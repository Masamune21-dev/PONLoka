<?php

namespace App\Application\Commands;

use App\Infrastructure\Agent\ZteReader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class InspectPort
{
    private function target(Request $request, string $tenant, string $olt, string $port): object
    {
        $sites = ManageInventory::sites($tenant, $request->user()->id)->where('can_connect', true)->pluck('id');
        $target = DB::table('pon_ports as p')->join('olts as o', 'o.id', '=', 'p.olt_id')
            ->join('tenants as t', 't.id', '=', 'o.tenant_id')->join('olt_connections as c', 'c.olt_id', '=', 'o.id')
            ->whereIn('o.site_id', $sites)->whereIn('o.site_id', DB::table('site_grants')->where(['user_id' => $request->user()->id, 'ability' => 'inventory.read'])->select('site_id'))
            ->where(['t.id' => $tenant, 't.simulation' => false, 'o.id' => $olt, 'p.id' => $port, 'o.vendor' => 'ZTE', 'o.inventory_only' => false])
            ->whereIn('o.model', ['C300', 'C320'])->where('c.sys_object_id', 'like', '1.3.6.1.4.1.3902.%')
            ->firstOrFail(['o.site_id','o.inventory_revision','p.slot','p.port','p.traffic','c.ip','c.port as udp','c.secret','c.paused']);
        abort_if($target->paused || ! OltConnection::allowed($target->site_id, $target->ip, $target->udp), 409);

        return $target;
    }

    public function __invoke(Request $request, string $tenant, string $olt, string $port, ZteReader $reader)
    {
        $target = $this->target($request, $tenant, $olt, $port);
        $bindings = fn () => DB::table('bindings as b')->join('onus as n', 'n.id', '=', 'b.onu_id')
            ->where(['b.tenant_id' => $tenant, 'n.tenant_id' => $tenant, 'b.olt_id' => $olt, 'b.slot' => $target->slot, 'b.port' => $target->port])
            ->whereNull('b.ended_at')->orderBy('b.onu_index')->limit(257)
            ->get(['b.id', 'b.revision', 'b.slot', 'b.port', 'b.onu_index', 'n.serial', 'n.name']);
        $rows = $bindings();
        abort_if($rows->count() > 256, 422);
        $data = [];
        if ($rows->isNotEmpty()) {
            $lock = Cache::lock('inspect-port:'.$port, 25);
            abort_unless($lock->get(), 429);
            try {
                $data = $reader->inspectPort($target, $rows->all());
            } catch (\Throwable) {
                abort(502);
            } finally {
                $lock->release();
            }
            abort_if(! $data, 502);
            $current = $this->target($request, $tenant, $olt, $port);
            unset($target->traffic, $current->traffic);
            abort_if($current != $target || $bindings()->all() != $rows->all(), 409);
        }
        $results = $rows->map(function ($row) use ($data) {
            $sample = $data[$row->onu_index] ?? [];
            $valid = ($sample['serial'] ?? null) === $row->serial && is_int($sample['phase'] ?? null);

            return ['index' => $row->onu_index, 'name' => $row->name, 'serial' => $row->serial,
                'reading' => $valid ? InspectOnu::reading($sample) : null];
        });

        return response()->json(['at' => now()->toIso8601String(), 'rows' => $results])->header('Cache-Control', 'private, no-store');
    }
}
