<?php

use App\Application\Commands\CheckOltAccess;
use App\Application\Commands\ControlOnu;
use App\Application\Commands\InspectOnu;
use App\Application\Commands\InspectPort;
use App\Application\Commands\ManageInventory;
use App\Application\Commands\OltConnection;
use App\Application\Commands\OltTerminal;
use App\Application\Commands\OnuDuplicates;
use App\Application\Commands\PollLedger;
use App\Application\Commands\ProvisionOlt;
use App\Application\Queries\Inventory;
use App\Audit;
use App\Management;
use App\Reports;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

Route::get('/', function (Request $request) {
    if (! $request->user()) {
        return Inertia::render('Landing');
    }
    $tenant = DB::table('site_grants as g')->join('sites as s', 's.id', '=', 'g.site_id')
        ->where('g.user_id', $request->user()->id)->where('g.ability', 'inventory.read')->join('tenants as t', 't.id', '=', 's.tenant_id')->orderBy('t.simulation')->orderBy('s.tenant_id')->value('s.tenant_id');
    abort_unless($tenant, 403);

    return redirect('/t/'.$tenant);
});
Route::get('/login', fn () => Inertia::render('Login'))->name('login');
Route::post('/login', function (Request $request) {
    $credentials = $request->validate(['email' => 'required|email', 'password' => 'required|string|max:255']);
    if (! Auth::attempt($credentials)) {
        return back()->withErrors(['email' => 'Email atau kata sandi salah.']);
    }
    if (DB::table('nms_members')->where('user_id', $request->user()->id)->where('enabled', false)->exists()) {
        Auth::logout();

        return back()->withErrors(['email' => 'Email atau kata sandi salah.']);
    }
    $request->session()->regenerate();
    Audit::session($request, 'login');

    return redirect('/');
})->middleware('throttle:10,1');
Route::middleware('auth')->group(function () {
    Route::post('/logout', function (Request $request) {
        Audit::session($request, 'logout');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    });
    Route::prefix('/t/{tenant}/preferences')->whereUuid('tenant')->controller(\App\MonitoringSettings::class)->group(function () {
        Route::get('health', 'health');
        Route::get('plans', 'plans');
        Route::post('telegram', 'testTelegram')->middleware('throttle:3,1,telegram-test')->name('telegram.test');
        Route::post('{olt}/interval', 'interval')->whereUuid('olt')->name('poll.interval');
        Route::post('{olt}/plan', 'plan')->whereUuid('olt')->name('backup.plan');
        Route::post('{olt}/files/{file}', 'download')->whereUuid('olt')->whereNumber('file')->name('backup.download');
    });
    Route::get('/t/{tenant}/manage/{module}', [Management::class, 'data'])->whereUuid('tenant')->whereIn('module', ['settings', 'users', 'roles', 'audit']);
    Route::post('/t/{tenant}/manage/{module}', [Management::class, 'save'])->whereUuid('tenant')->whereIn('module', ['settings', 'users', 'roles'])->middleware('throttle:30,1');
    Route::get('/t/{tenant}/reports/{format}', Reports::class)->whereUuid('tenant')->whereIn('format', ['preview', 'pdf', 'csv', 'xlsx'])->middleware('throttle:40,1');
    Route::post('/t/{tenant}/onus/{id}/control', ControlOnu::class)->whereUuid(['tenant', 'id'])->middleware('throttle:10,1');
    Route::post('/t/{tenant}/onus/{id}/inspect', InspectOnu::class)->whereUuid(['tenant', 'id'])->middleware('throttle:20,1');
    Route::post('/t/{tenant}/olts/{olt}/ports/{port}/inspect', InspectPort::class)->whereUuid(['tenant', 'olt', 'port'])->middleware('throttle:12,1,port-inspect:');
    Route::patch('/t/{tenant}/onus/{id}/label', function (Request $request, string $tenant, string $id) {
        $inventory = new Inventory($request, $tenant);
        $inventory->detail($id);
        abort_unless($inventory->canLabel($id), 403);
        $data = $request->validate(['name' => 'present|nullable|string|max:100', 'description' => 'present|nullable|string|max:255', 'label_revision' => 'required|integer|min:0']);
        $updated = DB::table('onus')->where('tenant_id', $tenant)->where('id', $id)
            ->where('label_revision', $data['label_revision'])->update([
                'name' => $data['name'], 'description' => $data['description'], 'label_revision' => DB::raw('label_revision + 1'),
            ]);
        if (! $updated) {
            throw ValidationException::withMessages(['label_revision' => 'conflict']);
        }

        return back(303);
    })->whereUuid(['tenant', 'id'])->middleware('throttle:30,1');

    Route::post('/t/{tenant}/polling', function (Request $request, string $tenant) {
        $action = $request->validate(['action' => 'required|in:pause,resume'])['action'];
        DB::transaction(function () use ($request, $tenant, $action) {
            $network = DB::table('tenants')->where('id', $tenant)->where('simulation', false)->lockForUpdate()->firstOrFail();
            abort_unless(in_array('settings', Management::access($request, $tenant), true), 403);
            $enabled = $action === 'resume';
            if ((bool) $network->polling_enabled === $enabled) {
                return;
            }
            DB::table('tenants')->where('id', $tenant)->update(['polling_enabled' => $enabled]);
            if (! $enabled) {
                $olts = DB::table('olts')->where('tenant_id', $tenant)->select('id');
                DB::table('poll_jobs')->whereIn('olt_id', $olts)->whereIn('state', ['queued', 'leased'])
                    ->update(['state' => 'failed', 'finished_at' => now(), 'error_code' => 'PAUSED']);
            }
        }, 3);

        return back(303);
    })->whereUuid('tenant')->middleware('throttle:10,1,network-polling:')->name('polling');

    Route::get('/t/{tenant}/olts/{olt}/traffic', function (Request $request, string $tenant, string $olt) {
        $data = $request->validate(['interface' => 'required|string|max:40', 'minutes' => 'required|integer|in:15,60,360,1440']);
        $history = (new Inventory($request, $tenant))->traffic($olt, $data['interface'], (int) $data['minutes']);

        return response()->json($history)->header('Cache-Control', 'private, no-store');
    })->whereUuid(['tenant', 'olt']);

    Route::post('/t/{tenant}/olts/{olt}/registration-preview', [ProvisionOlt::class, 'previewRegistration'])
        ->whereUuid(['tenant', 'olt'])->middleware('throttle:60,1,registration-preview:');

    Route::middleware('throttle:30,1')->prefix('/t/{tenant}/olts')->group(function () {
        Route::post('/', ManageInventory::class)->whereUuid('tenant')->name('olt.create');
        Route::patch('/{olt}', ManageInventory::class)->whereUuid(['tenant', 'olt'])->name('olt.edit');
        Route::get('/{olt}/ports/{port}/free-indices', [ProvisionOlt::class, 'freeIndices'])->whereUuid(['tenant', 'olt', 'port']);
        Route::post('/{olt}/terminal', OltTerminal::class)->whereUuid(['tenant', 'olt'])->middleware('throttle:5,1,terminal:')->name('olt.terminal');
        Route::post('/{olt}/provision', ProvisionOlt::class)->whereUuid(['tenant', 'olt'])->middleware('throttle:12,1,provision:');
        Route::post('/{olt}/service-profiles', CheckOltAccess::class)->whereUuid(['tenant', 'olt'])->name('olt.catalog');
        Route::post('/{olt}/access-check', CheckOltAccess::class)->whereUuid(['tenant', 'olt']);
        Route::post('/{olt}/poll', function (Request $request, string $tenant, string $olt) {
            $action = $request->validate(['action' => 'required|in:pause,resume,refresh'])['action'];
            DB::transaction(function () use ($request, $tenant, $olt, $action) {
                $enabled = DB::table('tenants')->where('id', $tenant)->lockForUpdate()->value('polling_enabled');
                $sites = ManageInventory::sites($tenant, $request->user()->id)->where('can_connect', true)->pluck('id');
                $device = DB::table('olts')->where('tenant_id', $tenant)->whereIn('site_id', $sites)->where('id', $olt)->lockForUpdate()->firstOrFail();
                $query = DB::table('olt_connections')->where('olt_id', $olt);
                $conn = $query->firstOrFail();
                if (! $enabled && $action === 'refresh') {
                    throw ValidationException::withMessages(['action' => 'Polling jaringan dinonaktifkan.']);
                }
                if ($action === 'pause') {
                    $query->update(['paused' => true]);
                    DB::table('poll_jobs')->where('olt_id', $olt)->whereIn('state', ['queued', 'leased'])->update(['state' => 'failed', 'finished_at' => now(), 'error_code' => 'PAUSED']);
                } else {
                    if ($action === 'resume') {
                        $query->update(['paused' => false]);
                    } elseif ($conn->paused) {
                        return;
                    }
                    if ($enabled) {
                        OltConnection::queue($device);
                    }
                }
            }, 3);

            return back(303);
        })->whereUuid(['tenant', 'olt'])->name('olt.poll');
        Route::patch('/{olt}/ports/{port}', ManageInventory::class)->whereUuid(['tenant', 'olt', 'port'])->name('pon.edit');
    });
    $network = function (Request $request, string $tenant) {
        $olt = $request->route('olt');
        $port = $request->route('port');
        $id = $request->route('id');
        $view = $olt ? ($port && ! $request->routeIs('inventory.pon') ? 'onus' : 'olts') : ($request->route('view') ?? 'overview');
        abort_if($id && $view !== 'onus', 404);
        if ($olt) {
            // The path is authoritative, including on reset and pagination.
            $request->merge(['olt_id' => $olt, 'port_id' => $port]);
        }
        $inventory = new Inventory($request, $tenant);
        $pageNumber = (int) ($request->validate(['page' => 'sometimes|integer|min:1|max:2147483647'])['page'] ?? 1);
        if ($inventory->tenant->simulation && DB::table('site_grants as g')->join('sites as s', 's.id', '=', 'g.site_id')->join('tenants as t', 't.id', '=', 's.tenant_id')->where('t.simulation', false)->where('g.user_id', $request->user()->id)->where('g.ability', 'inventory.read')->exists()) {
            return redirect('/');
        }
        $section = match (true) {
            $request->routeIs('inventory.register') || ($request->routeIs('inventory.unconfigured') && $request->boolean('register')) => 'register',
            $request->routeIs('inventory.uplinks') => 'uplinks',
            $request->routeIs('inventory.unconfigured') => 'unconfigured',
            $request->routeIs('inventory.profiles') => 'profiles',
            $request->routeIs('inventory.device') => 'detail',
            default => $olt ? 'ports' : null,
        };
        $device = $section === 'detail';
        $olts = $inventory->olts();
        if ($view === 'operations' || $device) {
            $warnings = DB::table('olt_connections')->whereIn('olt_id', $olts->pluck('id'))->whereNotNull('serial_conflicts')->pluck('serial_conflicts', 'olt_id');
            foreach ($olts as $item) {
                if (isset($warnings[$item->id])) {
                    $item->duplicates = OnuDuplicates::warnings($warnings[$item->id]);
                }
            }
        }
        $managedSites = in_array($view, ['olts', 'onus', 'operations'], true) ? ManageInventory::sites($tenant, $request->user()->id) : collect();
        $connection = null;
        if (in_array($section, ['detail', 'unconfigured', 'profiles', 'register', 'uplinks'], true)) {
            $current = $olts->firstWhere('id', $olt);
            abort_unless($current, 404);
            if ($section !== 'detail') {
                abort_if($current->inventory_only, 404);
            }
            if (in_array($section, ['profiles', 'register', 'uplinks'])) {
                abort_unless($managedSites->firstWhere('id', $current->site_id)?->can_connect, 404);
            }
            $connection = OltConnection::display($olt, $request->user()->id);
            if ($section !== 'detail') {
                abort_unless($connection, 404);
                $connection = (object) array_intersect_key((array) $connection, array_flip(
                    in_array($section, ['profiles', 'register']) ? ['cli_transport', 'cli_port', 'ip', 'catalog', 'catalog_at'] :
                        ($section === 'uplinks' ? ['cli_transport', 'cli_port', 'ip'] : ['discovery', 'discovery_read_at', 'discovery_ok', 'paused', 'error'])
                ));
                if ($section === 'uplinks') {
                    $snapshot = DB::table('olt_connections')->where('olt_id', $olt)->first(['uplinks', 'uplinks_at', 'paused', 'error']);
                    $connection->uplinks = collect(json_decode($snapshot->uplinks ?? '[]', true))
                        ->map(fn ($port) => array_diff_key($port, ['traffic' => true]))
                        ->sortByDesc(fn ($port) => $port['link'] === 'up')->values()->all();
                    $connection->uplinks_at = $snapshot->uplinks_at ? Carbon::parse($snapshot->uplinks_at)->toIso8601String() : null;
                    $connection->paused = (bool) $snapshot->paused;
                    $connection->error = $snapshot->error;
                }
            } elseif ($connection) {
                unset($connection->discovery,$connection->discovery_ok,$connection->discovery_read_at,$connection->catalog,$connection->catalog_at);
            }
        }
        $cli = null;
        if ($olt && $view === 'olts' && ($site = $managedSites->firstWhere('id', $olts->firstWhere('id', $olt)?->site_id))?->can_connect) {
            $cli = DB::table('olt_access_profiles')->where(['olt_id' => $olt, 'cli_transport' => 'telnet'])->whereNotNull('cli_secret')->exists()
                ? ['terminal' => OltTerminal::permitted($request->user()->id, $site->id)] : null;
        }
        $ports = match (true) {
            in_array($section, ['profiles', 'uplinks']) => collect(),
            $device || in_array($section, ['unconfigured', 'register']) || $port !== null => $inventory->ports($olt),
            $olt !== null => $inventory->portDirectory($olt),
            in_array($view, ['onus', 'overview', 'reports']) => $inventory->ports(),
            default => collect(),
        };
        if ($port) {
            $selected = $ports->firstWhere('id', $port);
            abort_unless($selected, 404);
            if ($id) {
                $binding = $inventory->detail($id)['binding'];
                abort_unless($binding['olt_id'] === $olt && $binding['address']['slot'] === $selected->slot
                    && $binding['address']['port'] === $selected->port, 404);
            }
        }
        $registration = null;
        if ($section === 'register') {
            $used = DB::table('bindings')->where('olt_id', $olt)->whereNull('ended_at')->get(['slot', 'port', 'onu_index'])->groupBy(fn ($b) => "$b->slot/$b->port")->map(fn ($rows) => $rows->pluck('onu_index'));
            foreach (OnuDuplicates::reserved($olt) as $address) {
                [$slot, $number, $index] = explode('/', $address);
                $path = "$slot/$number";
                $used->put($path, $used->get($path, collect())->push((int) $index));
            }
            foreach (DB::table('olt_changes')->where(['olt_id' => $olt, 'action' => 'copy'])->whereIn('status', ['sent', 'running', 'staged', 'unknown'])->pluck('target') as $target) {
                [, $address] = explode('@', $target);
                [$slot,$number,$index] = explode('/', $address);
                $path = "$slot/$number";
                $used->put($path, $used->get($path, collect())->push((int) $index));
            }
            $source = null;
            if ($request->filled('copy')) {
                $request->validate(['copy' => 'uuid']);
                $source = DB::table('bindings as b')->join('onus as n', 'n.id', '=', 'b.onu_id')->where(['b.id' => $request->query('copy'), 'b.olt_id' => $olt])->whereNull('b.ended_at')->firstOrFail(['b.id', 'b.slot', 'b.port', 'b.onu_index', 'n.serial', 'n.name']);
            }
            $registration = compact('used', 'source');
        }
        $history = $id ? $inventory->history($id) : null;
        $window = $request->query('window', '15m');
        $ranges = ['15m' => 900, '1h' => 3600, '24h' => 86400, '7d' => 604800, '30d' => 2592000, '365d' => 31536000];
        abort_unless(is_string($window) && isset($ranges[$window]), 422);
        $end = now()->timestamp;
        $start = $end - $ranges[$window];
        if ($window === '30d') {
            $start = now()->startOfHour()->timestamp - 719 * 3600;
        }
        if ($window === '365d') {
            $start = now()->startOfDay()->timestamp - 364 * 86400;
        }

        $access = Management::access($request, $tenant);
        if (isset(Management::RIGHTS[$view])) {
            abort_unless(in_array($view, $access), 403);
        }

        $preferences = DB::table('nms_settings')->where('tenant_id', $tenant)->first(['rx_limits','refresh_seconds']);
        $inventory->tenant->rx_limits = Management::limits($preferences->rx_limits ?? null);

        return Inertia::render('Network', [
            'access' => $access, 'refreshSeconds' => $preferences->refresh_seconds ?? 30,
            'history' => $history ? [
                'window' => $window,
                'metrics' => $history->metrics(['from' => gmdate('Y-m-d\TH:i:s\Z', $start), 'to' => gmdate('Y-m-d\TH:i:s\Z', $end)], $end),
                'events' => $history->events(), 'bindings' => $history->bindings(),
            ] : null,
            'tenant' => $inventory->tenant, 'view' => $view, 'summary' => $inventory->summary(), 'olts' => $olts,
            'alarmCount' => $inventory->incidents()->count(),
            'alarms' => $view === 'alarms' ? $inventory->incidents()->list() : [],
            'registration' => $registration,
            'copies' => $section === 'ports' && $olt && $managedSites->firstWhere('id', $olts->firstWhere('id', $olt)?->site_id)?->can_connect ? DB::table('olt_changes')->where(['olt_id' => $olt, 'action' => 'copy'])->whereIn('status', ['sent', 'staged', 'unknown'])->get(['target', 'status']) : [],
            'cli' => $cli, 'connection' => $connection, 'oltSection' => $section === 'register' ? 'unconfigured' : $section,
            'inventoryChanges' => $device ? $inventory->changes($olt) : [],
            'managedSites' => $managedSites,
            'actorId' => $request->user()->id,
            'profile' => fn () => [
                'name' => $request->user()->name,
                'role' => DB::table('nms_members as m')
                    ->join('nms_roles as r', 'r.id', '=', 'm.role_id')
                    ->where('m.tenant_id', $tenant)->where('r.tenant_id', $tenant)
                    ->where('m.user_id', $request->user()->id)->value('r.name') ?? (in_array('users', $access, true) ? 'Admin' : null),
            ],
            'ports' => $ports, 'deviceId' => $olt, 'ponId' => $port, 'deviceInfo' => $device,
            'agents' => $device ? collect($inventory->labAgents($request->user()->id))->where('olt_id', $olt)->values() : [],
            'operations' => in_array($view, ['overview', 'operations'], true) ? $inventory->operations() : null,
            'causes' => fn () => $view === 'onus' && ! $id ? $inventory->causes() : [],
            'filters' => $inventory->filters + ($pageNumber > 1 ? ['page' => $pageNumber] : []), 'page' => $view === 'onus' ? $inventory->page($pageNumber) : null,
            'onuControls' => fn () => $view === 'onus' && ! $inventory->tenant->simulation ? ControlOnu::capabilities($managedSites) : [],
            'labelOlts' => fn () => $view === 'onus' ? $olts->whereIn('site_id', DB::table('site_grants')->where(['user_id' => $request->user()->id, 'ability' => 'onu.label'])->pluck('site_id'))->pluck('id')->values() : [],
            'canLabel' => $id && $inventory->canLabel($id),
            'detail' => $id ? $inventory->detail($id) : null, 'staleSeconds' => Inventory::STALE_SECONDS,
        ]);
    };
    Route::get('/t/{tenant}/olts/{olt}', $network)->whereUuid(['tenant', 'olt'])->name('inventory.device');
    Route::get('/t/{tenant}/olts/{olt}/unconfigured', $network)->whereUuid(['tenant', 'olt'])->name('inventory.unconfigured');
    Route::get('/t/{tenant}/olts/{olt}/register', $network)->whereUuid(['tenant', 'olt'])->name('inventory.register');
    Route::get('/t/{tenant}/olts/{olt}/uplinks', $network)->whereUuid(['tenant', 'olt'])->name('inventory.uplinks');
    Route::get('/t/{tenant}/olts/{olt}/ports/{port}', $network)->whereUuid(['tenant', 'olt', 'port'])->name('inventory.pon');
    Route::get('/t/{tenant}/olts/{olt}/profiles', $network)->whereUuid(['tenant', 'olt'])->name('inventory.profiles');
    Route::get('/t/{tenant}/olts/{olt}/ports', $network)->whereUuid(['tenant', 'olt']);
    Route::get('/t/{tenant}/olts/{olt}/ports/{port}/onus/{id?}', $network)->whereUuid(['tenant', 'olt', 'port', 'id']);
    Route::get('/t/{tenant}/{view?}/{id?}', $network)->whereUuid(['tenant', 'id'])->whereIn('view', ['overview', 'olts', 'onus', 'operations', 'alarms', 'reports', 'guide', 'users', 'roles', 'audit', 'settings']);
});

