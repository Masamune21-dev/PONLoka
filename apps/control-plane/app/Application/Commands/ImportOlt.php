<?php

namespace App\Application\Commands;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ImportOlt
{
    private function clean(?string $text, int $max = 100): ?string
    {
        $text = trim(preg_replace('/[[:cntrl:]]/u', ' ', $text ?? ''));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    // Called only after the job has revalidated the live target, inside its commit transaction.
    public function apply(object $device, object $connection, array $reply): int
    {
        $system = $reply['system'] ?? [];
        $oid = ltrim($system['sys_object_id'] ?? '', '.');
        $model = strtoupper($device->model);
        if (! in_array($model, ['C300', 'C320'], true) || ($reply['driver'] ?? '') !== 'zte' || ! str_starts_with($oid, '1.3.6.1.4.1.3902.') ||
            ($connection->sys_object_id && $oid !== $connection->sys_object_id)) {
            throw new DomainException('DEVICE_MISMATCH');
        }
        $descr = $system['sys_descr'] ?? '';
        if ((preg_match('/\b(C300|C320|C600)\b/i', $descr, $match) && strtoupper($match[1]) !== $model)
            || ($model === 'C600') !== (stripos($descr, 'c600') !== false || str_contains($oid, '3902.1082.1001.600'))) {
            throw new DomainException('MODEL_MISMATCH');
        }
        if (empty($reply['ports']) || ! is_array($reply['onus'] ?? null)) {
            throw new DomainException('INCOMPLETE_READ');
        }
        $measurements = new OltMeasurements($reply['measurements'] ?? []);
        $previous = DB::table('pon_ports')->where('olt_id', $device->id)->get(['slot', 'port', 'traffic'])->keyBy(fn ($p) => $p->slot.'/'.$p->port);
        $portIndices = [];
        $ports = [];
        foreach ($reply['ports'] as $port) {
            $slot = (int) $port['slot'];
            $number = (int) $port['port'];
            if (min($slot, $number) < 1 || max($slot, $number) > 255 || isset($ports[$slot.'/'.$number])) {
                throw new DomainException('PORT_CONFLICT');
            }
            $ifIndex = $portIndices["$slot/$number"] = (int) ($port['if_index'] ?? 0);
            $ports[$slot.'/'.$number] = ['traffic' => $measurements->traffic($ifIndex, $previous->get("$slot/$number")?->traffic, (string) ($system['sys_uptime'] ?? '')), 'id' => (string) Str::uuid(), 'olt_id' => $device->id, 'slot' => $slot, 'port' => $number,
                'link_state' => match ($port['oper_status_code'] ?? null) {
                    1 => 'up',2 => 'down',default => 'unknown'
                }, 'link_observed_at' => now()];
        }
        foreach (array_chunk($ports, 100) as $batch) {
            DB::table('pon_ports')->upsert($batch, ['olt_id', 'slot', 'port'], ['link_state', 'link_observed_at', 'traffic']);
        }
        $tenant = $device->tenant_id;
        $active = DB::table('bindings as b')->join('onus as n', 'n.id', '=', 'b.onu_id')
            ->where('b.olt_id', $device->id)->whereNull('b.ended_at')->select('b.*', 'n.serial', 'n.version', 'n.label_revision')->lockForUpdate()->get()->keyBy('serial');
        $reply['onus'] = ReconcileOnu::copies($device->id, $active, $ports, $reply['onus']);
        // Never choose a winner by walk order. Quarantine every occurrence of an ambiguous new serial.
        $frequencies = array_count_values(array_map(static fn ($onu) => strtoupper(trim($onu['serial_number'] ?? '')), $reply['onus']));
        $conflicts = [];
        $rows = [];
        $addresses = [];
        foreach ($reply['onus'] as $onu) {
            $serial = strtoupper(trim($onu['serial_number'] ?? ''));
            $slot = (int) $onu['slot'];
            $port = (int) $onu['port'];
            $index = (int) $onu['onu_id'];
            $address = "$slot/$port/$index";
            if (! preg_match('/^[A-Z0-9]{12,16}$/D', $serial) || isset($rows[$serial]) || isset($addresses[$address]) || ! isset($ports["$slot/$port"]) || $index < 1 || $index > 32767) {
                throw new DomainException('IDENTITY_CONFLICT');
            }
            $addresses[$address] = true;
            if ($frequencies[$serial] > 1) {
                if ($active->has($serial) || DB::table('bindings')->where(['olt_id' => $device->id, 'slot' => $slot, 'port' => $port, 'onu_index' => $index])->whereNull('ended_at')->exists()) {
                    throw new DomainException('IDENTITY_CONFLICT');
                }
                $conflicts[$serial][] = $address;

                continue;
            }
            $oper = match (strtolower($onu['phase_state'] ?? '')) {
                'working' => 'online','los' => 'los','dyinggasp' => 'dying_gasp','offline' => 'offline','unknown','' => 'unknown',default => 'other'
            };
            if (! isset($onu['phase_state_code'])) {
                throw new DomainException('INCOMPLETE_READ');
            }
            $rx = $onu['rx_power_dbm'] ?? null;
            if (! is_numeric($rx) || $rx > 0 || $rx < -50) {
                $rx = null;
            }
            $rows[$serial] = ['model' => $device->model, 'serial' => $serial, 'slot' => $slot, 'port' => $port, 'index' => $index, 'oper' => $oper, 'rx' => $rx];
            $causeCode = $onu['last_down_cause_code'] ?? null;
            $rows[$serial]['diagnostics'] = $measurements->optics($oper === 'online', $portIndices["$slot/$port"], (int) ($onu['if_index'] ?? 0), $index) + [
                'onu_type' => $this->clean($onu['type_name'] ?? null),
                'phase_name' => $this->clean($onu['phase_state'] ?? null, 64),
                'admin_state' => match ($onu['admin_state_code'] ?? null) {
                    1 => 'active',2 => 'disabled',default => null
                },
                // C600 phase fallbacks describe current state, not a historical cause.
                'olt_cause' => is_int($causeCode) ? $this->clean($onu['last_down_cause'] ?? null, 64) : null,
                'olt_cause_code' => is_int($causeCode) ? $causeCode : null,
            ];
            $labels = ['name' => $this->clean($onu['name'] ?? null), 'description' => $this->clean($onu['description'] ?? null, 255)];
            if ($known = $active->get($serial)) {
                if ([$known->slot, $known->port, $known->onu_index] !== [$slot, $port, $index]) {
                    throw new DomainException('IDENTITY_CONFLICT');
                }
                $updates = array_filter($labels, fn ($v) => $v !== null);
                if ($updates) {
                    DB::table('onus')->where('id', $known->onu_id)->where('label_revision', 0)->update($updates);
                }
            } else {
                if (DB::table('bindings')->where(['olt_id' => $device->id, 'slot' => $slot, 'port' => $port, 'onu_index' => $index])->whereNull('ended_at')->exists()) {
                    throw new DomainException('IDENTITY_CONFLICT');
                }
                [$id,$revision] = ReconcileOnu::identity($tenant, $serial, $device->id, $labels);
                DB::table('bindings')->insert(['id' => Str::uuid(), 'tenant_id' => $tenant, 'onu_id' => $id, 'olt_id' => $device->id, 'slot' => $slot, 'port' => $port, 'onu_index' => $index, 'revision' => $revision, 'started_at' => now()]);
            }
        }
        if ($conflicts && ! $rows) {
            throw new DomainException('IDENTITY_CONFLICT');
        }
        $bindings = DB::table('bindings as b')->join('onus as n', 'n.id', '=', 'b.onu_id')->join('olts as o', 'o.id', '=', 'b.olt_id')
            ->where('b.olt_id', $device->id)->whereNull('b.ended_at')->select('b.*', 'n.serial', 'n.version', 'o.model')->get()->keyBy('serial');
        foreach (array_chunk($rows, 100) as $batch) {
            (new SaveObservations)->save($bindings, $batch);
        }
        ReconcileOnu::reconcile($device, $active, $frequencies, $ports);
        if (array_diff($active->keys()->all(), array_keys($rows))) {
            throw new DomainException('INCOMPLETE_READ');
        }
        $hardware = $measurements->discovery($connection->discovery ?? null, $ports, $frequencies);
        if (is_array($reply['uplinks'] ?? null)) {
            $uplinks = [];
            foreach ($reply['uplinks'] as $item) {
                $name = $item['name'] ?? '';
                if (! is_string($name) || ! preg_match('~^x?gei[_-]\d{1,3}/\d{1,3}/\d{1,3}$~D', $name)) {
                    continue;
                }
                $uplinks[$name] = [
                    'name' => $name,
                    'link' => match ($item['link'] ?? 0) {
                        1 => 'up',2 => 'down',3 => 'testing',5 => 'dormant',6 => 'absent',7 => 'lowerLayerDown',default => 'unknown'
                    },
                    'admin' => match ($item['admin'] ?? 0) {
                        1 => 'up',2 => 'down',3 => 'testing',default => 'unknown'
                    },
                    'speed' => ($item['speed'] ?? 0) > 0 ? (int) $item['speed'] : null,
                ];
            }
            ksort($uplinks, SORT_NATURAL);
            $hardware['uplinks'] = json_encode(array_values($uplinks), JSON_THROW_ON_ERROR);
            $hardware['uplinks_at'] = now();
        }
        if (isset($system['cards']) && is_array($system['cards'])) {
            $cards = [];
            foreach ($system['cards'] as $item) {
                if (! is_array($item) || ! is_int($item['index'] ?? null)) {
                    continue;
                }
                $cards[] = ['index' => $item['index'], 'model' => $this->clean($item['model'] ?? null), 'description' => $this->clean($item['description'] ?? null, 180), 'serial' => $this->clean($item['serial'] ?? null, 80), 'software' => $this->clean($item['software'] ?? null), 'firmware' => $this->clean($item['firmware'] ?? null)];
            }
            $hardware['cards'] = json_encode($cards, JSON_THROW_ON_ERROR);
            $hardware['cards_read_at'] = now();
        }
        if (preg_match('/\bVersion\s+(V?\d+\.\d+(?:\.\d+)*(?:[-_A-Za-z0-9]+)?)\b/i', $descr, $version)) {
            $hardware['detected_firmware'] = mb_substr($version[1], 0, 100);
        } else {
            $hardware['detected_firmware'] = null;
        }
        $shelf = trim($system['chassis_serial'] ?? '');
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{3,79}$/D', $shelf) && ! preg_match('/^(?:0+|unknown|none|null|n-a)$/i', $shelf)) {
            $hardware['detected_serial'] = $shelf;
        }
        DB::table('olt_connections')->where('olt_id', $device->id)->update($hardware + ['sys_name' => $this->clean($system['sys_name'] ?? null, 255), 'sys_descr' => $this->clean($descr, 500), 'sys_object_id' => $oid, 'uptime' => $this->clean((string) ($system['sys_uptime'] ?? '')), 'serial_conflicts' => $conflicts ? json_encode(array_values($conflicts), JSON_THROW_ON_ERROR) : null, 'error' => null]);
        DB::table('olts')->where('id', $device->id)->update(['last_success_at' => now()]);

        return count($rows);
    }
}
