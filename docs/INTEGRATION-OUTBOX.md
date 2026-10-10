# Worker Outbox Integrasi Job

Worker ini memindahkan sinkronisasi Mitra dan Cashflow keluar dari request web.
Endpoint Dashboard hanya menyimpan transaksi beserta baris outbox dalam database;
proses CLI terpisah mengirim perubahan integrasi dan melakukan retry bertahap.

## Operasional

```bash
# Caption: lihat status service tanpa mengubah antrean.
systemctl --user status dashboard-integration-outbox.service

# Caption: ringkasan antrean tidak menampilkan data pelanggan.
php /home/barokah/job/tools/process-integration-outbox.php --health

# Caption: lihat error worker terbaru untuk troubleshooting retry.
journalctl --user -u dashboard-integration-outbox.service -n 100 --no-pager
```

Kolom `pending` menunjukkan tujuan integrasi yang belum menyelesaikan revisi
terbaru. `retrying` menunjukkan baris yang pernah gagal dan sedang menunggu
percobaan berikutnya. Baris tidak dihapus saat gagal; error terakhir tersimpan
di `JobIntegrationOutbox.last_error`.

## Instalasi

```bash
# Caption: pasang unit dari source yang sedang aktif dan verifikasi statusnya.
/home/barokah/job/scripts/install-integration-outbox-service.sh
```

Installer tidak mengubah konfigurasi backup, WhatsApp, suara TV, tombol bel,
voice note, atau aplikasi invoice.
