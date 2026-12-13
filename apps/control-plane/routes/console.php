<?php

use App\Application\Commands\OltConnection;
use App\Application\Commands\PollLedger;
use App\Application\Commands\PollOlt;
use App\Application\Commands\RecordObservations;
use App\Application\Commands\ReplayLab;
use App\Infrastructure\Agent\LabExchange;
use App\Infrastructure\Agent\LabWorker;
use App\Models\User;
use App\TelegramAlerts;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

Artisan::command('lab:password', function () {
    if (! app()->environment('local')) {
        $this->error('Local only');

        return 1;
    }
    $user = User::where('email', 'noc@example.test')->firstOrFail();
    $password = Str::random(24);
    $user->update(['password' => $password]);
    $this->info($user->email.' / '.$password);
})->purpose('Rotate the local simulation password');

Artisan::command('lab:replay', function () {
    $data = stream_get_contents(STDIN, 65537);
    if (strlen($data) > 65536) {
        throw new LogicException('Snapshot exceeds 64 KiB');
    }
    $rows = json_decode($data, true, 16, JSON_THROW_ON_ERROR);
    app(ReplayLab::class)->apply($rows);
    $this->info('Simulated observations updated: '.count($rows));
})->purpose('Read the complete normalized simulation from stdin');

Artisan::command('lab:poll {--watch : Schedule every 60 seconds} {--force : Poll immediately on first pass}', function () {
    $ledger = app(PollLedger::class);
    $worker = new LabWorker;
    $force = $this->option('force');
    do {
        $targets = $ledger->targets()->whereNotIn('o.id', DB::table('lab_agents')->select('olt_id'))->get();
        if ($targets->isEmpty()) {
            $this->error('No simulated OLTs. Seed a local lab first.');

            return 1;
        }
        foreach ($targets as $target) {
            $ledger->schedule($target->id, $force);
        }
        $force = false;
        $failed = false;
        foreach ($targets->pluck('site_id')->unique() as $site) {
            while ($lease = $ledger->claim($site)) {
                try {
                    $ack = $ledger->complete($site, $worker->poll($lease));
                    $this->info(now()->toIso8601String().' '.$ack['job_id'].' succeeded ('.$ack['observations'].' ONU)');
                } catch (Throwable $e) {
                    $this->error('Poll failed for '.$lease['job']['id'].'. Lease will expire. '.get_class($e));
                    $failed = true;
                }
            }
        }
        if (! $this->option('watch')) {
            return $failed ? 1 : 0;
        }
        sleep(5);
    } while (true);
})->purpose('Run the local ZTE simulator through the read-only job ledger');

Artisan::command('lab:exchange', function () {
    if (! app()->environment('local', 'testing')) {
        return 1;
    }
    try {
        $request = json_decode(stream_get_contents(STDIN, 70000), true, 16, JSON_THROW_ON_ERROR);
        $data = app(LabExchange::class)->handle($request);
        $reply = ['status' => 200, 'data' => ['data' => $data]];
    } catch (DomainException $e) {
        $reply = ['status' => $e->getMessage() === 'AGENT_UNKNOWN' ? 403 : 409, 'data' => ['code' => $e->getMessage()]];
    }
    $this->line(json_encode($reply, JSON_THROW_ON_ERROR));
})->purpose('Local mTLS test adapter, accepts one verified envelope on stdin');

Artisan::command('metrics:prune', function () {
    $count = app(RecordObservations::class)->prune();
    $count += DB::table('port_traffic')->where('sampled_at', '<', now()->subDay()->timestamp)->delete();
    $this->info("Expired metric rows removed: $count");
})->purpose('Expire ONU metrics and port traffic')->hourly();

Artisan::command('lab:alarm-grants', function () {
    if (! app()->environment('local')) {
        return 1;
    }
    $user = User::where('email', 'noc@example.test')->firstOrFail();
    $sites = DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
        ->join('site_grants as g', 'g.site_id', '=', 's.id')->where('t.simulation', true)->where('g.user_id', $user->id)->where('g.ability', 'inventory.read')->pluck('s.id');
    foreach ($sites as $site) {
        foreach (['alarm.ack', 'alarm.assign', 'alarm.silence'] as $ability) {
            DB::table('site_grants')->insertOrIgnore(['user_id' => $user->id, 'site_id' => $site, 'ability' => $ability]);
        }
    }
    $this->info('Simulation sites: '.$sites->count());
})->purpose('Enable alarm handling on the existing local simulation account');

Artisan::command('nms:poll', function () {
    app(PollOlt::class)->run();
})->purpose('Read approved SNMP devices')->everyMinute()->withoutOverlapping(10)->runInBackground();

