<?php

namespace App\Application\Commands;

use App\Infrastructure\Agent\ZteCatalog;
use App\Infrastructure\Agent\ZtePlan;
use App\Infrastructure\Agent\ZteOptics;
use App\Infrastructure\Agent\ZteProvision;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class ProvisionOlt
{
    public function device(string $tenant, string $olt, int $actor): object
    {
        $sites = ManageInventory::sites($tenant, $actor)->where('can_connect', true)->pluck('id');
        $d = DB::table('olts as o')->join('tenants as t', 't.id', '=', 'o.tenant_id')
            ->join('olt_connections as c', 'c.olt_id', '=', 'o.id')->join('olt_access_profiles as p', 'p.olt_id', '=', 'o.id')
            ->where(['o.tenant_id' => $tenant, 'o.id' => $olt, 't.simulation' => false, 'o.inventory_only' => false, 'o.vendor' => 'ZTE', 'p.cli_transport' => 'telnet', 'c.paused' => false])
            ->whereIn('o.site_id', $sites)->whereIn('o.model', ['C300', 'C320'])->whereNotNull('o.last_success_at')
            ->where('c.sys_object_id', 'like', '1.3.6.1.4.1.3902.%')->firstOrFail(['o.site_id', 'o.inventory_revision', 'c.ip', 'c.port', 'p.cli_port', 'p.cli_secret', 'p.catalog']);
        abort_unless($d->cli_secret && OltConnection::allowed($d->site_id, $d->ip, $d->port) && DB::table('olt_cli_endpoints')->where(['site_id' => $d->site_id, 'ip' => $d->ip, 'port' => $d->cli_port, 'transport' => 'telnet'])->exists(), 403);

        return $d;
    }

    private function available(string $olt, object $port): array
    {
        $used = DB::table('bindings')->where(['olt_id' => $olt, 'slot' => $port->slot, 'port' => $port->port])
            ->whereNull('ended_at')->pluck('onu_index');
        foreach (OnuDuplicates::reserved($olt) as $address) {
            [$slot, $number, $index] = explode('/', $address);
            if ((int) $slot === $port->slot && (int) $number === $port->port) {
                $used->push((int) $index);
            }
        }
        // Copies awaiting reconciliation are deliberately absent from active bindings.
        $pending = DB::table('olt_changes')->where('olt_id', $olt)->whereIn('action', ['copy', 'register'])
            ->whereIn('status', ['running', 'sent', 'staged', 'unknown'])
            ->where('target', 'like', "%@$port->slot/$port->port/%")
            ->where(fn ($q) => $q->where('action', 'copy')->orWhere('created_at', '>', now()->subMinutes(10)))
            ->pluck('target')->map(fn ($target) => (int) substr(strrchr($target, '/'), 1));

        return array_values(array_diff(range(1, 128), $used->all(), $pending->all()));
    }

    public function freeIndices(Request $request, string $tenant, string $olt, string $port)
    {
        $this->device($tenant, $olt, $request->user()->id);
        $destination = DB::table('pon_ports')->where(['olt_id' => $olt, 'id' => $port])->firstOrFail();

        return response()->json(['indices' => $this->available($olt, $destination)])->header('Cache-Control', 'no-store');
    }

    private function previewResponse(array $lines)
    {
        return response()->json(['preview' => preg_replace('/( username [^ ]+ password )[^\s]+/', '$1********', implode("\n", ['conf t', ...$lines, 'end']))])->header('Cache-Control', 'no-store');
    }

    // This read-only route has no CLI driver and cannot execute a submitted action.
    public function previewRegistration(Request $request, string $tenant, string $olt)
    {
        $this->device($tenant, $olt, $request->user()->id);
        $data = $request->validate([
            'port_id' => 'required|uuid', 'index' => 'required|integer|between:1,128',
            'advanced' => 'required|array', 'action' => 'prohibited',
        ]);
        $port = DB::table('pon_ports')->where(['olt_id' => $olt, 'id' => $data['port_id']])->firstOrFail();
        abort_unless(in_array((int) $data['index'], $this->available($olt, $port), true), 409);
        $lines = ZtePlan::register($request->all(), "$port->slot/$port->port", (int) $data['index']);

        return $this->previewResponse($lines);
    }

    public function __invoke(Request $request, string $tenant, string $olt, ZteProvision $cli)
    {
        $data = $request->validate(['action' => 'required|in:optics,uplinks,uplink,bind,unbind,add,remove,register,preview,copy', 'confirm' => 'accepted', 'request_id' => 'required|uuid']);
        $actor = $request->user()->id;
        $action = $data['action'];
        $d = $this->device($tenant, $olt, $actor);
        $kind = $name = null;
        $synced = [];
        $source = null;
        $id = $data['request_id'];
        $lines = [];
        $iface = '';
        $vlan = 0;
        $port = '';
        $index = 0;
        $serial = '';
        $readOnly = in_array($action, ['uplinks', 'uplink', 'optics']);
        if (in_array($action, ['add', 'remove'])) {
            $lines = ZtePlan::profile($request->all(), $action === 'remove');
            $kind = $request->input('kind');
            $name = $request->input('name');
            $target = "$kind $name";
            $found = collect(json_decode($d->catalog ?? '[]', true))->contains(fn ($r) => $r['kind'] === $kind && $r['name'] === $name);
            abort_if($found !== ($action === 'remove'), 409);
        } elseif (in_array($action, ['register', 'preview', 'copy'])) {
            $v = $request->validate(['port_id' => 'required|uuid', 'index' => 'required|integer|between:1,128', 'serial' => ['required', 'string', 'regex:/^[A-Z0-9]{12,16}$/D']]);
            $serial = $v['serial'];
            $p = DB::table('pon_ports')->where(['olt_id' => $olt, 'id' => $v['port_id']])->firstOrFail();
            $port = "$p->slot/$p->port";
            $index = (int) $v['index'];
            $target = "$serial@$port/$index";
            abort_if(in_array("$port/$index", OnuDuplicates::reserved($olt), true), 409);
            abort_if(DB::table('bindings')->where(['olt_id' => $olt, 'slot' => $p->slot, 'port' => $p->port, 'onu_index' => $index])->whereNull('ended_at')->exists(), 409);
            if ($action === 'copy') {
                $request->validate(['source' => 'required|uuid']);
                $source = DB::table('bindings as b')->join('onus as n', 'n.id', '=', 'b.onu_id')->where(['b.olt_id' => $olt, 'b.id' => $request->input('source'), 'n.serial' => $serial])->whereNull('b.ended_at')->firstOrFail(['b.id', 'b.slot', 'b.port', 'b.onu_index', 'n.serial']);
                abort_if("$source->slot/$source->port" === $port || DB::table('olt_changes')->where('source_id', $source->id)->whereIn('status', ['running', 'sent', 'staged', 'unknown'])->exists(), 409);
            } else {
                $existing = DB::table('onus')->where(['tenant_id' => $tenant, 'serial' => $serial])->first();
                if ($existing) {
                    $last = DB::table('bindings')->where('onu_id', $existing->id)->orderByDesc('revision')->first();
                    abort_unless($last && $last->ended_at && $last->olt_id === $olt && DB::table('onu_controls')->where(['binding_id' => $last->id, 'action' => 'delete', 'status' => 'confirmed'])->exists(), 409);
                }
                $lines = ZtePlan::register($request->all(), $port, $index);
            }
        } elseif ($action === 'optics') {
            $idPort = $request->validate(['port_id' => 'required|uuid'])['port_id'];
            $pon = DB::table('pon_ports')->where(['olt_id' => $olt, 'id' => $idPort])->firstOrFail();
            $iface = "gpon-olt_1/$pon->slot/$pon->port";
        } elseif ($action !== 'uplinks') {
            $iface = $request->validate(['interface' => ['required', 'string', 'regex:~^(?:xgei|gei)_1/[1-9]\d{0,2}/[1-9]\d{0,2}$~D']])['interface'];
            if (! $readOnly) {
                $vlan = (int) $request->validate(['vlan' => 'required|integer|between:2,4094'])['vlan'];
            }
            $target = "$iface VLAN $vlan";
        }
        if ($action === 'preview') {
            return $this->previewResponse($lines);
        }
        $lock = Cache::lock("provision:$olt", 45);
        abort_unless($lock->get(), 409);
        $writing = false;
        $logged = false;
        try {
            if ($port) {
                abort_unless(in_array($index, $this->available($olt, $p), true), 409);
            }
            if ($action === 'register') {
                abort_if(DB::table('olt_changes')->where(['olt_id' => $olt, 'action' => 'register'])->where('target', 'like', $serial.'@%')->whereIn('status', ['sent', 'running', 'unknown'])->where('created_at', '>', now()->subMinutes(10))->exists(), 409);
            }
            if (! $readOnly) {
                if ($source) {
                    abort_if(DB::table('olt_changes')->where('source_id', $source->id)->whereIn('status', ['running', 'sent', 'staged', 'unknown'])->exists(), 409);
                }
                abort_if(DB::table('olt_changes')->where('id', $id)->exists(), 409);
                DB::table('olt_changes')->insert(['id' => $id, 'olt_id' => $olt, 'actor_id' => $actor, 'action' => $action, 'target' => $target, 'source_id' => $source?->id, 'created_at' => now(), 'status' => 'running']);
                $logged = true;
            }
            $result = $cli->sessionFor($d, function ($send) use ($kind, $name, &$synced, $tenant, $olt, $actor, $action, $iface, $vlan, $source, $port, $index, $serial, $lines, $d, &$writing) {
                if ($action === 'optics') {
                    return ZteOptics::read($iface, $send);
                }
                if ($action === 'uplinks') {
                    return ['items' => array_values(ZteProvision::uplinks($send('show interface port-status')))];
                }
                if ($iface) {
                    $current = ZteProvision::uplink($iface, $send);
                    if ($action === 'uplink') {
                        return $current + ['optics' => ZteOptics::read($iface, $send)];
                    }
                    if (! is_numeric($current['native']) || (int) $current['native'] === $vlan || in_array($vlan, $current['vlans'], true) !== ($action === 'unbind')) {
                        throw new DomainException('vlan');
                    }
                    $lines = ["interface $iface", $action === 'bind' ? "switchport vlan $vlan tag" : "no switchport vlan $vlan", 'exit'];
                }
                if ($port) {
                    $cfg = $send("show running-config interface gpon-olt_1/$port");
                    if (! preg_match("~^\\h*interface gpon-olt_1/$port\\h*\\r?$~mi", $cfg) || preg_match("/^\\h*onu $index\\b|\\bsn $serial\\b/mi", $cfg)) {
                        throw new DomainException('occupied');
                    }
                    if ($source) {
                        $lines = ZtePlan::copy($port, $index, $source, $send);
                        if (! DB::table('bindings')->where('id', $source->id)->whereNull('ended_at')->exists()) {
                            throw new DomainException('source_changed');
                        }
                    }
                }
                if ($kind) {
                    $before = ZteCatalog::readType($kind, $send);
                    if (in_array($name, array_column($before, 'name'), true) !== ($action === 'remove')) {
                        throw new DomainException('changed');
                    }
                }
                if ($this->device($tenant, $olt, $actor) != $d) {
                    throw new DomainException('changed');
                }
                $writing = true;
                ZteProvision::apply($lines, $send);
                if ($kind) {
                    $synced = ZteCatalog::readType($kind, $send);
                    if (in_array($name, array_column($synced, 'name'), true) !== ($action === 'add')) {
                        throw new DomainException('verify');
                    }
                }
                if ($iface) {
                    $after = ZteProvision::uplink($iface, $send);
                    if (in_array($vlan, $after['vlans'], true) !== ($action === 'bind')) {
                        throw new DomainException('verify');
                    }

                    return $after;
                }

                return ['status' => 'sent'];
            });
            if ($logged) {
                DB::table('olt_changes')->where(['id' => $id, 'status' => 'running'])->update(['status' => 'sent']);
                if (in_array($action, ['add', 'remove'])) {
                    $rows = collect(json_decode($d->catalog ?? '[]', true))->reject(fn ($r) => $r['kind'] === $kind)->values()->concat($synced);
                    DB::table('olt_access_profiles')->where('olt_id', $olt)->where('cli_secret', $d->cli_secret)->update(['catalog' => json_encode($rows), 'catalog_at' => null]);
                }
            }

            return response()->json($result);
        } catch (DomainException $e) {
            return response()->json(['reason' => $writing ? 'unknown' : $e->getMessage()], 409);
        } finally {
            if ($logged) {
                DB::table('olt_changes')->where(['id' => $id, 'status' => 'running'])->update(['status' => $writing ? 'unknown' : 'rejected']);
            }
            $lock->release();
        }
    }
}
