<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onu_last_down', function (Blueprint $t) {
            $t->foreignUuid('binding_id')->primary()->constrained('bindings')->cascadeOnDelete();
            $t->string('oper', 24);
            $t->bigInteger('seen_at');
        });

        // Prefer a recorded transition. A snapshot alone only proves the state at observation time.
        $down = ['los', 'dying_gasp', 'offline'];
        $latest = DB::table('onu_events')->whereIn('current_state', $down)
            ->selectRaw('binding_id, max(version) as version')->groupBy('binding_id');
        DB::table('onu_last_down')->insertUsing(['binding_id', 'oper', 'seen_at'],
            DB::table('onu_events as e')->joinSub($latest, 'l', fn ($j) => $j
                ->on('l.binding_id', '=', 'e.binding_id')->on('l.version', '=', 'e.version'))
                ->select('e.binding_id', 'e.current_state', 'e.sample_time'));
        DB::table('bindings as b')->leftJoin('onu_last_down as d', 'd.binding_id', '=', 'b.id')
            ->leftJoin('los_alarms as a', fn ($j) => $j->on('a.binding_id', '=', 'b.id')->whereNull('a.resolved_at'))
            ->whereNull('b.ended_at')->whereNotNull('b.observed_at')->whereNull('d.binding_id')
            ->whereIn('b.oper', $down)->select('b.id', 'b.oper', 'b.observed_at', 'a.first_seen')
            ->chunkById(250, function ($rows) {
                DB::table('onu_last_down')->insert($rows->map(fn ($row) => [
                    'binding_id' => $row->id, 'oper' => $row->oper,
                    'seen_at' => $row->oper === 'los' && $row->first_seen !== null ? $row->first_seen : Carbon::parse($row->observed_at)->timestamp,
                ])->all());
            }, 'b.id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('onu_last_down');
    }
};
