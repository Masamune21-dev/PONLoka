<?php

namespace App;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Management
{
    const RIGHTS = ['settings' => 'settings.manage', 'users' => 'users.manage', 'roles' => 'users.manage', 'audit' => 'audit.read', 'reports' => 'reports.read', 'guide' => 'inventory.read'];

    const ABILITIES = ['inventory.read', 'inventory.manage', 'olt.connection.manage', 'olt.terminal', 'onu.label', 'alarm.ack', 'alarm.assign', 'alarm.silence', 'reports.read', 'audit.read', 'settings.manage', 'users.manage'];

    public static function limits(?string $json): array
    {
        return $json ? json_decode($json, true) : [-28, -25, -10, -8];
    }

    public static function access(Request $request, string $tenant): array
    {
        $sites = DB::table('sites')->where('tenant_id', $tenant)->pluck('id');
        $grants = DB::table('site_grants')->where('user_id', $request->user()->id)->whereIn('site_id', $sites)->get()->groupBy('ability');
        $read = $grants->get('inventory.read', collect())->pluck('site_id');
        if ($read->isEmpty()) {
            return [];
        }

        return array_keys(array_filter(self::RIGHTS, function ($right) use ($grants, $read, $sites) {
            $required = in_array($right, ['inventory.read', 'reports.read']) ? $read : $sites;

            return $required->diff($grants->get($right, collect())->pluck('site_id'))->isEmpty();
        }));
    }

    public function data(Request $request, string $tenant, string $view)
    {
        abort_unless(in_array($view, self::access($request, $tenant)), 403);
        if ($view === 'settings') {
            $s = DB::table('nms_settings')->where('tenant_id', $tenant)->first();

            return ['rx_limits' => self::limits($s->rx_limits ?? null), 'name' => DB::table('tenants')->where('id', $tenant)->value('name'), 'refresh_seconds' => $s->refresh_seconds ?? 30, 'confirmations' => $s->confirmations ?? config('monitoring.los_confirmations', 2), 'telegram' => (bool) ($s->telegram ?? false), 'chat' => $s->chat ?? '', 'has_token' => ! empty($s->token), 'recovery' => (bool) ($s->recovery ?? true), 'failed' => DB::table('telegram_queue')->where('tenant_id', $tenant)->where('attempts', '>=', 3)->count()];
        }
        if ($view === 'audit') {
            $request->validate(['search' => 'nullable|string|max:100']);
            $search = '%'.$request->query('search').'%';

            return DB::table('nms_audit')->where('tenant_id', $tenant)->where(fn ($q) => $q->where('actor', 'like', $search)->orWhere('action', 'like', $search)->orWhere('target', 'like', $search))->orderByDesc('id')->paginate(25);
        }
        abort_unless(in_array($view, ['users', 'roles']), 404);
        $sites = DB::table('sites')->where('tenant_id', $tenant)->get(['id', 'name']);
        $roles = DB::table('nms_roles')->where('tenant_id', $tenant)->orderBy('name')->get()->each(fn ($role) => $role->abilities = json_decode($role->abilities));
        $members = DB::table('nms_members')->where('tenant_id', $tenant)->get()->keyBy('user_id');
        $grants = DB::table('site_grants')->whereIn('site_id', $sites->pluck('id'))->get()->groupBy('user_id');
        $users = DB::table('users')->whereNull('deleted_at')->whereIn('id', $grants->keys()->merge($members->keys()))->orderBy('name')->get(['id', 'name', 'email'])->map(function ($user) use ($members, $grants) {
            $m = $members->get($user->id);
            $user->role_id = $m?->role_id;
            $user->enabled = (bool) ($m->enabled ?? true);
            $user->sites = $m ? json_decode($m->sites) : $grants[$user->id]->pluck('site_id')->unique()->values();
            $user->abilities = $grants->get($user->id, collect())->pluck('ability')->unique()->values();

            return $user;
        });

        return compact('sites', 'roles', 'users') + ['abilities' => self::ABILITIES];
    }

