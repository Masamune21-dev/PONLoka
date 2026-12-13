<?php

namespace App\Application\Commands;

use Illuminate\Support\Facades\DB;

final class PortTraffic
{
    public static function record(object $device, array $ports, ?array $uplinks): void
    {
        $rows = [];
        $interval = ($device->poll_minutes ?? 1) * 60;
        foreach ([$ports, $uplinks ?? []] as $interfaces) {
            foreach ($interfaces as $key => $port) {
                $sample = json_decode($port['traffic'] ?? 'null', true);
                if (! $sample) {
                    continue;
                }
                $rows[] = [
                    'olt_id' => $device->id,
                    'interface' => (string) $key,
                    'sampled_at' => $sample['sampled_at'],
                    'interval_seconds' => $interval,
                    'up_mbps' => $sample['up_mbps'],
                    'down_mbps' => $sample['down_mbps'],
                ];
            }
        }
        foreach (array_chunk($rows, 100) as $batch) {
            DB::table('port_traffic')->upsert($batch, ['olt_id', 'interface', 'sampled_at'], ['up_mbps', 'down_mbps']);
        }
    }
}
