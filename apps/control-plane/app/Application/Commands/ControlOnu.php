<?php

namespace App\Application\Commands;

use App\Infrastructure\Agent\ZteControl;
use App\Infrastructure\Agent\ZteReader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ControlOnu
{
    public function __construct(private InspectOnu $targets, private ZteReader $reader, private ZteControl $driver) {}

    public static function capabilities($sites): array
    {
        $out = [];
        $rows = DB::table('olts as o')->join('olt_connections as c', 'c.olt_id', '=', 'o.id')
            ->join('olt_access_profiles as p', 'p.olt_id', '=', 'o.id')->whereIn('o.site_id', $sites->where('can_connect', true)->pluck('id'))
            ->where('o.vendor', 'ZTE')->whereIn('o.model', ['C300', 'C320'])->where('c.paused', false)->where('c.sys_object_id', 'like', '1.3.6.1.4.1.3902.%')
            ->select('o.id', 'o.site_id', 'c.ip', 'c.port as udp', 'p.cli_transport', 'p.cli_port')->selectRaw('case when p.write_secret is null then 0 else 1 end as writable')->get();
        foreach ($rows as $row) {
            if (! OltConnection::allowed($row->site_id, $row->ip, $row->udp)) {
                continue;
            }
            $out[$row->id] = ['cli' => self::cliAllowed($row, $row), 'admin' => (bool) $row->writable && function_exists('snmp2_set')];
        }

        return $out;
    }

    private static function cliAllowed(object $row, object $profile): bool
    {
        return $profile->cli_transport === 'telnet' && DB::table('olt_cli_endpoints')->where(['site_id' => $row->site_id, 'ip' => $row->ip, 'port' => $profile->cli_port, 'transport' => 'telnet'])->exists();
    }

    private function profile(object $row, string $action): object
    {
        $profile = DB::table('olt_access_profiles')->where('olt_id', $row->olt_id)->firstOrFail();
        abort_unless(in_array($action, ['enable', 'disable'], true) ? ($profile->write_secret && function_exists('snmp2_set')) : self::cliAllowed($row, $profile), 403);

        return $profile;
    }

    public function __invoke(Request $request, string $tenant, string $id)
    {
        $data = $request->validate(['binding_id' => 'required|uuid', 'revision' => 'required|integer|min:1', 'action' => 'required|in:reboot,enable,disable,delete', 'confirm' => 'accepted', 'serial' => 'required|string|max:16', 'delete_serial' => 'required_if:action,delete|nullable|string|max:16', 'request_id' => 'required|uuid']);
        $row = $this->targets->target($request, $tenant, $id);
        $action = $data['action'];
        abort_unless($row->id === $data['binding_id'] && $row->revision === (int) $data['revision'] && $row->serial === $data['serial'] && ($action !== 'delete' || $row->serial === $data['delete_serial']), 409);
        $profile = $this->profile($row, $action);
        $key = $data['request_id'];
        DB::transaction(function () use ($row, $request, $key, $action) {
            DB::table('olts')->where('id', $row->olt_id)->lockForUpdate()->firstOrFail();
            abort_if(DB::table('onu_controls')->where('id', $key)->exists() || DB::table('onu_controls')->where('binding_id', $row->id)->where('created_at', '>', now()->subMinute())->exists(), 409);
            DB::table('onu_controls')->insert(['id' => $key, 'binding_id' => $row->id, 'actor_id' => $request->user()->id, 'action' => $action, 'status' => 'running', 'created_at' => now()]);
        });
        $verified = false;
        $checking = false;
        try {
            $verify = function () use ($request, $tenant, $id, $row, $profile, $action, &$verified, &$checking) {
                $checking = true;
                $live = $this->reader->inspect($row, 0);
                if (! $live) {
                    throw new \RuntimeException('SNMP verification unavailable');
                }
                if (($live['serial'] ?? null) !== $row->serial || ! is_int($live['phase'] ?? null)) {
                    return false;
                }
                if ($action === 'enable' && ($live['admin'] ?? null) !== 2) {
                    return false;
                }
                if ($action === 'disable' && ($live['admin'] ?? null) !== 1) {
                    return false;
                }
                if ($action === 'reboot' && $live['phase'] !== 3) {
                    return false;
                }
                $current = $this->targets->target($request, $tenant, $id);
                foreach (['id', 'revision', 'serial', 'olt_id', 'slot', 'port', 'onu_index', 'site_id', 'ip', 'udp', 'inventory_revision', 'secret'] as $field) {
                    if ($current->$field !== $row->$field) {
                        return false;
                    }
                }

                return $verified = $this->profile($current, $action) == $profile;
            };
            $status = $this->driver->send($row, $profile, $action, $verify);
        } catch (\Throwable) {
            $status = $verified ? 'unknown' : ($checking ? 'verify_failed' : 'unavailable');
        }
        DB::table('onu_controls')->where('id', $key)->update(['status' => $status, 'finished_at' => now()]);

        if ($action === 'delete' && $status === 'sent') {
            try {
                if ($this->reader->deleted($row)) {
                    $status = DB::transaction(function () use ($key, $row, $request, $tenant, $id) {
                        DB::table('olts')->where('id', $row->olt_id)->lockForUpdate()->firstOrFail();
                        $control = DB::table('onu_controls')->where('id', $key)->lockForUpdate()->firstOrFail();
                        if ($control->status !== 'sent') {
                            return $control->status;
                        }
                        $current = $this->targets->target($request, $tenant, $id);
                        foreach (['id', 'revision', 'serial', 'olt_id', 'slot', 'port', 'onu_index', 'ip', 'udp', 'inventory_revision', 'secret'] as $field) {
                            if ($current->$field !== $row->$field) {
                                return 'sent';
                            }
                        }
                        ReconcileOnu::confirmDeletion($row->id, $key, $control->actor_id);

                        return 'confirmed';
                    });
                }
            } catch (\Throwable) {
                // Never retry the write. A later full poll can confirm this binding.
            }
            if ($status === 'confirmed') {
                return response()->json(['status' => 'confirmed']);
            }
        }

        return response()->json(['status' => $status], $status === 'sent' ? 202 : ($status === 'mismatch' ? 409 : 502));
    }
}
