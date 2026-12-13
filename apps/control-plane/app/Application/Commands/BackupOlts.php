<?php

namespace App\Application\Commands;

use App\Infrastructure\Agent\ZteProvision;
use App\Management;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class BackupOlts
{
    public function run(): void
    {
        $now = now('Asia/Jakarta');
        $day = $now->toDateString();
        $due = DB::table('olt_backup_plans')->where('daily_at', '<=', $now->format('H:i'))
            ->where(fn ($q) => $q->whereNull('attempt_day')->orWhere('attempt_day', '<', $day));
        foreach ((clone $due)->get() as $plan) {
            $olt = $plan->olt_id;
            $lock = Cache::lock("provision:$olt", 180);
            if (! $lock->get()) {
                continue;
            }
            try {
                $row = (clone $due)->where(['olt_id' => $olt, 'user_id' => $plan->user_id, 'daily_at' => $plan->daily_at, 'keep' => $plan->keep]);
                if (! $row->update(['attempt_day' => $day, 'result' => 'running'])) {
                    continue;
                }
                $current = DB::table('olt_backup_plans')->where(['olt_id' => $olt, 'attempt_day' => $day, 'user_id' => $plan->user_id]);
                try {
                    $tenant = DB::table('olts')->where('id', $olt)->value('tenant_id');
                    $actor = User::findOrFail($plan->user_id);
                    $request = Request::create('/');
                    $request->setUserResolver(fn () => $actor);
                    abort_if(DB::table('nms_members')->where(['user_id' => $actor->id, 'enabled' => false])->exists(), 403);
                    abort_unless(in_array('settings', Management::access($request, $tenant)), 403);
                    $device = app(ProvisionOlt::class)->device($tenant, $olt, $actor->id);
                    abort_unless(OltTerminal::permitted($actor->id, $device->site_id), 403);
                    $cipher = OltConnection::cipher();
                    [$body] = app(ZteProvision::class)->sessionFor($device, fn ($send) => [$send('show running-config')]);
                    $body = preg_replace('/^\s*show running-config\s*\r?\n/i', '', $body);
                    if (! preg_match('/^\h*interface\h+\S+/mi', $body) || preg_match('/--\s*more\s*--/i', $body)) {
                        throw new \DomainException('Incomplete configuration');
                    }
                    $payload = $cipher->encryptString($body);
                    DB::transaction(function () use ($current, $olt, $payload) {
                        $plan = $current->lockForUpdate()->first();
                        if (! $plan) {
                            return;
                        }
                        $files = DB::table('olt_backups')->where('olt_id', $olt);
                        DB::table('olt_backups')->insert(['olt_id' => $olt, 'created_at' => now(), 'payload' => $payload]);
                        $old = (clone $files)->orderByDesc('id')->skip($plan->keep)->take(100)->pluck('id');
                        $files->whereIn('id', $old)->delete();
                        $current->update(['result' => 'ok']);
                    });
                } catch (\Throwable) {
                    $current->update(['result' => 'failed']);
                }
            } finally {
                $lock->release();
            }
        }
    }
}
