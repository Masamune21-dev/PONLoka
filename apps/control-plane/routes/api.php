<?php

use App\Application\Commands\AlarmAction;
use App\Application\Queries\Inventory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

Route::get('v2/tenants/{tenant}/{resource}/{id?}/{section?}', function (Request $request, string $tenant, string $resource, ?string $id = null, ?string $section = null) {
    abort_unless($request->user()->tokenCan('inventory.read'), 403);
    abort_if($id && ! in_array($resource, ['onus', 'operations', 'alarms', 'ports', 'olts'], true), 404);
    $inventory = new Inventory($request, $tenant);
    abort_if($section && (! $id || ($section === 'ports' ? $resource !== 'olts' : $resource !== 'onus')), 404);
    abort_if($resource === 'olts' && $id && ! $section, 404);
    abort_if($resource === 'ports' && ! $id, 404);
    $state = $request->validate(['state' => 'sometimes|in:open,acknowledged,resolved'])['state'] ?? null;
    $response = $section ? ['data' => match ($section) {
        'ports' => $inventory->ports($id),
        'metrics' => $inventory->history($id)->metrics($request->query()),
        'events' => $inventory->history($id)->events(),
        'bindings' => $inventory->history($id)->bindings(),
    }] : match ($resource) {
        'alarms' => ['data' => $inventory->incidents()->list($id, $id ? null : $state)],
        'ports' => ['data' => $inventory->ports(null, $id)],
        'operations' => ['data' => $inventory->operations($id)],
        'summary' => ['data' => $inventory->summary()],
        'olts' => ['data' => $inventory->olts()],
        'onus' => $id ? ['data' => $inventory->detail($id)] : $inventory->page()
    };
    $requestId = (string) Str::uuid();
    $response['meta']['request_id'] = $requestId;
    $response['meta']['server_time'] = now()->toIso8601String();

    return response()->json($response)->header('X-Request-ID', $requestId)->header('Cache-Control', 'no-store');
})->whereUuid(['tenant', 'id'])->whereIn('resource', ['summary', 'olts', 'onus', 'operations', 'ports', 'alarms'])->whereIn('section', ['metrics', 'events', 'bindings', 'ports'])->middleware(['auth:sanctum', 'throttle:120,1']);

Route::post('v2/tenants/{tenant}/alarms/{id}/{action}', AlarmAction::class)
    ->whereUuid(['tenant', 'id'])->whereIn('action', ['ack', 'assign', 'silence', 'unsilence'])->middleware(['auth:sanctum', 'throttle:30,1']);
