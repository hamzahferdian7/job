# Aturan Keras Pengembangan Dashboard BCM

Dokumen ini berlaku untuk manusia maupun AI/vibe coding.

1. Jangan pernah menghapus, menonaktifkan, atau mengganti kontrak backup tanpa persetujuan pemilik.
2. Data wajib backup: database `Dashboard_BCM`, `shop`, `mitra`, `JobQueue`, `Cashflow_BCM`, `whatsapp`; folder `designs/`, `payment/`, `audio/`, `voice-messages/`; folder fiber; paket Cashflow/Mitra/WA; source; config dan token integrasi.
3. Google Drive harus fail-closed: kegagalan upload/verifikasi wajib menghasilkan exit non-zero dan status merah. Dilarang mengubah error menjadi sukses.
4. Dilarang memakai `rclone sync` untuk data bukti/fiber. Gunakan `copy` agar penghapusan lokal tidak menghapus histori cloud.
5. Jangan memasukkan secret, database, bukti transfer, atau upload pelanggan ke Git/GitHub. GitHub hanya untuk source dan dokumentasi.
6. Perubahan backup wajib memperbarui `docs/BACKUP-RECOVERY.md`, tes kontrak, dan Log Pembaruan aplikasi.
7. Jalankan `npm test`, `php tools/check-backup-contract.php`, dan syntax check sebelum handoff.
8. Jangan commit atau push tanpa instruksi eksplisit pemilik. Jangan menyentuh aplikasi invoice.
9. Beri caption/docblock berbahasa Indonesia pada blok kode baru agar tujuan bisnis dan troubleshooting mudah dipahami.
10. Setelah deployment, pastikan timer aktif, jalankan health check, dan lakukan uji restore berkala pada lokasi terpisah.
11. Dependency PHP yang dipanggil endpoint web wajib dapat dibaca/dilintasi `www-data`; jalankan tes kontrak setelah membuat folder source baru. File secret tetap wajib mode `0660` dan tidak boleh dibuat world-readable.

Jika aturan ini bertentangan dengan permintaan perubahan biasa, keselamatan data keuangan menang dan perubahan harus dihentikan untuk dikonfirmasi.
