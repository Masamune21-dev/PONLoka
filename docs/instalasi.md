# Instalasi PONLoka

[README](../README.md) · [OLT pertama](#olt-pertama) · [Produksi](#produksi) · [Pemecahan masalah](#pemecahan-masalah)

Panduan ini menggunakan Linux dan SQLite untuk satu server. Anda dapat masuk ke dasbor sebelum menghubungkan perangkat. Kode pembaca SNMP sudah termasuk dalam repositori ini.

## 1. Siapkan lingkungan

| Komponen | Kebutuhan |
| --- | --- |
| PHP | 8.3 CLI dengan SQLite/PDO, XML, mbstring, cURL, ZIP, OpenSSL dan fileinfo |
| Composer | Versi 2 untuk memasang dependensi Laravel |
| Node.js | 22.12 atau lebih baru dalam seri 22, beserta npm |
| Go | 1.18 atau lebih baru untuk membangun pembaca SNMP |
| Utilitas | Git, unzip, akses unduh dependensi dan izin menulis direktori aplikasi |

Contoh paket sistem di Ubuntu 24.04, bila PHP belum terpasang.

```bash
sudo apt update
sudo apt install -y git unzip ca-certificates composer golang-go php8.3-cli \
  php8.3-sqlite3 php8.3-xml php8.3-mbstring php8.3-curl php8.3-zip
```

Pasang [Node.js](https://nodejs.org/en/download) beserta npm jika diperlukan. Periksa versi sebelum melanjutkan.

```bash
php -v
composer --version
node -v
npm -v
go version
```

Gunakan akun Linux yang sama untuk instalasi, server lokal, dan penjadwal. Jalankan perintah berikut tanpa sudo.

## 2. Ambil kode dan bangun pembaca OLT

```bash
git clone https://github.com/Masamune21-dev/PONLoka.git
cd PONLoka
sh scripts/build-olt-reader.sh
cd apps/control-plane
ls -l storage/app/private/olt-reader storage/app/private/olt-entity
```

Skrip menjalankan tes Go dan menghasilkan dua berkas yang bisa dieksekusi. Semua perintah selanjutnya dijalankan dari **apps/control-plane**, kecuali jika disebutkan lain.

## 3. Siapkan aplikasi dan database

Untuk instalasi baru saja, jalankan langkah berikut.

```bash
cp .env.example .env
composer install --prefer-dist
composer check-platform-reqs
php artisan key:generate
touch database/database.sqlite
php artisan migrate
```

Konfigurasi bawaan memakai SQLite dan alamat lokal `http://127.0.0.1:8181`. Untuk menggunakan port lain, sesuaikan `APP_URL`, `SANCTUM_STATEFUL_DOMAINS` dan perintah server pada langkah 5.

## 4. Buat administrator pertama

Ganti email contoh dengan email Anda. Masukkan kata sandi dua kali saat diminta. Gunakan minimal 12 karakter dan maksimal 72 byte.

```bash
php artisan nms:init admin@example.org --create-admin
```

Perintah ini membuat akun, jaringan PONLoka, lokasi **Utama**, hak administrator dan kunci koneksi OLT. Jika sudah memiliki akun tetapi belum memiliki jaringan utama, jalankan perintah tanpa `--create-admin`. Gunakan menu **Pengguna** untuk akun berikutnya.

> Simpan salinan terenkripsi database, berkas `.env` yang memuat `APP_KEY`, dan `storage/app/private/olt.key`. Pisahkan akses ke kunci dari akses ke cadangan database. Jangan membuat ulang kunci pada instalasi yang sudah berisi data.

## 5. Buka dasbor

**Terminal pertama**

```bash
npm ci
npm run build
php artisan serve --host=127.0.0.1 --port=8181
```

Buka [halaman masuk](http://127.0.0.1:8181/login) dari komputer yang menjalankan aplikasi. Setelah masuk, pastikan menu **Pengguna** dan **Pengaturan** terlihat.

**Terminal kedua** — masuk ke direktori `PONLoka/apps/control-plane`.

```bash
php artisan schedule:list
php artisan schedule:work
```

Pastikan daftar memuat `nms:poll` dan `nms:telegram`. Biarkan kedua terminal berjalan selama pengujian lokal. Untuk server jarak jauh, gunakan terowongan SSH atau [konfigurasi produksi](#produksi).

<a id="olt-pertama"></a>
## 6. Hubungkan OLT pertama

Pastikan server dapat menjangkau IP manajemen OLT. Gunakan jaringan manajemen privat atau VPN. SNMP v2c dan Telnet mengirim kredensial tanpa enkripsi.

1. Di terminal lain, ganti IP contoh dengan IPv4 manajemen OLT. Izinkan hanya protokol dan port yang dibutuhkan oleh lokasi tersebut.

   ```bash
   php artisan nms:allow Utama 192.0.2.10 --protocol=snmp --port=161
   ```

2. Buka **OLT → Tambah OLT**. Pilih lokasi **Utama** dan model **C300** atau **C320**.
3. Pilih **SNMP v2c**, masukkan IP dan port UDP yang sama, lalu isi community baca saja.
4. Klik **Simpan & uji SNMP**. Tunggu siklus penjadwal berikutnya dan periksa menu **Polling**.
5. Buka **Detail OLT → Port PON**. Nilai trafik memerlukan dua sampel yang valid.

### Akses tambahan

Hanya jika diperlukan untuk operasi CLI, izinkan Telnet secara terpisah dan tambahkan profil di **Edit OLT**.

```bash
php artisan nms:allow Utama 192.0.2.10 --protocol=telnet --port=23
```

Untuk mencabut izin endpoint tersebut, ulangi perintah dengan `--remove`. Untuk aksi Enable dan Disable, pasang ekstensi PHP SNMP dan gunakan community tulis terpisah. Baca [panduan operator](operasional.md) sebelum mengubah layanan.

## Produksi

- Gunakan Nginx atau Apache dengan PHP-FPM dan HTTPS. Arahkan document root hanya ke `apps/control-plane/public`. Server `artisan serve` ditujukan untuk pengembangan lokal.
- Atur `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` sesuai URL HTTPS, `SESSION_SECURE_COOKIE=true` dan `SANCTUM_STATEFUL_DOMAINS` sesuai nama host. Jalankan `php artisan config:cache` setelah mengubah konfigurasi.
- Pastikan pengguna PHP-FPM dan penjadwal dapat menulis ke `storage`, `bootstrap/cache` dan direktori SQLite, membaca kunci OLT serta menjalankan kedua pembaca Go. Gunakan satu akun layanan dengan izin terbatas.
- Jalankan **satu penjadwal**. Hentikan `schedule:work` jika memakai cron. Contoh entri `crontab -e` untuk akun layanan, sesuaikan lokasi instalasi dan PHP.

```cron
* * * * * cd /opt/PONLoka/apps/control-plane && /usr/bin/php artisan schedule:run >> storage/logs/scheduler.log 2>&1
```

### Memperbarui aplikasi

Cadangkan database dan kunci terlebih dahulu. Dari direktori utama repositori, jalankan saat jendela pemeliharaan.

```bash
git pull --ff-only
sh scripts/build-olt-reader.sh
cd apps/control-plane
composer install --no-dev --prefer-dist --optimize-autoloader
php artisan migrate --force
npm ci
npm run build
php artisan config:cache
php artisan schedule:list
```

## Pemecahan masalah

| Gejala | Yang perlu diperiksa |
| --- | --- |
| Composer melaporkan ekstensi hilang | Jalankan `php --ini` dan `php -m`. Pastikan ekstensi tersedia untuk versi PHP CLI yang aktif. |
| Vite manifest tidak ditemukan | Jalankan `npm ci` dan `npm run build` dari `apps/control-plane`. |
| IP dan port belum diizinkan | Cocokkan lokasi, protokol, IP dan port dengan perintah `nms:allow`. Izin SNMP dan Telnet terpisah. |
| Polling tidak berjalan | Periksa penjadwal, izin eksekusi pembaca Go, konektivitas UDP, community dan `storage/logs/laravel.log`. |
| SQLite hanya bisa dibaca | Periksa izin berkas database dan direktori induknya untuk akun aplikasi. |
| Kunci OLT hilang | Pulihkan `olt.key` asli dari cadangan sebelum melanjutkan. |

## Terminal WebSocket opsional

Dari `apps/control-plane`, jalankan perintah berikut di terminal tambahan setelah `npm ci` dan `npm run build`. Gunakan pengguna Linux dan konfigurasi PHP yang sama dengan aplikasi.

```bash
npm run terminal
```

Layanan terminal mendengarkan di `127.0.0.1:8182`. Jika menjalankan Artisan langsung pada 8181 tanpa proksi, browser lokal juga perlu menjangkau 8182. Origin mengikuti `APP_URL`. Jika perlu, atur `OLT_WS_ORIGINS` dalam `.env` dengan daftar URL tepercaya yang dipisahkan koma. Mulai ulang layanan setelah mengubah pengaturan.

### Akses lokal melalui satu port

Jika memakai SSH atau VS Code, cukup teruskan **8181** saat menggunakan [konfigurasi proksi lokal](../scripts/preview-nginx.conf). Proksi meneruskan halaman web ke 8183 dan WebSocket ke 8182. Pertahankan `APP_URL=http://127.0.0.1:8181` dan biarkan layanan terminal berjalan.

1. Hentikan server Artisan yang memakai 8181. Dari `apps/control-plane`, jalankan `php artisan serve --host=127.0.0.1 --port=8183`.
2. Di terminal lain, dari direktori utama repositori dengan Nginx terpasang, jalankan instans lokal terpisah.

   ```bash
   preview_dir=$(mktemp -d)
   nginx -p "$preview_dir/" -c "$PWD/scripts/preview-nginx.conf"
   ```

3. Buka kembali `http://127.0.0.1:8181`. Pilih **OLT → Detail OLT → CLI**. Pada mode ini browser menghubungi `/ws/olt` pada alamat yang sama.

### HTTPS

Untuk produksi, jalankan `node terminal.mjs` melalui pengelola proses dengan direktori kerja `apps/control-plane` dan aktifkan restart otomatis. Gunakan sesi dan cache database bawaan agar proses web dan terminal berbagi data. Atur `APP_URL` sesuai origin HTTPS dan pastikan Laravel mengenali host serta skema HTTPS yang sama. Tambahkan blok berikut pada server HTTPS Nginx yang melayani aplikasi.

```nginx
location = /ws/olt {
    proxy_pass http://127.0.0.1:8182;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_read_timeout 75s;
}
```

Browser memakai `wss://` pada halaman HTTPS. Jangan buka port 8182 ke internet. Lihat [akses CLI dan pembacaan SFP](operasional.md#terminal-cli-langsung).
