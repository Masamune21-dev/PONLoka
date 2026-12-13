<?php

namespace App\Infrastructure\Agent;

class ZteLoginCheck
{
    protected static function cliFailure(string $command, string $body): ?string
    {
        if ($command === 'conf t') {
            // A Telnet read may end mid-banner. The caller separately requires the exact config prompt.
            $body = substr($body, 0, max((int) strrpos($body, "\r"), (int) strrpos($body, "\n")));
            $body = preg_replace('~(?:^|[\r\n])\h*%Info\h+20272\h*:\h*Enter configuration commands, one per line\.\h*End with CTRL/Z\.?\h*(?=[\r\n]|$)~iD', '', $body);
            if (preg_match('/(?:^|[\r\n])\h*%Warning\b/i', $body)) {
                return 'cli_config_warning';
            }
        }

        return preg_match('/(?:^|[\r\n])\h*(?:%|error\b|failure\b|failed\b|invalid\b|denied\b|unknown command|incomplete command|ambiguous command)/i', $body)
            ? 'cli_rejected' : null;
    }

    // One login using the saved account. No commands, enable mode, prompt responses or retries after authentication.
    public function check(string $ip, int $port, #[\SensitiveParameter] array $account): string
    {
        return $this->session($ip, $port, $account, false);
    }

    public function catalog(string $ip, int $port, #[\SensitiveParameter] array $account): array|string
    {
        return $this->session($ip, $port, $account, true);
    }

    private function session(string $ip, int $port, #[\SensitiveParameter] array $account, bool $catalog): array|string
    {
        if (empty($account['username']) || ! isset($account['password']) || $account['password'] === '' ||
           preg_match('/[[:cntrl:]]/', $account['username'].$account['password'])) {
            return 'invalid_profile';
        }
        $socket = @stream_socket_client("tcp://$ip:$port", $errno, $error, 3);
        if (! $socket) {
            return 'unreachable';
        }
        try {
            $filter = new TelnetIacFilter;
            $prompt = '';
            $status = $this->authenticate($socket, $account, $filter, $prompt);
            if (! $catalog || $status !== 'authenticated') {
                return $status;
            }
            if (str_contains($prompt, '(')) {
                return 'unconfirmed';
            }

            return (new ZteCatalog)->read($socket, $filter, $prompt);
        } finally {
            fclose($socket);
        }
    }

    protected function authenticate($socket, #[\SensitiveParameter] array $account, TelnetIacFilter $filter, string &$prompt): string
    {
        $deadline = hrtime(true) + 6000000000;
        $stage = 0;
        $buffer = '';
        stream_set_timeout($socket, 1);
        while (hrtime(true) < $deadline && ! feof($socket)) {
            $chunk = @fread($socket, 2048);
            if ($chunk === false) {
                break;
            }
            if ($chunk === '') {
                continue;
            }
            [$text,$response] = $filter->feed($chunk);
            if ($response !== '' && @fwrite($socket, $response) !== strlen($response)) {
                break;
            }
            $buffer = substr($buffer.$text, -4096);
            $screen = rtrim(preg_replace('/\x1b\[[0-9;?]*[a-zA-Z]/', '', $buffer));
            $login = preg_match('/(?:^|[\r\n])\s*(?:login|user\s*name)\s*:\s*$/i', $screen);
            $password = preg_match('/(?:^|[\r\n])\s*password\s*:\s*$/i', $screen);
            if ($stage > 0 && ($login || ($stage === 2 && $password) || preg_match('/(?:authentication failed|login incorrect|access denied|invalid password|login failed)/i', $screen))) {
                return 'rejected';
            }
            if ($stage === 2 && preg_match('~(?:^|[\r\n])\s*[A-Za-z0-9_.()/-]{1,128}[>#]$~', $screen, $matched)) {
                $prompt = trim($matched[0]);

                return 'authenticated';
            }
            if (($stage === 0 && $login) || ($stage === 1 && $password)) {
                $line = $account[$stage === 0 ? 'username' : 'password']."\r\n";
                if (@fwrite($socket, $line) !== strlen($line)) {
                    break;
                }
                $stage++;
                $buffer = '';
            }
        }

        return 'unconfirmed';
    }
}
