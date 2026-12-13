# Pedoman agen PONLoka

Berlaku untuk seluruh repositori. PONLoka adalah NMS untuk operator ZTE C300 dan C320. Pertahankan alur kerja operator, identitas PONLoka, dan perubahan lokal pengguna. Untuk tugas di luar UI, batasi perubahan pada ruang lingkup tugas.

## Sebelum mengubah UI

- Periksa `git status` dan baca komponen yang akan diubah. Cari pola serupa di `apps/control-plane/resources/js` sebelum menambah komponen atau dependensi.
- Gunakan `Network.vue` sebagai acuan kerangka halaman, `resources/css/app.css` untuk gaya bersama, `SettingsForm.vue` untuk formulir Pengaturan dan `olt-panel.css` untuk panel perangkat. Jalur ini relatif terhadap `apps/control-plane`.
- Perbaiki pola yang berulang di komponen atau gaya bersama. Batasi CSS khusus halaman dengan `<style scoped>`. Jangan menargetkan semua `nav`, `section`, atau `button` untuk menyelesaikan masalah lokal. Periksa dampak pada halaman lain saat mengubah gaya global.

## Aturan tampilan

| Elemen | Aturan |
| --- | --- |
| Kerangka | Satu `h1` per halaman. Pakai `.heading` dan `.heading-actions`. Tempatkan aksi utama di kanan. Hindari judul, statistik, dan tombol muat ulang yang berulang. |
| Panel | Pakai `.panel` dan `.panel-title` atau `.panel.work`. Gunakan `--card-gap` untuk jarak antarpanel (16 px, ponsel 12 px), `--inset` untuk ruang dalam (18 px, ponsel 14 px), `--panel-radius` 12 px dan `--control-radius` 8 px. Hindari panel dekoratif bertumpuk. |
| Tipografi | IBM Plex Sans 400/600. Ukuran acuan desktop 25 px untuk judul halaman, 17 px untuk judul bagian, 14 px untuk isi dan 12–13 px untuk metadata. Gunakan IBM Plex Mono untuk CLI dan kode. Pertahankan angka tabular beserta satuan. |
| Warna | Gunakan `--bg`, `--paper`, `--alt`, `--text`, `--muted`, `--line`, `--border`, `--accent`, `--soft`, `--on`. Status memakai `--green`, `--amber`, `--red` disertai teks atau ikon. Periksa tema terang, gelap dan sistem. |
| Navigasi | Gunakan `.olt-tabs` untuk tab sehalaman dan `aria-current` pada item aktif. Navigasi bawah yang tetap di ponsel hanya milik sidebar. Pastikan tab mengikuti alur konten. |
| Formulir | Label terlihat di atas kontrol, jarak 6 px. Gunakan `.work-grid` untuk masukan operasional. Di Pengaturan gunakan slot judul, deskripsi dan kolom `SettingsForm`. Kelompokkan opsi lanjutan dan pertahankan satu aksi utama per formulir. |
| Aksi | Gunakan `.primary` dan ikon `@lucide/vue` 16–18 px. Hindari panah diagonal, emoji dekoratif dan ikon tanpa makna. Tombol ikon memiliki nama aksesibel dan petunjuk. Gunakan `type="button"` untuk aksi selain submit dalam formulir. Pertahankan target sentuh 44 px pada ponsel. |
| Tabel | Letakkan filter yang paling sering dipakai di atas tabel, tindakan di kolom paling kanan, dan paginasi di bawah. Pada layar sempit gunakan label per baris atau gulir lokal. Jangan memotong identitas perangkat, nilai RX atau tombol penting. |
| Umpan balik | Gunakan `notify` dan `confirmAction` dari `feedback.ts`. Sebutkan target dan dampak saat konfirmasi. Cegah kirim ganda. Sediakan kondisi memuat, kosong, gagal dan tindakan coba lagi bila relevan. |

## Bahasa dan keselamatan

- Sediakan teks Indonesia dan Inggris melalui pola `t(id, en)`, termasuk pesan gagal dan label aksesibilitas. Tampilkan WIB melalui `time.ts`. Gunakan `RxBadge.vue` dan `useRx()` dari `rx.ts` agar batas RX mengikuti pengaturan jaringan.
- Pertahankan navigasi keyboard, indikator fokus, kontras, label kontrol, dan dukungan pengurangan gerak. Jangan menyembunyikan masalah tata letak dengan memotong seluruh halaman.
- Hindari ornamen, gradien, animasi dan bayangan berlebihan di dasbor. Landing page dan login dapat punya komposisi khusus dengan identitas yang sama.
- Pertahankan validasi dan otorisasi server. Uji dengan basis data terisolasi dan perangkat simulasi. Jangan mengirim pesan Telegram, menjalankan perintah pada OLT aktif, atau menampilkan data pelanggan dan rahasia dalam artefak uji.

## Pemeriksaan sebelum selesai

1. Dari `apps/control-plane`, jalankan `npm run typecheck` dan `npm run build` untuk perubahan antarmuka. Jalankan `php artisan test --compact` dengan konfigurasi pengujian bila menyentuh perilaku aplikasi. Periksa `git diff --check`.
2. Uji alur yang berubah di browser. Untuk komponen bersama, cek juga halaman lain yang memakainya. Periksa desktop 1440 px, tablet 900 px dan ponsel 375 px, tema terang dan gelap serta kedua bahasa. Pastikan tidak ada gulir horizontal halaman, navigasi menutupi konten, atau tombol yang hilang.
3. Laporkan perubahan, hasil pemeriksaan, dan batas pengujian. Lakukan commit atau push hanya jika diminta pengguna.
