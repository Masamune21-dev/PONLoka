<?php

namespace Tests\Feature;

use App\Application\Commands\OltConnection;
use App\Application\Commands\OltMeasurements;
use App\Application\Commands\OnuDuplicates;
use App\Infrastructure\Agent\ZteLoginCheck;
use App\Infrastructure\Agent\ZteReader;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class LiveOltTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_admin_on_empty_database(): void
    {
        $key = sys_get_temp_dir().'/olt-'.bin2hex(random_bytes(12));
        config(['monitoring.olt_key' => $key]);
        try {
            $args = ['email' => 'owner@example.test', '--create-admin' => true];
            $password = bin2hex(random_bytes(16));
            $this->artisan('nms:init', $args)
                ->expectsQuestion('Kata sandi administrator (minimal 12 karakter)', $password)
                ->expectsQuestion('Ulangi kata sandi', $password)
                ->assertSuccessful();
            $this->assertTrue(auth()->attempt(['email' => $args['email'], 'password' => $password]));
            $this->assertDatabaseHas('site_grants', ['user_id' => auth()->id(), 'ability' => 'users.manage']);
            $this->artisan('nms:init', ['email' => 'other@example.test', '--create-admin' => true])->assertFailed();
            $this->assertDatabaseCount('users', 1);
        } finally {
            if (file_exists($key)) {
                unlink($key);
            }
        }
    }

    public function test_optional_profiles_are_scoped_encrypted_and_removable(): void
    {
        $this->seed();
        $key = sys_get_temp_dir().'/olt-'.bin2hex(random_bytes(12));
        config(['monitoring.olt_key' => $key]);
        try {
            $owner = User::firstOrFail();
            $this->actingAs($owner);
            $this->artisan('nms:init', ['email' => $owner->email])->assertSuccessful();
            $tenant = DB::table('tenants')->where('simulation', false)->sole()->id;
            $site = DB::table('sites')->where('tenant_id', $tenant)->sole()->id;
            $url = '/t/'.$tenant.'/olts';
            $base = ['site_id' => $site, 'name' => 'Network', 'vendor' => 'ZTE', 'model' => 'C320', 'rack' => null, 'firmware' => null, 'chassis_serial' => null, 'connect' => true, 'ip' => '192.0.2.49', 'snmp_port' => 161];
            $data = $base + ['community' => 'read-token', 'write_action' => 'replace', 'write_community' => 'write-token', 'cli_action' => 'replace', 'cli_transport' => 'ssh', 'cli_port' => 22, 'cli_username' => 'operator-test', 'cli_password' => ' private-token '];
            $args = ['site' => 'Utama', 'ip' => $base['ip']];
            $this->artisan('nms:allow', $args)->assertSuccessful();
            $this->post($url, $data)->assertSessionHasErrors('cli_port');
            foreach (['community', 'write_community', 'cli_username', 'cli_password'] as $field) {
                $this->assertNull(session()->getOldInput($field));
            }
            $this->assertDatabaseCount('olt_connections', 0);
            $this->artisan('nms:allow', $args + ['--protocol' => 'ssh'])->assertSuccessful();
            $this->post($url, ['cli_transport' => 'telnet'] + $data)->assertSessionHasErrors('cli_port');
            $this->post($url, ['write_community' => 'read-token'] + $data)->assertSessionHasErrors('write_community');
            $this->post($url, $data)->assertSessionHasNoErrors()->assertStatus(303);
            $profile = DB::table('olt_access_profiles')->sole();
            $url .= '/'.$profile->olt_id;
            $cipher = OltConnection::cipher();
            $this->assertSame('write-token', $cipher->decryptString($profile->write_secret));
            $this->assertSame(['username' => 'operator-test', 'password' => ' private-token '], json_decode($cipher->decryptString($profile->cli_secret), true));
            $view = $this->get($url)->assertOk();
            foreach (['write-token', 'private-token', 'operator-test', $profile->cli_secret, $profile->write_secret] as $secret) {
                $view->assertDontSee($secret);
                $this->assertStringNotContainsString($secret, DB::table('inventory_changes')->sole()->changes);
            }
            $this->patch($url, $base + ['revision' => 0, 'community' => 'write-token'])->assertSessionHasErrors('write_community');
            $this->patch($url, $base + ['revision' => 0, 'write_action' => 'replace', 'write_community' => 'rotated'])->assertSessionHasNoErrors()->assertStatus(303);
            $this->assertSame('rotated', $cipher->decryptString(DB::table('olt_access_profiles')->value('write_secret')));
            $this->assertSame($profile->cli_secret, DB::table('olt_access_profiles')->value('cli_secret'));
            $login = $this->mock(ZteLoginCheck::class);
            $login->shouldReceive('check')->once()->with($base['ip'], 23, ['username' => 'operator-test', 'password' => ' private-token '])->andReturn('authenticated');
            $this->post($url.'/access-check')->assertSessionHasErrors('confirm');
            $this->post($url.'/access-check', ['confirm' => true])->assertStatus(303);
            $this->assertDatabaseHas('olt_access_checks', ['write_status' => 'stored', 'cli_status' => 'unsupported']);
            $this->artisan('nms:allow', $args + ['--protocol' => 'telnet'])->assertSuccessful();
            $this->patch($url, ['revision' => 1, 'cli_transport' => 'telnet', 'cli_port' => 23] + $data)->assertStatus(303);
            $this->assertNull(OltConnection::display($profile->olt_id, $owner->id)->access_check);
            $this->post($url.'/access-check', ['confirm' => true])->assertSessionHasErrors('access_check');
            $this->travel(61)->seconds();
            $this->post($url.'/access-check', ['confirm' => true])->assertStatus(303);
            $this->assertDatabaseHas('olt_access_checks', ['cli_status' => 'unverified']);
            DB::table('olts')->where('id', $profile->olt_id)->update(['last_success_at' => now()]);
            DB::table('olt_connections')->where('olt_id', $profile->olt_id)->update(['sys_object_id' => '1.3.6.1.4.1.3902.1012']);
            $this->travel(61)->seconds();
            $this->post($url.'/access-check', ['confirm' => true, 'ip' => '192.0.2.99'])->assertStatus(303);
            $this->assertSame('authenticated', OltConnection::display($profile->olt_id, $owner->id)->access_check->cli_status);
            $this->post($url.'/service-profiles', ['confirm' => true])->assertSessionHasErrors('confirm_profiles');
            $params = ['confirm' => true, 'confirm_profiles' => true];
            $this->post($url.'/service-profiles', $params)->assertSessionHasErrors('access_check');
            $login->shouldReceive('catalog')->twice()->with($base['ip'], 23, ['username' => 'operator-test', 'password' => ' private-token '])->andReturn([['kind' => 'VLAN', 'name' => 'internet', 'details' => ['CVLAN' => '123']]], []);
            $this->travel(61)->seconds();
            $this->post($url.'/service-profiles', $params)->assertSessionHasNoErrors();
            $this->assertDatabaseHas('olt_access_checks', ['catalog_request' => true, 'cli_status' => 'authenticated']);
            $this->travel(61)->seconds();
            $this->post($url.'/service-profiles', $params)->assertSessionHasErrors('catalog');
            $this->get($url.'/profiles')->assertInertia(fn ($p) => $p->where('oltSection', 'profiles')->where('connection.catalog.0.name', 'internet')->missing('connection.discovery')->has('ports', 0));
            $this->assertSame('internet', OltConnection::display($profile->olt_id, $owner->id)->catalog[0]['name']);
            $this->artisan('nms:allow', $args + ['--protocol' => 'telnet', '--remove' => true])->assertSuccessful();
            $this->travel(61)->seconds();
            $this->post($url.'/access-check', ['confirm' => true])->assertStatus(303);
            $this->assertDatabaseHas('olt_access_checks', ['cli_status' => 'not_allowed']);
            $this->patch($url, $base + ['revision' => 2, 'write_action' => 'remove', 'cli_action' => 'remove'])->assertStatus(303);
            $this->assertDatabaseCount('olt_access_profiles', 0);
            $this->assertDatabaseCount('olt_connections', 1);
        } finally {
            if (is_file($key)) {
                unlink($key);
            }
        }
    }

    public function test_discovery_retains_first_detection_and_rejects_unknown_ports(): void
    {
        $row = ['slot' => 1, 'port' => 1, 'serial' => 'ZTEG00000001'];
        $measurement = new OltMeasurements(['discovery' => [$row, ['port' => 2] + $row, $row]]);
        $ports = ['1/1' => true, '1/2' => true];
        $previous = json_encode([['first_seen' => '2026-01-01T00:00:00Z'] + $row]);
        $snapshot = $measurement->discovery($previous, $ports, [$row['serial'] => 1]);
        $items = json_decode($snapshot['discovery'], true);
        $this->assertCount(2, $items);
        $this->assertSame('2026-01-01T00:00:00Z', $items[0]['first_seen']);
        $this->assertTrue($items[0]['duplicate']);
        $this->assertTrue($items[1]['registered']);
        $this->assertSame(['discovery_ok' => false], $measurement->discovery($previous, ['1/1' => true], []));
    }

    public function test_duplicate_serial_follows_only_the_online_pon_and_preserves_history(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->withoutVite();
        $key = sys_get_temp_dir().'/olt-'.bin2hex(random_bytes(12));
        config(['monitoring.olt_key' => $key]);
        try {
            $this->artisan('nms:init', ['email' => $user->email])->assertSuccessful();
            $tenant = DB::table('tenants')->sole()->id;
            $site = DB::table('sites')->sole()->id;
            $this->artisan('nms:allow', ['site' => $site, 'ip' => '192.0.2.10'])->assertSuccessful();
            $url = "/t/$tenant/olts";
            $this->post($url, ['site_id' => $site, 'name' => 'Lab', 'vendor' => 'ZTE', 'model' => 'C300', 'rack' => null, 'firmware' => null, 'chassis_serial' => null, 'connect' => true, 'ip' => '192.0.2.10', 'snmp_port' => 161, 'community' => 'lab-read'])->assertSessionHasNoErrors();
            $id = DB::table('olts')->sole()->id;
            $sn = 'ZTEG00000001';
            $a = ['slot' => 2, 'port' => 15, 'onu_id' => 28, 'serial_number' => $sn, 'phase_state' => 'Working', 'phase_state_code' => 3, 'rx_power_dbm' => -23];
            $b = ['slot' => 3, 'port' => 5, 'onu_id' => 4, 'rx_power_dbm' => -19] + $a;
            $other = ['serial_number' => 'ZTEG00000002', 'onu_id' => 9] + $a;
            $off = ['phase_state' => 'LOS', 'phase_state_code' => 1, 'rx_power_dbm' => null];
            $reader = $this->mock(ZteReader::class);
            $poll = function (array $rows) use ($reader, $other) {
                $reader->shouldReceive('read')->once()->andReturn(['driver' => 'zte', 'system' => ['sys_object_id' => '1.3.6.1.4.1.3902.1012', 'sys_descr' => 'C300'], 'ports' => [['slot' => 2, 'port' => 15], ['slot' => 3, 'port' => 5]], 'onus' => [...$rows, $other]]);
                $this->travel(61)->seconds();
                $this->artisan('nms:poll')->assertSuccessful();

                return DB::table('poll_jobs')->orderByDesc('queued_at')->first();
            };
            $poll([$off + $a]);
            $original = DB::table('bindings')->where('onu_index', 28)->sole();
            $job = $poll([$b, $off + $a]);
            $this->assertSame('succeeded', $job->state);
            $this->assertSame(2, $job->observations);
            $this->assertDatabaseHas('bindings', ['onu_id' => $original->onu_id, 'revision' => 2, 'slot' => 3, 'port' => 5, 'onu_index' => 4, 'rx_dbm' => -19, 'ended_at' => null]);
            $this->assertDatabaseHas('onu_samples', ['binding_id' => $original->id]);
            $this->assertSame(['2/15/28'], OnuDuplicates::reserved($id));
            $this->get("/t/$tenant/operations")->assertInertia(fn ($p) => $p->where('olts.0.duplicates.0.selected', '3/5/4'));
            $poll([$off + $a, $b]);
            $this->assertDatabaseCount('bindings', 3);
            $this->assertSame('partial', $poll([$a, $b])->state);
            $this->assertSame(1, DB::table('poll_jobs')->orderByDesc('queued_at')->value('observations'));
            $this->assertSame('succeeded', $poll([$off + $a, $off + $b])->state);
            $this->assertDatabaseHas('bindings', ['onu_id' => $original->onu_id, 'revision' => 2, 'oper' => 'los', 'ended_at' => null]);
            $this->assertSame('succeeded', $poll([$a, $off + $b])->state);
            $this->assertDatabaseHas('bindings', ['onu_id' => $original->onu_id, 'revision' => 3, 'port' => 15, 'ended_at' => null]);
            $this->assertSame('succeeded', $poll([$a])->state);
            $this->assertDatabaseHas('olt_connections', ['olt_id' => $id, 'serial_conflicts' => null, 'error' => null]);
            $this->assertDatabaseCount('onus', 2);
        } finally {
            if (is_file($key)) {
                unlink($key);
            }
        }
    }

    public function test_live_inventory_and_scoped_read(): void
    {
        $this->seed();
        $key = sys_get_temp_dir().'/olt-'.bin2hex(random_bytes(12));
        config(['monitoring.olt_key' => $key]);
        try {
            $owner = User::firstOrFail();
            $this->actingAs($owner);
            $this->artisan('nms:init', ['email' => $owner->email])->assertSuccessful();
            $tenant = DB::table('tenants')->where('simulation', false)->sole()->id;
            $site = DB::table('sites')->where('tenant_id', $tenant)->sole()->id;
            $this->get('/')->assertRedirect('/t/'.$tenant);
            $this->get('/t/'.DB::table('tenants')->where('simulation', true)->value('id').'/olts')->assertRedirect('/');
            $url = '/t/'.$tenant.'/olts';
            $this->get($url)->assertOk()->assertDontSee('OLT-SLEMAN-01');
            $data = ['site_id' => $site, 'name' => 'Network', 'vendor' => 'ZTE', 'model' => 'C300', 'rack' => null, 'firmware' => null, 'chassis_serial' => null, 'connect' => true, 'ip' => '192.0.2.49', 'snmp_port' => 161, 'community' => 'read-token'];
            $this->post($url, $data)->assertSessionHasErrors('ip');
            $this->assertDatabaseMissing('olts', ['tenant_id' => $tenant]);
            $this->assertNull(session()->getOldInput('community'));
            $this->artisan('nms:allow', ['site' => 'Utama', 'ip' => $data['ip']])->assertSuccessful();
            $this->post($url, $data)->assertSessionHasNoErrors()->assertStatus(303);
            $id = DB::table('olts')->where('tenant_id', $tenant)->sole()->id;
            $url .= '/'.$id;
            $secret = DB::table('olt_connections')->sole()->secret;
            $this->assertSame($data['community'], OltConnection::cipher()->decryptString($secret));
            $this->assertStringNotContainsString($data['community'], DB::table('inventory_changes')->sole()->changes);
            $this->get($url)->assertOk()->assertDontSee($secret)->assertDontSee($data['community']);
            $reply = ['driver' => 'zte', 'system' => ['sys_object_id' => '.1.3.6.1.4.1.3902.1012', 'sys_descr' => 'C300 Version V2.1.0 Software, Copyright (c) by ZTE Corporation Compiled', 'chassis_serial' => '012345678912'], 'ports' => [['slot' => 1, 'port' => 1, 'oper_status_code' => 1]], 'onus' => [['slot' => 1, 'port' => 1, 'onu_id' => 5, 'name' => 'Link', 'description' => 'Unit', 'serial_number' => 'ZTEG00000099', 'phase_state' => 'Working', 'phase_state_code' => 3, 'rx_power_dbm' => -22.1]]];
            $reply['system']['cards'] = [['index' => 30, 'model' => 'GTGH', 'description' => 'GPON', 'software' => 'V2.1.0', 'serial' => 'TEST-CARD']];
            $reply['onus'][0] += ['type_name' => 'Model-A', 'admin_state_code' => 1, 'last_down_cause' => 'DyingGasp', 'last_down_cause_code' => 9];
            $reply['ports'][0]['if_index'] = 11;
            $reply['onus'][0]['if_index'] = 22;
            $reply['system']['sys_uptime'] = '12000';
            $reply['measurements'] = ['discovery' => [['serial' => 'ABCD00000001', 'slot' => 1, 'port' => 1]], 'tx' => ['22.5.1' => 16194], 'distance' => ['11.5' => 7725], 'counter_time' => 160, 'counters' => [11 => ['in' => '7500100', 'out' => '15000100']]];
            $reply['uplinks'] = [['name' => 'xgei_1/19/1', 'index' => 33, 'link' => 1]];
            $reply['measurements']['counters'][33] = $reply['measurements']['counters'][11];
            $at = now()->timestamp;
            $reply['measurements']['counter_time'] = $at;
            $partial = $reply;
            $partial['onus'] = [];
            $partial['ports'][0]['oper_status_code'] = 2;
            $duplicates = $reply;
            $duplicates['system']['sys_uptime'] = '6000';
            $duplicates['measurements']['counter_time'] = $at - 60;
            $duplicates['measurements']['counters'][33] = $duplicates['measurements']['counters'][11] = ['in' => '100', 'out' => '100'];
            foreach ([6, 7] as $index) {
                $duplicates['onus'][] = ['serial_number' => 'ZTEG00000088', 'onu_id' => $index] + $reply['onus'][0];
            }
            $collision = $reply;
            // A warning still commits independent PON counters between these two samples.
            $collision['system']['sys_uptime'] = '9000';
            $collision['measurements']['counter_time'] = $at - 30;
            $collision['measurements']['counters'][33] = $collision['measurements']['counters'][11] = ['in' => '3750100', 'out' => '7500100'];
            $collision['onus'][] = ['onu_id' => 8] + $reply['onus'][0];
            $reader = $this->mock(ZteReader::class);
            $reader->shouldReceive('read')->times(4)->andReturn($duplicates, $collision, $reply, $partial);
            $this->artisan('nms:poll')->assertSuccessful();
            $this->assertDatabaseHas('poll_jobs', ['olt_id' => $id, 'state' => 'partial', 'observations' => 1, 'error_code' => 'DUPLICATE_SERIAL']);
            $this->assertDatabaseMissing('onus', ['tenant_id' => $tenant, 'serial' => 'ZTEG00000088']);
            $this->assertSame([['1/1/6', '1/1/7']], OltConnection::display($id, $owner->id)->conflicts);
            $this->post($url.'/poll', ['action' => 'refresh'])->assertStatus(303);
            $this->artisan('nms:poll')->assertSuccessful();
            $this->assertDatabaseHas('olt_connections', ['olt_id' => $id, 'error' => null]);
            $this->assertDatabaseHas('poll_jobs', ['olt_id' => $id, 'state' => 'partial', 'observations' => 0, 'error_code' => 'DUPLICATE_SERIAL']);
            $this->get('/t/'.$tenant.'/operations')->assertInertia(fn ($page) => $page
                ->where('olts.0.duplicates.0.serial', 'ZTEG00000099')
                ->where('olts.0.duplicates.0.selected', null)
                ->where('olts.0.duplicates.0.locations.1.address', '1/1/8'));
            $this->post($url.'/poll', ['action' => 'refresh'])->assertStatus(303);
            $this->artisan('nms:poll')->assertSuccessful();
            $this->assertSame(null, DB::table('olt_connections')->value('error'));
            $this->get($url.'/unconfigured')->assertInertia(fn ($p) => $p->where('oltSection', 'unconfigured')->where('connection.discovery.0.serial', 'ABCD00000001')->where('connection.discovery_ok', true)->missing('connection.ip')->missing('connection.catalog')->missing('ports.0.members'));
            $portId = DB::table('pon_ports')->where('olt_id', $id)->sole()->id;
            $traffic = $url.'/traffic?minutes=15&interface=';
            $this->getJson($traffic.$portId)->assertOk()->assertJsonCount(3, 'samples')
                ->assertJsonPath('samples.0.up_mbps', null)->assertJsonPath('samples.2.up_mbps', 1)
                ->assertJsonPath('samples.2.down_mbps', 2)->assertJsonMissingPath('samples.2.in');
            $this->getJson($traffic.'xgei_1/19/1')->assertOk()
                ->assertJsonPath('samples.2.down_mbps', 1)->assertJsonPath('samples.2.up_mbps', 2);
            $this->getJson($url.'/traffic?minutes=999&interface='.$portId)->assertUnprocessable();
            $this->get($url)->assertInertia(fn ($p) => $p->where('oltSection', 'detail')->missing('connection.discovery')->missing('connection.catalog')->where('ports.0.traffic.up_mbps', 1)->missing('ports.0.traffic.in')->where('connection.cards.0.model', 'GTGH')->where('connection.cards.0.index', 30));
            $this->get('/t/'.$tenant.'/onus')->assertInertia(fn ($p) => $p->where('causes.0.code', 9)->where('causes.0.label', 'DyingGasp'));
            $directory = '/api/v2/tenants/'.$tenant.'/onus';
            $this->getJson($directory.'?q=model-a&admin_state=active&cause_code=9')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.optical.distance_m', 7725)->assertJsonPath('data.0.optical.onu_tx_dbm', 2.388)->assertJsonPath('data.0.diagnostics.type', 'Model-A')->assertJsonPath('data.0.diagnostics.phase', 'Working')->assertJsonPath('data.0.diagnostics.cause', 'DyingGasp')->assertJsonPath('data.0.state.last_down', null);
            $this->getJson($directory.'?admin_state=disabled')->assertJsonCount(0, 'data');
            $this->getJson($directory.'?cause_code=0')->assertJsonCount(0, 'data');
            $this->getJson($directory.'?cause_code=-1')->assertUnprocessable();
            $this->getJson($directory.'?admin_state=wrong')->assertUnprocessable();
            $this->assertSame([], OltConnection::display($id, $owner->id)->conflicts);
            $this->get($url)->assertInertia(fn ($p) => $p->where('olts.0.detected_firmware', 'V2.1.0')->where('olts.0.detected_serial', '012345678912')->where('olts.0.chassis_serial', null));
            $this->assertDatabaseHas('poll_jobs', ['olt_id' => $id, 'state' => 'succeeded', 'observations' => 1]);
            $this->assertDatabaseHas('onus', ['tenant_id' => $tenant, 'name' => 'Link', 'description' => 'Unit']);
            $binding = DB::table('bindings')->where('olt_id', $id)->sole();
            $this->assertSame('online', $binding->oper);
            $inspect = '/t/'.$tenant.'/onus/'.$binding->onu_id.'/inspect';
            $params = ['binding_id' => $binding->id, 'revision' => $binding->revision];
            $reader->shouldReceive('inspect')->twice()->andReturn(['serial' => 'ZTEG00000099', 'phase' => 3, 'admin' => 1, 'distance' => 6123, 'rx' => 64032, 'tx' => 16000], ['serial' => 'ZTEG00000098', 'phase' => 3]);
            $this->postJson($inspect, ['revision' => 999] + $params)->assertStatus(409);
            $this->postJson($inspect, $params)->assertOk()->assertJsonPath('rx_dbm', -33.008)->assertJsonPath('distance_m', 6123)->assertJsonPath('tx_dbm', 2)->assertJsonMissingPath('serial');
            $this->postJson($inspect, $params)->assertStatus(502);
            $this->assertDatabaseHas('bindings', ['id' => $binding->id, 'distance_m' => 7725]);
            $this->assertDatabaseMissing('onus', ['serial' => 'ABCD00000001']);
            $this->assertDatabaseHas('onu_samples', ['binding_id' => $binding->id, 'rx_milli' => -22100]);
            $this->post($url.'/poll', ['action' => 'pause'])->assertStatus(303);
            $this->postJson($inspect, $params)->assertStatus(409);
            $this->artisan('nms:poll')->assertSuccessful();
            $this->post($url.'/poll', ['action' => 'resume'])->assertStatus(303);
            $this->artisan('nms:poll')->assertSuccessful();
            $this->assertDatabaseHas('olt_connections', ['error' => 'INCOMPLETE_READ']);
            $this->assertDatabaseHas('pon_ports', ['olt_id' => $id, 'link_state' => 'up']);
            $this->artisan('nms:allow', ['site' => 'Utama', 'ip' => $data['ip'], '--remove' => true])->assertSuccessful();
            $this->post($url.'/poll', ['action' => 'refresh'])->assertStatus(303);
            $this->artisan('nms:poll')->assertSuccessful();
            $this->assertDatabaseHas('olt_connections', ['error' => 'NOT_ALLOWED']);
            DB::table('site_grants')->where(['site_id' => $site, 'ability' => 'olt.connection.manage'])->delete();
            $this->get($url)->assertOk()->assertDontSee($data['ip']);
            $this->getJson($traffic.'xgei_1/19/1')->assertNotFound();
            $this->get($url.'/profiles')->assertNotFound();
            $this->postJson($inspect, $params)->assertNotFound();
            $this->get($url.'/unconfigured')->assertOk()->assertDontSee($data['ip']);
            $this->post($url.'/poll', ['action' => 'refresh'])->assertNotFound();
        } finally {
            if (is_file($key)) {
                unlink($key);
            }
        }
    }
}
