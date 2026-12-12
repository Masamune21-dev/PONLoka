<?php

namespace App\Infrastructure\Agent;

use DomainException;

final class ZteOptics
{
    public static function read(string $interface, callable $send): array
    {
        try {
            $output = $send("show interface optical-module-info $interface");
        } catch (DomainException) {
            // Optional diagnostics must never discard a successful VLAN read.
            $output = '';
        }

        return self::parse($interface, $output) + ['at' => now()->toIso8601String()];
    }

    public static function parse(string $interface, string $output): array
    {
        $unknown = ['state' => 'unknown'];
        if (preg_match('~Optical module information\h*:\h*([^\s]+)~i', $output, $m)
            && strcasecmp($m[1], $interface) !== 0) {
            return $unknown;
        }
        if (preg_match('/\b(?:optical module|transceiver|sfp) (?:is )?(?:absent|not (?:present|installed|inserted|exist))\b/i', $output)) {
            return ['state' => 'absent'];
        }
        if (! str_contains(strtolower($output), 'optical module information')) {
            return $unknown;
        }
        $fields = [];
        foreach (preg_split('/\R/', $output) as $line) {
            preg_match_all('/([\w-]+)\h*:\h*(.*?)(?=\h+[\w-]+\h*:|$)/', $line, $pairs, PREG_SET_ORDER);
            foreach ($pairs as [, $key, $value]) {
                $fields[strtolower($key)] = trim($value);
            }
        }
        $data = [];
        foreach (['vendor-name', 'vendor-pn', 'vendor-sn', 'module-type', 'connector'] as $key) {
            if (! in_array(strtolower($fields[$key] ?? ''), ['', 'n/a', '--', '-'], true)) {
                $data[$key] = mb_substr($fields[$key], 0, 80);
            }
        }
        $warnings = [];
        foreach (['rxpower', 'txpower', 'txbias-current', 'temperature', 'supply-vol', 'wavelength'] as $key) {
            if (! is_numeric($value = strtok($fields[$key] ?? '', " \t(["))) {
                continue;
            }
            $data[$key] = (float) $value;
            $prefix = ['txbias-current' => 'bias', 'supply-vol' => 'voltage'][$key] ?? $key;
            foreach (['upper', 'lower'] as $bound) {
                $limit = strtok($fields["$prefix-$bound"] ?? '', " \t([");
                if (is_numeric($limit) && ($bound === 'upper' ? $value > $limit : $value < $limit)) {
                    $warnings[] = $key;
                }
            }
        }

        return $data ? ['state' => 'present', 'values' => $data, 'warnings' => $warnings] : $unknown;
    }
}
