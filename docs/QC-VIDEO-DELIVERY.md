# Pengiriman MP4 QC

## Pemrosesan

Setelah foto dan antrean tersimpan, PHP-FPM mengembalikan status queued ke HP. Proses yang sama melanjutkan render setelah respons selesai. Bila layanan PHP-FPM dihentikan paksa, periksa antrean sebelum mencoba ulang.

Drawing memakai ImageMagick melalui /usr/bin/convert. Periksa juga FFmpeg, ffprobe, GD dan FreeType. Jika bahan tambahan gagal diproses, jalur otomatis mencoba sekali lagi dengan foto QC tanpa audio. Periksa log PHP untuk menemukan penyebab awal. Video Status di atas batas dikompresi terpisah dari MP4 untuk Buffer.

## Pemasangan

- Pasang `app/TikTok/QcVideoAccess.php`, `app/TikTok/FfmpegRenderer.php`, `japi/qc-video-auth.php`, `japi/buffer.php` dan `upload-qc-photo.php` bersama di root Job. Pastikan PHP-FPM bisa membaca source dan menulis direktori video. Nginx perlu akses baca dan lintas ke direktori video.
- Muat `config/nginx-qc-wa.conf` dalam konteks HTTP. Listener ini hanya menerima permintaan lokal di 127.0.0.1 port 8306. Jangan arahkan tunnel publik ke listener ini.
- Muat `config/nginx-qc-buffer.conf` dalam blok server Job. Gabungkan aturan GET dan HEAD untuk `/qc-buffer/` dari `config/nginx-job-token-map.conf` ke map aktif. Pasang keduanya bersamaan. Jangan membuka akses publik ke `/designs/`. Jalankan `nginx -t` sebelum memuat ulang Nginx.
- Atur `QC_VIDEO_SIGNING_KEY` dari penyimpanan rahasia layanan Job ke seluruh proses penanda tangan dan pemeriksa. Jika kosong, aplikasi memakai `JWT_SECRET` dengan konteks khusus video. Kunci minimal 32 byte. File rahasia tetap 0660 dan di luar Git. Jangan mencatat URL bertanda tangan di log.
- Di gateway WhatsApp pada host yang sama, pasang `dashboard/qc-status.cjs` dan perubahan rute `dashboard/server.cjs`. Pastikan `wa_bot_url` mengarah ke gateway aktif dan kredensial Job cocok. Isi `WHATSAPP_QC_STATUS_ACCOUNTS` pada layanan gateway dengan pasangan `id_sesi:nomor_internasional` tanpa tanda tambah, dipisahkan koma. Gunakan hanya akun yang diaktifkan pemilik. Nilai kosong menonaktifkan posting QC pada gateway ini.
- Periksa status layanan dan timer setelah pemasangan. Jangan uji kirim WhatsApp nyata tanpa izin pemilik.

## Pemeriksaan

Tautan Buffer berlaku 24 jam untuk satu nama MP4. Nginx meminta validasi PHP-FPM sebelum membaca file. Uji GET, HEAD dan Range dengan video contoh. Respons yang diharapkan adalah 200, 200 dan 206. Tautan palsu atau kedaluwarsa harus ditolak. Pastikan proses proxy atau CDN tidak menyimpan video dan tidak membuang parameter URL.

Gateway WhatsApp di server BCM berjalan sebagai layanan pengguna barokah. Periksa dengan `systemctl --user status whatsapp-barokah.service`. Bila konfirmasi WA terlambat, gateway memeriksa ID pesan pada Story akun yang sama hingga 30 detik.

Gunakan `php tests/qc-video-access.test.php` di Job dan `node --test dashboard/qc-status.test.cjs dashboard/stories.test.cjs` di gateway. Tes gateway memakai sesi tiruan.

## Pemulihan satu pengiriman

Cocokkan nomor order dan nama foto dengan satu baris TikTokQcQueue. Periksa last_error, publish_id, buffer_status dan riwayat aktual di Buffer serta Story setiap akun. Jangan unggah ulang foto lewat endpoint QC karena notifikasi grup dan pelanggan akan berjalan lagi.

Pakai bfPrepareTikTokQcMedia untuk merender sekali. Panggil bfSendPreparedQcStatus hanya untuk Status yang belum terkirim. Gateway menyimpan penanda per kejadian dan nomor dalam STATE_DIRECTORY/qc-status. Jika penanda pending, periksa Story sebelum mencoba lagi. Panggil bfAutoQueueTikTokQcItem hanya bila belum ada kiriman Buffer dan periksa setiap channel yang dipilih. Status queued berarti menunggu publikasi. Konfirmasi hasil akhir dari status sent dan tautan posting bila tersedia.
