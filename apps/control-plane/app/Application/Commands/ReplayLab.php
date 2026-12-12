<?php

namespace App\Application\Commands;

use App\Application\Queries\Inventory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use LogicException;

final class ReplayLab
{
    public function guard(string $oltId): string
    {
        $bindings = DB::table('bindings as b')->join('onus as n', 'b.onu_id', '=', 'n.id')
            ->where('b.olt_id', $oltId)->whereNull('b.ended_at')->orderBy('b.id')
            ->get(['b.id', 'b.revision', 'b.onu_id', 'n.version', 'n.serial', 'b.slot', 'b.port', 'b.onu_index']);

        return hash('sha256', json_encode($bindings, JSON_THROW_ON_ERROR));
    }

    // Synthetic fixture only. Each model occurs on one OLT in the lab.
    public function apply(array $rows, ?string $oltId = null, ?string $siteId = null, ?string $guard = null): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new LogicException('Local simulation only');
        }
        Validator::make(['rows' => $rows], [
            'rows' => 'required|array|list|max:256',
            'rows.*' => 'array:model,serial,slot,port,index,oper,rx',
            'rows.*.model' => 'required|in:C300,C320',
            'rows.*.serial' => 'required|string|size:12|distinct:strict',
            'rows.*.slot' => 'required|integer|min:1',
            'rows.*.port' => 'required|integer|min:1',
            'rows.*.index' => 'required|integer|min:1',
            'rows.*.oper' => ['required', Rule::in(Inventory::STATES)],
            'rows.*.rx' => 'present|nullable|numeric|between:-50,0',
        ])->validate();

        DB::transaction(function () use ($rows, $oltId, $siteId, $guard) {
            $tenant = DB::table('tenants')->where('simulation', true)->lockForUpdate()->sole();
            $active = DB::table('bindings as b')->join('onus as n', 'b.onu_id', '=', 'n.id')
                ->join('olts as o', 'b.olt_id', '=', 'o.id')
                ->when($oltId, fn ($q) => $q->where('b.olt_id', $oltId)->where('o.site_id', $siteId))
                ->where('b.tenant_id', $tenant->id)->whereNull('b.ended_at')
                ->select('b.*', 'n.serial', 'n.version', 'o.model')->lockForUpdate()->get();
            if ($oltId && $guard !== $this->guard($oltId)) {
                throw new \DomainException('SNAPSHOT_CHANGED');
            }
            $bySerial = $active->keyBy('serial');
            if ($bySerial->count() !== count($rows) || $active->count() !== count($rows)) {
                throw new LogicException('Incomplete or ambiguous lab snapshot');
            }
            try {
                (new SaveObservations)->save($bySerial, $rows);
            } catch (\DomainException $e) {
                if ($e->getMessage() === 'BINDING_CHANGED') {
                    throw new LogicException('Lab binding changed', 0, $e);
                }
                throw $e;
            }
            $time = now();
            DB::table('olts')->whereIn('id', $active->pluck('olt_id'))->update(['last_success_at' => $time]);
        });
    }
}
