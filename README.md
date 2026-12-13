# PONLoka

**Sistem manajemen jaringan optik untuk ZTE C300 dan C320.** Pantau port PON, cari ONU berdasarkan nomor seri, dan telusuri gangguan dari riwayat sinyal hingga alarm LOS.

[Instalasi](docs/instalasi.md) · [Hubungkan OLT pertama](docs/instalasi.md#olt-pertama) · [Panduan operator](docs/operasional.md) · [Lisensi MIT](LICENSE)

![Halaman awal PONLoka dengan ilustrasi OLT dan jalur serat optik](docs/landing.png)

## Apa yang bisa dilakukan?

| Menu | Fungsi |
| --- | --- |
| **OLT** | Inventaris perangkat, identitas SNMP, kartu fisik, port PON dan uplink |
| **ONU** | Status, jarak, daya optik, riwayat RX, pendaftaran dan penyalinan konfigurasi |
| **Profil layanan** | Kelola profil ZTE dan periksa VLAN pada uplink |
| **Alarm** | Tinjau LOS, tetapkan penanggung jawab dan kirim notifikasi Telegram |
| **Laporan** | Filter data per perangkat atau port, lalu unduh PDF, XLSX atau CSV |
| **Pengaturan** | Atur batas RX, interval polling, Telegram, status layanan dan backup harian OLT |
| **Administrasi** | Atur pengguna, peran, akses lokasi dan log audit |

## Mulai cepat

Siapkan Linux dengan Git, PHP 8.3, Composer 2, Node.js 22.12+ beserta npm, dan Go 1.18+. Lihat [daftar ekstensi PHP dan langkah instalasi](docs/instalasi.md) sebelum menjalankan perintah berikut.

Untuk instalasi baru dengan SQLite, jalankan sebagai pengguna aplikasi. Ganti `admin@example.org` dengan email Anda.

```bash
git clone https://github.com/Masamune21-dev/PONLoka.git
cd PONLoka
sh scripts/build-olt-reader.sh
cd apps/control-plane
cp .env.example .env
composer install --prefer-dist
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan nms:init admin@example.org --create-admin
npm ci
npm run build
php artisan serve --host=127.0.0.1 --port=8181
```

Buka [PONLoka di komputer lokal](http://127.0.0.1:8181/login). Gunakan email dan kata sandi yang Anda buat saat inisialisasi. Ringkasan awal akan menampilkan nol perangkat.

Di terminal kedua, masuk ke `PONLoka/apps/control-plane` dan jalankan penjadwal untuk polling, Telegram dan backup terjadwal.

```bash
php artisan schedule:work
```

**Berikutnya** — [Izinkan alamat manajemen dan tambahkan OLT](docs/instalasi.md#olt-pertama). Pemantauan dasar cukup dengan SNMP v2c baca saja. Aksi yang mengubah layanan memerlukan akses tambahan.

## Struktur proyek

| Direktori | Isi |
| --- | --- |
| [apps/control-plane](apps/control-plane) | Aplikasi Laravel 12, Inertia, Vue 3 dan TypeScript |
| [scripts](scripts) | Pembaca SNMP dalam Go beserta pengujian |
| [engine](engine) | Mesin simulasi dan agen lab dalam Rust, opsional untuk pengembangan |
| [docs](docs) | Instalasi, pemeliharaan dan panduan operator |

## Pengujian

Dari direktori utama, gunakan lingkungan pengembangan dengan dependensi Composer dan npm terpasang.

```bash
(cd scripts && go test ./...)
cd apps/control-plane
php artisan test
npm run typecheck
npm run build
```

## Lisensi

PONLoka dirilis dengan [lisensi MIT](LICENSE). Saat melaporkan masalah, samarkan alamat manajemen, kredensial, nomor seri dan data pelanggan.
