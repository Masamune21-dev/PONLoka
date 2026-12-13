<?php

namespace Tests\Feature;

use App\Infrastructure\Agent\ZteReader;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PollingSwitchTest extends TestCase
{
    use RefreshDatabase;

    public function test_network_switch_stops_polling_and_preserves_per_device_pauses(): void
    {
        $key = sys_get_temp_dir().'/olt-'.bin2hex(random_bytes(12));
        config(['monitoring.olt_key' => $key]);
        try {
            $user = User::factory()->create();
            $this->actingAs($user);
            $this->artisan('nms:init', ['email' => $user->email])->assertSuccessful();
            $tenant = DB::table('tenants')->sole()->id;
            $site = DB::table('sites')->sole()->id;
            $root = '/t/'.$tenant;
            $add = function ($n) use ($root, $site) {
                $ip = "192.0.2.$n";
                $this->artisan('nms:allow', ['site' => $site, 'ip' => $ip])->assertSuccessful();
                $this->post($root.'/olts', ['site_id' => $site, 'name' => "OLT-$n", 'vendor' => 'ZTE',
                    'model' => 'C300', 'rack' => null, 'chassis_serial' => null, 'firmware' => null,
                    'connect' => true, 'ip' => $ip, 'snmp_port' => 161, 'community' => 'read-token'])->assertStatus(303);

                return DB::table('olts')->where('name', "OLT-$n")->sole()->id;
            };
            $first = $add(1);
            $second = $add(2);
            $third = $add(3);
            $this->post("$root/olts/$first/poll", ['action' => 'pause'])->assertStatus(303);
            $this->get("$root/operations")->assertInertia(fn ($page) => $page
                ->where('olts.0.polling_paused', true)->where('olts.1.polling_paused', false)
                ->where('managedSites.0.can_connect', true));
            $this->assertDatabaseHas('nms_audit', ['action' => 'olt.poll.pause', 'target' => $first]);
            $connection = ['user_id' => $user->id, 'site_id' => $site, 'ability' => 'olt.connection.manage'];
            DB::table('site_grants')->where($connection)->delete();
            $this->postJson("$root/olts/$first/poll", ['action' => 'resume'])->assertNotFound();
            DB::table('site_grants')->insert($connection);
            $grant = ['user_id' => $user->id, 'site_id' => $site, 'ability' => 'settings.manage'];
            DB::table('site_grants')->where($grant)->delete();
            $this->post("$root/polling", ['action' => 'pause'])->assertForbidden();
            DB::table('site_grants')->insert($grant);
            DB::table('poll_jobs')->where('olt_id', $second)->update(['state' => 'leased']);
            $this->post("$root/polling", ['action' => 'pause'])->assertStatus(303);
            foreach ([$second, $third] as $id) {
                $this->assertDatabaseHas('poll_jobs', ['olt_id' => $id, 'state' => 'failed', 'error_code' => 'PAUSED']);
            }
            $this->post("$root/olts/$first/poll", ['action' => 'resume'])->assertStatus(303);
            $this->assertDatabaseHas('olt_connections', ['olt_id' => $first, 'paused' => false]);
            $this->post("$root/olts/$first/poll", ['action' => 'pause'])->assertStatus(303);
            $this->assertDatabaseMissing('poll_jobs', ['state' => 'queued']);
            $fourth = $add(4);
            $this->assertDatabaseMissing('poll_jobs', ['olt_id' => $fourth]);
            $this->postJson("$root/olts/$second/poll", ['action' => 'refresh'])->assertUnprocessable();
            $this->artisan('nms:poll')->assertSuccessful();
            $this->assertDatabaseCount('poll_jobs', 3);
            $this->assertDatabaseHas('nms_audit', ['action' => 'polling.pause', 'status' => 303]);
            $this->post("$root/polling", ['action' => 'resume'])->assertStatus(303);
            $this->mock(ZteReader::class)->shouldReceive('read')->times(3)->andThrow(new \DomainException('SNMP_READ_FAILED'));
            $this->artisan('nms:poll')->assertSuccessful();
            $this->assertDatabaseCount('poll_jobs', 6);
            $this->assertDatabaseHas('olt_connections', ['olt_id' => $first, 'paused' => true, 'last_attempt_at' => null]);
        } finally {
            if (is_file($key)) {
                unlink($key);
            }
        }
    }
}
