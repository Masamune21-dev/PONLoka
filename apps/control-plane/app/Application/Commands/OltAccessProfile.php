<?php

namespace App\Application\Commands;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OltAccessProfile
{
    // Called in the inventory transaction after the site and connection have been authorized.
    public static function save(Request $request, object $device): array
    {
        $request->validate(['write_action' => 'sometimes|required|in:keep,replace,remove', 'cli_action' => 'sometimes|required|in:keep,replace,remove']);
        $write = $request->input('write_action', 'keep');
        $cli = $request->input('cli_action', 'keep');
        $connection = DB::table('olt_connections')->where('olt_id', $device->id)->firstOrFail();
        $key = ['olt_id' => $device->id];
        $profiles = DB::table('olt_access_profiles');
        $existing = (clone $profiles)->where($key)->first();
        $values = [];
        $audit = [];
        if ($write === 'replace') {
            $data = $request->validate(['write_community' => ['required', 'string', 'max:128', 'regex:/^[[:graph:]]+$/D']]);
            $values['write_secret'] = OltConnection::cipher()->encryptString($data['write_community']);
        } elseif ($write === 'remove') {
            $values['write_secret'] = null;
        }
        $secret = array_key_exists('write_secret', $values) ? $values['write_secret'] : $existing?->write_secret;
        if ($secret && ($write === 'replace' || $request->filled('community'))) {
            $cipher = OltConnection::cipher();
            if (hash_equals($cipher->decryptString($connection->secret), $cipher->decryptString($secret))) {
                throw ValidationException::withMessages(['write_community' => 'same_read']);
            }
        }
        if ($cli === 'replace') {
            $data = $request->validate([
                'cli_transport' => 'required|in:ssh,telnet',
                'cli_port' => 'required|integer|between:1,65535',
                'cli_username' => ['required', 'string', 'max:128', 'not_regex:/[[:cntrl:]]/'],
                'cli_password' => ['required', 'string', 'max:512', 'not_regex:/[[:cntrl:]]/'],
            ]);
            $target = ['site_id' => $device->site_id, 'ip' => $connection->ip, 'port' => (int) $data['cli_port'], 'transport' => $data['cli_transport']];
            if (! DB::table('olt_cli_endpoints')->where($target)->exists()) {
                throw ValidationException::withMessages(['cli_port' => 'not_allowed']);
            }
            $values['cli_transport'] = $target['transport'];
            $values['cli_port'] = $target['port'];
            $values['cli_secret'] = OltConnection::cipher()->encryptString(json_encode(['username' => $data['cli_username'], 'password' => $data['cli_password']], JSON_THROW_ON_ERROR));
        } elseif ($cli === 'remove') {
            $values += ['cli_transport' => null, 'cli_port' => null, 'cli_secret' => null];
        }
        if ($values) {
            if ($cli !== 'keep') {
                $values += ['catalog' => null, 'catalog_at' => null];
            }
            $values['last_check_id'] = null;
            if (! $secret && ! ($values['cli_transport'] ?? ($cli === 'keep' ? $existing?->cli_transport : null))) {
                $profiles->where($key)->delete();
            } else {
                $profiles->updateOrInsert($key, $values);
            }
            if ($write !== 'keep') {
                $audit['snmp_write'] = $write;
            }
            if ($cli !== 'keep') {
                $audit['cli'] = $cli;
            }
        }

        return $audit;
    }

    public static function describe(string $id, object $view): void
    {
        $profile = DB::table('olt_access_profiles')->where('olt_id', $id)->select('catalog', 'catalog_at', 'cli_transport', 'cli_port', 'last_check_id')->selectRaw('CASE WHEN write_secret IS NULL THEN 0 ELSE 1 END AS has_write')->first();
        $view->access_check = $profile?->last_check_id ? DB::table('olt_access_checks')->where('olt_id', $id)->where('id', $profile->last_check_id)->first(['cli_status', 'write_status', 'checked_at']) : null;
        if ($view->access_check) {
            $view->access_check->checked_at = Carbon::parse($view->access_check->checked_at)->toIso8601String();
        }
        $view->catalog = json_decode($profile?->catalog ?? '[]', true);
        $view->catalog_at = $profile?->catalog_at ? Carbon::parse($profile->catalog_at)->toIso8601String() : null;
        $view->has_write = (bool) $profile?->has_write;
        $view->cli_transport = $profile?->cli_transport;
        $view->cli_port = $profile?->cli_port;
    }
}
