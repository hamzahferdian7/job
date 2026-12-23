# Database MySQL dan konsistensi data

| Data | Titik acuan di source |
| --- | --- |
| Nota, status dan histori | `JobDetails`, `JobOrderHistories`, query/mutasi di `japi/jobs.php` dan `db.php`. |
| Penawaran dan relasi ke Nota | `SalesQuotations`, `japi/sq.php`, konversi dari `japi/jobs.php`. |
| Pembayaran Nota | `Payments`, `app/Order/PaymentSettlement.php`, `japi/payments.php`, perubahan DP di `japi/jobs.php`. |
| Bukti dan transaksi bank | `app/PaymentReconciliation/PaymentReconciliationService.php`, repository BRImo di `app/PaymentReconciliation/`, `docs/BRIMO-PAYMENT-RECONCILIATION.md`. |
| Retry integrasi dan idempotensi | `JobIntegrationOutbox` dan `MutationIdempotency`, masing-masing dibentuk oleh class terkait di `app/`. |
| Shop | `ensureShopSchema` di `db.php`, konsumsi melalui `japi/shop*.php`. |
| Voice dan pengumuman | `japi/voice.php`, `app/Audio/VoiceTtsQueue.php`, `app/Announcement/AnnouncementScheduleService.php`. |

- `db.php` menyediakan PDO MySQL (`getDB`) dengan pemeriksaan schema standar. `getDB(false)` memungkinkan jalur baca yang ditetapkan melewati pemeriksaan migrasi. Beberapa domain memiliki `ensureSchema` sendiri atau alat instalasi di `tools/`. Baca definisi kolom dan query aktual sebelum menulis migrasi.
- Gunakan parameter PDO untuk nilai input dan daftar nilai tetap untuk identifier yang perlu dipilih. Preferensikan migrasi idempoten dan kompatibel dengan data lama. Uji schema terbaru dan peningkatan dari schema sebelumnya menggunakan database terpisah berisi fixture sintetis. Periksa perilaku kolom baru tanpa data, serta efek DDL terhadap lock dan query yang aktif. Jalankan operasi produksi sesuai lingkup izin yang diberikan.
- Pertahankan filter dan indeks untuk query panas. `ensureDeliverySchema` menyiapkan contohnya `idx_job_status_created` dan `idx_sq_status_created`. Untuk perubahan query daftar, periksa rencana `EXPLAIN` di DB uji, jumlah baris, urutan/paginasi, batas tanggal, job aktif lama, dan histori selesai. Bedakan hasil nol dari kegagalan baca.
- Telusuri unit transaksi yang mencakup Nota, histori, pembayaran dan pekerjaan outbox sesuai alur yang berubah. Pertahankan guard konkurensi dan deduplikasi ketika request diulang atau koneksi putus setelah commit. Pastikan nilai lunas, refund, koreksi bukti dan sinkronisasi mengikuti sumber keputusan domain. Uji retry dan dua mutasi berdekatan dengan fixture.
- Cakupan backup mencakup `Dashboard_BCM`, `shop`, `mitra`, `JobQueue`, `Cashflow_BCM` dan `whatsapp`. Baca [operasional](operasional.md) dan `docs/BACKUP-RECOVERY.md` saat perubahan memengaruhi pemulihan data atau media.
