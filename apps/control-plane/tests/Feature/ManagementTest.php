<?php

namespace Tests\Feature;

use App\Application\Commands\DetectLos;
use App\Models\User;
use App\TelegramAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ManagementTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::firstOrFail();
        $this->actingAs($this->admin)->withoutVite();
        $this->root = '/t/'.DB::table('tenants')->value('id');
    }

    public function test_scoped_user_role_updates_and_disabled_access(): void
    {
        $path = $this->root.'/manage/';
        $this->postJson($path.'roles', ['name' => 'Unknown', 'abilities' => ['unsupported.manage']])->assertUnprocessable();
        $role = ['name' => 'Operator', 'abilities' => ['inventory.read', 'reports.read']];
        $id = $this->postJson($path.'roles', $role)->assertOk()->json('id');
        $role['id'] = $id;
        $olt = DB::table('olts')->first();
        $user = ['role_id' => $id, 'name' => 'Rina', 'email' => 'rina@example.test', 'enabled' => true, 'password' => 'example-only-000', 'sites' => [$olt->site_id]];
        $uid = $this->postJson($path.'users', $user)->assertOk()->json('id');
        $this->getJson($path.'users')->assertOk()->assertJsonCount(2, 'users')->assertDontSee($user['password']);
        $this->postJson($path.'roles', $role + ['remove' => true])->assertUnprocessable();
        $this->actingAs(User::find($uid));
        $this->getJson($path.'roles')->assertForbidden();
        $this->getJson($this->root.'/settings')->assertForbidden();
        $this->getJson($this->root.'/reports/preview?kind=olts')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.0', $olt->name);
        $this->getJson($this->root.'/reports/csv?kind=onus&olt='.DB::table('olts')->where('id', '!=', $olt->id)->value('id'))->assertNotFound();
        $this->actingAs($this->admin);
        $role['abilities'] = ['inventory.read'];
        $this->postJson($path.'roles', $role)->assertOk();
        $this->actingAs(User::find($uid))->getJson($this->root.'/reports/csv?kind=olts')->assertForbidden();
        $this->actingAs($this->admin);
        $user['enabled'] = false;
        $user['id'] = $uid;
        unset($user['password']);
        $this->postJson($path.'users', $user)->assertOk();
        $this->assertDatabaseMissing('site_grants', ['user_id' => $uid]);
        $this->getJson($path.'audit?search=users.create')->assertOk()->assertJsonPath('total', 1)->assertDontSee('example-only-000');
    }

    public function test_administrator_can_create_users_without_bootstrap_account(): void
    {
        $path = $this->root.'/manage/';
        $sites = DB::table('sites')->pluck('id')->all();
        $role = ['name' => 'Administrator', 'abilities' => ['inventory.read', 'users.manage']];
        $id = $this->postJson($path.'roles', $role)->assertOk()->json('id');
        $operator = $this->postJson($path.'roles', ['name' => 'Operator', 'abilities' => ['inventory.read']])->assertOk()->json('id');
        $data = ['name' => 'Manager', 'email' => 'manager@example.test', 'password' => 'example-only-000', 'enabled' => true, 'role_id' => $id, 'sites' => $sites];
        $this->postJson($path.'users', ['sites' => [$sites[0]]] + $data)->assertJsonValidationErrors('sites');
        $uid = $this->postJson($path.'users', $data)->assertOk()->json('id');
        DB::table('site_grants')->where('user_id', $this->admin->id)->delete();
        $this->admin->delete();
        $this->actingAs(User::findOrFail($uid));
        $this->getJson($path.'users')->assertOk()->assertJsonCount(1, 'users');
        $this->get($this->root.'/users')->assertOk()->assertSee('Administrator');
        $this->postJson($path.'roles', ['id' => $id, 'name' => 'Administrator', 'abilities' => ['inventory.read']])->assertJsonValidationErrors('abilities');
        $this->postJson($path.'users', ['id' => $uid, 'enabled' => false] + $data)->assertForbidden();
        $this->postJson($path.'users', ['role_id' => $operator, 'name' => 'Staff', 'email' => 'staff@example.test'] + $data)->assertOk();
        $this->getJson($path.'users')->assertJsonCount(2, 'users');
        $this->actingAs(User::where('email', 'staff@example.test')->firstOrFail());
        $this->postJson($path.'roles', $role)->assertForbidden();
        $this->postJson($path.'users', $data)->assertForbidden();
    }

    public function test_pon_report_and_filtered_onu_export(): void
    {
        $url = $this->root.'/reports/';
        $port = DB::table('pon_ports')->first();
        $other = DB::table('olts')->where('id', '!=', $port->olt_id)->value('id');
        $filter = "&olt=$port->olt_id&port_id=$port->id";
        $count = DB::table('bindings')->where(['olt_id' => $port->olt_id, 'slot' => $port->slot, 'port' => $port->port])->whereNull('ended_at')->count();
        $this->getJson($url.'preview?kind=ports&olt=')->assertOk()->assertJsonPath('total', DB::table('pon_ports')->count());
        $this->getJson($url.'preview?kind=ports'.$filter)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.1', "$port->slot/$port->port")->assertJsonPath('data.0.4', $count);
        $this->getJson($url.'preview?kind=onus'.$filter)->assertOk()->assertJsonPath('total', $count);
        $csv = $this->get($url.'csv?kind=onus'.$filter)->assertOk()->streamedContent();
        $lines = explode("\n", trim($csv));
        $this->assertCount(1 + $count, $lines);
        foreach (array_slice($lines, 1) as $line) {
            $this->assertStringStartsWith("$port->slot/$port->port/", str_getcsv($line)[1]);
        }
        $this->getJson($url."preview?kind=alarms&olt=$other&port_id=$port->id")->assertNotFound();
        $this->getJson($url."csv?kind=onus&olt=$other&port_id=$port->id")->assertNotFound();
        $this->getJson($url.'preview?kind=polling'.$filter)->assertUnprocessable();
    }

    public function test_formats_and_wib(): void
    {
        $url = $this->root.'/reports/';
        DB::table('onus')->update(['name' => '=1+2']);
        $this->getJson($url.'preview?kind=onus')->assertOk()->assertJsonPath('total', 16);
        $this->getJson($url.'preview?kind=polling')->assertOk();
        $csv = $this->get($url.'csv?kind=onus')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=1+2", $csv);
        $this->assertStringStartsWith('%PDF', $this->get($url.'pdf?kind=onus')->assertOk()->getContent());
        $response = $this->get($url.'xlsx?kind=onus')->assertOk();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()));
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('=1+2', $xml);
        $this->assertStringNotContainsString('<f>', $xml);
        $zip->close();
        unlink($response->baseResponse->getFile()->getPathname());
    }

    public function test_alarm_preferences_queue_and_bot_secret(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        $settings = ['name' => 'NOC', 'refresh_seconds' => 15, 'confirmations' => 3, 'telegram' => true, 'chat' => '-123456', 'token' => '123456:abcdef1234567890abcdefghijkl', 'recovery' => true];
        $api = $this->root.'/manage/settings';
        $this->postJson($api, $settings)->assertNoContent();
        $this->getJson($api)->assertOk()->assertJsonPath('has_token', true)->assertDontSee($settings['token']);
        $this->assertDatabaseMissing('nms_settings', ['token' => $settings['token']]);
        $binding = DB::table('bindings')->where('oper', 'online')->value('id');
        $time = strtotime('2026-05-02 17:10:00 UTC');
        foreach (['los', 'los', 'los', 'online', 'online', 'online'] as $i => $oper) {
            app(DetectLos::class)->observe([$binding => $oper], $time + $i * 30);
            if ($i === 1) {
                $this->assertDatabaseCount('telegram_queue', 0);
            }
            app(TelegramAlerts::class)->dispatch();
        }
        Http::assertSentCount(2);
        $this->assertDatabaseCount('telegram_queue', 0);
        $this->getJson($this->root.'/reports/preview?kind=alarms&from=2026-05-03&until=2026-05-03')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.3', '03/05/2026 00:11:00');
    }

    public function test_unsupported_olts_are_rejected(): void
    {
        $base = ['name' => 'OLT', 'site_id' => DB::table('sites')->value('id'), 'chassis_serial' => null, 'rack' => null, 'firmware' => null];
        $this->postJson($this->root.'/olts', $base + ['vendor' => 'ZTE', 'model' => 'C600'])->assertJsonValidationErrors('model');
        $this->postJson($this->root.'/olts', $base + ['vendor' => 'Other', 'model' => 'C320'])->assertJsonValidationErrors('vendor');
    }
}
