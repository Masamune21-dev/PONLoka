<?php

namespace App\Application\Commands;

final class OltMeasurements
{
    public function __construct(private array $data) {}

    public function traffic(int $index, ?string $previous, string $uptime, int $minutes = 1, bool $uplink = false): ?string
    {
        $sample = $this->data['counters'][$index] ?? null;
        $at = $this->data['counter_time'] ?? null;
        if ($index <= 0 || ! is_int($at) || ! ctype_digit($uptime) || ! ctype_digit((string) ($sample['in'] ?? '')) || ! ctype_digit((string) ($sample['out'] ?? ''))) {
            return null;
        }
        $old = json_decode($previous ?? 'null', true);
        $elapsed = $at - ($old['sampled_at'] ?? 0);
        $valid = ($old['index'] ?? null) === $index && $elapsed > 0 && $elapsed <= $minutes * 90 && $uptime > $old['uptime'];
        $result = ['sampled_at' => $at, 'index' => $index, 'uptime' => $uptime];
        // Rates are relative to subscribers. Inbound uplink octets are downstream.
        $directions = $uplink ? ['in' => 'down_mbps', 'out' => 'up_mbps'] : ['in' => 'up_mbps', 'out' => 'down_mbps'];
        foreach ($directions as $key => $rate) {
            $result[$key] = $sample[$key];
            $result[$rate] = $valid && $sample[$key] >= $old[$key] ? round(($sample[$key] - $old[$key]) * 8 / $elapsed / 1000000, 3) : null;
        }

        return json_encode($result, JSON_THROW_ON_ERROR);
    }

    public function optics(bool $online, int $portIndex, int $onuIndex, int $id): array
    {
        // ZTE uses the IF-MIB port index for range and the GPON index for optical levels.
        $distance = $this->data['distance']["$portIndex.$id"] ?? null;
        $raw = $this->data['tx']["$onuIndex.$id.1"] ?? null;

        return self::levels($online, $portIndex > 0 ? $distance : null, $onuIndex > 0 ? $raw : null);
    }

    public static function levels(bool $online, mixed $distance, mixed $raw): array
    {
        return ['distance_m' => $online && is_int($distance) && $distance > 0 && $distance <= 60000 ? $distance : null,
            'tx_dbm' => $online && is_int($raw) && $raw >= 10000 && $raw <= 20000 ? $raw / 500 - 30 : null];
    }

    public function discovery(?string $previous, array $ports, array $registered): array
    {
        $entries = $this->data['discovery'] ?? null;
        $failed = ['discovery_ok' => false];
        if (! is_array($entries) || ! array_is_list($entries) || count($entries) > 4096) {
            return $failed;
        }
        $key = static fn ($entry) => $entry['slot'].'/'.$entry['port'].'/'.$entry['serial'];
        $seen = [];
        foreach (json_decode($previous ?? '[]', true) as $entry) {
            $seen[$key($entry)] = $entry['first_seen'];
        }
        $items = [];
        $time = now();
        foreach ($entries as $entry) {
            $slot = $entry['slot'] ?? null;
            $port = $entry['port'] ?? null;
            $serial = $entry['serial'] ?? '';
            if (! is_int($slot) || ! is_int($port) || ! isset($ports["$slot/$port"]) || ! is_string($serial) || ! preg_match('/^[A-Z0-9]{12,16}$/D', $serial)) {
                return $failed;
            }
            if (preg_match('/^(0+|F+)$/D', $serial)) {
                continue;
            }
            $items[$key($entry)] = compact('serial', 'slot', 'port') + ['first_seen' => $seen[$key($entry)] ?? $time->toIso8601String(), 'registered' => isset($registered[$serial])];
        }
        $counts = array_count_values(array_column($items, 'serial'));
        $rows = array_map(fn ($row) => $row + ['duplicate' => $counts[$row['serial']] > 1], array_values($items));

        return ['discovery_ok' => true, 'discovery' => json_encode($rows, JSON_THROW_ON_ERROR), 'discovery_read_at' => $time];
    }
}
