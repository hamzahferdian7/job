# Video TikTok FFmpeg

Renderer aktif membuat video vertikal 1080×1920, 30 fps, dan durasi 4 sampai 30 detik untuk Buffer serta Status WhatsApp. Panel pengaturan tidak berubah: pilihan musik, durasi, mode publikasi, dan toggle Status WhatsApp tetap memakai kontrak yang sama.

## Arah visual

Video ditujukan kepada calon pelanggan BCM yang ingin melihat hubungan antara referensi, Drawing yang disetujui, dan hasil produksi. Bahasa visualnya editorial-industri dengan ENERGY 2, RHYTHM 2, dan MOTION 3.

FFmpeg mempertahankan koordinat komposisi sebelumnya:

- Kanvas 1080×1920 dengan latar navy dari media yang diburamkan.
- Bidang utama diperbesar menjadi 1080×1550 pada koordinat `(0,280)`.
- Logo selebar 180 px pada koordinat `(55,40)`.
- Judul tahap 48 px masuk menuju kanan atas pada `y=78`.
- Nomor order 50 px pada `y=164` dipusatkan dan memakai sapuan pelangi dari kiri ke kanan setiap dua detik.
- Garis nomor order selebar 405 px dipusatkan pada `y=248`.
- Badge promo berada pada `y=1745`, berjarak 30 px dari bawah, dengan petir serta tiga kelompok api yang berdenyut mandiri di atas pelat.
- Tiga babak bertumpuk selama 0,6 detik atau 18 frame.
- Referensi masuk bergiliran dari arah berbeda dan masing-masing memenuhi bidang media.
- Drawing memakai noise dan sembilan pita warna bergerak sampai sebelum pergantian babak. Glitter kotak statis dihapus; efek partikel berikutnya memakai aset overlay black-screen yang bersih.

Urutan babak tetap:

1. Desain Referensi
2. Drawing
3. Hasil Produksi

Crop privasi, rotasi referensi, perspektif Drawing, dan watermark BCM disiapkan oleh helper PHP sebelum aset masuk ke FFmpeg.

## Stabilitas proses

Renderer tidak membutuhkan Node, Chromium, React, atau lisensi Remotion. Satu file lock pada folder output memastikan hanya satu render FFmpeg berat yang berjalan, sehingga dua foto QC bersamaan tidak berebut CPU. Stdout dan stderr dibaca bersamaan, proses dibatasi 10 menit, dan kegagalan selalu menghasilkan exception.

MP4 ditulis ke file parsial. Nama final `qc-music-<hash>.mp4` hanya dibuat setelah hasil berukuran valid. Hash mencakup aset, durasi, offset audio, nomor order, arah masuk referensi, logo, dan badge promo.

## Audio

Audio sampai 120 detik dimulai dari detik 0. Audio yang lebih panjang dimulai dari salah satu menit utuh yang masih menyisakan durasi video penuh. Audio pendek di-loop. Fade 0,65 detik dan volume 72 persen dipakai pada awal serta akhir video.

## Render manual

Perintah berikut membuat satu file lokal tanpa mengirim ke Buffer atau WhatsApp:

```bash
php tools/generate-tiktok-speed-samples.php --queue-id=ID_ANTREAN_UJI
```

Periksa hasil teknis dengan:

```bash
ffprobe -v error \
  -show_entries stream=codec_name,width,height,r_frame_rate \
  -show_entries format=duration,size \
  -of json /path/hasil.mp4
```

## Akses www-data

Endpoint web hanya membutuhkan file PHP renderer, binary sistem, font DejaVu atau URW Bookman, aset sumber, serta folder output yang dapat ditulis. Secret tetap mengikuti permission yang sudah berlaku dan tidak pernah masuk filtergraph.

```bash
sudo -u www-data test -r app/TikTok/FfmpegRenderer.php
sudo -u www-data test -x /usr/bin/ffmpeg
sudo -u www-data test -x /usr/bin/ffprobe
sudo -u www-data test -w designs/qc-photos/tiktok-videos
```

## Troubleshooting

`Kunci antrean FFmpeg tidak dapat dibuat` berarti folder output belum dapat ditulis PHP-FPM.

`Renderer FFmpeg melewati batas 10 menit` berarti proses tidak selesai dalam batas aman. Periksa beban CPU, ruang disk, dan jumlah frame sumber.

`FFmpeg tidak menghasilkan MP4 yang valid` berarti proses berakhir tanpa file parsial yang layak. Pesan stderr disertakan pada error utama untuk menunjukkan filter atau aset yang gagal.

`Ukuran video Status WhatsApp masih melewati batas 15 MB` berarti kompresi 720p belum cukup. Video penuh tetap disimpan dan pengiriman Status dihentikan secara terbuka.
