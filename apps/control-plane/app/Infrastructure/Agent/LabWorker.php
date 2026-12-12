<?php

namespace App\Infrastructure\Agent;

use RuntimeException;

// Only a fixed, locally built simulator is started. Never pass the Laravel
// environment, device addresses or credentials to the child.
final class LabWorker
{
    private $process = null;

    private array $pipes = [];

    public function poll(array $lease): array
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('LAB_ONLY');
        }
        $request = json_encode($lease, JSON_THROW_ON_ERROR)."\n";
        if (strlen($request) > 4096) {
            throw new RuntimeException('LEASE_TOO_LARGE');
        }
        if (! $this->process) {
            $binary = base_path('../../engine/target/release/zte-replay');
            if (! is_executable($binary)) {
                throw new RuntimeException('Build engine with cargo build --release --locked');
            }
            $this->process = proc_open([$binary, '--worker'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $this->pipes, null, []);
            if (! is_resource($this->process)) {
                throw new RuntimeException('WORKER_START_FAILED');
            }
            stream_set_blocking($this->pipes[1], false);
        }
        try {
            if (fwrite($this->pipes[0], $request) !== strlen($request)) {
                throw new RuntimeException('WORKER_WRITE_FAILED');
            }
            $line = '';
            $deadline = hrtime(true) + 5_000_000_000;
            while (! str_ends_with($line, "\n")) {
                $read = [$this->pipes[1]];
                $write = $except = null;
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('WORKER_TIMEOUT');
                }
                $ready = stream_select($read, $write, $except, 0, 200000);
                if ($ready === false) {
                    throw new RuntimeException('WORKER_READ_FAILED');
                }
                if (! $ready) {
                    continue;
                }
                $part = fread($this->pipes[1], 8192);
                if ($part === false || $part === '') {
                    throw new RuntimeException('WORKER_DISCONNECTED');
                }
                $line .= $part;
                if (strlen($line) > 65536) {
                    throw new RuntimeException('RESULT_TOO_LARGE');
                }
            }

            return json_decode($line, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->close();
            throw $e;
        }
    }

    public function close(): void
    {
        if (! is_resource($this->process)) {
            return;
        }
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        proc_terminate($this->process);
        proc_close($this->process);
        $this->process = null;
    }

    public function __destruct()
    {
        $this->close();
    }
}
