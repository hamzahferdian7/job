# Pembayaran tempo melalui Mitra

Nomor resmi Helmi mengikuti aturan tempo sejak nota tertaut pertama pada 10 Juni 2026. Pemetaan pelanggan di Mitra memakai nomor, bukan nama. Status Selesai menandakan serah terima. Job tetap menampilkan piutang sampai ada alokasi deposit dalam rekap.

## Pengiriman

Pasang tabel dari `docs/tempo.md` di Mitra, konfigurasi internal `config/tempo-webhook.nginx.conf` di Job dan kunci acak khusus di `/etc/bcm-tempo.key` di luar web. Hanya kedua akun aplikasi dan pengelola yang boleh membaca kunci. Jangan masukkan kunci ke Git.

Setelah commit, Job mengirim ID ke Mitra saat nota siap atau selesai. Mitra memeriksa ulang identitas dan harga. Nota tanpa harga menunggu pemulihan. Revisi Job yang belum diakui tetap ada di JobIntegrationOutbox. Perubahan nota berikutnya mencoba lagi.

Saat rekap berubah, Mitra mengirim revisi bertanda tangan. Job membaca ulang sumber data dalam satu transaksi. Nomor nota, ID, pemilik dan nilai tagihan harus cocok. Untuk nota lama, ID cutting dan desain merujuk rincian asli. Hanya harga asal dan nilai acuan yang tercatat dalam HelmiJobArchive yang diterima. Jika kedua nilai berbeda, persentase pembayaran Mitra diterapkan ke nilai Job. Deposit parsial dibagi proporsional dengan pembulatan ke bawah dalam rupiah. Sisa pembulatan berada di rekap sampai lunas. Pembatalan mengembalikan saldo terutang. Alokasi ini tidak menambah penerimaan Cashflow. Pembayaran sebelum koreksi tercatat di JobTempoPaymentArchive.

## Pemeriksaan

Periksa `SELECT revision,sent FROM mitra.TempoWebhook`. Jika revisi lebih besar, periksa log PHP kedua aplikasi dan buka kembali rekap admin untuk mencoba ulang. Periksa harga bersih serta nomor nota jika tagihan masih terbuka. Jangan mengubah is_paid secara manual. Webhook tidak memerlukan timer.
