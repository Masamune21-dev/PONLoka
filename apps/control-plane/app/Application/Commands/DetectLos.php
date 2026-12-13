<?php

namespace App\Application\Commands;

use App\Application\Queries\Inventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DetectLos
{
    // Called inside the transaction that locks and updates the observed bindings.
    public function observe(array $states, int $time): void
    {
        $ids = array_keys($states);
        $checks = DB::table('los_checks')->whereIn('binding_id', $ids)->get()->keyBy('binding_id');
        $active = DB::table('los_alarms')->whereIn('binding_id', $ids)->whereNull('resolved_at')->lockForUpdate()->get()->keyBy('binding_id');
        $next = [];
        $settings = DB::table('bindings as b')->join('olts as o', 'o.id', '=', 'b.olt_id')->leftJoin('nms_settings as s', 's.tenant_id', '=', 'o.tenant_id')->whereIn('b.id', $ids)->get(['b.id', 'o.poll_minutes', 'o.tenant_id', 's.confirmations', 's.recovery', 's.telegram'])->keyBy('id');
        $default = max(2, (int) config('monitoring.los_confirmations', 2));
        foreach ($states as $id => $status) {
            $pref = $settings->get($id);
            $threshold = $pref->confirmations ?? $default;
            $check = $checks->get($id);
            $episode = $active->get($id);
            $direction = match ($status) {
                'los' => 1,'online' => -1,default => 0
            };
            $continued = $check && $check->streak * $direction > 0 && $time - $check->checked <= Inventory::STALE_SECONDS * ($pref->poll_minutes ?? 1);
            $n = $continued ? min($threshold, abs($check->streak) + 1) : 1;
            $start = $continued ? $check->started : $time;
            $next[] = ['binding_id' => $id, 'streak' => $direction * $n, 'checked' => $time, 'started' => $start];
            if ($n < $threshold || ! $direction) {
                continue;
            }
            if ($direction === 1 && ! $episode) {
                $alarmId = (string) Str::uuid();
                $version = 1;
                $action = 'opened';
                DB::table('los_alarms')->insert(['id' => $alarmId, 'binding_id' => $id, 'state' => 'open', 'first_seen' => $start, 'opened_at' => $time]);
            } elseif ($direction === -1 && $episode) {
                $alarmId = $episode->id;
                $version = $episode->version + 1;
                $action = 'resolved';
                DB::table('los_alarms')->where('id', $alarmId)->update(['state' => 'resolved', 'resolved_at' => $time, 'version' => $version, 'silenced_until' => null]);
            } else {
                continue;
            }
            if (($pref->telegram ?? false) && ($action === 'opened' || $pref->recovery) && ($episode->silenced_until ?? 0) <= $time) {
                DB::table('telegram_queue')->insert(['tenant_id' => $pref->tenant_id, 'event' => $action, 'alarm_id' => $alarmId, 'available_at' => now()]);
            }
            DB::table('alarm_events')->insert(['id' => Str::uuid(), 'alarm_id' => $alarmId, 'version' => $version, 'occurred_at' => $time, 'action' => $action]);
        }
        if ($next) {
            DB::table('los_checks')->upsert($next, ['binding_id'], ['streak', 'checked', 'started']);
        }
    }
}
