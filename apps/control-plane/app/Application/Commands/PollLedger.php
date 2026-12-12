<?php

namespace App\Application\Commands;

use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PollLedger
{
    public const INTERVAL = 60;

    private const TTL = 60;

    private const MAX_ATTEMPTS = 3;

    public function __construct(private ReplayLab $replay)
    {
        if (! app()->environment('local', 'testing')) {
            throw new DomainException('LAB_ONLY');
        }
    }

    public function targets()
    {
        return DB::table('olts as o')->join('tenants as t', 't.id', '=', 'o.tenant_id')
            ->where('t.simulation', true)->where('o.inventory_only', false)->where('o.vendor', 'ZTE')->whereIn('o.model', ['C300', 'C320'])
            ->select('o.id', 'o.site_id', 'o.model');
    }

    public function schedule(string $oltId, bool $force = false): ?string
    {
        return DB::transaction(function () use ($oltId, $force) {
            $olt = $this->targets()->where('o.id', $oltId)->lockForUpdate()->firstOrFail();
            $jobs = DB::table('poll_jobs')->where('olt_id', $oltId);
            $active = (clone $jobs)->whereIn('state', ['queued', 'leased'])->first();
            if ($active) {
                return $active->id;
            }
            if (! $force && (clone $jobs)->where('queued_at', '>', now()->subSeconds(self::INTERVAL))->exists()) {
                return null;
            }
            $id = (string) Str::uuid();
            $jobs->insert(['id' => $id, 'olt_id' => $oltId, 'site_id' => $olt->site_id, 'model' => $olt->model,
                'queued_at' => now(), 'fence' => (clone $jobs)->max('fence') ?? 0]);

            return $id;
        }, 3);
    }

    // A local worker is scoped to one site per claim. Reclaim expired reads only.
    public function claim(string $siteId, ?string $oltId = null, ?string $pin = null): ?array
    {
        return DB::transaction(function () use ($siteId, $oltId, $pin) {
            $job = DB::table('poll_jobs as j')->where('j.site_id', $siteId)
                ->when($oltId, fn ($q) => $q->where('j.olt_id', $oltId))
                ->when(! $pin, fn ($q) => $q->whereNotIn('j.olt_id', DB::table('lab_agents')->select('olt_id')))
                ->where(function ($q) {
                    $q->where('state', 'queued')->orWhere(function ($q) {
                        $q->where('state', 'leased')->whereExists(function ($a) {
                            $a->selectRaw('1')->from('poll_attempts as a')->whereColumn('a.job_id', 'j.id')
                                ->whereColumn('a.fence', 'j.fence')->where('a.expires_at', '<=', now());
                        });
                    });
                })->orderBy('queued_at')->orderBy('id')
                ->lock(DB::getDriverName() === 'pgsql' ? 'FOR UPDATE SKIP LOCKED' : true)->first();
            if (! $job) {
                return null;
            }
            $target = $this->targets()->where('o.site_id', $siteId)->where('o.id', $job->olt_id)->where('o.model', $job->model)->exists();
            if (! $target || $job->attempts >= self::MAX_ATTEMPTS) {
                $this->fail($job->id, $target ? 'LEASE_EXPIRED' : 'TARGET_CHANGED');

                return null;
            }
            $attempt = (string) Str::uuid();
            $lease = (string) Str::uuid();
            $fence = $job->fence + 1;
            $now = now()->startOfSecond();
            $expiry = $now->copy()->addSeconds(self::TTL);
            DB::table('poll_jobs')->where('id', $job->id)->update(['state' => 'leased', 'attempts' => $job->attempts + 1, 'fence' => $fence]);
            DB::table('poll_attempts')->insert(['id' => $attempt, 'job_id' => $job->id, 'lease_id' => $lease, 'fence' => $fence, 'agent_pin' => $pin, 'snapshot_guard' => $this->replay->guard($job->olt_id), 'leased_at' => $now, 'expires_at' => $expiry]);

            return ['schema_version' => 1, 'lease_id' => $lease, 'attempt_id' => $attempt, 'fence' => $fence,
                'expires_at' => $expiry->toIso8601String(), 'job' => ['id' => $job->id, 'type' => 'poll.status', 'olt_id' => $job->olt_id, 'model' => $job->model]];
        }, 3);
    }

    private function fail(string $id, string $code): void
    {
        DB::table('poll_jobs')->where('id', $id)->update(['state' => 'failed', 'error_code' => $code, 'finished_at' => now()]);
    }

    public function complete(string $siteId, array $result, ?string $pin = null): array
    {
        if (($result['schema_version'] ?? null) !== 1 || ($result['seq'] ?? null) !== 1 || ! in_array($result['coverage'] ?? null, $pin ? ['complete', 'failed'] : ['complete'], true)
            || ! is_array($result['rows'] ?? null) || ! Str::isUuid($result['lease_id'] ?? null)) {
            throw new DomainException('INVALID_RESULT');
        }
        $hash = hash('sha256', json_encode($result, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($siteId, $result, $hash, $pin) {
            $jobId = DB::table('poll_attempts')->where('lease_id', $result['lease_id'])->value('job_id');
            $job = DB::table('poll_jobs')->where('site_id', $siteId)->where('id', $jobId)->lockForUpdate()->first();
            if (! $job) {
                throw new DomainException('INVALID_LEASE');
            }
            $a = DB::table('poll_attempts')->where('lease_id', $result['lease_id'])->firstOrFail();
            if ($a->agent_pin !== $pin || $a->id !== ($result['attempt_id'] ?? null) || $job->fence !== $a->fence || $a->fence !== ($result['fence'] ?? null)
                || $job->id !== ($result['job_id'] ?? null) || $job->olt_id !== ($result['olt_id'] ?? null)) {
                throw new DomainException('STALE_ATTEMPT');
            }
            if ($a->result_hash) {
                if (! hash_equals($a->result_hash, $hash)) {
                    throw new DomainException('RESULT_CONFLICT');
                }

                return ['job_id' => $job->id, 'observations' => $job->observations];
            }
            if ($job->state !== 'leased' || now()->gte(Carbon::parse($a->expires_at))) {
                throw new DomainException('LEASE_EXPIRED');
            }
            if (! $this->targets()->where('o.id', $job->olt_id)->where('o.site_id', $siteId)->where('o.model', $job->model)->exists()) {
                throw new DomainException('TARGET_CHANGED');
            }
            if ($pin) {
                $agent = DB::table('lab_agents')->where('olt_id', $job->olt_id)->where('site_id', $siteId)->where('fingerprint', $pin);
                if (! (clone $agent)->lockForUpdate()->first()) {
                    throw new DomainException('AGENT_CHANGED');
                }
                if ($result['coverage'] === 'failed') {
                    $code = $result['error_code'] ?? '';
                    if ($result['rows'] !== [] || ! in_array($code, ['SNMP_SOCKET', 'DEVICE_TIMEOUT', 'SNMP_ERROR', 'OID_UNSUPPORTED', 'INVALID_UPTIME', 'TARGET_CHANGED', 'EXCESS_DATA'], true)) {
                        throw new DomainException('INVALID_FAILURE');
                    }
                    $agent->update(['last_error' => $code]);
                    $this->fail($job->id, $code);
                    DB::table('poll_attempts')->where('id', $a->id)->update(['result_hash' => $hash]);

                    return ['job_id' => $job->id, 'observations' => null];
                }
                $snmp = $result['snmp'] ?? [];
                if (($snmp['sys_name'] ?? '') !== 'LAB-'.$job->model || ! is_string($snmp['sys_object_id'] ?? null) ||
                    ! preg_match('/^1\.3\.6\.1(?:\.\d{1,10}){1,20}$/D', $snmp['sys_object_id']) ||
                    ! is_int($snmp['uptime_ticks'] ?? null) || $snmp['uptime_ticks'] < 0 || $snmp['uptime_ticks'] > 4294967295) {
                    throw new DomainException('INVALID_SNMP_RESULT');
                }
                $agent->update(['sys_name' => $snmp['sys_name'], 'sys_object_id' => $snmp['sys_object_id'], 'uptime_ticks' => $snmp['uptime_ticks'], 'observed_at' => now(), 'last_error' => null]);
            }
            $this->replay->apply($result['rows'], $job->olt_id, $siteId, $a->snapshot_guard);
            if (now()->gte(Carbon::parse($a->expires_at))) {
                throw new DomainException('LEASE_EXPIRED');
            }
            $count = count($result['rows']);
            DB::table('poll_attempts')->where('id', $a->id)->update(['result_hash' => $hash]);
            DB::table('poll_jobs')->where('id', $job->id)->update(['state' => 'succeeded', 'observations' => $count, 'finished_at' => now()]);

            return ['job_id' => $job->id, 'observations' => $count];
        }, 3);
    }
}
