<?php

namespace App\Application\Commands;

use App\Application\Queries\Inventory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class SaveObservations
{
    // Caller locks the current bindings and validates coverage inside a transaction.
    public function save(Collection $bySerial, array $rows): void
    {
        if (! $rows) {
            return;
        }
        $time = now();
        $samples = [];
        $events = [];
        $down = [];
        $states = [];
        foreach ($rows as $row) {
            $binding = $bySerial->get($row['serial']);
            if (! $binding || [$binding->model, $binding->slot, $binding->port, $binding->onu_index] !== [$row['model'], $row['slot'], $row['port'], $row['index']]) {
                throw new \DomainException('BINDING_CHANGED');
            }
            $states[$binding->id] = $row['oper'];
            if (in_array($row['oper'], Inventory::DOWN_STATES, true) &&
                ($binding->observed_at === null || $binding->oper !== $row['oper'])) {
                $down[] = ['binding_id' => $binding->id, 'oper' => $row['oper'], 'seen_at' => $time->timestamp];
            }
            $key = ['binding_id' => $binding->id, 'version' => $binding->version + 1, 'sample_time' => $time->timestamp];
            $samples[] = $key + ['rx_milli' => $row['rx'] === null ? null : (int) round($row['rx'] * 1000)];
            if ($binding->observed_at !== null && $binding->oper !== $row['oper']) {
                $events[] = $key + ['previous' => $binding->oper, 'current_state' => $row['oper']];
            }
            DB::table('bindings')->where('id', $binding->id)->update(['oper' => $row['oper'], 'rx_dbm' => $row['rx'], 'observed_at' => $time] + ($row['diagnostics'] ?? []));
            DB::table('onus')->where('id', $binding->onu_id)->increment('version');
        }
        if ($down) {
            DB::table('onu_last_down')->upsert($down, ['binding_id'], ['oper', 'seen_at']);
        }
        (new DetectLos)->observe($states, $time->timestamp);
        (new RecordObservations)->append($samples, $events);
    }
}
