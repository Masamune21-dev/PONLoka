<?php

namespace App\Infrastructure\Agent;

use App\Application\Commands\OltConnection;
use DomainException;

class ZteProvision extends ZteLoginCheck
{
    public function sessionFor(object $device, callable $work): array
    {
        $account = json_decode(OltConnection::cipher()->decryptString($device->cli_secret), true, 4, JSON_THROW_ON_ERROR);
        if (empty($account['username']) || empty($account['password']) || preg_match('/[[:cntrl:]]/', $account['username'].$account['password'])) {
            throw new DomainException('login');
        }
        $s = @stream_socket_client("tcp://$device->ip:$device->cli_port", $errno, $error, 3);
        if (! $s) {
            throw new DomainException('login');
        }
        try {
            $filter = new TelnetIacFilter;
            $prompt = '';
            if ($this->authenticate($s, $account, $filter, $prompt) !== 'authenticated' || ! preg_match('/^[\w.-]+#$/D', $prompt)) {
                throw new DomainException('login');
            }
            $host = preg_quote(substr($prompt, 0, -1), '~');
            $deadline = microtime(true) + 20;
            $exchange = function (#[\SensitiveParameter] string $cmd, string $mode = '') use ($s, $filter, $host, $deadline) {
                $backup = $cmd === 'show running-config';
                $limit = $backup ? 16777216 : 524288;
                if ($backup) {
                    $deadline = microtime(true) + 120;
                }
                $line = $cmd."\r\n";
                if (preg_match('/[[:cntrl:]]/', $cmd) || microtime(true) > $deadline || @fwrite($s, $line) !== strlen($line)) {
                    throw new DomainException('cli');
                }
                $body = '';
                $expect = $mode === '' ? '' : '\('.$mode.'\)';
                while (! feof($s) && microtime(true) < $deadline && strlen($body) < $limit) {
                    $chunk = @fread($s, 4096);
                    if ($chunk === false) {
                        break;
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    [$text,$reply] = $filter->feed($chunk);
                    if ($reply !== '' && @fwrite($s, $reply) !== strlen($reply)) {
                        break;
                    }
                    $body .= preg_replace('/\x1b\[[0-9;?]*[a-zA-Z]/', '', $text);
                    if ($backup && ! str_ends_with(rtrim(substr($body,-256)), '#')) {
                        continue;
                    }
                    if (preg_match('/(?:^|[\r\n])\h*(?:%|error\b|failure\b|failed\b|invalid\b|denied\b|unknown command|incomplete command|ambiguous command)/i', $body)) {
                        throw new DomainException('cli');
                    }
                    if (preg_match("~(?:^|[\r\n])$host$expect#\\s*$~D", $body, $match)) {
                        return substr($body, 0, -strlen($match[0]));
                    }
                }
                throw new DomainException('cli');
            };
            $exchange('terminal length 0');

            return $work($exchange);
        } finally {
            fclose($s);
        }
    }

    public static function apply(array $lines, callable $send): void
    {
        $send('conf t', 'config');
        $mode = 'config';
        foreach ($lines as $line) {
            $mode = match (true) {
                $line === 'exit' => 'config',
                $line === 'pon' || $line === 'gpon' => '(?:config-)?'.$line,
                str_starts_with($line, 'interface ') => 'config-if',
                str_starts_with($line, 'pon-onu-mng ') => 'gpon-onu-mng',
                default => $mode
            };
            $send($line, $mode);
        }
        $send('end');
    }

    public static function uplinks(string $body): array
    {
        preg_match_all('~^\h*((?:xgei|gei)_1/\d{1,3}/\d{1,3})(?:\h+(\S+)){1}\h+(\S+)\h+(\S+)\h+(\S+)\h+(\S+)\h+(\S+)\h+(\S+)\h+(\S+)~mi', $body, $matches, PREG_SET_ORDER);
        $rows = [];
        foreach ($matches as $m) {
            $rows[$m[1]] = ['name' => $m[1], 'mode' => $m[2], 'native' => $m[3], 'speed' => $m[5], 'duplex' => $m[6], 'admin' => $m[8], 'link' => $m[9]];
        }
        if (! $rows) {
            throw new DomainException('uplink');
        }

        return $rows;
    }

    public static function uplink(string $name, callable $read): array
    {
        $row = self::uplinks($read("show interface port-status $name"))[$name] ?? throw new DomainException('uplink');
        $body = $read("show vlan port $name");
        if (! preg_match('/^\h*Tagged\h*Vlan\h*:\h*([^\r\n]*(?:[\r\n]+\h*[\d,-]+[ \t]*(?=[\r\n]|$))*)/mi', $body, $match)) {
            throw new DomainException('uplink');
        }
        $vlans = [];
        foreach (preg_split('/[\s,]+/', trim($match[1]), -1, PREG_SPLIT_NO_EMPTY) as $chunk) {
            if (strtolower($chunk) === 'none' || $chunk === '-') {
                continue;
            }
            if (! preg_match('/^(\d{1,4})(?:-(\d{1,4}))?$/D', $chunk, $range)) {
                throw new DomainException('uplink');
            }
            $end = (int) ($range[2] ?? $range[1]);
            if ((int) $range[1] < 1 || $end > 4094 || $end < (int) $range[1]) {
                throw new DomainException('uplink');
            }
            for ($i = (int) $range[1]; $i <= $end; $i++) {
                $vlans[$i] = $i;
            }
        }

        return $row + ['vlans' => array_values($vlans)];
    }
}
