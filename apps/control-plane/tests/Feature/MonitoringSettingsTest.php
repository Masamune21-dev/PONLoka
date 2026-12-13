<?php

namespace Tests\Feature;

use App\Application\Commands\DetectLos;
use App\Infrastructure\Agent\ZteProvision;
use App\Infrastructure\Agent\ZteReader;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MonitoringSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_limits_telegram_and_permissions(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->seed();
        $user = User::firstOrFail();
        $this->actingAs($user)->withoutVite();
        $root = '/t/'.DB::table('tenants')->value('id');
        $api = "$root/manage/settings";
        $settings = $this->getJson($api)->assertJsonPath('rx_limits', [-28, -25, -10, -8])->json();
        $settings['rx_limits'] = [-29, -24.25, -11, -8];
        $settings['chat'] = '-12345';
        $settings['token'] = '123456:abcdef1234567890abcdefghijkl';
        $this->postJson($api, ['rx_limits' => [-28, -29, -12, -8]] + $settings)->assertUnprocessable();
        $this->postJson($api, $settings)->assertNoContent();
        $this->get("$root/settings")->assertInertia(fn ($page) => $page->where('tenant.rx_limits', $settings['rx_limits']));
        $this->postJson("$root/preferences/telegram", ['chat' => '-123'])->assertUnprocessable();
        $this->postJson("$root/preferences/telegram", ['chat' => '-12345'])->assertNoContent();
        Http::assertSentCount(1);
        $this->getJson("$root/preferences/health")->assertJsonPath('database', true);
        DB::table('site_grants')->where('ability', 'settings.manage')->delete();
        $this->getJson("$root/preferences/health")->assertForbidden();
        $this->getJson("$root/preferences/plans")->assertForbidden();
        $this->postJson("$root/preferences/telegram", ['chat' => '-12345'])->assertForbidden();
    }

    public function test_five_minute_polling_keeps_consecutive_los_observations(): void
    {
        $this->seed();
        $binding = DB::table('bindings')->where('oper', 'online')->firstOrFail();
        DB::table('olts')->where('id', $binding->olt_id)->update(['poll_minutes' => 5]);
        $detector = app(DetectLos::class);
        $detector->observe([$binding->id => 'los'], time());
        $detector->observe([$binding->id => 'los'], time() + 300);
        $this->assertDatabaseHas('los_alarms', ['binding_id' => $binding->id, 'state' => 'open']);
    }

    public function test_interval_and_opt_in_encrypted_daily_backup(): void
    {
        $key = sys_get_temp_dir().'/olt-'.bin2hex(random_bytes(12));
        config(['monitoring.olt_key' => $key]);
        try {
            $user = User::factory()->create();
            $this->actingAs($user);
            $this->artisan('nms:init', ['email' => $user->email])->assertSuccessful();
            $root = '/t/'.DB::table('tenants')->sole()->id;
            $site = DB::table('sites')->sole()->id;
            $args = ['site' => $site, 'ip' => '192.0.2.12'];
            $this->artisan('nms:allow', $args)->assertSuccessful();
            $this->artisan('nms:allow', $args + ['--protocol' => 'telnet'])->assertSuccessful();
            $this->post("$root/olts", ['site_id' => $site, 'name' => 'Lab', 'vendor' => 'ZTE', 'model' => 'C300', 'rack' => null, 'firmware' => null, 'chassis_serial' => null, 'connect' => true, 'ip' => $args['ip'], 'snmp_port' => 161, 'community' => 'lab-read', 'cli_action' => 'replace', 'cli_transport' => 'telnet', 'cli_port' => 23, 'cli_username' => 'lab', 'cli_password' => 'lab-pass'])->assertSessionHasNoErrors();
            $id = DB::table('olts')->sole()->id;
            $api = "$root/preferences/$id";
            $this->postJson("$api/interval", ['poll_minutes' => 4])->assertUnprocessable();
            $this->postJson("$api/interval", ['poll_minutes' => 5])->assertNoContent();
            DB::table('poll_jobs')->delete();
            DB::table('olts')->update(['last_success_at' => now()]);
            DB::table('olt_connections')->update(['last_attempt_at' => now()->subMinutes(3), 'sys_object_id' => '1.3.6.1.4.1.3902.1']);
            $this->mock(ZteReader::class)->shouldNotReceive('read');
            $this->artisan('nms:poll')->assertSuccessful();
            $this->assertDatabaseCount('poll_jobs', 0);
            $this->getJson("$root/preferences/plans")->assertJsonPath('0.poll_minutes', 5);
            $body = "interface gpon-olt_1/2/3\n description secret-value\n!";
            $this->mock(ZteProvision::class)->shouldReceive('sessionFor')->twice()->andReturnUsing(function ($device, $work) use ($body) {
                return $work(function ($cmd) use ($body) {
                    $this->assertSame('show running-config', $cmd);

                    return $body;
                });
            });
            $this->artisan('nms:backups')->assertSuccessful();
            $this->assertDatabaseCount('olt_backups', 0);
            $this->postJson("$api/plan", ['enabled' => true, 'daily_at' => '00:00', 'keep' => 1])->assertNoContent();
            $this->artisan('nms:backups')->assertSuccessful();
            $this->artisan('nms:backups')->assertSuccessful();
            $file = DB::table('olt_backups')->sole();
            $this->assertStringNotContainsString('secret-value', $file->payload);
            $this->post("$api/files/$file->id")->assertOk()->assertContent($body);
            $this->getJson("$root/preferences/plans")->assertDontSee('payload')->assertDontSee('secret-value');
            $this->travel(1)->days();
            $this->artisan('nms:backups')->assertSuccessful();
            $this->assertGreaterThan($file->id, DB::table('olt_backups')->sole()->id);
            DB::table('site_grants')->where('ability', 'settings.manage')->delete();
            $this->travel(1)->days();
            $this->artisan('nms:backups')->assertSuccessful();
            $this->assertDatabaseHas('olt_backup_plans', ['result' => 'failed']);
            $this->post("$api/files/$file->id")->assertForbidden();
        } finally {
            if (is_file($key)) {
                unlink($key);
            }
        }
    }
}
