<?php

namespace App\Application\Commands;

use App\Infrastructure\Agent\ZteReader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InspectOnu
{
    public function target(Request $request, string $tenant, string $id): object
    {
        $sites = ManageInventory::sites($tenant, $request->user()->id)->where('can_connect', true)->pluck('id');
        $row = DB::table('bindings as b')->join('onus as n', 'n.id', '=', 'b.onu_id')
            ->join('olts as o', 'o.id', '=', 'b.olt_id')->join('tenants as t', 't.id', '=', 'o.tenant_id')
            ->join('olt_connections as c', 'c.olt_id', '=', 'o.id')
            ->join('pon_ports as p', fn ($join) => $join->on('p.olt_id', '=', 'o.id')->on('p.slot', '=', 'b.slot')->on('p.port', '=', 'b.port'))
            ->whereIn('o.site_id', $sites)->whereNull('b.ended_at')
            ->where(['t.id' => $tenant, 'n.tenant_id' => $tenant, 'b.tenant_id' => $tenant, 'n.id' => $id, 't.simulation' => false, 'o.vendor' => 'ZTE', 'o.inventory_only' => false])
            ->whereIn('o.model', ['C300', 'C320'])->where('c.sys_object_id', 'like', '1.3.6.1.4.1.3902.%')
            ->firstOrFail(['b.olt_id', 'b.id', 'b.revision', 'b.slot', 'b.port', 'b.onu_index', 'c.ip', 'c.port as udp', 'c.paused', 'c.secret', 'o.site_id', 'o.inventory_revision', 'n.serial', 'p.traffic']);
        abort_if($row->paused || ! OltConnection::allowed($row->site_id, $row->ip, $row->udp), 409);

        return $row;
    }

    public function __invoke(Request $request, string $tenant, string $id, ZteReader $reader)
    {
        $input = $request->validate(['binding_id' => 'required|uuid', 'revision' => 'required|integer|min:1']);
        $row = $this->target($request, $tenant, $id);
        abort_unless($row->id === $input['binding_id'] && $row->revision === (int) $input['revision'], 409);
        $portIndex = json_decode($row->traffic ?? 'null', true)['index'] ?? 0;
        try {
            $data = $reader->inspect($row, (int) $portIndex);
        } catch (\Throwable) {
            abort(502);
        }
        abort_unless(($data['serial'] ?? null) === $row->serial && is_int($data['phase'] ?? null), 502);
        $current = $this->target($request, $tenant, $id);
        foreach (['id', 'revision', 'serial', 'site_id', 'ip', 'udp', 'inventory_revision', 'secret'] as $key) {
            abort_unless($current->$key === $row->$key, 409);
        }
        return response()->json(self::reading($data))->header('Cache-Control', 'no-store');
    }

    public static function reading(array $data): array
    {
        $online = $data['phase'] === 3;
        $raw = $data['rx'] ?? null;
        $rx = null;
        if ($online && is_int($raw)) {
            $rx = match (true) {
                $raw >= -50000 && $raw <= -3000 && $raw !== -32768 => $raw / 1000,
                $raw >= -500 && $raw <= -5 => $raw / 10,
                $raw > 0 && $raw < 65535 => ($raw > 32767 ? $raw - 65536 : $raw) / 500 - 30,
                default => null
            };
            if ($rx !== null && ($rx > 0 || $rx < -45)) {
                $rx = null;
            }
        }

        return [
            'phase' => [0 => 'Logging', 1 => 'LOS', 2 => 'Sync MIB', 3 => 'Online', 4 => 'Dying gasp', 5 => 'Auth failed', 6 => 'Offline'][$data['phase']] ?? 'Unknown',
            'admin' => [1 => 'active', 2 => 'disabled'][$data['admin'] ?? 0] ?? null,
            'rx_dbm' => $rx,
            'observed_at' => now()->toIso8601String(),
        ] + OltMeasurements::levels($online, $data['distance'] ?? null, $data['tx'] ?? null);
    }
}
