# Panduan operator PONLoka

[README](../README.md) · [Instalasi dan koneksi pertama](instalasi.md)

## Administrasi PONLoka

Pengunjung membuka halaman awal di `/`. Sesi aktif langsung menuju ringkasan. Di ponsel, buka **Menu** pada bilah bawah untuk mengakses bagian Manajemen.

- **Peran dan akses** mengatur izin untuk setiap peran. Buat peran sebelum menambah akun di **Pengguna**. Pilih semua lokasi untuk peran yang boleh membaca audit, mengubah pengaturan atau mengelola pengguna dan peran. Izin **Kelola pengguna dan peran** memberikan hak administrator. Pengelola tidak dapat menonaktifkan akun sendiri atau mencabut izin pengelolaannya sendiri.
- **Pengaturan** mengatur nama organisasi, interval pembaruan tampilan dan jumlah polling berturut-turut untuk konfirmasi LOS dan pemulihan. Interval tampilan tidak mengubah jadwal polling OLT.
- Untuk Telegram, beri bot izin mengirim pesan ke tujuan, masukkan ID chat dan token, lalu nyalakan notifikasi. Token disimpan terenkripsi dengan kunci aplikasi. Penjadwal Laravel menjalankan `nms:telegram` setiap menit. Pesan gagal dicoba hingga tiga kali. Mematikan notifikasi atau mengganti tujuan menghapus antrean lama.
- **Log audit** mencatat sesi, permintaan perubahan dan ekspor sejak migrasi. Kode HTTP menunjukkan respons aplikasi. Untuk memastikan hasil perintah di perangkat, periksa juga riwayat tindakan perangkat.
- **Laporan** menyediakan inventaris OLT dan status ONU saat ini, serta alarm dan polling berdasarkan tanggal WIB. Ekspor PDF, XLSX dan CSV mencakup seluruh hasil filter di lokasi yang diizinkan.
- **Panduan** memuat langkah operasional yang dapat dicari.

Untuk memperbarui instalasi, jalankan `composer install`, `php artisan migrate --force` dan `npm run build` dari `apps/control-plane`. Migrasi memberi izin administrasi otomatis hanya bila terdapat satu operator dengan seluruh izin operasional di semua lokasi tenant. Pastikan penjadwal Laravel berjalan.

## Diagnostik OLT dan ONU

- Pilih tab **ONU Unconfigured** pada OLT. Filter Kandidat baru dan Perlu diperiksa memisahkan seri baru dari seri yang sudah terdaftar atau muncul pada beberapa PON. Cari nomor seri atau PON dan klik PON untuk membuka daftar pelanggan pada port itu. Waktu pertama terdeteksi berlaku selama seri terus terlihat pada port yang sama. Pemindaian gagal mempertahankan hasil terakhir dengan peringatan. Entri ini tidak otomatis masuk inventaris.
- Kartu, tabel dan ringkasan PON menampilkan rata-rata unduh ↓ dan unggah ↑ dalam Mbps dari selisih penghitung IF-MIB 64 bit. Nilai perlu dua sampel dengan indeks yang sama. Perangkat yang baru menyala ulang, penghitung yang berkurang atau jeda lebih dari lima menit memerlukan sampel baru.
- Tabel dan detail ONU menampilkan jarak dalam meter serta TX dalam dBm bila ONU online dan hasil valid. Pembacaan ini sudah diuji pada C300. Nilai TX mengikuti skala ZTE dan belum dibandingkan dengan keluaran CLI perangkat ini.

## Profil opsional SNMP Write dan CLI

Pada **Tambah OLT** atau **Edit OLT**, pilih **Tambah community** untuk menyimpan community tulis yang berbeda dari community baca. Untuk CLI pilih **Tambah profil**, pilih SSH atau Telnet dan masukkan port TCP, username serta kata sandi. SSH menjadi pilihan awal. Telnet mengirim kredensial tanpa enkripsi dan memerlukan izin tersendiri. Protokol dan port harus diizinkan di lokasi yang sama dengan IP manajemen OLT. Ganti IP contoh berikut dengan alamat perangkat.

```sh
php artisan nms:allow Utama 192.0.2.10 --protocol=telnet --port=23
```

Kredensial disimpan terenkripsi terpisah dari akun polling. Saat mengedit, profil lama dipertahankan kecuali operator memilih ganti atau hapus. Untuk mengganti profil CLI masukkan kembali username dan kata sandi. Pilihan hapus membersihkan profil dari basis data aplikasi. Pencabutan izin melalui `--remove` berlaku untuk pasangan protokol dan alamat yang dipilih.

