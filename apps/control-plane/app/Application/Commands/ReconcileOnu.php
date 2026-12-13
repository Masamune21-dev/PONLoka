<?php

namespace App\Application\Commands;

use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReconcileOnu
{
    // Only a new, complete poll can acknowledge removal. Unrelated missing rows still roll back the transaction.
    public static function reconcile(object $device, $active, array $serials, array $ports): void
    {
        $started = DB::table('olt_connections')->where('olt_id', $device->id)->value('last_attempt_at');
        if (! $started) {
            return;
        }
        $pending = DB::table('onu_controls as a')->join('bindings as b', 'a.binding_id', '=', 'b.id')
            ->where('b.olt_id', $device->id)->whereNull('b.ended_at')->where('a.status', 'sent')
            ->where('a.finished_at', '<', $started)->where('a.finished_at', '>=', Carbon::parse($started)->subMinutes(10))
            ->whereIn('a.action', ['enable', 'disable', 'delete'])->select('a.*')->get();
        if ($pending->isEmpty()) {
            return;
        }
        $byId = $active->keyBy('id');
        foreach ($pending as $item) {
            $binding = $byId->get($item->binding_id);
            if (! $binding) {
                continue;
            }
            if ($item->action !== 'delete') {
                $admin = DB::table('bindings')->where('id', $binding->id)->value('admin_state');
                if ($admin === ($item->action === 'enable' ? 'active' : 'disabled')) {
                    DB::table('onu_controls')->where('id', $item->id)->update(['status' => 'confirmed']);
                }

                continue;
            }
            if (isset($serials[$binding->serial]) || ! isset($ports[$binding->slot.'/'.$binding->port])) {
                continue;
            }
            DB::table('bindings')->where('id', $binding->id)->update(['ended_at' => now()]);
            self::closeAlarm($binding, $item->actor_id, 'ONU deregistered');
            DB::table('onu_controls')->where('id', $item->id)->update(['status' => 'confirmed']);
            $active->forget($binding->serial);
        }
    }

    private static function closeAlarm(object $binding, ?int $actor, string $note): void
    {
        $alarm = DB::table('los_alarms')->where('binding_id', $binding->id)->whereNull('resolved_at')->lockForUpdate()->first();
        if ($alarm) {
            DB::table('los_alarms')->where('id', $alarm->id)->update(['state' => 'resolved', 'resolved_at' => time(), 'version' => $alarm->version + 1, 'silenced_until' => null]);
            DB::table('alarm_events')->insert(['id' => Str::uuid(), 'alarm_id' => $alarm->id, 'version' => $alarm->version + 1, 'action' => 'resolved', 'occurred_at' => time(), 'actor_id' => $actor, 'note' => $note]);
        }
    }

    public static function move(object $b, string $destination, ?int $actor): void
    {
        [$slot, $port, $index] = array_map('intval', explode('/', $destination));
        DB::table('bindings')->where('id', $b->id)->update(['ended_at' => now()]);
        self::closeAlarm($b, $actor, 'ONU moved');
        $b->id = (string) Str::uuid();
        $b->revision++;
        $b->slot = $slot;
        $b->port = $port;
        $b->onu_index = $index;
        DB::table('bindings')->insert(['id' => $b->id, 'tenant_id' => $b->tenant_id, 'onu_id' => $b->onu_id, 'olt_id' => $b->olt_id, 'slot' => $slot, 'port' => $port, 'onu_index' => $index, 'revision' => $b->revision, 'started_at' => now()]);
    }

    // A staged duplicate is authorized only for this active binding and exact target.
    // When both are present, the duplicate selector compares their live states.
    public static function copies(string $olt, $active, array $ports, array $rows): array
    {
        $copies = DB::table('olt_changes as c')->join('bindings as b', 'b.id', '=', 'c.source_id')
            ->where('c.olt_id', $olt)->whereNull('b.ended_at')->where('c.action', 'copy')
            ->whereIn('c.status', ['running', 'sent', 'unknown', 'staged'])->get(['c.*']);
        if ($copies->isEmpty()) {
            return $rows;
        }
        $seen = [];
        foreach ($rows as $k => $r) {
            $sn = strtoupper(trim($r['serial_number'] ?? ''));
            $seen[$sn][$r['slot'].'/'.$r['port'].'/'.$r['onu_id']][] = $k;
        }
        foreach ($copies as $copy) {
            [$sn,$dest] = explode('@', $copy->target);
            $b = $active->get($sn);
            if (! $b || $copy->source_id !== $b->id) {
                continue;
            }
            $source = "$b->slot/$b->port/$b->onu_index";
            [$slot,$port,$idx] = array_map('intval', explode('/', $dest));
            if (! isset($ports["$slot/$port"],$ports["$b->slot/$b->port"])) {
                continue;
            }
            $log = DB::table('olt_changes')->where('id', $copy->id);
            if (empty($seen[$sn][$dest])) {
                if (isset($seen[$sn][$source]) && Carbon::parse($copy->created_at)->lt(now()->subMinutes(10))) {
                    $log->update(['status' => 'removed']);
                }

                continue;
            }
            if (count($seen[$sn][$dest]) !== 1 || array_diff(array_keys($seen[$sn]), [$source, $dest])) {
                throw new DomainException('IDENTITY_CONFLICT');
            }
            if (DB::table('bindings')->where(['olt_id' => $olt, 'slot' => $slot, 'port' => $port, 'onu_index' => $idx])->whereNull('ended_at')->exists()) {
                throw new DomainException('IDENTITY_CONFLICT');
            }
            if (isset($seen[$sn][$source])) {
                $log->update(['status' => 'staged']);

                continue;
            }
            if ($copy->status !== 'staged' && $copy->status !== 'sent') {
                throw new DomainException('IDENTITY_CONFLICT');
            }
            DB::table('onu_controls')->where(['binding_id' => $b->id, 'action' => 'delete', 'status' => 'sent'])->update(['status' => 'confirmed']);
            self::move($b, $dest, $copy->actor_id);
            $log->update(['status' => 'moved']);
        }

        return $rows;
    }

    public static function identity(string $tenant, string $serial, string $olt, array $labels): array
    {
        $existing = DB::table('onus')->where(['tenant_id' => $tenant, 'serial' => $serial])->lockForUpdate()->first();
        if (! $existing) {
            $id = (string) Str::uuid();
            DB::table('onus')->insert(['id' => $id, 'tenant_id' => $tenant, 'serial' => $serial] + $labels);

            return [$id, 1];
        }
        $last = DB::table('bindings')->where('onu_id', $existing->id)->orderByDesc('revision')->first();
        if (! $last || ! $last->ended_at || $last->olt_id !== $olt || ! DB::table('onu_controls')->where(['binding_id' => $last->id, 'action' => 'delete', 'status' => 'confirmed'])->exists()) {
            throw new DomainException('IDENTITY_CONFLICT');
        }

        return [$existing->id, $last->revision + 1];
    }
}
