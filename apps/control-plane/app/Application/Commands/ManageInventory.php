<?php

namespace App\Application\Commands;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ManageInventory
{
    public static function sites(string $tenant, int $actor)
    {
        $grants = DB::table('site_grants')->where('user_id', $actor);

        return DB::table('sites')->where('tenant_id', $tenant)
            ->whereIn('id', (clone $grants)->where('ability', 'inventory.read')->select('site_id'))
            ->whereIn('id', (clone $grants)->where('ability', 'inventory.manage')->select('site_id'))
            ->orderBy('name')->get(['id', 'name'])->each(function ($site) use ($actor) {
                $site->can_connect = OltConnection::permitted($actor, $site->id);
            });
    }

    public function __invoke(Request $request, string $tenant, ?string $olt = null, ?string $port = null)
    {
        $actor = $request->user()->id;
        $action = $request->route()->getName();
        $id = DB::transaction(function () use ($tenant, $actor, $action, $request, $olt, $port) {
            DB::table('tenants')->where('id', $tenant)->lockForUpdate()->firstOrFail();
            $sites = self::sites($tenant, $actor)->pluck('id');
            $device = $olt ? DB::table('olts')->where('tenant_id', $tenant)->whereIn('site_id', $sites)->where('id', $olt)->lockForUpdate()->firstOrFail() : null;
            if (! $device) {
                $site = $request->validate(['site_id' => 'required|uuid'])['site_id'];
                abort_unless($sites->containsStrict($site), 403);
            }
            $id = $olt ?? (string) Str::uuid();
            if ($action === 'olt.create' || $action === 'olt.edit') {
                $rules = ['name' => 'required|string|max:64', 'rack' => 'present|nullable|string|max:100', 'chassis_serial' => 'present|nullable|string|max:80', 'firmware' => 'present|nullable|string|max:100'];
                if (! $device || $device->inventory_only) {
                    $rules += ['vendor' => 'required|string|in:ZTE', 'model' => 'required|string|in:C300,C320'];
                }
                $data = $request->validate($rules);
                $others = DB::table('olts')->where('tenant_id', $tenant)->where('id', '!=', $id);
                foreach (['name', 'chassis_serial'] as $field) {
                    if ($data[$field] !== null && (clone $others)->whereRaw("LOWER($field) = LOWER(?)", [$data[$field]])->exists()) {
                        throw ValidationException::withMessages([$field => 'duplicate']);
                    }
                }
                if ($device) {
                    $this->checkRevision($request, $device);
                    DB::table('olts')->where('id', $id)->update($data + ['inventory_revision' => $device->inventory_revision + 1]);
                } else {
                    DB::table('olts')->insert($data + ['id' => $id, 'tenant_id' => $tenant, 'site_id' => $site, 'inventory_only' => true]);
                }
                if ($request->boolean('connect')) {
                    abort_if(DB::table('tenants')->where('id', $tenant)->value('simulation'), 403);
                    $current = DB::table('olts')->find($id);
                    OltConnection::save($request, $current);
                    $data += OltAccessProfile::save($request, $current);
                }
            } else {
                abort_unless($action === 'pon.edit' && $port, 404);
                $record = DB::table('pon_ports')->where('olt_id', $id)->where('id', $port)->lockForUpdate()->firstOrFail();
                $this->checkRevision($request, $record);
                $data = $request->validate(['description' => 'present|nullable|string|max:160']);
                DB::table('pon_ports')->where('id', $port)->update($data + ['inventory_revision' => $record->inventory_revision + 1]);
                $data += ['slot' => $record->slot, 'port' => $record->port];
            }
            DB::table('inventory_changes')->insert(['id' => Str::uuid(), 'olt_id' => $id, 'actor_id' => $actor, 'action' => $action, 'changes' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return $id;
        }, 3);

        return redirect('/t/'.$tenant.'/olts/'.$id.(str_starts_with($action, 'pon.') ? '/ports' : ''), 303);
    }

    private function checkRevision(Request $request, object $record): void
    {
        $revision = $request->validate(['revision' => 'required|integer|min:0'])['revision'];
        if ((int) $revision !== $record->inventory_revision) {
            throw ValidationException::withMessages(['revision' => 'conflict']);
        }
    }
}
