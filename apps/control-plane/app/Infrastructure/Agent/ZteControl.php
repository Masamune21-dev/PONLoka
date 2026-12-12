<?php

namespace App\Infrastructure\Agent;

use App\Application\Commands\OltConnection;
use Closure;

class ZteControl extends ZteLoginCheck
{
    public function send(object $row, object $profile, string $action, Closure $verify): string
    {
        if (in_array($action, ['enable', 'disable'], true)) {
            if (! $profile->write_secret || ! function_exists('snmp2_set')) {
                return 'unavailable';
            }
            $secret = OltConnection::cipher()->decryptString($profile->write_secret);
            $index = 0x10000000 | ($row->slot << 16) | ($row->port << 8);
            $oid = ".1.3.6.1.4.1.3902.1012.3.28.1.1.17.$index.$row->onu_index";
            if (! $verify()) {
                return 'mismatch';
            }
            $value = $action === 'enable' ? '1' : '2';

            // Never retry a write. A timeout cannot establish whether the OLT applied it.
            return @snmp2_set("$row->ip:$row->udp", $secret, $oid, 'i', $value, 2000000, 0) ? 'sent' : 'unknown';
        }
        if (! in_array($action, ['delete', 'reboot'], true) || $profile->cli_transport !== 'telnet' || ! $profile->cli_secret) {
            return 'unavailable';
        }
        $account = json_decode(OltConnection::cipher()->decryptString($profile->cli_secret), true, 4, JSON_THROW_ON_ERROR);
        if (empty($account['username']) || empty($account['password']) || preg_match('/[[:cntrl:]]/', $account['username'].$account['password'])) {
            return 'unavailable';
        }
        $socket = @stream_socket_client("tcp://$row->ip:$profile->cli_port", $errno, $error, 3);
        if (! $socket) {
            return 'unavailable';
        }
        try {
            $filter = new TelnetIacFilter;
            $prompt = '';
            if ($this->authenticate($socket, $account, $filter, $prompt) !== 'authenticated' || ! preg_match('/^[\w.-]+#$/D', $prompt)) {
                return 'login_failed';
            }

            return $this->execute($socket, $filter, $prompt, $row, $action, $verify);
        } finally {
            fclose($socket);
        }
    }

    // Accept only the expected prompt on the same chassis. No user-supplied CLI text.
    protected function execute($socket, TelnetIacFilter $filter, string $prompt, object $row, string $action, Closure $verify): string
    {
        $port = "1/$row->slot/$row->port";
        $onu = 'gpon-onu_'.$port.":$row->onu_index";
        $host = preg_quote(substr($prompt, 0, -1), '~');
        $config = $host.'\(config\)#';
        $mng = $host.'\(gpon-onu-mng\)#';
        $iface = $host.'\(config-if\)#';
        $exec = preg_quote($prompt, '~');
        $deadline = microtime(true) + 13;
        $exchange = function (string $command, string $expected, bool $reboot = false) use ($socket, $filter, $deadline): ?string {
            $line = $command."\r\n";
            if (microtime(true) >= $deadline || @fwrite($socket, $line) !== strlen($line)) {
                return null;
            }
            $body = '';
            while (! feof($socket) && microtime(true) < $deadline && strlen($body) < 65536) {
                $chunk = @fread($socket, 4096);
                if ($chunk === false) {
                    return null;
                }
                if ($chunk === '') {
                    continue;
                }
                [$text,$reply] = $filter->feed($chunk);
                if ($reply !== '' && @fwrite($socket, $reply) !== strlen($reply)) {
                    return null;
                }
                $body .= preg_replace('/\x1b\[[0-9;?]*[a-zA-Z]/', '', $text);
                if (preg_match('/(?:^|[\r\n])\s*(?:%|error\b|failure\b|failed\b|invalid\b|denied\b|unknown command)/i', $body)) {
                    return null;
                }
                if ($reboot && preg_match('~(?:^|[\r\n])[^\r\n]*\breboot\b[^\r\n]*(?:\[y/n\]|\(y/n\)|yes/no)[ ?:]*$~iD', rtrim($body))) {
                    if (@fwrite($socket, "y\r\n") !== 3) {
                        return null;
                    }
                    $body = '';
                    $reboot = false;

                    continue;
                }
                if (preg_match('~(?:^|[\r\n])'.$expected.'\s*$~D', $body)) {
                    return $body;
                }
            }

            return null;
        };
        if ($exchange('terminal length 0', $exec) === null) {
            return 'unavailable';
        }
        $detail = $exchange("show gpon onu detail-info $onu", $exec);
        if (! $detail || ! preg_match('~^\h*ONU interface\h*:\h*'.preg_quote($onu, '~').'\h*\r?$~mi', $detail)
            || ! preg_match('/^\h*(?:Serial number|SN)\h*:\h*([A-Z0-9]{12,16})\h*\r?$/mi', $detail, $sn)
            || strtoupper($sn[1]) !== $row->serial) {
            return 'mismatch';
        }
        if ($exchange('conf t', $config) === null) {
            return 'unavailable';
        }
        if ($action === 'reboot') {
            if ($exchange("pon-onu-mng $onu", $mng) === null) {
                return 'unavailable';
            }
            if (! $verify()) {
                return 'mismatch';
            }

            return $exchange('reboot', $mng, true) !== null ? 'sent' : 'unknown';
        }
        if ($action !== 'delete' || $exchange("interface gpon-olt_$port",$iface) === null) {
            return 'unavailable';
        }
        if (! $verify()) {
            return 'mismatch';
        }

        return $exchange("no onu $row->onu_index",$iface) !== null ? 'sent' : 'unknown';
    }
}
