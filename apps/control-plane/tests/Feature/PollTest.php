<?php

namespace Tests\Feature;

use App\Application\Commands\PollLedger;
use App\Application\Commands\ReplayLab;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PollTest extends TestCase
{
    use RefreshDatabase;

    private PollLedger $ledger;

    private object $olt;

    private array $rows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->seed();
        $this->ledger = app(PollLedger::class);
        $this->olt = DB::table('olts')->where('model', 'C300')->first();
        $this->rows = json_decode(file_get_contents(base_path('../../engine/fixtures/normalized.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function claim(): array
    {
        $this->ledger->schedule($this->olt->id);
        $lease = $this->ledger->claim($this->olt->site_id);
        $this->assertNotNull($lease);

        return ['schema_version' => 1, 'lease_id' => $lease['lease_id'], 'attempt_id' => $lease['attempt_id'], 'fence' => $lease['fence'],
            'job_id' => $lease['job']['id'], 'olt_id' => $lease['job']['olt_id'], 'seq' => 1, 'coverage' => 'complete',
            'rows' => array_values(array_filter($this->rows, fn ($r) => $r['model'] === $lease['job']['model']))];
    }

    private function reject(array $result, string $code, ?string $site = null): void
    {
        try {
            $this->ledger->complete($site ?? $this->olt->site_id, $result);
            $this->fail('Result unexpectedly accepted');
        } catch (DomainException $e) {
            $this->assertSame($code, $e->getMessage());
        }
    }

    public function test_single_flight_and_duplicate_response(): void
    {
        $result = $this->claim();
        $this->assertSame($result['job_id'], $this->ledger->schedule($this->olt->id, true));
        $this->assertNull($this->ledger->claim($this->olt->site_id));
        $ack = $this->ledger->complete($this->olt->site_id, $result);
        $this->assertSame(8, $ack['observations']);
        $this->assertSame($ack, $this->ledger->complete($this->olt->site_id, $result));
        $this->assertDatabaseCount('onu_samples', 8);
        $this->assertNull($this->ledger->schedule($this->olt->id));
        $result['rows'][0]['oper'] = 'offline';
        $this->reject($result, 'RESULT_CONFLICT');
        $this->assertSame(8, DB::table('onus')->where('version', 2)->count());
        $this->assertSame(8, DB::table('onus')->where('version', 1)->count());
    }

    public function test_stale_fence_and_expiry(): void
    {
        $old = $this->claim();
        $this->travel(60)->seconds();
        $this->reject($old, 'LEASE_EXPIRED');
        $new = $this->claim();
        $this->assertSame($old['job_id'], $new['job_id']);
        $this->assertGreaterThan($old['fence'], $new['fence']);
        $this->reject($old, 'STALE_ATTEMPT');
        $this->ledger->complete($this->olt->site_id, $new);
        $this->travel(61)->seconds();
        $next = $this->claim();
        $this->assertNotSame($next['job_id'], $new['job_id']);
        $this->assertGreaterThan($new['fence'], $next['fence']);
    }

    public function test_snapshot_replaced_out_of_band(): void
    {
        $old = $this->claim();
        app(ReplayLab::class)->apply($this->rows);
        $this->reject($old, 'SNAPSHOT_CHANGED');
        $this->assertSame(16, DB::table('onus')->where('version', 2)->count());
    }

    public function test_failed_read_cannot_mark_onus_offline(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $result = $this->claim();
            $result['coverage'] = 'partial';
            $this->reject($result, 'INVALID_RESULT');
            $this->travel(61)->seconds();
        }
        $this->assertNull($this->ledger->claim($this->olt->site_id));
        $this->assertDatabaseHas('poll_jobs', ['state' => 'failed', 'attempts' => 3, 'error_code' => 'LEASE_EXPIRED']);
        $this->assertSame(16, DB::table('onus')->where('version', 1)->count());
    }

    public function test_site_scope_and_safe_timeline(): void
    {
        $result = $this->claim();
        $other = DB::table('olts')->where('model', 'C320')->value('site_id');
        $this->assertNull($this->ledger->claim($other));
        $this->reject($result, 'INVALID_LEASE', $other);
        $this->ledger->complete($this->olt->site_id, $result);
        Sanctum::actingAs(User::first(), ['inventory.read']);
        $url = '/api/v2/tenants/'.$this->olt->tenant_id.'/operations';
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($url.'/'.$result['job_id'])->assertOk()->assertJsonPath('data.timeline.0.accepted', true)
            ->assertDontSee('lease_id')->assertDontSee('result_hash')->assertDontSee('snapshot_guard');
        DB::table('site_grants')->where('site_id', $this->olt->site_id)->delete();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'/'.$result['job_id'])->assertNotFound();
    }
}
