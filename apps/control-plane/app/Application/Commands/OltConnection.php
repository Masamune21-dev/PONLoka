<?php

namespace App\Application\Commands;

use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OltConnection
{
    public static function valid(string $ip, int $port): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_RES_RANGE) || $port < 1 || $port > 65535) {
            return false;
        }
        $first = (int) explode('.', $ip)[0];
        if ($first === 0 || $first === 127 || $first >= 224 || str_starts_with($ip, '169.254.') || str_starts_with($ip, '100.100.100.')) {
            return false;
        }
        foreach (net_get_interfaces() ?: [] as $interface) {
            foreach ($interface['unicast'] ?? [] as $addr) {
                if (($addr['address'] ?? '') === $ip) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function allowed(string $site, string $ip, int $port): bool
    {
        return self::valid($ip, $port) && DB::table('olt_endpoints')->where(['site_id' => $site, 'ip' => $ip, 'port' => $port])->exists();
    }

    public static function cipher(): Encrypter
    {
        $key = config('monitoring.olt_key');
        if (! is_file($key) || (fileperms($key) & 0077) !== 0) {
            throw new \RuntimeException('OLT_KEY_UNAVAILABLE');
        }

        return new Encrypter(file_get_contents($key), 'AES-256-GCM');
    }

    public static function permitted(int $actor, string $site): bool
    {
        return DB::table('site_grants')->where(['user_id' => $actor, 'site_id' => $site, 'ability' => 'olt.connection.manage'])->exists();
    }

    public static function save(Request $request, object $device): void
    {
        abort_unless(self::permitted($request->user()->id, $device->site_id), 403);
        if (strtoupper($device->vendor) !== 'ZTE' || ! in_array(strtoupper($device->model), ['C300', 'C320'], true)) {
            throw ValidationException::withMessages(['model' => 'unsupported']);
        }
        $existing = DB::table('olt_connections')->where('olt_id', $device->id)->first();
        $data = $request->validate(['ip' => 'required|ipv4', 'snmp_port' => 'required|integer|between:1,65535', 'community' => [($existing ? 'nullable' : 'required'), 'string', 'max:128', 'regex:/^[[:graph:]]+$/']]);
        $ip = $data['ip'];
        $port = (int) $data['snmp_port'];
        if (! self::allowed($device->site_id, $ip, $port)) {
            throw ValidationException::withMessages(['ip' => 'not_allowed']);
        }
        if ($existing && ($ip !== $existing->ip || $port !== $existing->port)) {
            throw ValidationException::withMessages(['ip' => 'locked']);
        }
        if (DB::table('olt_connections')->where('ip', $ip)->where('port', $port)->where('olt_id', '!=', $device->id)->exists()) {
            throw ValidationException::withMessages(['ip' => 'duplicate']);
        }
        $values = ['ip' => $ip, 'port' => $port];
        if (isset($data['community'])) {
            $values['secret'] = self::cipher()->encryptString($data['community']);
        }
        DB::table('olt_connections')->updateOrInsert(['olt_id' => $device->id], $values);
        DB::table('olts')->where('id', $device->id)->update(['inventory_only' => false]);
        if ((! $existing || (! $existing->paused && isset($values['secret']))) && DB::table('tenants')->where('id', $device->tenant_id)->value('polling_enabled')) {
            self::queue($device);
        }
    }

    public static function queue(object $olt): void
    {
        if (DB::table('poll_jobs')->where('olt_id', $olt->id)->whereIn('state', ['queued', 'leased'])->exists()) {
            return;
        }
        DB::table('poll_jobs')->insert(['id' => Str::uuid(), 'olt_id' => $olt->id, 'site_id' => $olt->site_id, 'model' => $olt->model, 'queued_at' => now()]);
    }

    public static function display(string $id, int $actor): ?object
    {
        $row = DB::table('olt_connections as c')->join('olts as o', 'o.id', '=', 'c.olt_id')->where('o.id', $id)->first(['o.site_id', 'c.ip', 'c.port', 'c.paused', 'c.error', 'c.discovery', 'c.discovery_ok', 'c.discovery_read_at', 'c.cards', 'c.cards_read_at', 'c.sys_name', 'c.sys_descr', 'c.sys_object_id', 'c.uptime', 'c.last_attempt_at']);
        if (! $row) {
            return null;
        }
        $row->discovery = json_decode($row->discovery ?? '[]', true);
        $row->discovery_ok = (bool) $row->discovery_ok;
        if ($row->discovery_read_at) {
            $row->discovery_read_at = Carbon::parse($row->discovery_read_at)->toIso8601String();
        }
        $row->cards = json_decode($row->cards ?? '[]', true);
        if ($row->cards_read_at) {
            $row->cards_read_at = Carbon::parse($row->cards_read_at)->toIso8601String();
        }
        $row->pending = DB::table('poll_jobs')->where('olt_id', $id)->whereIn('state', ['queued', 'leased'])->exists();
        $row->paused = (bool) $row->paused;
        if (! self::permitted($actor, $row->site_id)) {
            unset($row->ip,$row->port);
        } else {
            $warnings = OnuDuplicates::warnings(DB::table('olt_connections')->where('olt_id', $id)->value('serial_conflicts'));
            $row->conflicts = array_map(fn ($group) => array_column($group['locations'], 'address'), $warnings);
            OltAccessProfile::describe($id, $row);
        }

        return $row;
    }
}
