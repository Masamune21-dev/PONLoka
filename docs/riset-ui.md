# PONLoka · Riset antarmuka operasional

13 Desember 2026 · Vue 3 · Inertia · Vite

## Keputusan

Operator bisa mencari sebuah PON di Ringkasan, memeriksa trafik dua arah, lalu membuka detail port. Grafik menunjukkan **satu port**. Nama OLT dan nomor PON tetap terlihat agar operator tahu sumber data. Saat ada beberapa port, pilihan awal mengutamakan port dengan pembacaan trafik. Pilihan pengguna bertahan selama halaman terbuka dan data diperbarui.

Panel Gangguan LOS memperlihatkan perangkat yang terdampak. Jika hanya satu OLT terdampak, tautan per PON membuka daftar ONU dengan filter OLT, port, dan LOS. Angka alarm aktif dan jumlah ONU LOS dihitung terpisah karena konfirmasi alarm bisa tertunda.

## Perbandingan library

Versi paket mengikuti tag npm `latest` yang diperiksa pada tanggal riset. Tautan menuju sumber proyek dan catatan rilis. Hanya Reka UI yang ditambahkan sebagai dependensi langsung.

| Kandidat | Lisensi | JS gzip di uji terpisah | Pertimbangan |
| --- | --- | ---: | --- |
| [Reka UI 2.12.0](https://github.com/unovue/reka-ui/releases/tag/v2.12.0) | MIT | 40,5 KB | Dipakai untuk pencarian PON. Komponen Vue menangani pilihan, fokus dan navigasi keyboard. Gaya mengikuti tema PONLoka. |
| [Floating UI Vue 2.0.1](https://floating-ui.com/docs/vue) | MIT | 6,9 KB | Menangani posisi menu. Untuk pencarian tetap perlu logika filter, fokus dan pilihan. Sudah dipakai lewat Reka UI. |
| [shadcn-vue 2.9.0](https://github.com/unovue/shadcn-vue) | MIT | — | Berguna sebagai referensi komposisi. Mengadopsi templat lengkap akan menambah pekerjaan untuk menyelaraskan gaya, formulir dan tema yang sudah ada. |
| [uPlot 1.6.32](https://github.com/leeoniya/uPlot/releases/tag/1.6.32) | MIT | 23,2 KB | Kandidat untuk data deret waktu yang jauh lebih rapat. Perlu integrasi Canvas dengan interaksi sentuh, akses keyboard dan format WIB. |
| [Unovis 1.8.1](https://github.com/f5/unovis/releases/tag/1.8.1) | Apache-2.0 | 57,8 KB | Komponen Vue modular. Layak dievaluasi lagi jika operator perlu membandingkan beberapa seri antarport dalam satu tampilan. |
| [Apache ECharts 6.1.0](https://github.com/apache/echarts/releases/tag/6.1.0) | Apache-2.0 | 171,5 KB | Pilihan untuk analisis dengan banyak jenis grafik dan zoom. Konfigurasi garis yang diuji sudah cukup besar untuk tampilan dua seri. |
| [VChart 2.2.2](https://github.com/VisActor/VChart) | MIT | — | Cakupannya luas untuk visualisasi lintas platform. PONLoka saat ini membutuhkan grafik waktu di browser. |

### Metode dan batas pengukuran

Uji terpisah memakai Node 22, esbuild 0.28.2 dengan bundling ESM, minifikasi, target ES2022, Vue eksternal dan gzip bawaan Node. Ukuran dalam KB desimal. Modul yang diuji meliputi komponen Combobox Reka, useFloating beserta flip, shift dan autoUpdate, ekspor standar uPlot, komponen XY, Line, Area, Axis, Crosshair dan Tooltip Unovis, serta inti ECharts dengan LineChart, Grid, Tooltip dan CanvasRenderer. Tanda — berarti paket ditinjau tanpa pengukuran bundel. Angka ini mengukur JavaScript, belum mencakup CSS, waktu render, konsumsi memori atau kecepatan perangkat.

Pada build Vite PONLoka, berkas JS utama berubah dari 192,72 KB menjadi 110,52 KB gzip setelah halaman dipisah. Modul Network sekitar 79,60 KB dan pencarian port 37,46 KB dimuat terpisah. Login dan landing tidak memerlukan kedua modul itu. **Ringkasan dengan banyak port mengunduh lebih banyak JS pada kunjungan pertama** karena fitur pencarian baru. Browser dapat menyimpan modul berkas bernama hash untuk kunjungan selanjutnya.

Grafik SVG yang ada tetap dipakai. Dengan interval semenit, satu hari berisi sekitar 1.440 sampel per port. Dua garis sudah mendukung pilihan rentang, pembacaan dengan tombol panah, jeda polling, dan zona waktu WIB. Bila rentang atau frekuensi ditambah, ukur ulang respons saat kursor bergerak, penggunaan memori dan waktu render di ponsel sebelum mengganti mesin grafik.

## Pemeriksaan regresi

- Gunakan data simulasi. Bandingkan tema terang dan gelap, bahasa Indonesia dan Inggris, serta lebar 320, 375, 900 dan 1440 piksel.
- Cari nomor PON dengan keyboard, tekan Enter dan periksa identitas port serta status tanpa sampel. Periksa pula [pola interaksi combobox WAI-ARIA](https://www.w3.org/WAI/ARIA/apg/patterns/combobox/) dan [dokumentasi Reka](https://reka-ui.com/docs/components/combobox).
- Pastikan pembacaan nol tetap tampil dan jeda polling memutus garis. Buka rentang 15 menit, 1 jam, 6 jam dan 24 jam.
- Periksa tautan LOS hingga ke tabel ONU dan pastikan ketiga filter ikut terbawa.
- Jalankan pemeriksaan otomatis aksesibilitas bersama pengujian manual. Hasil pemindaian otomatis saja belum menjamin pengalaman pengguna pembaca layar.