Artisan::command('nms:init {email} {--create-admin : Create the first administrator interactively}', function () {
    $email = $this->argument('email');
    if ($this->option('create-admin')) {
        if (DB::table('tenants')->where('simulation', false)->exists() || DB::table('users')->where('email', $email)->exists()) {
            $this->error('Jaringan utama atau email sudah terdaftar.');

            return 1;
        }
        $password = $this->secret('Kata sandi administrator (minimal 12 karakter)');
        if (! is_string($password) || strlen($password) > 72 || mb_strlen($password) < 12
            || ! filter_var($email, FILTER_VALIDATE_EMAIL) || $password !== $this->secret('Ulangi kata sandi')) {
            $this->error('Periksa email dan kata sandi (minimal 12 karakter, maksimal 72 byte).');

            return 1;
        }

        return DB::transaction(function () use ($email, $password) {
            User::create(['email' => $email, 'name' => 'Administrator', 'password' => $password]);

            return $this->call('nms:init', ['email' => $email]);
        });
    }
    $owner = User::where('email', $email)->firstOrFail();
    $key = config('monitoring.olt_key');
    if (! file_exists($key)) {
        if (DB::table('olt_connections')->exists()) {
            throw new RuntimeException('Restore the OLT key before continuing');
        }
        $mask = umask(0077);
        try {
            $file = fopen($key, 'xb');
            if (! $file || fwrite($file, random_bytes(32)) !== 32) {
                throw new RuntimeException('Cannot create OLT key');
            }
            fclose($file);
        } finally {
            umask($mask);
        }
    }
    OltConnection::cipher();
    DB::transaction(function () use ($owner) {
        if (DB::table('tenants')->where('simulation', false)->exists()) {
            return;
        }
        $tenant = (string) Str::uuid();
        $site = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $tenant, 'name' => 'PONLoka', 'simulation' => false]);
        DB::table('sites')->insert(['id' => $site, 'tenant_id' => $tenant, 'name' => 'Utama']);
        foreach (['settings.manage', 'users.manage', 'audit.read', 'reports.read', 'inventory.read', 'inventory.manage', 'olt.connection.manage', 'onu.label', 'alarm.ack', 'alarm.assign', 'alarm.silence'] as $ability) {
            DB::table('site_grants')->insert(['site_id' => $site, 'user_id' => $owner->id, 'ability' => $ability]);
        }
    });
})->purpose('Initialize an empty network for an existing user or a new administrator');

Artisan::command('nms:allow {site} {ip} {--port=} {--protocol=snmp} {--remove}', function () {
    $name = $this->argument('site');
    $site = DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->where('t.simulation', false)->where(Str::isUuid($name) ? 's.id' : 's.name', $name)->sole(['s.id']);
    $ip = $this->argument('ip');
    $protocol = $this->option('protocol');
    $ports = ['snmp' => 161, 'ssh' => 22, 'telnet' => 23];
    if (! isset($ports[$protocol])) {
        return 1;
    }
    $port = filter_var($this->option('port') ?? $ports[$protocol], FILTER_VALIDATE_INT);
    if (! $port || ! OltConnection::valid($ip, $port)) {
        $this->error('Invalid management endpoint');

        return 1;
    }
    $target = ['site_id' => $site->id, 'ip' => $ip, 'port' => $port];
    $table = 'olt_endpoints';
    if ($protocol !== 'snmp') {
        $table = 'olt_cli_endpoints';
        $target['transport'] = $protocol;
    }
    if ($this->option('remove')) {
        DB::table($table)->where($target)->delete();
    } else {
        DB::table($table)->insertOrIgnore($target);
    }
})->purpose('Authorize or revoke one SNMP, SSH or Telnet endpoint for one site');

Artisan::command('nms:telegram', function () {
    app(TelegramAlerts::class)->dispatch();
})->everyMinute()->withoutOverlapping(5);

Artisan::command('nms:terminal-bridge', function () {
    try {
        $input = json_decode(fgets(STDIN, 1024), true, 3, JSON_THROW_ON_ERROR);
        $terminal = app(\App\Application\Commands\OltTerminal::class);
        $terminal->bridge($terminal->redeem($input['ticket'], $input['origin']));

        return 0;
    } catch (Throwable $e) {
        return $e instanceof \DomainException ? 2 : 1;
    }
})->purpose('Serve one authorized terminal stream for the local WebSocket gateway');

\Illuminate\Support\Facades\Schedule::call(fn () => \Illuminate\Support\Facades\Cache::forever('nms:heartbeat', time()))->everyMinute();

Artisan::command('nms:backups', function () {
    app(\App\Application\Commands\BackupOlts::class)->run();
})->purpose('Back up scheduled OLT configurations')->everyMinute()->withoutOverlapping(60)->runInBackground();
