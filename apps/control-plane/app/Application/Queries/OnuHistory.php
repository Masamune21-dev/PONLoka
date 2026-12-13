<?php

namespace App\Application\Queries;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class OnuHistory
{
    public function __construct(private Builder $scope) {}

    private function scoped(): Builder
    {
        return (clone $this->scope)->select('b.id');
    }

    public function bindings()
    {
        return (clone $this->scope)->orderByDesc('b.revision')->limit(100)
            ->get(['b.id', 'b.revision', 'b.olt_id', 'o.name as olt', 's.name as site', 'b.slot', 'b.port', 'b.onu_index', 'b.started_at', 'b.ended_at'])
            ->map(function ($b) {
                $b->started_at = Carbon::parse($b->started_at)->utc()->toIso8601String();
                $b->ended_at = $b->ended_at ? Carbon::parse($b->ended_at)->utc()->toIso8601String() : null;

                return $b;
            });
    }

    public function events()
    {
        return DB::table('onu_events as e')->whereIn('e.binding_id', $this->scoped())
            ->join('bindings as b', 'b.id', '=', 'e.binding_id')
            ->orderByDesc('e.version')->limit(100)
            ->get(['b.revision', 'e.previous', 'e.current_state', 'e.sample_time', 'e.version'])
            ->map(fn ($e) => ['revision' => $e->revision, 'version' => $e->version, 'previous' => $e->previous, 'current' => $e->current_state, 'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $e->sample_time)]);
    }

    public function metrics(array $params, ?int $clock = null): array
    {
        $args = Validator::make($params, [
            'metric' => 'sometimes|in:onu_rx_dbm',
            'resolution' => 'sometimes|in:auto,raw,hourly,daily',
            'from' => 'sometimes|date_format:Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s\+00:00',
            'to' => 'sometimes|date_format:Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s\+00:00',
        ])->validate();
        $now = $clock ?? now()->timestamp;
        $to = isset($args['to']) ? strtotime($args['to']) : $now;
        $from = isset($args['from']) ? strtotime($args['from']) : $to - 3600;
        abort_if($to > $now || $from >= $to, 422);
        $resolution = $args['resolution'] ?? 'auto';
        $limits = ['raw' => 86400, 'hourly' => 30 * 86400, 'daily' => 365 * 86400];
        if ($resolution === 'auto') {
            $resolution = match (true) {
                $now - $from <= 86400 => 'raw',
                $now - $from <= 30 * 86400 => 'hourly',
                default => 'daily',
            };
        }
        abort_if($from < $now - $limits[$resolution], 422);
        $period = ['raw' => 0, 'hourly' => 3600, 'daily' => 86400][$resolution];
        $minutes = (clone $this->scope)->orderByDesc('b.revision')->value('o.poll_minutes') ?? 1;
        $interval = 60 * $minutes;
        $points = [];
        $samples = 0;
        $valid = 0;
        $covered = 0;
        $sum = 0;
        $min = null;
        $max = null;
        $last = null;
        $bucketStart = $period ? intdiv($from, $period) * $period : $from;
        // Historical aggregate queries use full UTC buckets. Never include a
        // partial historical end bucket that could reveal later measurements.
        if ($period && $to !== $now && $to % $period !== 0) {
            abort(422);
        }
        if ($period) {
            $stop = $to === $now ? $to + 1 : $to;
            $rows = DB::table('onu_rollups')->whereIn('binding_id', $this->scoped())
                ->where('period', $period)->where('bucket', '>=', $bucketStart)->where('bucket', '<', $stop)
                ->selectRaw('bucket, sum(samples) as samples, sum(valid) as valid, sum(sum_milli) as total, min(min_milli) as low, max(max_milli) as high')
                ->groupBy('bucket')->orderBy('bucket')->get()->keyBy('bucket');
            for ($t = $bucketStart; $t < $stop; $t += $period) {
                $r = $rows->get($t);
                $n = (int) ($r->valid ?? 0);
                $count = (int) ($r->samples ?? 0);
                $samples += $count;
                $valid += $n;
                $sum += (int) ($r->total ?? 0);
                $covered += min($count, (int) ceil(min($period, $stop - $t) / $interval));
                if ($n) {
                    $min = min($min ?? PHP_INT_MAX, (int) $r->low);
                    $max = max($max ?? PHP_INT_MIN, (int) $r->high);
                }
                $points[] = ['timestamp' => gmdate('Y-m-d\TH:i:s\Z', $t), 'sample_count' => $count, 'valid_count' => $n,
                    'min' => $n ? $r->low / 1000 : null, 'avg' => $n ? round($r->total / $n / 1000, 3) : null, 'max' => $n ? $r->high / 1000 : null];
            }
        } else {
            $rows = DB::table('onu_samples')->whereIn('binding_id', $this->scoped())->whereBetween('sample_time', [$from, $to])
                ->orderBy('sample_time')->orderBy('version')->limit(2001)->get();
            $slots = [];
            foreach ($rows as $r) {
                $time = (int) $r->sample_time;
                $slots[intdiv($time - $from, $interval)] = true;
                $gap = $last && ($last->binding_id !== $r->binding_id || $time - $last->sample_time > Inventory::STALE_SECONDS * $minutes);
                $samples++;
                if ($r->rx_milli !== null) {
                    $valid++;
                    $sum += $r->rx_milli;
                    $min = min($min ?? PHP_INT_MAX, $r->rx_milli);
                    $max = max($max ?? PHP_INT_MIN, $r->rx_milli);
                }
                $points[] = ['timestamp' => gmdate('Y-m-d\TH:i:s\Z', $time), 'value' => $r->rx_milli === null ? null : $r->rx_milli / 1000, 'break_before' => (bool) $gap];
                $last = $r;
            }
            $covered = count($slots);
        }
        abort_if(count($points) > 2000, 422);

        return ['metric' => 'onu_rx_dbm', 'unit' => 'dBm', 'effective_resolution' => $resolution,
            'from' => gmdate('Y-m-d\TH:i:s\Z', $bucketStart), 'to' => gmdate('Y-m-d\TH:i:s\Z', $to),
            'sample_count' => $samples, 'valid_count' => $valid, 'coverage' => min(1, round($covered / ceil(($to - $bucketStart) / $interval), 4)),
            'min' => $valid ? $min / 1000 : null, 'avg' => $valid ? round($sum / $valid / 1000, 3) : null, 'max' => $valid ? $max / 1000 : null, 'points' => $points];
    }
}
