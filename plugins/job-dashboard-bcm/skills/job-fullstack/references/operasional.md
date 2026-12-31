# Operasional dan kontrak produksi

## WhatsApp

Baca `docs/WHATSAPP-FALLBACK.md` sebelum menyunting pengiriman berbasis identitas. Sesi milik sales/admin aktif mengirim ke tujuan aslinya. Jika offline, WA Utama mengirim ke nomor sales. Jika WA Utama juga offline, sesi lain yang aktif hanya mengirim ke nomor WA Utama. Jaga identitas pengirim, deduplikasi antrean, dan informasi sukses/gagal. Baris pertama instruksi handoff maksimal 72 karakter. Isi order boleh mengikuti di bawah, dan caption media tetap ringkas.

Telusuri kiriman lewat `app/WhatsApp/`, endpoint terkait, UI pending dan `integrations/whatsapp-gateway/`. Perbarui dokumentasi serta kontrak saat mengubah fallback. Gunakan gateway mock/fixture untuk pengujian. Pengiriman WhatsApp nyata memerlukan izin eksplisit pemilik.

## TV, voice dan pengumuman

Baca `docs/TV-AUDIO.md` dan `docs/TV-ANNOUNCEMENTS.md`. Koordinator `assets/js/tv-audio.js` menyatukan bel, nada broadcast, jingle, TTS dan voice note. Aktifkan Web Audio dan pemutar media pada gesture yang sama. Kesiapan membutuhkan keduanya, kegagalan harus terlihat, dan refresh versi harus mempertahankan re-arm.

Pengumuman berbunyi pada akun produksi asli. Admin, finance, finishing dan View-As senyap. Jadwal mengikuti hari terpilih dan kalender Libur. Putar maksimal sekali per tanggal+revisi, antre tanpa memotong voice note, serta hasilkan MP3 secara fail-closed sebelum penyimpanan konfigurasi. Simpan file di `voice-messages/` untuk backup dan pertahankan file itu dari penghapusan otomatis.

Jika perubahan menyentuh jalur audio dalam `AGENTS.md`, uji kontrak lokal serta verifikasi bel dan voice note di perangkat TV setelah deployment. Uji bunyi nyata hanya dengan izin eksplisit pemilik.

## Backup dan pemulihan

- Baca `docs/BACKUP-RECOVERY.md`, `app/Backup/BackupCatalog.php`, `app/Backup/BackupService.php`, `app/Backup/GoogleDriveClient.php` dan `japi/backup.php`. Pertahankan kontrak backup dan minta persetujuan eksplisit pemilik bila kontrak harus dihapus, dinonaktifkan atau diganti.
- Cakupan wajib meliputi enam database dari [referensi database](database.md), `designs/`, `payment/`, `audio/`, `voice-messages/`, folder fiber, paket Cashflow/Mitra/WA, source, config dan token integrasi. Git/GitHub hanya berisi source dan dokumentasi yang bebas dari secret, database, bukti pembayaran dan upload pelanggan.
- Google Drive menggunakan API langsung dengan operasi tambah/perbarui. Penghapusan lokal tidak merambat ke histori cloud. Upload/verifikasi gagal wajib keluar non-zero dan terlihat merah. Jika jalur gateway kantor terlibat, ikuti alur dan status delivery pada checkout aktif.
- Setelah perubahan backup, perbarui dokumentasi, tes kontrak dan Log Pembaruan aplikasi. Setelah deploy yang terotorisasi, pastikan timer relevan aktif, lakukan health check dan verifikasi artefak. Uji restore secara berkala di lokasi terpisah sesuai runbook. Pertahankan hasil yang dapat diverifikasi tanpa memuat isi rahasia atau data pelanggan.

## Layanan pendukung

- Integrasi pembayaran: `docs/INTEGRATION-OUTBOX.md` dan `systemd/dashboard-integration-outbox.service`.
- Penawaran dari WhatsApp: `docs/WA-QUOTE-INTAKE.md`, `systemd/dashboard-wa-intake.timer` dan `tools/sync-wa-quote-intakes.php`.
- Print Agent dan mesin: `docs/BCM-PRINT-AGENT.md`, `japi/print-agent.php`, `app/PrintAgent/PrintQueueService.php`, serta tools runtime di `tools/`.
- Voice TTS: `systemd/dashboard-voice-tts.service` dan `config/php-fpm-dashboard.conf`. Konfirmasi health worker dan slowlog pada perubahan kontrak performa yang sudah diterapkan.