Route::post('/t/{tenant}/lab/{olt}', function (Request $request, string $tenant, string $olt) {
    abort_unless(app()->environment('local', 'testing'), 404);
    $input = $request->validate(['action' => 'required|in:pause,resume,refresh', 'revision' => 'required|integer|min:1', 'request_id' => 'required|uuid']);
    DB::transaction(function () use ($request, $tenant, $olt, $input) {
        $ledger = app(PollLedger::class);
        $agent = DB::table('lab_agents')->where('olt_id', $olt)->lockForUpdate()->firstOrFail();
        $ledger->targets()->where('o.tenant_id', $tenant)->where('o.id', $olt)->where('o.site_id', $agent->site_id)->firstOrFail();
        $user = $request->user()->id;
        $grants = DB::table('site_grants')->where('site_id', $agent->site_id)->where('user_id', $user)->pluck('ability');
        abort_unless($grants->contains('inventory.read'), 404);
        abort_unless($grants->contains('lab.poll'), 403);
        $previous = DB::table('lab_actions')->find($input['request_id']);
        if ($previous) {
            abort_unless($previous->user_id === $user && $previous->olt_id === $olt && $previous->action === $input['action'], 409);

            return;
        }
        if ($agent->revision !== (int) $input['revision']) {
            throw ValidationException::withMessages(['revision' => 'STALE_POLICY']);
        }
        if ($input['action'] === 'refresh') {
            $ledger->schedule($olt, true);
        } else {
            DB::table('lab_agents')->where('olt_id', $olt)->update(['paused' => $input['action'] === 'pause', 'revision' => $agent->revision + 1]);
        }
        DB::table('lab_actions')->insert(['id' => $input['request_id'], 'action' => $input['action'], 'user_id' => $user, 'olt_id' => $olt, 'created_at' => now()]);
    }, 3);

    return redirect('/t/'.$tenant.'/olts/'.$olt, 303);
})->whereUuid(['tenant', 'olt'])->middleware(['auth', 'throttle:12,1']);
