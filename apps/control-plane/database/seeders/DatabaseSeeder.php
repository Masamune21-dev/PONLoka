<?php

namespace Database\Seeders;

use App\Application\Queries\Inventory;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \LogicException('Local simulation only');
        }
        $rows = json_decode(file_get_contents(base_path('../../engine/fixtures/normalized.json')), true, flags: JSON_THROW_ON_ERROR);
        $password = Str::random(24);
        DB::transaction(function () use ($password, $rows) {
            $user = User::create(['name' => 'NOC Lab', 'email' => 'noc@example.test', 'password' => $password]);
            $tenant = (string) Str::uuid();
            DB::table('tenants')->insert(['id' => $tenant, 'name' => 'PONLoka Lab', 'simulation' => true]);
            foreach (['C300' => 'Sleman', 'C320' => 'Bantul'] as $model => $name) {
                $site = (string) Str::uuid();
                $olt = (string) Str::uuid();
                DB::table('sites')->insert(['id' => $site, 'tenant_id' => $tenant, 'name' => $name]);
                DB::table('site_grants')->insert(['user_id' => $user->id, 'site_id' => $site, 'ability' => 'inventory.read']);
                DB::table('site_grants')->insert(['user_id' => $user->id, 'site_id' => $site, 'ability' => 'lab.poll']);
                foreach (['settings.manage', 'users.manage', 'audit.read', 'reports.read', 'alarm.ack', 'alarm.assign', 'alarm.silence'] as $ability) {
                    DB::table('site_grants')->insert(['user_id' => $user->id, 'site_id' => $site, 'ability' => $ability]);
                }
                $time = now()->subSeconds($model === 'C300' ? 20 : 670);
                DB::table('olts')->insert(['id' => $olt, 'tenant_id' => $tenant, 'site_id' => $site, 'name' => 'OLT-'.strtoupper($name).'-01', 'model' => $model, 'vendor' => 'ZTE', 'last_success_at' => $time]);
                foreach ($rows as $row) {
                    if ($row['model'] !== $model) {
                        continue;
                    }
                    DB::table('pon_ports')->insertOrIgnore(['id' => Str::uuid(), 'olt_id' => $olt, 'slot' => $row['slot'], 'port' => $row['port']]);
                    $onu = (string) Str::uuid();
                    DB::table('onus')->insert(['id' => $onu, 'tenant_id' => $tenant, 'serial' => $row['serial']]);
                    $binding = (string) Str::uuid();
                    DB::table('bindings')->insert(['id' => $binding, 'tenant_id' => $tenant, 'onu_id' => $onu, 'olt_id' => $olt, 'revision' => 1, 'slot' => $row['slot'], 'port' => $row['port'], 'onu_index' => $row['index'], 'oper' => $row['oper'], 'rx_dbm' => $row['rx'], 'started_at' => $time, 'observed_at' => $time]);
                    if (in_array($row['oper'], Inventory::DOWN_STATES, true)) {
                        DB::table('onu_last_down')->insert(['binding_id' => $binding, 'oper' => $row['oper'], 'seen_at' => $time->timestamp]);
                    }
                }
            }
        });
        $this->call(OnuLabelSeeder::class);
        $this->call(InventoryGrantSeeder::class);
        if (app()->environment('local')) {
            $this->command->info("noc@example.test / $password");
        }
    }
}
