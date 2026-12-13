<?php

namespace App\Application\Commands;

use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class OnuDuplicates
{
    // Keep the original SNMP rows intact until every candidate has been checked.
    public static function select(array $rows, Collection $active, array $ports): array
    {
        $groups = $addresses = $warnings = [];
        foreach ($rows as $key => $row) {
            $serial = strtoupper(trim($row['serial_number'] ?? ''));
            $path = (int) $row['slot'].'/'.(int) $row['port'];
            $index = (int) $row['onu_id'];
            $address = "$path/$index";
            if (! preg_match('/^[A-Z0-9]{12,16}$/D', $serial) || isset($addresses[$address]) || ! isset($ports[$path]) || $index < 1 || $index > 32767) {
                throw new DomainException('IDENTITY_CONFLICT');
            }
            $addresses[$address] = $serial;
            $groups[$serial][$address] = $key;
        }

        $occupied = $active->keyBy(fn ($b) => "$b->slot/$b->port/$b->onu_index");
        foreach ($groups as $serial => $entries) {
            if (count($entries) < 2) {
                continue;
            }
            $known = $active->get($serial);
            $source = $known ? "$known->slot/$known->port/$known->onu_index" : null;
            $paths = $online = $locations = [];
            $ambiguous = false;
            foreach ($entries as $address => $key) {
                $row = $rows[$key];
                $path = substr($address, 0, strrpos($address, '/'));
                $owner = $occupied->get($address);
                if ($owner && $owner->serial !== (string) $serial) {
                    throw new DomainException('IDENTITY_CONFLICT');
                }
                $state = isset($row['phase_state_code']) ? strtolower($row['phase_state'] ?? '') : 'unknown';
                if ($state === 'working') {
                    $online[] = $address;
                } elseif (! in_array($state, ['los', 'dyinggasp', 'offline'], true)) {
                    $ambiguous = true;
                }
                $paths[$path] = true;
                $locations[] = ['address' => $address, 'state' => $state];
            }
            $selected = null;
            if (! $ambiguous && count($paths) === count($entries) && count($online) <= 1 && (! $source || isset($entries[$source]))) {
                $selected = $online[0] ?? $source;
            }
            if ($selected && $known && $source !== $selected) {
                DB::table('olt_changes')->where(['source_id' => $known->id, 'action' => 'copy',
                    'target' => "$serial@$selected", 'status' => 'staged'])->update(['status' => 'moved']);
                ReconcileOnu::move($known, $selected, null);
            }
            foreach ($entries as $address => $key) {
                if ($address !== $selected) {
                    unset($rows[$key]);
                }
            }
            $warnings[$serial] = ['serial' => (string) $serial, 'selected' => $selected, 'locations' => $locations];
        }

        return [$rows, $warnings];
    }

    public static function warnings(?string $json): array
    {
        $groups = json_decode($json ?? '[]', true, 16, JSON_THROW_ON_ERROR);

        // Older polls only recorded a list of addresses per group.
        return array_map(fn ($g) => isset($g['locations']) ? $g : [
            'serial' => null, 'selected' => null,
            'locations' => array_map(fn ($address) => ['address' => $address, 'state' => 'unknown'], $g),
        ], $groups);
    }

    public static function reserved(string $olt): array
    {
        $json = DB::table('olt_connections')->where('olt_id', $olt)->value('serial_conflicts');
        $addresses = [];
        foreach (self::warnings($json) as $group) {
            foreach ($group['locations'] as $location) {
                if ($location['address'] !== $group['selected']) {
                    $addresses[] = $location['address'];
                }
            }
        }

        return $addresses;
    }
}
