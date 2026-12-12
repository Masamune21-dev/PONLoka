<?php

namespace App\Application\Commands;

use App\Infrastructure\Agent\ZteLoginCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CheckOltAccess
{
    public function __construct(private ZteLoginCheck $login) {}

    public function __invoke(Request $request, string $tenant, string $olt)
    {
        $catalog = $request->routeIs('olt.catalog');
        $request->validate(['confirm' => 'accepted', 'confirm_profiles' => $catalog ? 'accepted' : 'prohibited']);
        $actor = $request->user()->id;
        [$profile,$device,$id] = DB::transaction(function () use ($tenant, $olt, $actor, $catalog) {
            $sites = ManageInventory::sites($tenant, $actor)->where('can_connect', true)->pluck('id');
            $device = DB::table('olts')->where('tenant_id', $tenant)->where('id', $olt)->whereIn('site_id', $sites)->where('inventory_only', false)->lockForUpdate()->firstOrFail();
            abort_unless(DB::table('tenants')->where('id', $tenant)->where('simulation', false)->exists(), 404);
            $profile = DB::table('olt_access_profiles as p')->join('olt_connections as c', 'c.olt_id', '=', 'p.olt_id')->where('p.olt_id', $olt)->firstOrFail(['p.cli_secret', 'p.cli_port', 'p.cli_transport', 'p.write_secret', 'c.ip', 'c.port', 'c.sys_object_id']);
            if (DB::table('olt_access_checks')->where('olt_id', $olt)->where('checked_at', '>', now()->subMinute())->exists()) {
                throw ValidationException::withMessages(['access_check' => 'cooldown']);
            }
            $id = DB::table('olt_access_checks')->insertGetId(['catalog_request' => $catalog, 'actor_id' => $actor, 'olt_id' => $olt, 'checked_at' => now(), 'cli_status' => 'pending', 'write_status' => 'pending']);

            return [$profile, $device, $id];
        }, 3);
        $write = $catalog ? 'skipped' : 'absent';
        if (! $catalog && $profile->write_secret !== null) {
            try {
                $write = OltConnection::cipher()->decryptString($profile->write_secret) !== '' ? 'stored' : 'invalid_profile';
            } catch (\Throwable) {
                $write = 'invalid_profile';
            }
        }
        try {
            $result = $this->checkCli($profile, $device, $catalog);
            $cli = is_array($result) ? ($result ? 'authenticated' : 'incomplete') : $result;
        } catch (\Throwable) {
            $cli = 'invalid_profile';
        }
        $rows = is_array($result ?? null) ? $result : [];
        $saved = DB::transaction(function () use ($device, $id, $cli, $write, $olt, $rows, $catalog) {
            $revision = DB::table('olts')->where('id', $olt)->lockForUpdate()->value('inventory_revision');
            DB::table('olt_access_checks')->where('id', $id)->update(['cli_status' => $cli, 'write_status' => $write]);
            if ($revision === $device->inventory_revision) {
                if ($catalog) {
                    if (! $rows) {
                        return false;
                    }

                    return DB::table('olt_access_profiles')->where('olt_id', $olt)->update(['catalog' => json_encode($rows, JSON_THROW_ON_ERROR), 'catalog_at' => now()]) === 1;
                }
                DB::table('olt_access_profiles')->where('olt_id', $olt)->update(['last_check_id' => $id]);
            }
        }, 3);

        if ($catalog && ! $saved) {
            throw ValidationException::withMessages(['catalog' => $cli === 'authenticated' ? 'changed' : $cli]);
        }

        return back(303);
    }

    private function checkCli(object $profile, object $device, bool $catalog): array|string
    {
        if (! $profile->cli_transport) {
            return 'absent';
        }
        if ($profile->cli_transport !== 'telnet') {
            return 'unsupported';
        }
        if (! OltConnection::allowed($device->site_id, $profile->ip, $profile->port) ||
            ! DB::table('olt_cli_endpoints')->where(['site_id' => $device->site_id, 'ip' => $profile->ip, 'port' => $profile->cli_port, 'transport' => 'telnet'])->exists()) {
            return 'not_allowed';
        }
        if ($device->vendor !== 'ZTE' || ! str_starts_with($profile->sys_object_id ?? '', '1.3.6.1.4.1.3902.') || ! $device->last_success_at) {
            return 'unverified';
        }
        $account = json_decode(OltConnection::cipher()->decryptString($profile->cli_secret), true, 4, JSON_THROW_ON_ERROR);

        if ($catalog) {
            return $this->login->catalog($profile->ip, $profile->cli_port, $account);
        }

        return $this->login->check($profile->ip, $profile->cli_port, $account);
    }
}
