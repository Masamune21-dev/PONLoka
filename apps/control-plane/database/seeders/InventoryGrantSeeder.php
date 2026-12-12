<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class InventoryGrantSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \LogicException('Local simulation only');
        }
        $sites = DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->join('site_grants as g', 'g.site_id', '=', 's.id')->join('users as u', 'g.user_id', '=', 'u.id')
            ->where('t.simulation', true)->where('t.name', 'PONLoka Lab')->where('u.email', 'noc@example.test')
            ->where('g.ability', 'inventory.read')->get(['g.site_id', 'g.user_id']);
        foreach ($sites as $site) {
            DB::table('site_grants')->insertOrIgnore((array) $site + ['ability' => 'inventory.manage']);
        }
    }
}
