# Pengumuman Bersuara TV/Produksi

Fitur ini bekerja seperti alarm operasional. Admin mengatur jadwal melalui
**Pengaturan → Pengumuman**, sedangkan suara hanya boleh keluar pada sesi akun
Produksi/TV asli.

## Contoh bawaan

| Jam | Pengumuman | Ulang | Hari |
|---|---|---:|---|
| 12.00 | Waktu istirahat dimulai | 2 kali | Senin–Kamis, Sabtu, Minggu |
| 12.50 | Istirahat tersisa 10 menit; bersiap, mandi, dan salat | 2 kali | Senin–Kamis, Sabtu, Minggu |
| 16.15 | Ingat check-in lembur dan check-out setelah selesai | 2 kali | Senin–Kamis, Sabtu, Minggu |

Jumat tidak dipilih pada contoh karena kalender kerja dashboard menganggapnya
libur reguler. Admin tetap dapat mencentang Jumat pada alarm tertentu. Opsi
**Jangan berbunyi pada tanggal di kalender Libur** menghubungkan alarm ke tab
**Pengaturan → Libur**, termasuk tanggal libur berulang tahunan.

## Kontrak penyimpanan dan pemutaran

- Konfigurasi disimpan pada tabel `Settings` dengan key
  `tv_announcement_schedule_v1`, sehingga ikut backup database
  `Dashboard_BCM` yang sudah ada.
- Saat admin menyimpan, server membuat MP3 bahasa Indonesia lebih dahulu.
  Jika pembuatan MP3 gagal, konfigurasi lama dipertahankan dan UI menampilkan
  error. Ini sengaja fail-closed.
- MP3 memakai nama berbasis hash dan disimpan di `voice-messages/`, folder yang
  sudah termasuk kontrak backup. File lama tidak dihapus otomatis agar restore
  dan histori cloud aman.
- TV memeriksa waktu setiap lima detik, menyelaraskan jam dengan server, dan
  memuat ulang konfigurasi setiap lima menit. SSE membuat perubahan admin
  terserap lebih cepat.
- Alarm hanya dianggap selesai setelah seluruh pengulangan berakhir. Kunci
  `tanggal + ID + revisi` di local storage mencegah bunyi ganda akibat polling,
  SSE, atau refresh halaman.
- Ada masa pemulihan dua menit. Jika browser baru selesai refresh atau audio
  baru diaktifkan sesaat setelah jam alarm, alarm masih dapat diputar. Setelah
  lewat dua menit, alarm tidak dibunyikan terlambat.
- Alarm dan voice note berbagi pemutar. Voice note baru ditahan selama alarm
  berjalan lalu dilanjutkan setelah alarm selesai.

## Operasional admin

1. Buka **Pengaturan → Pengumuman**.
2. Tambah atau ubah nama, jam, kalimat, hari, jumlah pengulangan, dan jeda.
3. Aktifkan opsi kalender libur untuk jadwal hari kerja.
4. Klik **Simpan Pengumuman** dan tunggu sampai MP3 selesai dibuat.
5. Jangan menguji bunyi dari akun admin. Masuk ke perangkat TV dengan akun
   Produksi dan pastikan indikator **Aktifkan Suara** sudah hijau/tersembunyi.

## Troubleshooting

1. Bila tab gagal menyimpan, periksa akses internet server untuk pembuatan TTS,
   permission tulis `voice-messages/`, dan log PHP dengan prefix
   `[announcements]`.
2. Bila jadwal tampil tetapi TV diam, klik **Aktifkan Suara**, periksa volume
   HDMI/speaker, lalu cari log browser dengan prefix `[tv-announcement]`.
3. Pastikan akun perangkat memiliki permission `job_produksi` dan bukan mode
   View-As dari admin.
4. Pastikan hari tercentang dan tanggal tersebut tidak berada di kalender Libur.
5. Periksa bahwa `audio_url` dari `GET /japi/announcements.php` tidak kosong dan
   URL `/voice-messages/announcement_*.mp3` menghasilkan HTTP 200.

## Verifikasi setelah deployment

Jalankan pengujian tanpa membunyikan speaker:

```bash
node tests/tv-announcement-contract.test.js
php tests/announcement-schedule.test.php
npm test
php tools/check-backup-contract.php
```

Tes bunyi nyata pada TV hanya dilakukan dengan izin pemilik. Saat diizinkan,
buat alarm sementara beberapa menit ke depan, verifikasi dua kali pengulangan,
uji tanggal Libur, lalu hapus alarm sementara melalui UI.
