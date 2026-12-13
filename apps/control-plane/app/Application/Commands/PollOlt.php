<?php

namespace App\Application\Commands;

use App\Infrastructure\Agent\ZteReader;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PollOlt
{
    public function __construct(private ZteReader $reader, private ImportOlt $import) {}

    public function run(): void
    {
        $ids = DB::table('olt_connections as c')->join('olts as o', 'o.id', '=', 'c.olt_id')->join('tenants as t', 't.id', '=', 'o.tenant_id')->where('t.simulation', false)->where('t.polling_enabled', true)->where('o.vendor', 'ZTE')->whereIn('o.model', ['C300', 'C320'])->where('c.paused', false)->orderBy('c.last_attempt_at')->pluck('o.tenant_id', 'o.id');
        foreach ($ids as $id => $tenant) {
            $this->poll($id, $tenant);
        }
    }

    private function poll(string $id, string $tenant): void
    {
        $claim = DB::transaction(function () use ($id, $tenant) {
            // Serialize claiming work with the network switch, without holding a lock during SNMP.
            if (! DB::table('tenants')->where('id', $tenant)->lockForUpdate()->value('polling_enabled')) {
                return null;
            }
            $device = DB::table('olts')->where('tenant_id', $tenant)->where('id', $id)->lockForUpdate()->firstOrFail();
            $connection = DB::table('olt_connections')->where('olt_id', $id)->first();
            if (! $connection || $connection->paused || $device->inventory_only || $device->vendor !== 'ZTE' || ! in_array($device->model, ['C300', 'C320'], true)) {
                return null;
            }
            $job = DB::table('poll_jobs')->where('olt_id', $id)->whereIn('state', ['queued', 'leased'])->first();
            $last = $connection->last_attempt_at ? Carbon::parse($connection->last_attempt_at) : null;
            if ($job?->state === 'leased') {
                if ($last?->gt(now()->subSeconds(150))) {
                    return null;
                }
                DB::table('poll_jobs')->where('id', $job->id)->update(['state' => 'failed', 'finished_at' => now(), 'error_code' => 'TIMEOUT']);
                $job = null;
            }
            if (! $job && $last?->gt(now()->subSeconds($device->poll_minutes * 60 - 5))) {
                return null;
            }
            OltConnection::queue($device);
            $queued = DB::table('poll_jobs')->where('olt_id', $id)->where('state', 'queued');
            $jobId = $queued->value('id');
            if (! $queued->update(['state' => 'leased', 'attempts' => 1, 'fence' => 1])) {
                return null;
            }
            DB::table('olt_connections')->where('olt_id', $id)->update(['last_attempt_at' => now()]);

            return [$device, $connection, $jobId];
        }, 3);
        if (! $claim) {
            return;
        }
        [$device,$connection,$job] = $claim;
        try {
            $this->check($device, $connection);
            $reply = $this->reader->read($connection);
            DB::transaction(function () use ($device, $connection, $job, $reply, $id) {
                DB::table('tenants')->where('id', $device->tenant_id)->where('simulation', false)->lockForUpdate()->firstOrFail();
                $current = DB::table('olts')->where('id', $id)->lockForUpdate()->firstOrFail();
                $lease = DB::table('poll_jobs')->where('id', $job)->where('state', 'leased');
                if (! $lease->exists()) {
                    return;
                }
                $this->check($current, $connection);
                if ($current->inventory_revision !== $device->inventory_revision || $current->site_id !== $device->site_id) {
                    throw new DomainException('CONFIG_CHANGED');
                }
                $count = $this->import->apply($current, $connection, $reply);
                $warnings = OnuDuplicates::warnings(DB::table('olt_connections')->where('olt_id', $id)->value('serial_conflicts'));
                $partial = collect($warnings)->contains(fn ($group) => $group['selected'] === null);
                $lease->update(['state' => $partial ? 'partial' : 'succeeded', 'error_code' => $partial ? 'DUPLICATE_SERIAL' : null, 'observations' => $count, 'finished_at' => now()]);
            }, 3);
        } catch (\Throwable $e) {
            $error = $e instanceof DomainException && in_array($e->getMessage(), ['CONFIG_CHANGED', 'NOT_ALLOWED', 'READER_UNAVAILABLE', 'DEVICE_MISMATCH', 'MODEL_MISMATCH', 'INCOMPLETE_READ', 'PORT_CONFLICT', 'IDENTITY_CONFLICT', 'SNMP_READ_FAILED'], true) ? $e->getMessage() : 'POLL_FAILED';
            DB::transaction(function () use ($id, $job, $error) {
                DB::table('olts')->where('id', $id)->lockForUpdate()->first();
                if (DB::table('poll_jobs')->where('id', $job)->where('state', 'leased')->update(['state' => 'failed', 'finished_at' => now(), 'error_code' => $error])) {
                    DB::table('olt_connections')->where('olt_id', $id)->update(['error' => $error]);
                }
            }, 3);
        }
    }

    private function check(object $device, object $connection): void
    {
        if (! OltConnection::allowed($device->site_id, $connection->ip, $connection->port)) {
            throw new DomainException('NOT_ALLOWED');
        }
    }
}
