# Arsip Video TikTok Remotion

Dokumen ini hanya menyimpan riwayat renderer lama. Jalur produksi sejak 17 November 2026 memakai FFmpeg dan didokumentasikan di `docs/TIKTOK-FFMPEG.md`. Node, Chromium, dan Remotion tidak lagi dipanggil oleh endpoint Buffer.

Renderer ini membuat video vertikal 1080×1920, 30 fps, dan 27 detik untuk alur Buffer serta Status WhatsApp. `bfTikTokMusicVideoUrl()` tetap mengembalikan URL publik seperti sebelumnya. File MP4 disimpan lokal di `designs/qc-photos/tiktok-videos/`.

## Arah visual

Video ditujukan kepada calon pelanggan BCM yang ingin melihat hubungan antara referensi, drawing yang disetujui, dan hasil produksi. Bahasa visualnya editorial-industri dengan ENERGY 2, RHYTHM 2, dan MOTION 3.

Navy menjaga foto tetap terbaca saat latar memakai media yang sama. Kuning menandai tahap serta klaim kecepatan. Gerak kamera, parallax, dan masked reveal membantu mata mengikuti objek tanpa bounce. Logo, label, nomor order, dan badge berada di ruang aman TikTok.

Ukuran logo dan badge memakai angka warisan FFmpeg yang dibekukan dalam `LEGACY_FFMPEG_LAYOUT`. Logo selalu selebar 180 px pada koordinat `(55,40)`. Badge selalu berukuran 395×105 px, berada di tengah pada `y=1535`, dibuka oleh kilat, lalu deretan api menyala di atas pelat industrial bersudut. Judul masuk dari kiri ke kanan selama 72 frame dan garis di bawah nomor order selebar 405 px. Progress kuning di bagian bawah dihapus agar bidang media dapat diperbesar menjadi 876×1150 px.

Jika babak referensi berisi lebih dari satu gambar, semua gambar tetap berada dalam satu babak tetapi masuk bergiliran. Satu atau dua gambar memakai baris lebar; untuk tiga gambar atau lebih, gambar dipasangkan dan gambar ganjil terakhir memakai satu baris penuh agar bidang utama terisi tanpa crop. Arah dipilih ulang saat render dan dua gambar berurutan tidak pernah memakai arah yang sama. Crop privasi serta rotasi adaptif dilakukan per gambar; Remotion hanya menambahkan outline tepat pada tepi gambar. Drawing memakai 120 kilau dari sembilan warna dan sembilan pita gangguan selama sekitar delapan detik, lalu kembali bersih sebelum pergantian babak.

Tiga babaknya selalu berurutan:

1. Desain Referensi
2. Drawing
3. Hasil Produksi

Crop privasi, rotasi referensi, perspektif Drawing, dan watermark BCM tetap dijalankan oleh helper PHP sebelum aset masuk ke Remotion.

Nomor order memakai tinggi huruf 50 px, berada sedikit lebih rendah, dan mendapat gradien RGB yang menyapu enam kali sepanjang video sebagai pembeda dari aksen kuning tahapan. Nomor order tetap mengutamakan font `Algerian`. Font tersebut tidak disertakan karena lisensinya bukan font bebas. Chromium memakai Algerian bila font berlisensi sudah terpasang pada server; bila belum, stack font beralih ke URW Bookman lalu DejaVu Serif agar render tidak terhenti.

## Struktur paket

Paket berada di `video/tiktok-remotion/` dan tidak memakai dependency dari `package.json` utama.

```text
video/tiktok-remotion/
├── package.json
├── package-lock.json
├── scripts/
│   ├── output-hash.mjs
│   └── render.mjs
├── src/
│   ├── index.jsx
│   ├── render-rules.mjs
│   ├── root.jsx
│   └── tiktok-showcase.jsx
└── test/
    └── render-rules.test.mjs
```

