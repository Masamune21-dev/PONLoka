<?php

namespace App\Infrastructure\Agent;

use App\Application\Commands\OltConnection;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

class ZteReader
{
    private function query(object $row, string $mode, array $input, int $timeout = 5): mixed
    {
        $process = new Process([storage_path('app/private/olt-entity'), $row->ip, (string) $row->udp, $mode], null,
            ['KV_SNMP_COMMUNITY' => OltConnection::cipher()->decryptString($row->secret)], json_encode($input, JSON_THROW_ON_ERROR), $timeout);
        $process->run();

        return $process->isSuccessful() ? json_decode($process->getOutput(), true) : null;
    }

    private function target(object $row, int $portIndex): array
    {
        return ['slot' => $row->slot, 'port' => $row->port, 'index' => $row->onu_index, 'serial' => $row->serial, 'portIndex' => $portIndex];
    }

    public function inspect(object $row, int $portIndex): array
    {
        return $this->query($row, 'onu', $this->target($row, $portIndex)) ?? [];
    }

    public function deleted(object $row): bool
    {
        return $this->query($row, 'deleted', $this->target($row, 0)) === true;
    }

    public function inspectPort(object $port, array $rows): array
    {
        $index = (int) (json_decode($port->traffic ?? 'null', true)['index'] ?? 0);
        $input = array_map(fn ($row) => $this->target($row, $index), $rows);

        return $this->query($port, 'port', $input, 18) ?? [];
    }

    public function read(object $connection): array
    {
        $binary = storage_path('app/private/olt-reader');
        if (! is_executable($binary)) {
            throw new \DomainException('READER_UNAVAILABLE');
        }
        $env = ['KV_SNMP_COMMUNITY' => OltConnection::cipher()->decryptString($connection->secret)];
        $process = new Process([$binary, '-host', $connection->ip, '-port', (string) $connection->port, '-version', 'v2c', '-include-rx', '-max-repetitions', '16', '-timeout', '3s', '-retries', '1'],
            null, $env, null, 75);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new \DomainException('SNMP_READ_FAILED');
        }
        $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        if (($result['ok'] ?? false) !== true) {
            throw new \DomainException('SNMP_READ_FAILED');
        }

        $entity = storage_path('app/private/olt-entity');
        if (is_executable($entity) && ($result['driver'] ?? '') === 'zte' && is_array($result['system'] ?? null)) {
            $probe = new Process([$entity, $connection->ip, (string) $connection->port], null, $env, null, 6);
            try {
                $probe->run();
                if ($probe->isSuccessful()) {
                    $inventory = json_decode($probe->getOutput(), true);
                    $result['system']['chassis_serial'] = $inventory['chassis_serial'] ?? null;
                    if (isset($inventory['cards'])) {
                        $result['system']['cards'] = $inventory['cards'];
                    }
                }
            } catch (RuntimeException) {
                // Optional ENTITY-MIB failures must not block ONU observations.
            }
            $system = $result['system'];
            $titan = stripos($system['sys_descr'] ?? '', 'c600') !== false || str_contains($system['sys_object_id'] ?? '', '3902.1082.1001.600');
            $indices = array_column($result['ports'] ?? [], 'if_index');
            foreach ($result['uplinks'] ?? [] as $uplink) {
                if (count($indices) < 512 && ($uplink['index'] ?? 0) > 0) {
                    $indices[] = $uplink['index'];
                }
            }
            $metrics = new Process([$entity, $connection->ip, (string) $connection->port, $titan ? 'c600' : 'c300'], null, $env, json_encode($indices), 30);
            try {
                $metrics->run();
                if ($metrics->isSuccessful()) {
                    $result['measurements'] = json_decode($metrics->getOutput(), true) ?? [];
                }
            } catch (RuntimeException) {
                // A timeout must not discard the main inventory.
            }
        }

        return $result;
    }
}
