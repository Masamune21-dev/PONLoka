<?php

namespace App\Application\Commands;

use App\Infrastructure\Agent\TelnetIacFilter;
use App\Infrastructure\Agent\ZteLoginCheck;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class OltTerminal extends ZteLoginCheck
{
    public static function permitted(int $actor, string $site): bool
    {
        return DB::table('site_grants')->where(['user_id' => $actor, 'site_id' => $site])
            ->whereIn('ability', ['users.manage', 'olt.terminal'])->exists();
    }

    private function device(array $grant): object
    {
        $actor = $grant['actor'];
        $device = app(ProvisionOlt::class)->device($grant['tenant'], $grant['olt'], $actor);
        abort_unless(self::permitted($actor, $device->site_id) && User::whereKey($actor)->exists()
            && ! DB::table('nms_members')->where(['user_id' => $actor, 'enabled' => false])->exists(), 403);

        return $device;
    }

    public function __invoke(Request $request, string $tenant, string $olt)
    {
        $request->validate(['confirm' => 'accepted']);
        $grant = ['tenant' => $tenant, 'olt' => $olt, 'actor' => $request->user()->id,
            'origin' => $request->getSchemeAndHttpHost(), 'session' => $request->session()->getId()];
        $grant['revision'] = $this->device($grant)->inventory_revision;
        $ticket = bin2hex(random_bytes(32));
        Cache::put('terminal:'.hash('sha256', $ticket), $grant, 20);

        return response()->json([
            'ticket' => $ticket,
            'same_origin' => $request->header('X-PONLoka-WebSocket') === '1',
        ])->header('Cache-Control', 'no-store');
    }

    public function redeem(string $ticket, string $origin): array
    {
        $key = 'terminal:'.hash('sha256', $ticket);
        $grant = Cache::lock($key.':lock', 5)->get(fn () => Cache::pull($key));
        abort_unless($grant && $grant['origin'] === $origin, 403);

        return $grant;
    }

    private function verify(array $grant): object
    {
        $device = $this->device($grant);
        abort_unless($device->inventory_revision === $grant['revision'], 403);
        if (config('session.driver') === 'database') {
            abort_unless(DB::connection(config('session.connection'))->table(config('session.table'))
                ->where(['id' => $grant['session'], 'user_id' => $grant['actor']])
                ->where('last_activity', '>', time() - config('session.lifetime') * 60)->exists(), 403);
        }

        return $device;
    }

    public function bridge(array $grant): void
    {
        $d = $this->verify($grant);
        $audit = ['tenant_id' => $grant['tenant'], 'actor' => User::findOrFail($grant['actor'])->email,
            'target' => $grant['olt'], 'status' => 200];
        $lock = Cache::lock('provision:'.$grant['olt'], 940);
        abort_unless($lock->get(), 409);
        $stream = null;
        $opened = false;
        try {
            $account = json_decode(OltConnection::cipher()->decryptString($d->cli_secret), true, 4, JSON_THROW_ON_ERROR);
            $stream = @stream_socket_client("tcp://$d->ip:$d->cli_port", $errno, $error, 3);
            $filter = new TelnetIacFilter;
            $prompt = '';
            if (! $stream || $this->authenticate($stream, $account, $filter, $prompt) !== 'authenticated') {
                throw new \DomainException('login');
            }
            unset($account);
            $this->verify($grant);
            DB::table('nms_audit')->insert($audit + ['action' => 'terminal.open', 'created_at' => now()]);
            $opened = true;
            fwrite(STDOUT, "READY\n".$prompt);
            $start = $active = $check = time();
            while (time() - $start < 900 && time() - $active < 180 && ! feof($stream) && ! feof(STDIN)) {
                $read = [STDIN, $stream];
                $write = $except = null;
                if (stream_select($read, $write, $except, 1) === false) {
                    break;
                }
                if (time() - $check >= 5) {
                    if ($this->verify($grant)->cli_secret !== $d->cli_secret) {
                        break;
                    }
                    $check = time();
                }
                foreach ($read as $source) {
                    $bytes = fread($source, 8192);
                    if ($bytes === false || $bytes === '') {
                        break 2;
                    }
                    if ($source === STDIN) {
                        $active = time();
                        $reply = str_replace("\xff", "\xff\xff", $bytes);
                    } else {
                        [$text, $reply] = $filter->feed($bytes);
                        if ($text !== '' && fwrite(STDOUT, $text) !== strlen($text)) {
                            break 2;
                        }
                    }
                    if ($reply !== '' && fwrite($stream, $reply) !== strlen($reply)) {
                        break 2;
                    }
                }
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $lock->release();
            DB::table('nms_audit')->insert(['action' => $opened ? 'terminal.close' : 'terminal.failed',
                'status' => $opened ? 200 : 502, 'created_at' => now()] + $audit);
        }
    }
}