Seluruh paket Remotion memakai versi eksak yang sama. React dan React DOM juga dikunci pada versi eksak agar hasil render tidak berubah karena pembaruan minor otomatis.

## Instalasi

Jalankan instalasi dari root proyek:

```bash
npm --prefix video/tiktok-remotion ci
npm --prefix video/tiktok-remotion run browser:ensure
npm --prefix video/tiktok-remotion run check
```

Renderer membutuhkan Node.js, `ffprobe`, dan browser headless yang dapat dipakai `@remotion/renderer`.

## Lisensi

BCM saat ini terdiri dari pemilik dan satu karyawan, sehingga memenuhi Free License Remotion untuk organisasi sampai tiga orang. Jika `REMOTION_LICENSE_KEY` kosong, renderer meneruskan token resmi `free-license` ke `renderMedia()`. Token ini didokumentasikan Remotion khusus untuk pengguna yang memenuhi syarat dan bukan key palsu.

Jika jumlah seluruh orang yang terlibat pada usaha atau proyek Remotion menjadi empat atau lebih, beli Company License dan isi `REMOTION_LICENSE_KEY` melalui environment. Key perusahaan selalu mengalahkan token Free License. Nilainya tidak masuk ke manifest, nama file, stdout, log aplikasi, source, atau Git.

Pengguna Company License menyiapkan key pada shell tanpa menuliskannya ke repository:

```bash
export REMOTION_LICENSE_KEY='nilai-dari-dashboard-remotion'
```

Untuk PHP-FPM, pasang key melalui environment service atau konfigurasi pool yang dikelola server. Pastikan worker menerima variabel tersebut setelah restart PHP-FPM. Jangan menaruh key di `config.local.php`, database, atau manifest render.

Tidak ada fallback ke renderer video lama. Pengguna Free License tidak membutuhkan akun atau environment key, tetapi wajib memperbarui konfigurasi lisensi bila jumlah orang yang terlibat melewati batas Free License.

## Manifest

PHP memvalidasi lalu membuat manifest sementara dengan mode `0600`. Manifest berisi:

```json
{
  "version": 2,
  "duration_seconds": 27,
  "job": {"order_number": "JO-20261107-004"},
  "stages": [
    {
      "label": "Desain Referensi",
      "sources": [
        {"source": "/path/lokal/reference-1.jpg", "width": 900, "height": 1400},
        {"source": "/path/lokal/reference-2.jpg", "width": 900, "height": 1400}
      ]
    },
    {"label": "Drawing", "sources": [{"source": "/path/lokal/drawing.png", "width": 1400, "height": 900}]},
    {"label": "Hasil Produksi", "sources": [{"source": "/path/lokal/qc.jpg", "width": 1080, "height": 1920}]}
  ],
  "audio": {"source": "/path/lokal/music.mp3"},
  "logo": {"source": "/path/lokal/logo.png"},
  "speed_promo": {"visible": true, "label": "3 hari"},
  "output_dir": "/path/lokal/tiktok-videos"
}
```

Node menyalin aset ke staging sementara, memilih menit audio, membundel komposisi, dan merender ke file parsial. File parsial baru diubah menjadi nama final setelah MP4 lolos pemeriksaan ukuran. Staging dan manifest selalu dibersihkan setelah proses selesai.

Ringkasan render memuat hash output, durasi audio, offset audio, durasi video, status loop, dan urutan arah masuk referensi. Ringkasan tidak memuat key lisensi.

## Aturan audio

Audio sampai 120 detik dimulai dari detik 0. Audio di atas 120 detik memilih ulang salah satu kelipatan 60 detik pada setiap render. Menit terakhir hanya masuk kandidat bila masih menyisakan 27 detik penuh.

Lagu 519,6 detik memiliki kandidat `01:00` sampai `08:00`. Offset terpilih masuk ke hash output dan ringkasan render. Audio hanya di-loop bila lebih pendek dari 27 detik. Fade 0,65 detik dipakai pada awal dan akhir video.

