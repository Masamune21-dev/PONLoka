<?php

namespace Tests\Feature;

use App\Application\Commands\RecordObservations;
use App\Application\Commands\ReplayLab;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OnuHistoryTest extends TestCase
{
    use RefreshDatabase;

    private array $rows;

    private string $base;

    private object $binding;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        $this->seed();
        Sanctum::actingAs(User::firstOrFail(), ['inventory.read']);
        $this->rows = json_decode(file_get_contents(base_path('../../engine/fixtures/normalized.json')), true, flags: JSON_THROW_ON_ERROR);
        $id = DB::table('onus')->where('serial', $this->rows[0]['serial'])->value('id');
        $this->binding = DB::table('bindings')->where('onu_id', $id)->first();
        $this->base = '/api/v2/tenants/'.$this->binding->tenant_id.'/onus/'.$id;
    }

    private function sample(?float $value, string $status = 'online'): void
    {
        $this->rows[0]['rx'] = $value;
        $this->rows[0]['oper'] = $status;
        app(ReplayLab::class)->apply($this->rows);
    }

    public function test_last_down_survives_repeated_poll_and_recovery(): void
    {
        $this->getJson($this->base)->assertOk()->assertJsonPath('data.state.last_down', null);
        $this->sample(null, 'los');
        $seen = gmdate('c', now()->timestamp);
        foreach (['los', 'unknown', 'online'] as $oper) {
            $this->travel(1)->minutes();
            $this->sample(null, $oper);
            $this->getJson($this->base)->assertOk()->assertJsonPath('data.state.last_down.oper', 'los')->assertJsonPath('data.state.last_down.seen_at', $seen);
        }
        $directory = dirname($this->base);
        $this->getJson($directory.'?last_down=los&status=online')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->binding->onu_id);
        $this->getJson($directory.'?last_down=online')->assertUnprocessable();
        $this->travel(1)->minutes();
        $this->sample(null, 'dying_gasp');
        $this->getJson($this->base)->assertJsonPath('data.state.last_down.oper', 'dying_gasp')->assertJsonPath('data.state.last_down.seen_at', gmdate('c', now()->timestamp));
        $this->getJson($directory.'?last_down=los&status=online')->assertJsonCount(0, 'data');
    }

    public function test_null_samples_gaps_and_aggregates(): void
    {
        $this->sample(-21.125);
        $this->travel(1)->minutes();
        $this->sample(null, 'los');
        $this->travel(1)->minutes();
        $this->sample(null, 'los');
        $this->travel(3)->minutes();
        $this->sample(-22.875);
        $this->getJson($this->base.'/metrics')->assertOk()->assertJsonPath('data.sample_count', 4)->assertJsonPath('data.valid_count', 2)
            ->assertJsonPath('data.points.1.value', null)->assertJsonPath('data.points.3.break_before', true);
        foreach (['hourly', 'daily'] as $period) {
            $this->getJson($this->base.'/metrics?resolution='.$period)
                ->assertOk()->assertJsonPath('data.min', -22.875)->assertJsonPath('data.avg', -22)->assertJsonPath('data.max', -21.125)
                ->assertJsonPath('data.valid_count', 2)->assertJsonPath('data.sample_count', 4);
        }
        $this->getJson($this->base.'/events')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.current', 'online')->assertJsonPath('data.1.current', 'los');
    }

    public function test_binding_swap_and_grants(): void
    {
        $this->sample(-20);
        $binding = (array) $this->binding;
        DB::table('bindings')->where('id', $binding['id'])->update(['ended_at' => now()]);
        $newId = (string) Str::uuid();
        DB::table('onus')->insert(['id' => $newId, 'tenant_id' => $binding['tenant_id'], 'serial' => 'ZTEG99990000']);
        DB::table('bindings')->insert(array_replace($binding, ['id' => Str::uuid(), 'onu_id' => $newId]));
        $newBase = str_replace($binding['onu_id'], $newId, $this->base);
        $this->getJson($newBase.'/metrics')->assertOk()->assertJsonPath('data.sample_count', 0);
        $this->getJson($newBase.'/bindings')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->base.'/metrics')->assertNotFound();
        DB::table('site_grants')->delete();
        foreach (['events', 'metrics', 'bindings'] as $route) {
            $this->getJson($newBase.'/'.$route)->assertNotFound();
        }
    }

    public function test_move_only_includes_permitted_binding_history(): void
    {
        $this->sample(-22.1, 'los');
        $old = (array) $this->binding;
        $source = DB::table('olts')->find($old['olt_id']);
        $target = DB::table('olts')->where('id', '!=', $source->id)->first();
        DB::table('bindings')->where('id', $old['id'])->update(['ended_at' => now()]);
        DB::table('bindings')->insert(array_replace($old, [
            'id' => (string) Str::uuid(), 'revision' => 2, 'olt_id' => $target->id, 'onu_index' => 99, 'started_at' => now(),
        ]));
        $this->getJson($this->base.'/bindings')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson($this->base.'/metrics')->assertOk()->assertJsonPath('data.sample_count', 1);
        DB::table('site_grants')->where('site_id', $source->site_id)->delete();
        $this->getJson($this->base.'/events')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($this->base.'/bindings')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.revision', 2);
        $this->getJson($this->base.'/metrics')->assertOk()->assertJsonPath('data.sample_count', 0);
        $this->getJson($this->base.'/metrics?resolution=daily')->assertOk()->assertJsonPath('data.sample_count', 0);
    }

    public function test_retention(): void
    {
        $this->sample(-22.125);
        $prune = app(RecordObservations::class);
        $this->travel(25)->hours();
        $prune->prune();
        $this->assertDatabaseCount('onu_samples', 0);
        $this->assertDatabaseCount('onu_rollups', 32);
        $this->travel(31)->days();
        $prune->prune();
        $this->assertDatabaseCount('onu_rollups', 16);
        $this->travel(365)->days();
        $prune->prune();
        $this->assertDatabaseCount('onu_rollups', 0);
    }

    public function test_range_validation_and_resolution(): void
    {
        $from = gmdate('Y-m-d\TH:i:s\Z', now()->timestamp - 2 * 86400);
        $this->getJson($this->base.'/metrics?from='.$from)->assertOk()->assertJsonPath('data.effective_resolution', 'hourly');
        foreach (['from='.$from.'&resolution=raw', 'resolution=weekly', 'metric=other', 'from=now', 'from=2026-02-30T01:00:00Z'] as $invalid) {
            $this->getJson($this->base.'/metrics?'.$invalid)->assertUnprocessable();
        }
    }
}
