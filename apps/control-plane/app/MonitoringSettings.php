<?php

namespace App;

use App\Application\Commands\ManageInventory;
use App\Application\Commands\OltConnection;
use App\Application\Commands\OltTerminal;
use App\Application\Commands\ProvisionOlt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class MonitoringSettings
{
    private function authorize(Request $request, string $tenant): void
    {
        abort_unless(in_array('settings', Management::access($request, $tenant)), 403);
    }

    public function testTelegram(Request $request, string $tenant)
    {
        $this->authorize($request, $tenant);
        $s = DB::table('nms_settings')->where('tenant_id', $tenant)->first();
        abort_unless($s?->token && $s->chat && $s->chat === $request->input('chat'), 422);
        try {
            $response = Http::timeout(5)->withoutRedirecting()->post('https://api.telegram.org/bot'.Crypt::decryptString($s->token).'/sendMessage', [
                'chat_id' => $s->chat, 'text' => 'PONLoka · Tes notifikasi Telegram · '.now('Asia/Jakarta')->format('d/m/Y H:i').' WIB',
            ]);
            $ok = $response->successful() && $response->json('ok') === true;
        } catch (\Throwable) {
            $ok = false;
        }
        abort_unless($ok, 502);

        return response()->noContent();
    }

    public function health(Request $request, string $tenant)
    {
        $this->authorize($request, $tenant);
        $heartbeat = Cache::get('nms:heartbeat');
        $socket = @fsockopen('127.0.0.1', (int) config('monitoring.ws_port', 8182), $errno, $error, 0.3);
        $terminal = is_resource($socket);
        if ($terminal) {
            fclose($socket);
        }

        return [
            'database' => true, // Access checks above require a successful database query.
            'scheduler' => $heartbeat ? time() - $heartbeat < 150 : null,
            'reader' => is_executable(storage_path('app/private/olt-reader')),
            'entity' => is_executable(storage_path('app/private/olt-entity')),
            'terminal' => $terminal,
            'checked' => now()->toIso8601String(),
            'heartbeat' => $heartbeat,
        ];
    }

    private function devices(Request $request, string $tenant)
    {
        $this->authorize($request, $tenant);
        $sites = ManageInventory::sites($tenant, $request->user()->id)->where('can_connect', true)->pluck('id');

        return DB::table('olts as o')->join('olt_connections as c', 'c.olt_id', '=', 'o.id')
            ->where('o.tenant_id', $tenant)->whereIn('o.site_id', $sites)->where('o.inventory_only', false)
            ->where('o.vendor', 'ZTE')->whereIn('o.model', ['C300', 'C320']);
    }

    public function interval(Request $request, string $tenant, string $olt)
    {
        $this->devices($request, $tenant)->where('o.id', $olt)->firstOrFail();
        $data = $request->validate(['poll_minutes' => 'required|integer|in:1,2,3,5']);
        DB::table('olts')->where(['tenant_id' => $tenant, 'id' => $olt])->update($data);

        return response()->noContent();
    }

    public function plans(Request $request, string $tenant)
    {
        $devices = $this->devices($request, $tenant)->leftJoin('olt_backup_plans as b', 'b.olt_id', '=', 'o.id')
            ->orderBy('o.name')->get(['o.id', 'o.name', 'o.site_id', 'o.poll_minutes', 'b.daily_at', 'b.keep', 'b.result', 'b.attempt_day']);
        $files = DB::table('olt_backups')->whereIn('olt_id', $devices->pluck('id'))->orderByDesc('id')
            ->get(['id', 'olt_id', 'created_at'])->groupBy('olt_id');
        foreach ($devices as $d) {
            $d->terminal = OltTerminal::permitted($request->user()->id, $d->site_id);
            $d->files = $d->terminal ? ($files[$d->id] ?? []) : [];
        }

        return $devices;
    }

    private function terminal(Request $request, string $tenant, string $olt): void
    {
        $site = $this->devices($request, $tenant)->where('o.id', $olt)->firstOrFail(['o.site_id']);
        abort_unless(OltTerminal::permitted($request->user()->id, $site->site_id), 403);
    }

    public function plan(Request $request, string $tenant, string $olt)
    {
        $this->terminal($request, $tenant, $olt);
        $data = $request->validate(['enabled' => 'required|boolean', 'daily_at' => 'required_if:enabled,true|date_format:H:i', 'keep' => 'required_if:enabled,true|integer|between:1,30']);
        $plans = DB::table('olt_backup_plans');
        if ($data['enabled']) {
            app(ProvisionOlt::class)->device($tenant, $olt, $request->user()->id);
            $plans->updateOrInsert(['olt_id' => $olt], ['user_id' => $request->user()->id, 'daily_at' => $data['daily_at'], 'keep' => $data['keep']]);
        } else {
            $plans->where('olt_id', $olt)->delete();
        }

        return response()->noContent();
    }

    public function download(Request $request, string $tenant, string $olt, int $file)
    {
        $this->terminal($request, $tenant, $olt);
        $snapshot = DB::table('olt_backups')->where('olt_id', $olt)->where('id', $file)->firstOrFail();
        $body = OltConnection::cipher()->decryptString($snapshot->payload);

        return response($body, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store', 'Content-Disposition' => 'attachment; filename="olt-'.$olt.'-'.$file.'.cfg"']);
    }
}
