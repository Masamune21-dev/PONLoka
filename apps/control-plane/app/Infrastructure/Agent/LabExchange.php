<?php

namespace App\Infrastructure\Agent;

use App\Application\Commands\PollLedger;
use DomainException;
use Illuminate\Support\Facades\DB;

final class LabExchange
{
    public function __construct(private PollLedger $ledger) {}

    // Enrollment comes from the local launcher only. The HTTPS listener exposes
    // only claim/complete. It computes the pin directly from the verified TLS peer.
    public function handle(array $request): array
    {
        return DB::transaction(function () use ($request) {
            $route = $request['route'] ?? '';
            if ($route === 'enroll') {
                foreach (['C300', 'C320'] as $model) {
                    $pin = $request['pins'][$model] ?? '';
                    if (! preg_match('/^[0-9a-f]{64}$/D', $pin)) {
                        throw new DomainException('INVALID_PIN');
                    }
                    $olt = $this->ledger->targets()->where('o.model', $model)->sole();
                    DB::table('lab_agents')->updateOrInsert(['olt_id' => $olt->id], ['site_id' => $olt->site_id, 'fingerprint' => $pin, 'last_seen_at' => null]);
                }

                return [];
            }
            $agent = DB::table('lab_agents')->where('fingerprint', $request['fingerprint'] ?? '')->lockForUpdate()->first();
            if (! $agent || ! $this->ledger->targets()->where('o.id', $agent->olt_id)->where('o.site_id', $agent->site_id)->exists()) {
                throw new DomainException('AGENT_UNKNOWN');
            }
            $body = $request['body'] ?? [];
            if (($body['schema_version'] ?? null) !== 1) {
                throw new DomainException('INVALID_SCHEMA');
            }
            DB::table('lab_agents')->where('olt_id', $agent->olt_id)->update(['last_seen_at' => now()]);
            if ($route === 'leases/claim') {
                if (($body['slots'] ?? null) !== 1 || ($body['types'] ?? null) !== ['poll.status']) {
                    throw new DomainException('INVALID_JOB_TYPE');
                }
                if (! $agent->paused) {
                    $this->ledger->schedule($agent->olt_id);
                }
                $lease = $this->ledger->claim($agent->site_id, $agent->olt_id, $agent->fingerprint);

                return $lease ? [$lease] : [];
            }
            if ($route === 'leases/'.($body['lease_id'] ?? '').'/complete' && ($body['olt_id'] ?? null) === $agent->olt_id) {
                return $this->ledger->complete($agent->site_id, $body, $agent->fingerprint);
            }
            throw new DomainException('SCOPE_MISMATCH');
        }, 3);
    }
}
