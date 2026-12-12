<?php

namespace Tests\Feature;

use App\Application\Commands\ReplayLab;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AlarmTest extends TestCase
{
    use RefreshDatabase;

    private array $rows;

    private object $olt;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->seed();
        $this->rows = json_decode(file_get_contents(base_path('../../engine/fixtures/normalized.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($this->rows as &$row) {
            $row['oper'] = 'online';
        }
        $this->olt = DB::table('olts')->where('model', 'C300')->first();
        $this->base = '/api/v2/tenants/'.$this->olt->tenant_id;
        Sanctum::actingAs(User::firstOrFail(), ['inventory.read', 'alarm.ack', 'alarm.assign', 'alarm.silence']);
    }

    private function poll(string $status): void
    {
        $this->travel(60)->seconds();
        $this->rows[0]['oper'] = $status;
        app(ReplayLab::class)->apply($this->rows);
    }

    private function episode(): string
    {
        $this->poll('los');
        $this->poll('los');

        return $this->base.'/alarms/'.DB::table('los_alarms')->whereNull('resolved_at')->sole()->id;
    }

    private function headers(int $version): array
    {
        return ['If-Match' => '"'.$version.'"', 'Idempotency-Key' => (string) Str::uuid()];
    }

    public function test_confirmed_raise_clear_and_reopen(): void
    {
        $this->poll('los');
        $this->poll('dying_gasp');
        $this->poll('los');
        $this->assertDatabaseCount('los_alarms', 0);
        $this->travel(4)->minutes();
        $this->poll('los');
        $this->assertDatabaseCount('los_alarms', 0);
        $this->poll('los');
        $this->poll('los');
        $this->poll('online');
        $this->poll('unknown');
        $this->poll('online');
        $this->assertDatabaseCount('los_alarms', 1);
        $this->assertDatabaseHas('los_alarms', ['state' => 'open']);
        $this->poll('online');
        $this->assertDatabaseHas('los_alarms', ['state' => 'resolved']);
        $this->episode();
        $this->assertDatabaseCount('los_alarms', 2);
        $this->assertDatabaseCount('alarm_events', 3);
        $this->getJson($this->base.'/alarms?state=resolved')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.onu_name', 'Klinik Melati')->assertJsonPath('data.0.onu_description', 'Meja pendaftaran');
    }

    public function test_ack_assignment_silence_and_version_checks(): void
    {
        $url = $this->episode();
        $headers = $this->headers(1);
        $this->postJson($url.'/ack', ['note' => 'NOC-42'], $headers)->assertOk()->assertJsonPath('data.version', 2);
        $this->postJson($url.'/ack', ['note' => 'NOC-42'], $headers)->assertOk();
        $this->postJson($url.'/ack', ['note' => 'changed'], $headers)->assertConflict();
        $this->postJson($url.'/assign', ['assignee_id' => User::first()->id], $this->headers(1))->assertStatus(412);
        $this->postJson($url.'/assign', ['assignee_id' => User::factory()->create()->id], $this->headers(2))->assertUnprocessable();
        $this->postJson($url.'/assign', ['assignee_id' => User::first()->id], $this->headers(2))->assertOk();
        $this->postJson($url.'/silence', ['reason' => 'check', 'until' => now()->subHour()->format('Y-m-d\TH:i:s.v\Z')], $this->headers(3))->assertUnprocessable();
        $this->postJson($url.'/silence', ['reason' => 'check', 'until' => now()->addHour()->format('Y-m-d\TH:i:s.v\Z')], $this->headers(3))->assertOk();
        $this->getJson($url)->assertJsonPath('data.state', 'acknowledged')->assertJsonPath('data.assigned_to_me', true)->assertJsonCount(4, 'data.timeline');
        $this->postJson($url.'/unsilence', [], $this->headers(4))->assertOk();
        $this->poll('online');
        $this->poll('online');
        $this->postJson($url.'/ack', [], $this->headers(6))->assertConflict();
        $this->getJson($url)->assertJsonPath('data.state', 'resolved')->assertJsonCount(6, 'data.timeline');
    }

    public function test_port_aggregation_and_scope(): void
    {
        $url = $this->episode();
        $result = $this->getJson($this->base.'/olts/'.$this->olt->id.'/ports')->assertOk()->assertJsonCount(2, 'data');
        $port = $result->json('data.0.id');
        $this->getJson($this->base.'/ports/'.$port)->assertOk()->assertJsonPath('data.total', 4)->assertJsonPath('data.los', 1)->assertJsonPath('data.oper', 'unknown');
        $this->getJson($this->base.'/onus?port_id='.$port.'&status=los')->assertOk()->assertJsonCount(1, 'data');
        DB::table('site_grants')->where('ability', 'alarm.ack')->delete();
        $this->postJson($url.'/ack', [], $this->headers(1))->assertForbidden();
        DB::table('site_grants')->where('site_id', $this->olt->site_id)->delete();
        $this->getJson($this->base.'/ports/'.$port)->assertNotFound();
        $this->getJson($url)->assertNotFound();
        $this->getJson($this->base.'/alarms')->assertJsonCount(0, 'data');
        $this->getJson($this->base.'/onus?port_id='.$port)->assertJsonCount(0, 'data');
    }
}
