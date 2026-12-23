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
