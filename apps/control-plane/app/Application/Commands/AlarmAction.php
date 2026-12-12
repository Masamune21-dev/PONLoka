<?php

namespace App\Application\Commands;

use App\Application\Queries\Inventory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AlarmAction
{
    public function __invoke(Request $request, string $tenant, string $id, string $action)
    {
        $actor = $request->user();
        $ability = $action === 'unsilence' ? 'alarm.silence' : 'alarm.'.$action;
        abort_unless($actor->tokenCan('inventory.read') && $actor->tokenCan($ability), 403);
        $input = $request->validate([
            'note' => 'nullable|string|max:500',
            'reason' => ($action === 'silence' ? 'required' : 'nullable').'|string|max:250',
            'until' => ($action === 'silence' ? 'required' : 'nullable').'|date_format:Y-m-d\TH:i:s\Z,Y-m-d\TH:i:s.v\Z',
            'assignee_id' => ($action === 'assign' ? 'required' : 'nullable').'|integer|min:1',
        ]);
        $key = $request->header('Idempotency-Key');
        abort_unless(Str::isUuid($key), 422);
        $etag = $request->header('If-Match');
        abort_unless($etag, 428);
        $hash = hash('sha256', json_encode([$actor->id, $id, $action, $input], JSON_THROW_ON_ERROR));
        $data = DB::transaction(function () use ($actor, $tenant, $id, $action, $ability, $input, $key, $hash, $etag, $request) {
            $alarms = (new Inventory($request, $tenant))->incidents();
            $alarm = $alarms->list($id);
            abort_unless($alarm->permissions->contains($ability), 403);
            $row = DB::table('los_alarms')->where('id', $id)->lockForUpdate()->firstOrFail();
            $previous = DB::table('alarm_events')->find($key);
            if ($previous) {
                abort_unless($previous->request_hash === $hash, 409);

                return ['id' => $id, 'version' => $previous->version, 'action' => $action];
            }
            abort_unless($etag === '"'.$row->version.'"', 412);
            abort_if($row->resolved_at !== null, 409);
            $update = ['version' => $row->version + 1];
            $note = $input['note'] ?? null;
            switch ($action) {
                case 'ack':
                    if ($row->state === 'acknowledged') {
                        return ['id' => $id, 'version' => $row->version, 'action' => $action];
                    }
                    $update['state'] = 'acknowledged';
                    break;
                case 'assign':
                    $candidate = DB::table('users as u')->join('site_grants as g', 'g.user_id', '=', 'u.id')
                        ->where('g.site_id', $alarm->site_id)->where('g.ability', 'inventory.read')->where('u.id', $input['assignee_id'])->value('u.name');
                    abort_if($candidate === null, 422);
                    $update['owner_id'] = (int) $input['assignee_id'];
                    $note = $candidate;
                    break;
                case 'silence':
                    $until = strtotime($input['until']);
                    abort_if($until <= now()->timestamp || $until > now()->timestamp + 86400, 422);
                    $update['silenced_until'] = $until;
                    $note = $input['reason'].' · '.gmdate('Y-m-d H:i', $until).' UTC';
                    break;
                case 'unsilence':
                    $update['silenced_until'] = null;
                    break;
                default:abort(404);
            }
            DB::table('los_alarms')->where('id', $id)->update($update);
            DB::table('alarm_events')->insert(['id' => $key, 'alarm_id' => $id, 'version' => $update['version'], 'actor_id' => $actor->id, 'action' => $action, 'occurred_at' => now()->timestamp, 'note' => $note, 'request_hash' => $hash]);

            return ['id' => $id, 'version' => $update['version'], 'action' => $action];
        }, 3);
        $requestId = (string) Str::uuid();

        return response()->json(['data' => $data, 'meta' => ['request_id' => $requestId, 'server_time' => now()->toIso8601String()]])->header('Cache-Control','no-store')->header('X-Request-ID',$requestId);
    }
}
