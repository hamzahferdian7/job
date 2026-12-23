# Verifikasi sebelum handoff

Gunakan perintah di root repo. Jalankan `npm test`, `php tools/check-backup-contract.php` dan pemeriksaan sintaks sesuai file yang berubah. Skrip berikut menjalankan kedua perintah dasar dan lint PHP, JS, shell atau JSON yang diberikan. Ganti contoh path sesuai perubahan. Path skrip relatif terhadap direktori skill yang aktif, termasuk jika skill berasal dari cache plugin.

```bash
bash /path/ke/job-fullstack/scripts/check-dashboard.sh /path/ke/repo japi/jobs.php assets/js/tv-audio.js
```

Untuk JS inline di HTML, gunakan pemeriksaan skrip halaman yang mencakup blok yang berubah dan cek console browser. Untuk layout, verifikasi pada browser dengan viewport dan pembesaran teks di [referensi frontend](frontend.md). Untuk schema, uji migrasi dan query terhadap DB fixture. Catat tes runtime yang memerlukan perangkat atau lingkungan yang belum tersedia.

## Pilih kontrak sesuai dampak

Path tes relatif terhadap `tests/`, kecuali disebutkan lain. Gunakan runner `node` untuk JS, `php` untuk PHP dan `python3` untuk Python.

| Perubahan | Tes / sumber verifikasi |
| --- | --- |
| API GET, SSE, TTS, multipart, slowlog | `dashboard-request-coordinator.test.js`, `voice-queue-contract.test.js`, `voice-tts-queue.test.php`, `php-fpm-performance-contract.test.js`. Setelah deployment terkait, periksa kesehatan worker dan slowlog. |
| Nota dan fiber | `job-detail-performance-contract.test.js`, `local-fiber-scan.test.php`, `dashboard-lazy-loading-contract.test.js`. |
| UI, Pengaturan, tema dan gambar | `ui-polish-contract.test.js`, `settings-loading-skeleton.test.js`, `dashboard-theme-auto.test.js`, `system-image-picker-contract.test.js`; tambah verifikasi viewport pada area yang berubah. |
| Konversi, harga/cetak dan geometri | `mutation-idempotency-contract.test.js`, `nota-price-guard.test.php`, `nota-print-contract.test.js`, `npm run test:vector` sesuai modul yang berubah. |
| Pembayaran dan rekonsiliasi | `payment-edit-contract.test.js`, `additional-payment-contract.test.js`, `payment-settlement.test.php`, `payment-reconciliation-contract.test.js`, `payment-reconciliation.test.php`, `integration-outbox-contract.test.js`. |
| Fallback WA, draft, pesan tertunda/undo | `designer-delivery-fallback.test.php`, `wa-draft-gate.test.js`, `draft-reference-delivery.test.js`, `wa-pending-ui.test.js`, `wa-stage-undo.test.php` sesuai alur. Untuk intake gunakan `npm run test:wa-intake`. |
| Peran, kalender, pengumuman dan reload/update | `tv-audio-contract.test.js`, `tv-announcement-contract.test.js`, `announcement-schedule.test.php`. Pakai verifikasi TV sesuai izin. |
| Backup, Drive, scheduler, office/restore | `npm run test:backup`, `php tools/check-backup-contract.php`, runbook dan health check pascadeploy; restore di lokasi terpisah. |

## Contoh penelusuran

- **Detail Nota lambat.** Dari `openDetail` temukan timing respons visual dan render HTML. Periksa apakah request tambahan atau fiber menahan render utama. Coba buka Nota tanpa DXF dua kali. Jalankan kontrak detail/fiber dan verifikasi pergantian antarkartu saat request lama masih berjalan.
- **Tambah filter board.** Ikuti state frontend sampai query `japi/jobs.php` atau `japi/stats.php`. Pastikan rentang hanya memangkas histori selesai, parameter scope sesuai role, query memakai indeks dan detail tetap diminta per ID. Cek data kosong dan job aktif di luar periode.
- **Bukti pembayaran muncul ganda.** Telusuri penerimaan file, pencatatan pembayaran, tanda lunas, retry integrasi dan tampilan riwayat. Ulangi simpan dengan fixture serta periksa jumlah record dan outbox untuk request yang sama.
- **Tab Pengaturan sulit ditutup di HP.** Periksa overflow, susunan kolom dan scroll area. Uji tutup dan navigasi tab pada jendela pendek, HP tegak/mendatar, teks diperbesar, serta dialog konfirmasi. Jika perubahan menyentuh `index.html`, ikuti kontrak audio dalam `AGENTS.md`.