**Simpan & uji SNMP** hanya mengantrekan pembacaan SNMP. Dari **Detail OLT → Akses perangkat → Uji akses**, pengelola koneksi dapat memeriksa satu kali login Telnet pada OLT ZTE yang telah dikenali lewat SNMP. Periksa IP dan port sebelum mengonfirmasi. Gunakan jaringan manajemen tepercaya karena Telnet mengirim kredensial tanpa enkripsi. Sesi ditutup setelah pemeriksaan tanpa menjalankan perintah. Pemeriksaan dibatasi satu per menit per OLT. Riwayat menyimpan operator, waktu dan kode hasil. Penggantian profil mengosongkan hasil terakhir di halaman detail.

Pemeriksaan SNMP Write hanya memverifikasi bahwa profil di server dapat didekripsi. Hak tulis baru digunakan ketika operator mengonfirmasi aksi. SSH dan terminal interaktif belum tersedia.

## Aksi dan redaman ONU

Pada ZTE C300 dan C320, pengelola koneksi di lokasi terkait dapat membuka **ONU → Aksi**. Polling rutin tetap hanya membaca data. NMS memeriksa ulang nomor seri dan penempatan sebelum mengirim perintah. Setiap percobaan yang diterima dicatat di `onu_controls` dan dibatasi satu per menit per penempatan.

- **Enable** dan **Disable** mengubah status administratif melalui SNMP Write. Disable memutus layanan hingga diaktifkan kembali.
- **Reboot** dan **Delete** memerlukan profil Telnet yang diizinkan. Reboot memutus layanan sementara. Delete menghapus registrasi ONU di OLT dan meminta operator mengetik ulang nomor seri. Untuk memulihkan layanan setelah Delete, daftarkan kembali ONU.
- Setelah **Delete**, PONLoka langsung memeriksa slot, port dan ID ONU yang dipilih dua kali melalui SNMP. Jika OLT mengonfirmasi registrasi sudah hilang, daftar diperbarui dan riwayat tetap tersimpan. Registrasi dengan seri yang sama di port lain tetap terpisah. Jika hasil masih **Terkirim**, tunggu verifikasi polling penuh sebelum mengulang tindakan. Enable dan Disable juga dikonfirmasi saat polling.

Warna RX mengikuti NMS lama. Hijau untuk RX di atas −25 dan di bawah −10 dBm. Merah untuk RX ≤ −28 atau ≥ −8 dBm. Kuning untuk nilai di antara zona hijau dan merah. Abu-abu menandakan tidak ada pembacaan aktif.

## Katalog layanan ZTE

Pengelola koneksi dapat memilih **Profil Layanan → Baca profil** pada OLT untuk perangkat dengan Telnet yang diizinkan. Dialog menampilkan tujuan dan lima perintah baca tetap. Satu sesi membaca T-CONT, VLAN, IP, tipe ONU dan Traffic. Batas satu akses per menit berlaku bersama Uji akses. Tinjau tujuan sebelum mengonfirmasi karena Telnet mengirim kredensial tanpa enkripsi.

NMS menyimpan nama dan parameter hasil penguraian beserta waktu pembacaan. Respons terpotong, kategori yang tidak dapat dipastikan kosong atau format yang tidak dikenali membatalkan pembaruan agar katalog terakhir tetap tersedia. Mengganti atau menghapus akun CLI menghapus katalog yang tersimpan. Tidak ada pembacaan profil otomatis.

## Pengelolaan ZTE C300 dan C320