## Aturan durasi produksi

Durasi dihitung dari histori `SVG_TO_DXF` terbaru sampai foto QC masuk antrean. Histori terbaru dipakai agar revisi produksi tidak bercampur dengan siklus sebelumnya.

- Kurang dari 24 jam tampil sebagai `1 hari`; sisa hari pertama tetap dibulatkan ke bawah sebagai `1 hari`.
- Dua hari sampai sebelum tiga hari tampil sebagai `2 hari`.
- Tiga hari sampai `3 hari 23 jam 59 menit 59 detik` tampil sebagai `3 hari`.
- Tepat `4×24 jam` atau lebih menghilangkan badge dan kalimat promo.
- Histori yang tidak lengkap juga menghilangkan seluruh promo.

Batas empat hari berlaku untuk semua luas material.

## Render manual dari antrean uji

Perintah berikut hanya membuat file lokal. Perintah ini tidak mengirim ke Buffer atau WhatsApp.

```bash
php tools/generate-tiktok-speed-samples.php \
  --queue-id=ID_ANTREAN_UJI \
  --audio-path='/audio/lagu-uji.mp3'
```

Hasil JSON menampilkan `video_path` dan objek `render`. Periksa teknis output dengan:

```bash
ffprobe -v error \
  -show_entries stream=codec_name,width,height,r_frame_rate \
  -show_entries format=duration \
  -of json /path/hasil.mp4
```

## Akses www-data

Source dan dependency Node yang dipanggil endpoint web harus dapat dibaca serta seluruh folder induknya dapat dilintasi `www-data`. Folder output harus dapat ditulis oleh group tersebut.

```bash
sudo chgrp -R www-data video/tiktok-remotion
sudo find video/tiktok-remotion -type d -exec chmod 0750 {} +
sudo find video/tiktok-remotion -type f -exec chmod 0640 {} +
sudo chgrp www-data designs/qc-photos/tiktok-videos
sudo chmod 2775 designs/qc-photos/tiktok-videos
sudo -u www-data test -r video/tiktok-remotion/scripts/render.mjs
sudo -u www-data test -r video/tiktok-remotion/node_modules/@remotion/renderer/package.json
sudo -u www-data test -x video/tiktok-remotion/node_modules/.remotion/chrome-headless-shell/linux64/chrome-headless-shell-linux64/chrome-headless-shell
sudo -u www-data test -w designs/qc-photos/tiktok-videos
```

Folder `audio/` tetap mengikuti kontrak backup dan permission server yang sudah ada. Jangan memindahkan audio atau video runtime ke Git.

## Troubleshooting

`REMOTION_LICENSE_KEY` hanya wajib untuk Company License. Jika key perusahaan sudah disetel tetapi ditolak, perbaiki environment, restart worker, lalu ulangi render. Usaha yang masih memenuhi Free License otomatis memakai `free-license`.

`Dependency Remotion belum terpasang` berarti `npm ci` belum dijalankan pada paket mandiri atau `node_modules` tidak dapat dibaca `www-data`.

`Aset ... tidak ditemukan` berarti URL desain tidak dapat dipetakan ke file di `designs/`, atau permission file tidak memberi akses baca kepada worker.

`Offset audio ... bukan kelipatan satu menit` menunjukkan ringkasan render melanggar kontrak. Proses dianggap gagal dan URL tidak dikembalikan.

`File MP4 Remotion tidak valid` berarti render berhenti sebelum file parsial selesai. Periksa ruang disk, akses folder output, browser headless, dan stderr Remotion yang diteruskan dalam pesan error.

Nomor order belum menyerupai Algerian berarti font berlisensi belum terpasang atau belum terbaca oleh Chromium. Pasang `Alger.ttf` dari sumber Microsoft yang sah pada font sistem, jalankan `fc-cache`, lalu restart worker yang merender video. Repository tidak boleh menyimpan salinan font tersebut.
