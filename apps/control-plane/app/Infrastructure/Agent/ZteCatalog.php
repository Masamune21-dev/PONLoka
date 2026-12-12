<?php

namespace App\Infrastructure\Agent;

final class ZteCatalog
{
    private const COMMANDS = ['T-CONT' => 'show gpon profile tcont', 'VLAN' => 'show gpon onu profile vlan', 'IP' => 'show gpon onu profile ip', 'ONU' => 'show onu-type', 'Traffic' => 'show gpon profile traffic'];

    // Only a complete response ending at the original OLT prompt allows another command.
    public function read($socket, TelnetIacFilter $filter, string $prompt): array
    {
        $end = hrtime(true) + 15000000000;
        $catalog = [];
        $complete = 0;
        foreach (self::COMMANDS as $kind => $command) {
            $line = $command."\r\n";
            if (@fwrite($socket, $line) !== strlen($line)) {
                break;
            }
            $body = '';
            $pages = 0;
            while (! feof($socket) && hrtime(true) < $end && strlen($body) < 524288) {
                $chunk = @fread($socket, 4096);
                if ($chunk === false) {
                    break 2;
                }
                if ($chunk === '') {
                    continue;
                }
                [$text,$reply] = $filter->feed($chunk);
                if ($reply !== '' && @fwrite($socket, $reply) !== strlen($reply)) {
                    break 2;
                }
                $body .= preg_replace('/\x1b\[[0-9;?]*[a-zA-Z]|\x08/', '', $text);
                if (preg_match('/--\s*More\s*--\s*$/iD', $body, $m)) {
                    if (++$pages > 128 || @fwrite($socket, ' ') !== 1) {
                        break 2;
                    }
                    $body = substr($body, 0, -strlen($m[0]));

                    continue;
                }
                if (preg_match('/[\r\n]'.preg_quote($prompt, '/').'\s*$/D', $body)) {
                    $rows = self::section($kind, $body);
                    if ($rows === null) {
                        break 2;
                    }
                    $complete++;
                    array_push($catalog, ...$rows);

                    continue 2;
                }
            }
            break;
        }

        return $complete === count(self::COMMANDS) ? $catalog : [];
    }

    public static function section(string $kind, string $body): ?array
    {
        if (preg_match('/^\h*(?:%|error\b|invalid command)/mi', $body)) {
            return null;
        }
        if (! preg_match('/^\h*(?:Profile name|ONU type name)\h*:/mi', $body) && preg_match('/^\h*(?:total\s*:?\s*0|no profiles?|empty)\b/im', $body)) {
            return [];
        }

        return self::parse($kind, $body) ?: null;
    }

    public static function readType(string $kind, callable $read): array
    {
        return self::section($kind, $read(self::COMMANDS[$kind])) ?? throw new \DomainException('catalog');
    }

    public static function parse(string $kind, string $body): array
    {
        $label = $kind === 'ONU' ? 'ONU type name' : 'Profile name';
        $parts = preg_split('/^\h*'.$label.'\h*:\h*/mi', str_replace("\r", "\n", $body));
        array_shift($parts);
        $rows = [];
        foreach ($parts as $block) {
            [$name,$fields] = array_pad(explode("\n", $block, 2), 2, '');
            $name = trim($name);
            if (! preg_match('~^[A-Za-z0-9._/+@()-]{1,96}$~D', $name) || count($rows) >= 1024) {
                return [];
            }
            $details = [];
            if ($kind === 'T-CONT' && preg_match('/^\h*(\d+)\h+\d+\h+\d+\h+(\d+)\b/m', $fields, $m)) {
                $details = ['Type' => $m[1], 'Max' => $m[2]];
            } elseif ($kind === 'VLAN' && preg_match('/^\h*CVLAN\h*:\h*(\d+)\b/im', $fields, $m)) {
                $details = ['CVLAN' => $m[1]];
                if (preg_match('/^\h*Tag mode\h*:\h*([\w.-]+)/im', $fields, $tag)) {
                    $details['Mode'] = $tag[1];
                }
                if (preg_match('/^\h*CVLAN priority\h*:\h*(\d+)/im', $fields, $pri)) {
                    $details['Priority'] = $pri[1];
                }
            } elseif ($kind === 'IP') {
                foreach (['Gateway', 'Primary DNS', 'Secondary DNS'] as $field) {
                    if (preg_match('/^\h*'.$field.'\h*:\h*([0-9.]+)/im', $fields, $m) && filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                        $details[$field] = $m[1];
                    }
                }
            } elseif ($kind === 'ONU' && preg_match('/^\h*PON type\h*:\h*([\w.-]+)/im', $fields, $m)) {
                $details = ['PON' => $m[1]];
            }
            if ($kind === 'Traffic' && preg_match('/^\h*(\d+)\h+(\d+)\b(?:\h+(\d+|default)\h+(\d+|default))?/mi', $fields, $m)) {
                $details = ['SIR' => $m[1], 'PIR' => $m[2]];
                if (isset($m[4])) {
                    $details += ['CBS' => $m[3], 'PBS' => $m[4]];
                }
            }
            if (! $details) {
                return [];
            }
            $rows[] = compact('kind', 'name', 'details');
        }

        return $rows;
    }
}
