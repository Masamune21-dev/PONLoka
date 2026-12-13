<?php

namespace Tests\Feature;

use App\Application\Commands\ImportOlt;
use App\Application\Commands\OltConnection;
use App\Infrastructure\Agent\ZteControl;
use App\Infrastructure\Agent\ZteProvision;
use App\Infrastructure\Agent\ZteReader;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OnuControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_writes_send_the_expected_integers_to_loopback(): void
    {
        if (! function_exists('snmp2_set')) {
            $this->markTestSkipped('Requires SNMP');
        }
        $script = <<<'PHP'
        $server = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
        echo explode(':', stream_socket_get_name($server, false))[1]."\n";
        stream_set_timeout($server, 5);
        foreach ([1,2] as $value) {
            $packet = stream_socket_recvfrom($server,2048,0,$peer);
            if (!$packet || !str_ends_with($packet,"\x05\x02\x01".chr($value)) || !str_contains($packet,"lab-write\xa3")) exit(1);
            $packet[strpos($packet,"\xa3")] = "\xa2";
            stream_socket_sendto($server,$packet,0,$peer);
        }
        PHP;
        $key = tempnam(sys_get_temp_dir(), 'kv-snmp-');
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
        try {
            file_put_contents($key, random_bytes(32));
            config(['monitoring.olt_key' => $key]);
            $port = (int) fgets($pipes[1]);
            $this->assertGreaterThan(0, $port);
            $profile = (object) ['write_secret' => OltConnection::cipher()->encryptString('lab-write')];
            $row = (object) ['slot' => 2, 'port' => 1, 'onu_index' => 5, 'ip' => '127.0.0.1', 'udp' => $port];
            $driver = new ZteControl;
            foreach (['enable', 'disable'] as $action) {
                $this->assertSame('sent', $driver->send($row, $profile, $action, fn () => true));
            }
        } finally {
            unlink($key);
            fclose($pipes[1]);
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function test_control_validates_scope_serial_confirmation_replay_and_poll(): void
    {
        $this->seed();
        $user = User::firstOrFail();
        $this->actingAs($user);
        $key = sys_get_temp_dir().'/kv-onu-'.Str::uuid();
        config(['monitoring.olt_key' => $key]);
        try {
            $this->artisan('nms:init', ['email' => $user->email])->assertSuccessful();
            $tenant = DB::table('tenants')->where('simulation', false)->sole()->id;
            $site = DB::table('sites')->where('tenant_id', $tenant)->sole()->id;
            $ip = '192.0.2.49';
            foreach (['snmp', 'telnet'] as $proto) {
                $this->artisan('nms:allow', ['site' => 'Utama', 'ip' => $ip] + ($proto === 'telnet' ? ['--protocol' => 'telnet', '--port' => 23] : []))->assertSuccessful();
            }
            $root = '/t/'.$tenant;
            $this->post($root.'/olts', ['site_id' => $site, 'name' => 'Lab', 'vendor' => 'ZTE', 'model' => 'C300', 'rack' => null, 'chassis_serial' => null, 'firmware' => null, 'connect' => true, 'ip' => $ip, 'snmp_port' => 161, 'community' => 'read-token', 'write_action' => 'replace', 'write_community' => 'other-token', 'cli_action' => 'replace', 'cli_transport' => 'telnet', 'cli_port' => 23, 'cli_username' => 'test', 'cli_password' => 'test'])->assertSessionHasNoErrors();
            $device = DB::table('olts')->where('tenant_id', $tenant)->sole();
            $sn = 'ZTEG00000099';
            $reply = ['driver' => 'zte', 'system' => ['sys_object_id' => '1.3.6.1.4.1.3902.1012', 'sys_descr' => 'C300'], 'ports' => [['slot' => 1, 'port' => 1]], 'onus' => [['slot' => 1, 'port' => 1, 'onu_id' => 5, 'serial_number' => $sn, 'phase_state' => 'Working', 'phase_state_code' => 3, 'admin_state_code' => 1]]];
            $poll = function ($data) use ($device) {
                DB::table('olt_connections')->where('olt_id', $device->id)->update(['last_attempt_at' => now()]);
                DB::transaction(fn () => app(ImportOlt::class)->apply($device, DB::table('olt_connections')->where('olt_id', $device->id)->sole(), $data));
            };
            $poll($reply);
            $row = DB::table('bindings')->where('olt_id', $device->id)->sole();
            $url = $root.'/onus/'.$row->onu_id.'/control';
            $params = ['binding_id' => $row->id, 'revision' => 1, 'serial' => $sn, 'confirm' => true, 'action' => 'delete', 'request_id' => (string) Str::uuid()];
            $reader = $this->mock(ZteReader::class);
            $reader->shouldReceive('deleted')->twice()->andReturn(false, true);
            $reader->shouldReceive('inspect')->times(7)->andReturn([], ...array_map(fn ($admin) => ['serial' => $admin === 0 ? 'ZTEG00000088' : $sn, 'phase' => 3, 'admin' => $admin], [0, 1, 2, 1, 1, 1]));
            $this->mock(ZteControl::class)->shouldReceive('send')->times(7)->andReturnUsing(fn ($target, $profile, $op, $verify) => $verify() ? 'sent' : 'mismatch');
            $this->postJson($url, $params)->assertUnprocessable();
            $this->postJson($url, ['delete_serial' => 'wrong'] + $params)->assertStatus(409);
            $this->postJson($url, ['action' => 'arbitrary'] + $params)->assertUnprocessable();
            $this->assertDatabaseCount('onu_controls', 0);
            $this->postJson($url, ['delete_serial' => $sn, 'request_id' => (string) Str::uuid()] + $params)
                ->assertStatus(502)->assertJsonPath('status', 'verify_failed');
            $this->assertDatabaseHas('onu_controls', ['binding_id' => $row->id, 'action' => 'delete', 'status' => 'verify_failed']);
            $this->assertDatabaseHas('bindings', ['id' => $row->id, 'ended_at' => null]);
            $this->travel(61)->seconds();
            $this->postJson($url, ['action' => 'reboot'] + $params)->assertStatus(409);
            foreach (['disable', 'enable', 'reboot', 'delete'] as $op) {
                $this->travel(61)->seconds();
                $req = ['action' => $op, 'request_id' => (string) Str::uuid(), 'delete_serial' => $sn] + $params;
                $this->postJson($url, $req)->assertStatus(202)->assertJsonPath('status', 'sent');
            }
            $this->postJson($url, $req)->assertStatus(409);
            $this->assertDatabaseHas('bindings', ['id' => $row->id, 'ended_at' => null]);
            $this->travel(61)->seconds();
            $poll(['onus' => []] + $reply);
            $this->assertNotNull(DB::table('bindings')->where('id', $row->id)->value('ended_at'));
            $this->assertDatabaseHas('onu_controls', ['action' => 'delete', 'status' => 'confirmed']);
            $poll($reply);
            $this->assertDatabaseHas('bindings', ['onu_id' => $row->onu_id, 'revision' => 2, 'ended_at' => null]);
            $reply['ports'][] = ['slot' => 1, 'port' => 2];
            $reply['uplinks'] = [['name' => 'xgei_1/19/10', 'link' => 2, 'admin' => 1, 'speed' => 0], ['name' => 'xgei_1/19/2', 'link' => 1, 'admin' => 1, 'speed' => 10000], ['name' => 'gpon-olt_1/1/1']];
            $poll($reply);
            $binding = DB::table('bindings')->where('olt_id', $device->id)->whereNull('ended_at')->sole();
            $oltUrl = $root.'/olts/'.$device->id;
            $dest = DB::table('pon_ports')->where('olt_id', $device->id)->where('port', 2)->sole()->id;
            $this->get($oltUrl.'/ports/'.$dest)->assertInertia(fn ($p) => $p->where('ponId', $dest)->where('view', 'olts'));
            $this->get($oltUrl.'/unconfigured?register=1')->assertInertia(fn ($p) => $p->where('oltSection', 'unconfigured')->has('registration.used')->missing('connection.cli_secret'));
            $this->get($oltUrl.'/register?copy='.$binding->id)->assertInertia(fn ($p) => $p->where('registration.source.serial', $sn)->missing('connection.cli_secret'));
            $this->get($oltUrl.'/uplinks')->assertInertia(fn ($p) => $p->where('oltSection', 'uplinks')->has('connection.uplinks', 2)->where('connection.uplinks.0.name', 'xgei_1/19/2')->where('connection.uplinks.0.link', 'up')->where('connection.uplinks.0.speed', 10000)->where('connection.uplinks.1.link', 'down')->where('connection.uplinks.1.speed', null)->missing('connection.cli_secret'));
            $ticketUrl = $oltUrl.'/terminal';
            $this->postJson($ticketUrl, [])->assertUnprocessable();
            $this->postJson($ticketUrl, ['confirm' => true])->assertOk()->assertJsonPath('same_origin', false);
            $ticket = $this->postJson($ticketUrl, ['confirm' => true], ['X-PONLoka-WebSocket' => '1'])
                ->assertOk()->assertJsonPath('same_origin', true)->json('ticket');
            $terminal = app(\App\Application\Commands\OltTerminal::class);
            $this->assertSame($device->id, $terminal->redeem($ticket, request()->getSchemeAndHttpHost())['olt']);
            try {
                $terminal->redeem($ticket, request()->getSchemeAndHttpHost());
                $this->fail('Reused terminal ticket');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
            $admin = ['site_id' => $site, 'user_id' => $user->id, 'ability' => 'users.manage'];
            DB::table('site_grants')->where($admin)->delete();
            $this->postJson($ticketUrl, ['confirm' => true])->assertForbidden();
            DB::table('site_grants')->insert($admin);
            $free = $oltUrl.'/ports/'.$dest.'/free-indices';
            $this->getJson($free)->assertOk()->assertJsonCount(128, 'indices');
            $this->getJson($oltUrl.'/ports/'.Str::uuid().'/free-indices')->assertNotFound();
            $api = $oltUrl.'/provision';
            $copy = ['action' => 'copy', 'request_id' => (string) Str::uuid(), 'source' => $binding->id, 'serial' => $sn, 'port_id' => $dest, 'index' => 7, 'confirm' => true];
            $sent = [];
            $this->mock(ZteProvision::class)->shouldReceive('sessionFor')->andReturnUsing(function ($device, $work) use (&$sent, $sn) {
                return $work(function ($line) use (&$sent, $sn) {
                    $sent[] = $line;

                    return match ($line) {
                        'show running-config interface gpon-olt_1/1/2' => "interface gpon-olt_1/1/2\n!",
                        'show running-config interface gpon-olt_1/1/1' => "interface gpon-olt_1/1/1\nonu 5 type ZTE sn $sn\n!",
                        'show running-config interface gpon-onu_1/1/1:5' => "interface gpon-onu_1/1/1:5\n name TEST\n tcont 1 name 1 profile GOLD\n!",
                        'show onu running config gpon-onu_1/1/1:5' => "pon-onu-mng gpon-onu_1/1/1:5\n service NET gemport 1 cos 0 vlan 99\n!",
                        'show gpon profile traffic' => in_array('profile traffic GOLD sir 128 pir 256', $sent) && ! in_array('no profile traffic GOLD', $sent) ? "Profile name: GOLD\n128 256 default default" : 'Total: 0',
                        'show interface optical-module-info gpon-olt_1/1/2' => "Optical module information:gpon-olt_1/1/2\nTxPower : 4.5(dbm)",
                        'show interface optical-module-info xgei_1/19/1' => "Optical module information:xgei_1/19/1\nRxPower : -7.25(dbm)",
                        'show interface port-status xgei_1/19/1' => 'xgei_1/19/1 hybrid 1 auto 10000 full off up up',
                        'show vlan port xgei_1/19/1' => 'TaggedVlan: 10-12,20'.(in_array('switchport vlan 77 tag', $sent) && ! in_array('no switchport vlan 77', $sent) ? ',77' : ''),
                        default => '',
                    };
                });
            });
            $this->postJson($api, ['confirm' => false] + $copy)->assertUnprocessable();
            $this->postJson($api, ['index' => 129] + $copy)->assertUnprocessable();
            $this->postJson($api, $copy)->assertOk();
            $this->assertNotContains(7, $this->getJson($free)->assertOk()->json('indices'));
            $this->assertContains("onu 7 type ZTE sn $sn", $sent);
            $this->assertContains('interface gpon-onu_1/1/2:7', $sent);
            $this->postJson($api, $copy)->assertStatus(409);
            $cloned = ['port' => 2, 'onu_id' => 7] + $reply['onus'][0];
            foreach ([[$cloned, $reply['onus'][0]], [$reply['onus'][0], $cloned]] as $both) {
                $poll(['onus' => $both] + $reply);
                $this->assertSame($binding->id, DB::table('bindings')->where('olt_id', $device->id)->whereNull('ended_at')->sole()->id);
                $this->assertDatabaseHas('olt_changes', ['status' => 'staged']);
            }
            try {
                $poll(['onus' => [$reply['onus'][0], $cloned, ['onu_id' => 11] + $cloned]] + $reply);
                $this->fail('Unapproved third address was accepted');
            } catch (\DomainException $e) {
                $this->assertSame('IDENTITY_CONFLICT', $e->getMessage());
            }
            $this->assertDatabaseHas('bindings', ['id' => $binding->id, 'ended_at' => null]);
            $poll(['onus' => [$cloned]] + $reply);
            $this->assertDatabaseHas('bindings', ['onu_id' => $row->onu_id, 'revision' => 3, 'port' => 2, 'onu_index' => 7, 'ended_at' => null]);
            $this->assertDatabaseHas('olt_changes', ['status' => 'moved']);
            $this->assertSame(1, DB::table('onus')->where('tenant_id', $tenant)->count());
            $post = fn ($action, $fields) => $this->postJson($api, ['confirm' => true, 'request_id' => (string) Str::uuid(), 'action' => $action] + $fields);
            $this->travel(61)->seconds();
            $uplink = ['interface' => 'xgei_1/19/1', 'vlan' => 77];
            $post('optics', ['port_id' => $dest, 'interface' => 'ignored'])->assertOk()->assertJsonPath('values.txpower', 4.5);
            $post('optics', ['port_id' => Str::uuid()->toString()])->assertNotFound();
            $post('uplink', $uplink)->assertOk()->assertJsonPath('optics.values.rxpower', -7.25)->assertJsonPath('vlans', [10, 11, 12, 20]);
            $this->travel(61)->seconds();
            $post('bind', ['interface' => "xgei_1/19/1\nexit"] + $uplink)->assertUnprocessable();
            $post('bind', $uplink)->assertOk()->assertJsonPath('vlans', [10, 11, 12, 20, 77]);
            $post('unbind', $uplink)->assertOk()->assertJsonPath('vlans', [10, 11, 12, 20]);
            $profile = ['kind' => 'Traffic', 'name' => 'GOLD', 'sir' => 128, 'pir' => 256];
            $post('add', ['pir' => 64] + $profile)->assertUnprocessable();
            $post('add', $profile)->assertOk();
            $post('remove', $profile)->assertOk();
            $this->assertContains('profile traffic GOLD sir 128 pir 256', $sent);
            $this->assertContains('no profile traffic GOLD', $sent);
            $preview = $post('preview', ['port_id' => $dest, 'serial' => 'ZTEG00000133', 'index' => 8, 'name' => 'Test', 'type' => 'ZTE', 'wan' => 'pppoe', 'username' => 'password', 'password' => 'LABSECRET', 'services' => [['service' => 'NET', 'vlan' => 22, 'tcont' => 'GOLD']]])->assertOk()->json('preview');
            $this->assertStringNotContainsString('LABSECRET', $preview);
            $this->assertStringContainsString('password ********', $preview);
            $advanced = [
                'port_id' => $dest, 'serial' => 'ZTEG00000144', 'index' => 9, 'name' => 'Test', 'type' => 'ZTE',
                'advanced' => [
                    'tconts' => [['id' => 2, 'profile' => 'GOLD', 'gap' => 'mode0']],
                    'gemports' => [['id' => 3, 'tcont' => 2, 'traffic_down' => 'LIMIT'], ['id' => 5, 'tcont' => 2]],
                    'service_ports' => [['id' => 7, 'vport' => 3, 'user_vlan' => 41, 'vlan' => 42]],
                    'services' => [['name' => 'NET', 'gem' => 3, 'mode' => 'vlanpri', 'cos' => 0, 'vlan' => 42],
                        ['name' => 'TV', 'gem' => 5, 'mode' => 'transparent']],
                    'vlan_ports' => [['port_type' => 'veip', 'port' => 1, 'mode' => 'tag', 'priority' => 0, 'def_vlan' => 41]],
                    'wan_ips' => [
                        ['id' => 1, 'host' => 1, 'mode' => 'pppoe', 'pppoe_username' => 'test', 'pppoe_password' => 'SECRET_A'],
                        ['id' => 2, 'host' => 2, 'mode' => 'static', 'static_ip' => '192.0.2.3', 'ip_profile' => 'LAB', 'static_mask_length' => 25],
                        ['id' => 3, 'host' => 3, 'mode' => 'dhcp', 'ping_response' => true],
                    ],
                    'tr069' => true, 'acs_url' => 'https://acs.example.test/', 'acs_username' => 'test', 'acs_password' => 'SECRET_B',
                    'remote_ont' => true, 'remote_ont_id' => 1, 'remote_ont_mode' => 'discard', 'remote_ont_protocol' => 'web',
                ],
            ];
            $before = $sent;
            $preview = $post('preview', $advanced)->assertOk()->json('preview');
            $this->postJson($oltUrl.'/registration-preview', $advanced)->assertOk()->assertJsonPath('preview', $preview);
            $this->postJson($oltUrl.'/registration-preview', ['action' => 'register'] + $advanced)->assertUnprocessable();
            $this->assertSame($before, $sent);
            $this->assertStringNotContainsString('SECRET_', $preview);
            $this->assertSame(2, substr_count($preview, 'password ********'));
            $this->assertStringContainsString('gemport 3 traffic-limit downstream LIMIT', $preview);
            $this->assertStringContainsString('service-port 7 vport 3 user-vlan 41 vlan 42', $preview);
            $this->assertStringContainsString("service TV gemport 5\n", $preview);
            $this->assertStringContainsString('vlan port veip_1 mode tag def-vlan 41 priority 0', $preview);
            $this->assertStringContainsString('mask 255.255.255.128 host 2', $preview);
            $this->assertStringContainsString('wan-ip 3 ping-response enable traceroute-response disable', $preview);
            $this->assertStringContainsString('security-mgmt 1 state enable mode discard protocol web', $preview);
            $this->assertDatabaseMissing('olt_changes', ['action' => 'preview']);
            $this->travel(61)->seconds();
            $post('register', $advanced)->assertOk();
            $this->assertContains('gemport 5 tcont 2', $sent);
            $this->assertContains('service NET gemport 3 cos 0 vlan 42', $sent);
            $post('register', ['port_id' => $dest, 'serial' => 'ZTEG00000133', 'index' => 8, 'name' => 'Test', 'type' => 'ZTE', 'wan' => 'bridge', 'services' => [['service' => 'NET', 'vlan' => 22, 'tcont' => 'GOLD'], ['service' => 'IPTV', 'vlan' => 24, 'tcont' => 'TV', 'up' => 'U', 'down' => 'D']]])->assertOk();
            $this->assertContains('gemport 2 traffic-limit upstream U downstream D', $sent);
            $inspectPort = $oltUrl.'/ports/'.$dest.'/inspect';
            $reader->shouldReceive('inspectPort')->twice()->andReturn(
                [7 => ['serial' => $sn, 'phase' => 3, 'rx' => -21500, 'admin' => 1]],
                [7 => ['serial' => 'TEST00000002', 'phase' => 3, 'rx' => -17000]]
            );
            $this->postJson($inspectPort)->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.reading.rx_dbm', -21.5)->assertJsonMissingPath('rows.0.id');
            $this->postJson($inspectPort)->assertOk()->assertJsonPath('rows.0.reading', null);
            $this->travel(61)->seconds();
            $current = DB::table('bindings')->where('onu_id', $row->onu_id)->whereNull('ended_at')->sole();
            $this->postJson($url, ['request_id' => (string) Str::uuid(), 'binding_id' => $current->id, 'revision' => $current->revision, 'delete_serial' => $sn] + $params)
                ->assertOk()->assertJsonPath('status', 'confirmed');
            $this->assertDatabaseMissing('bindings', ['onu_id' => $row->onu_id, 'ended_at' => null]);

            // A sent deletion can be confirmed even if a known duplicate remains on another PON.
            $this->travel(61)->seconds();
            $poll(['onus' => [$cloned]] + $reply);
            $poll(['onus' => [$cloned, $reply['onus'][0]]] + $reply);
            $source = DB::table('bindings')->where('onu_id', $row->onu_id)->whereNull('ended_at')->sole();
            $this->assertSame(2, $source->port);
            DB::table('onu_controls')->insert(['id' => (string) Str::uuid(), 'actor_id' => $user->id, 'binding_id' => $source->id,
                'action' => 'delete', 'status' => 'sent', 'created_at' => now(), 'finished_at' => now()]);
            $this->travel(61)->seconds();
            $poll($reply);
            $this->assertDatabaseHas('onu_controls', ['binding_id' => $source->id, 'status' => 'confirmed']);
            $this->assertDatabaseHas('bindings', ['onu_id' => $row->onu_id, 'port' => 1, 'ended_at' => null]);

            DB::table('site_grants')->where(['site_id' => $site, 'ability' => 'olt.connection.manage'])->delete();
            $this->postJson($inspectPort)->assertNotFound();
            $this->postJson($url, $req)->assertNotFound();
            $post('bind', $uplink)->assertNotFound();
            $this->get($oltUrl.'/register')->assertNotFound();
            $this->get($oltUrl.'/unconfigured?register=1')->assertNotFound();
        } finally {
            if (is_file($key)) {
                unlink($key);
            }
        }
    }
}