- **Port PON → pilih port → Refresh ONU** membaca ulang status, RX, TX dan jarak ONU terdaftar pada port tersebut melalui SNMP. Waktu hasil ditampilkan dalam WIB. Aktifkan **Otomatis 15 dtk** untuk pemeriksaan berulang selama halaman terlihat. Pilih **Kembali ke data polling** untuk berhenti. Dari detail PON, Refresh ONU membuka tabel yang bisa dicari.
- Pembacaan memerlukan hak kelola koneksi dan koneksi OLT yang tidak dijeda. ONU yang tidak dapat diverifikasi tidak diberi nilai optik. Penemuan ONU baru, filter daftar, alarm dan riwayat tetap mengikuti polling rutin. Setelah memperbarui kode, bangun ulang pembaca dengan `scripts/build-olt-reader.sh` dari direktori utama.
- **Port PON → Detail** menampilkan status link, rentang RX, trafik, waktu pembacaan dan tautan ke ONU di port itu. Kartu utama tetap membuka daftar ONU.
- **Uplink** otomatis menampilkan GEI/XGEI dari ifName dan ifDescr saat polling SNMP. Port dengan link UP muncul paling atas. Kecepatan berasal dari ifHighSpeed dalam Mbps. Buka Detail VLAN untuk membaca konfigurasi melalui Telnet. Pemeriksaan manual tersedia jika perangkat tidak mengiklankan nama port melalui SNMP. Aksi memeriksa daftar VLAN tagged sebelum dan sesudah perubahan. Gunakan VLAN yang sudah ada. VLAN 1 dan VLAN native dilindungi. Unbind dapat memutus layanan yang melewati uplink itu.
- **Trafik** tersedia di detail PON dan lewat tombol Trafik pada setiap uplink. Pilih 15 menit, 1 jam, 6 jam atau 24 jam. Arah unduh dan unggah mengikuti sisi pelanggan. Setiap titik menunjukkan rata-rata Mbps antara dua pembacaan SNMP berurutan. Puncak adalah nilai tertinggi dalam rentang pilihan. Garis terputus saat pembacaan terlewat atau penghitung direset. Riwayat mulai terkumpul setelah migrasi dan data lebih dari 24 jam dibersihkan setiap jam oleh `metrics:prune`.
- **Profil Layanan** memiliki formulir sesuai jenis profil. Traffic memakai SIR dan PIR dalam kbps. NMS membaca jenis terkait sebelum dan sesudah penambahan atau penghapusan. Pastikan profil yang akan dihapus tidak digunakan. Baca profil untuk menyegarkan kategori lainnya.
- **ONU Unconfigured → Register ONU** membuka formulir dalam tab yang sama. Registrasi juga bisa dimulai dari kandidat baru atau detail port. Mode Simple menyediakan satu layanan. Mode Lanjutan menyediakan satu sampai delapan layanan dengan T-CONT, GEM, pemetaan VLAN dan batas Traffic. WAN tersedia untuk layanan pertama. Pratinjau CLI hanya menyusun perintah di server dan menyamarkan sandi PPPoE. Telnet memerlukan jaringan manajemen tepercaya.
- **Aksi ONU → Salin ONU ke port lain** menyalin konfigurasi dalam OLT yang sama. Periksa port dan ID kosong. Konfigurasi sumber dibaca melalui CLI. Format tak dikenal dan kata sandi tersamarkan dapat membatalkan salinan. NMS tidak menghapus sumber. Periksa hasil di perangkat sebelum melepas sumber.
- **Seri ONU ganda** muncul sebagai peringatan di **Polling** dan **Detail OLT**. Cocokkan nomor seri, alamat slot/PON/ONU dan status setiap posisi. Label **Dipantau** menunjukkan sumber data terbaru. Alamat duplikat tetap dianggap terpakai saat registrasi.
- Jika hanya satu posisi online di PON berbeda dan posisi lainnya jelas offline, polling mengikuti posisi online. Riwayat tetap terhubung ke ONU yang sama. Saat semua posisi offline, PONLoka mempertahankan posisi yang sudah dikenal. Jika posisi ambigu, termasuk dua posisi online atau seri ganda di PON yang sama, polling melewati seri tersebut dan tetap memperbarui ONU lain. Peringatan hilang saat hasil polling valid berikutnya tidak lagi memuat duplikat. Tidak ada konfigurasi OLT yang dihapus otomatis.

Perubahan memerlukan izin pengelola inventaris dan koneksi, profil Telnet yang diizinkan, serta konfirmasi. Tabel `olt_changes` mencatat operator, waktu, tujuan dan hasil. Perintah mengubah konfigurasi berjalan. NMS tidak menjalankan penyimpanan global atau rollback CLI otomatis. Jika respons tidak pasti, periksa perangkat sebelum mengulang karena sebagian perintah mungkin sudah diterapkan. Pengujian perubahan dilakukan pada simulator lokal.

## Terminal CLI langsung

Buka halaman OLT, pilih **CLI**, periksa nama perangkat lalu klik **Hubungkan**. Perintah langsung masuk ke sesi perangkat dengan hak akun Telnet tersimpan. Hindari menempelkan beberapa baris sekaligus. Gunakan **Tutup** setelah selesai.

- OLT harus memiliki polling SNMP yang pernah berhasil, pemantauan aktif, serta profil dan izin endpoint Telnet yang valid.
- Akses membutuhkan izin inventaris dan pengelolaan koneksi. Pengguna juga perlu hak administrator atau izin **Terminal CLI langsung (akses penuh)** di lokasi terkait. Berikan izin ini hanya kepada operator tepercaya.
- Satu sesi mengunci jalur provisioning OLT yang sama. Tutup terminal sebelum membaca SFP atau mengubah VLAN lewat antarmuka.
- Tiket berlaku 20 detik untuk satu koneksi. Sesi berakhir setelah 3 menit tanpa input atau maksimal 15 menit. Log audit mencatat pembukaan dan penutupan sesi tanpa merekam isi terminal.
- WebSocket menghubungkan browser ke server PONLoka. Koneksi server ke perangkat memakai Telnet tanpa enkripsi. Gunakan jaringan manajemen terisolasi atau VPN.

