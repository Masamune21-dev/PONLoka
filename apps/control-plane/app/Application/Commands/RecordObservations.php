<?php

namespace App\Application\Commands;

use Illuminate\Support\Facades\DB;

final class RecordObservations
{
    // The caller already holds the binding locks and the poll transaction.
    public function append(array $samples, array $events): void
    {
        DB::table('onu_samples')->insert($samples);
        if ($events) {
            DB::table('onu_events')->insert($events);
        }
        foreach ([3600, 86400] as $period) {
            $values = [];
            foreach ($samples as $sample) {
                $milli = $sample['rx_milli'];
                $values[] = [$sample['binding_id'], $period, intdiv($sample['sample_time'], $period) * $period, 1, (int) ($milli !== null), $milli ?? 0, $milli, $milli];
            }
            $tuples = implode(',', array_fill(0, count($values), '(?,?,?,?,?,?,?,?)'));
            DB::statement("INSERT INTO onu_rollups
                (binding_id,period,bucket,samples,valid,sum_milli,min_milli,max_milli) VALUES $tuples
                ON CONFLICT (binding_id,period,bucket) DO UPDATE SET
                samples=onu_rollups.samples+1,
                valid=onu_rollups.valid+excluded.valid,
                sum_milli=onu_rollups.sum_milli+excluded.sum_milli,
                min_milli=CASE WHEN onu_rollups.min_milli IS NULL OR excluded.min_milli<onu_rollups.min_milli
                    THEN excluded.min_milli ELSE onu_rollups.min_milli END,
                max_milli=CASE WHEN onu_rollups.max_milli IS NULL OR excluded.max_milli>onu_rollups.max_milli
                    THEN excluded.max_milli ELSE onu_rollups.max_milli END", array_merge(...$values));
        }
    }

    public function prune(): int
    {
        $now = now()->timestamp;
        $deleted = DB::table('onu_samples')->where('sample_time', '<', $now - 86400)->delete();
        foreach ([3600 => 30, 86400 => 365] as $period => $days) {
            $start = intdiv($now - $days * 86400, $period) * $period;
            $deleted += DB::table('onu_rollups')->where('period', $period)->where('bucket', '<', $start)->delete();
        }

        return $deleted;
    }
}