    public function save(Request $request, string $tenant, string $view)
    {
        return DB::transaction(function () use ($request, $tenant, $view) {
            DB::table('tenants')->where('id', $tenant)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($view, self::access($request, $tenant)), 403);
            if ($view === 'settings') {
                $data = $request->validate(['name' => 'required|string|max:80', 'refresh_seconds' => 'required|integer|in:15,30,60,120', 'confirmations' => 'required|integer|between:2,10', 'telegram' => 'required|boolean', 'chat' => ['nullable', 'required_if:telegram,true', 'string', 'regex:/^(-?[0-9]{1,20}|@[A-Za-z0-9_]{5,32})$/'], 'token' => 'nullable|string|regex:/^[0-9]{5,16}:[a-zA-Z0-9_-]{20,100}$/', 'recovery' => 'required|boolean', 'remove' => 'boolean', 'rx_limits' => 'sometimes|array|list|size:4', 'rx_limits.*' => 'required|numeric|between:-50,10|decimal:0,2']);
                if (isset($data['rx_limits'])) {
                    $limits = array_map('floatval', $data['rx_limits']);
                    for ($i = 1; $i < 4; $i++) {
                        if ($limits[$i] <= $limits[$i - 1]) {
                            throw ValidationException::withMessages(['rx_limits' => 'Batas RX harus berurutan dari kecil ke besar.']);
                        }
                    }
                    $data['rx_limits'] = json_encode($limits);
                }
                $settings = DB::table('nms_settings')->where('tenant_id', $tenant)->first();
                $data['token'] = ($data['remove'] ?? false) ? null : (! empty($data['token']) ? Crypt::encryptString($data['token']) : ($settings->token ?? null));
                if ($data['telegram'] && ! $data['token']) {
                    throw ValidationException::withMessages(['token' => 'Isi token bot Telegram.']);
                }
                if (! $data['telegram'] || $data['token'] !== ($settings->token ?? null) || ($data['chat'] ?? null) !== ($settings->chat ?? null)) {
                    DB::table('telegram_queue')->where('tenant_id', $tenant)->delete();
                }
                DB::table('tenants')->where('id', $tenant)->update(['name' => $data['name']]);
                unset($data['remove'],$data['name']);
                DB::table('nms_settings')->updateOrInsert(['tenant_id' => $tenant], $data);

                return response()->noContent();
            }
            $roles = DB::table('nms_roles')->where('tenant_id', $tenant);
            $members = DB::table('nms_members')->where('tenant_id', $tenant);
            $sites = DB::table('sites')->where('tenant_id', $tenant)->pluck('id');
            if ($view === 'roles') {
                $d = $request->validate(['id' => 'nullable|integer|min:1', 'name' => 'required|string|max:60', 'abilities' => 'required|array', 'abilities.*' => ['string', 'distinct', Rule::in(self::ABILITIES)], 'remove' => 'boolean']);
                $id = $d['id'] ?? null;
                if ($id) {
                    (clone $roles)->where('id', $id)->firstOrFail();
                }
                $members->where('role_id', $id);
                if ($d['remove'] ?? false) {
                    abort_unless($id, 422);
                    if ($members->exists()) {
                        throw ValidationException::withMessages(['role' => 'Peran masih digunakan.']);
                    }
                    $roles->where('id', $id)->delete();

                    return response()->noContent();
                }
                if ((clone $roles)->where('name', $d['name'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                    throw ValidationException::withMessages(['name' => 'Nama peran sudah digunakan.']);
                }
                $abilities = array_values(array_unique(['inventory.read', ...$d['abilities']]));
                if ($id && ! in_array('users.manage', $abilities, true) && (clone $members)->where('user_id', $request->user()->id)->exists()) {
                    throw ValidationException::withMessages(['abilities' => 'Anda tidak dapat mencabut izin kelola pengguna dari peran Anda sendiri.']);
                }
                $row = ['tenant_id' => $tenant, 'name' => $d['name'], 'abilities' => json_encode($abilities)];
                if (! $id) {
                    return ['id' => $roles->insertGetId($row)];
                }
                $roles->where('id', $id)->update($row);
                foreach ($members->get() as $m) {
                    $this->sync($m, $abilities, $sites);
                }

                return ['id' => $id];
            }
            abort_unless($view === 'users', 404);
            $d = $request->validate(['id' => 'nullable|integer|min:1', 'name' => 'required|string|max:80', 'password' => ['nullable', 'required_without:id', 'string', 'min:12', 'max:72'], 'role_id' => 'required|integer', 'enabled' => 'required|boolean', 'sites' => 'required|array|min:1', 'sites.*' => ['uuid', 'distinct', Rule::in($sites->all())]]);
            $role = $roles->where('id', $d['role_id'])->firstOrFail();
            if (! empty($d['id'])) {
                $members->where('user_id', $d['id'])->firstOrFail();
                $user = User::findOrFail($d['id']);
                abort_if($user->id === $request->user()->id || DB::table('site_grants')->where('user_id', $user->id)->whereNotIn('site_id', $sites)->exists(), 403);
            } else {
                $user = new User;
                $user->email = $request->validate(['email' => 'required|string|email|max:180|unique:users,email'])['email'];
            }
            $user->name = $d['name'];
            if (! empty($d['password'])) {
                $user->password = $d['password'];
            }
            $user->save();
            $m = ['tenant_id' => $tenant, 'role_id' => $role->id, 'sites' => json_encode(array_values($d['sites'])), 'enabled' => $d['enabled']];
            DB::table('nms_members')->updateOrInsert(['user_id' => $user->id], $m);
            $this->sync((object) ($m + ['user_id' => $user->id]), json_decode($role->abilities), $sites);
            if (! $d['enabled'] || ! empty($d['password'])) {
                $user->tokens()->delete();
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }

            return ['id' => $user->id];
        }, 3);
    }

    private function sync(object $m, array $abilities, $sites): void
    {
        DB::table('site_grants')->where('user_id', $m->user_id)->whereIn('site_id', $sites)->delete();
        if (! $m->enabled) {
            return;
        }
        $assigned = $sites->intersect(json_decode($m->sites));
        if ($assigned->count() !== $sites->count() && array_intersect($abilities, ['audit.read', 'settings.manage', 'users.manage'])) {
            throw ValidationException::withMessages(['sites' => 'Pengelolaan pengguna, audit dan pengaturan memerlukan semua lokasi.']);
        }
        foreach ($assigned as $site) {
            foreach ($abilities as $ability) {
                DB::table('site_grants')->insert(['user_id' => $m->user_id, 'site_id' => $site, 'ability' => $ability]);
            }
        }
    }
}