## Rilis Dashboard Job

1. Bandingkan checksum situs, berkas terpasang di `/srv/bcm-job`, dan versi dasar checkout. Baca `/version.php` dan log terbaru. Gabungkan hanya patch terkait ke salinan produksi bila source berbeda. Pilih nomor rilis yang belum digunakan.
2. Cocokkan `data-release` HTML dengan `VERSION` dan `package.json`. Perbarui URL aset yang berubah. Tulis catatan untuk pengguna di `CHANGELOG.md`. Uji salinan yang akan dipasang dan jalankan `node tests/dashboard-release.test.js`, tes wajib repo, serta kontrak TV.
3. Untuk frontend, gunakan klien rilis Job di bawah. Untuk berkas di luar cakupannya, cek izin terlebih dahulu dan gunakan satu sesi sudo interaktif bila perlu. Cadangkan di luar web root, pasang aset dahulu dan HTML terakhir, lalu verifikasi checksum. Bila sesi tidak menyediakan input sandi, siapkan perintah terminal sekali jalan yang memeriksa ulang checksum dasar dan berhenti saat gagal. Jangan menyimpan kredensial atau mengubah kebijakan sudo.
4. Klien rilis sudah mencatat log. Untuk pemasangan manual, setelah verifikasi catat versi, judul, uraian dan waktu di `Dashboard_BCM.LogUpdate` lewat akses admin yang sah. Periksa duplikat sebelum menulis dan baca ulang entri. Cocokkan dengan `release` dan akhiran `v` dari `/version.php`, lalu verifikasi HTML dan aset dari domain publik.
5. Uji halaman lama saat menerima respons pertama dan saat tab kembali aktif. Tombol mengambang Pembaruan tersedia harus muncul sekali, Refresh tetap memakai koordinator audio, dan halaman terbaru tidak memunculkan pemberitahuan palsu. Pastikan Log Pembaruan bisa dijangkau dari menu admin di layar pendek. Laporkan batas akses, status layanan dan timer, serta uji perangkat yang belum dilakukan.

### Klien rilis frontend di server BCM

- Gunakan direktori privat baru per rilis di luar web root. Di dalamnya, simpan `before` berisi keluaran `sha256sum` dari versi dasar produksi, `new/` berisi hanya berkas hasil pengujian, dan `after` berisi keluaran `sha256sum` dari dalam `new/`. Kedua daftar memakai path relatif terhadap web root tanpa awalan `./`. Aset baru hanya masuk `after`.
- Sertakan `VERSION` dengan satu baris x.y.z yang lebih tinggi, `package.json` produksi yang hanya berubah versinya, `CHANGELOG.md` dan `index.html` dengan `data-release` yang sama. Format catatan memakai `## x.y.z`, tanggal, `### Judul` dan uraian. Aset opsional meliputi `assets/css/*.css`, `assets/js/*.js` langsung di kedua folder dan `sw.js`. Jangan memasukkan PHP, konfigurasi, unggahan, atau paket lain.
- Jalankan `~/.local/share/job-release/client DIREKTORI_RILIS` sebagai barokah. Klien mengirim paket ke `sudo -n /usr/local/sbin/bcm-job-release` tanpa argumen. Pemasang milik root memvalidasi checksum, membuat cadangan di `/var/backups/bcm-job-releases/`, memasang HTML terakhir dan mengisi LogUpdate. Periksa status keluar, versi terpasang, log dan situs. Bila versi dasar berubah, bandingkan ulang dan uji hasil penggabungan sebelum membuat paket baru.
- Sudo biasa memang tetap meminta autentikasi. Jangan menganggap hasil `sudo -n true` sebagai tes akses klien rilis. Jangan mengubah pemasang atau memperluas izin tanpa permintaan pemilik.