## Diagnostik modul optik

Gunakan **Detail Port PON → Baca SFP** atau **Uplink → SFP & VLAN**. Konfirmasi pembacaan dan periksa waktu WIB pada hasilnya. Gunakan **Baca ulang** untuk menyegarkan uplink. Bind dan unbind tetap tersedia di bagian **Tagged VLAN**.

Status link menunjukkan koneksi antarmuka. Status SFP mengikuti respons modul terhadap perintah baca CLI. Daya TX dan RX adalah pengukuran pada sisi OLT. Nilai RX pada modul PON bisa kosong meskipun ONU melaporkan RX. Tanda **—** berarti perangkat tidak memberikan nilai. Peringatan mengikuti ambang yang dilaporkan modul.

## Mematikan polling SNMP

- **Semua OLT** — buka **Polling** atau **Pengaturan → Polling**, pilih **Matikan polling**, lalu konfirmasi. Tindakan ini memerlukan izin pengaturan seluruh lokasi dan berlaku untuk jaringan yang sedang dibuka.
- **Satu OLT** — buka **Polling → Polling per OLT** dan ubah sakelar di baris perangkat. Kontrol yang sama tersedia di **Detail OLT → Pemantauan**. Saat polling jaringan nonaktif, pilihan per OLT disimpan dan berlaku setelah jaringan diaktifkan kembali. Gunakan akun yang dapat mengelola inventaris dan koneksi di lokasi perangkat.

Antrean dibatalkan. Pembacaan yang sudah dikirim ke perangkat dapat selesai, tetapi hasilnya diabaikan. Data terakhir dan histori tetap tersedia. Alarm LOS baru dan pemulihan tidak dapat dideteksi selama polling mati. Pemuatan ulang halaman hanya membaca data tersimpan.

Pilih **Aktifkan polling** untuk melanjutkan pada siklus berikutnya. Pengaktifan seluruh jaringan mempertahankan pilihan nonaktif per OLT.


## Pengaturan pemantauan

- **Redaman ONU** berlaku untuk seluruh jaringan. Batas awal dalam dBm adalah −28, −25, −10 dan −8. Nilai di antara −25 dan −10 berwarna hijau. Nilai ≤ −28 atau ≥ −8 berwarna merah. Sisanya berwarna kuning. Perubahan warna tidak memicu LOS.
- **Polling** memungkinkan pengelola koneksi memilih interval 1, 2, 3 atau 5 menit per OLT. Nilai awal 1 menit. Data dianggap terlambat setelah dua interval. Konfirmasi LOS dan pemulihan tetap dihitung dalam jumlah pengamatan berurutan. Cakupan grafik menggunakan interval saat ini, termasuk untuk rentang sebelum perubahan.
- **Telegram** menyediakan tombol **Kirim pesan tes**. Simpan token dan ID chat terlebih dahulu. Tes tetap bisa dikirim saat notifikasi otomatis mati. Batasnya tiga permintaan per menit.
- **Sistem** menampilkan akses basis data, pembaca SNMP, waktu terakhir penjadwal berjalan dan port TCP terminal lokal. Pemeriksaan port tidak menguji login ke OLT. Tunggu hingga dua menit setelah penjadwal dijalankan pertama kali.

## Backup konfigurasi OLT

Backup otomatis awalnya nonaktif. Gunakan akun dengan hak pengaturan seluruh lokasi, pengelolaan inventaris, koneksi dan terminal di lokasi OLT. Pastikan polling OLT sudah berhasil dan akses Telnet diizinkan.

1. Buka **Pengaturan → Backup**, pilih OLT dan pilih **Setiap hari**.
2. Tentukan jam WIB dan jumlah salinan yang disimpan (1–30). Nilai awal di formulir adalah pukul 02.00 dan 7 salinan.
3. Simpan dan konfirmasi. Penjadwal menjalankan `nms:backups` setiap menit. Jika jam pilihan sudah lewat, backup dapat berjalan pada menit berikutnya. Saat terminal sedang dipakai, penjadwal menunggu siklus berikutnya. Jika pembacaan gagal, percobaan berikutnya berlangsung esok hari.
4. Periksa hasil di tab yang sama. **Unduh** menghasilkan berkas konfigurasi teks yang dapat memuat kredensial. Simpan berkas di tempat aman.

PONLoka membaca `show running-config` dan menyimpan hasil terenkripsi di basis data menggunakan kunci OLT. Jaga salinan kunci secara terpisah. Batas waktu baca 120 detik dan ukuran sekitar 16 MiB. Salinan lama dipangkas setelah backup baru berhasil. Menonaktifkan jadwal mempertahankan salinan yang telah dibuat.
