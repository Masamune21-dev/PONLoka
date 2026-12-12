<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class OnuLabelSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \LogicException('Local simulation only');
        }
        $labels = [
            ['Klinik Melati', 'Meja pendaftaran'],
            ['Toko Sinar', 'Kasir lantai dasar'],
            ['Wisma Kenanga', 'Lobi utama'],
            ['Bengkel Roda', 'Ruang administrasi'],
            ['Kedai Pagi', 'Area pelanggan'],
            ['Studio Langit', 'Ruang produksi'],
            ['Griya Asri', 'Blok A nomor 7'],
            ['Apotek Sehat', 'Ruang farmasi'],
            ['Taman Ilmu', 'Perpustakaan'],
            ['Toko Mentari', 'Gudang belakang'],
            ['Koperasi Maju', 'Loket pelayanan'],
            ['Rumah Anggrek', 'Blok B nomor 12'],
            ['Kafe Senja', 'Meja bar'],
            ['Percetakan Warna', 'Ruang desain'],
            ['Pondok Cemara', 'Resepsionis'],
            ['Galeri Kayu', 'Ruang pamer'],
        ];
        $sites = DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->join('site_grants as g', 'g.site_id', '=', 's.id')->join('users as u', 'g.user_id', '=', 'u.id')
            ->where('t.simulation', true)->where('t.name', 'PONLoka Lab')->where('u.email', 'noc@example.test')
            ->where('g.ability', 'inventory.read')->get(['g.site_id', 'g.user_id']);
        foreach ($sites as $site) {
            DB::table('site_grants')->insertOrIgnore(['site_id' => $site->site_id, 'user_id' => $site->user_id, 'ability' => 'onu.label']);
        }
        $ids = DB::table('bindings as b')->join('olts as o', 'b.olt_id', '=', 'o.id')
            ->whereIn('o.site_id', $sites->pluck('site_id'))->whereNull('b.ended_at')->select('b.onu_id');
        foreach ($labels as $i => [$name,$description]) {
            DB::table('onus')->whereIn('id', $ids)->where('serial', sprintf('ZTEG%08d', $i + 1))
                ->where('label_revision', 0)->whereNull('name')->whereNull('description')->update(compact('name', 'description'));
        }
    }
}
