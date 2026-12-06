# WA Intake

WA Intake menyimpan calon penawaran dari sesi WA Utama setiap sekitar 20 detik. Worker mengambil pesan yang masuk pada 24 jam terakhir saat pemasangan pertama, lalu melanjutkan pembacaan menggunakan posisi tersimpan. Pemicu ada di awal balasan keluar dan ringkasannya harus menyertakan ukuran bersatuan serta jumlah, material, atau ketebalan. Salinan instruksi yang hanya menyebut kalimat pemicu di tengah pesan tidak memenuhi syarat.

Admin dan sales membuka WA Intake sebelum DP Masuk. Gunakan Daftar Harga BCM untuk semua item, termasuk grill, dan sesuaikan tarif bila diperlukan sebelum menekan **Simpan SQ**. Estimasi dari chat tampil sebagai referensi. Nomor WA yang belum terverifikasi dapat menyusul sebelum pengiriman penawaran.

Editor memilih **Dari Perusahaan** ketika pelanggan belum menyebut sumber bahan. Pernyataan eksplisit pelanggan yang membawa bahan sendiri memilih **Dari Pelanggan** dan menampilkan peringatan agar sales memeriksa kondisi, kecukupan bahan, dan tarif jasa. Meta Agent membahas sumber bahan hanya jika pelanggan menyebutkannya sendiri. Pelanggan masih bisa menyampaikan perubahan setelah ringkasan awal. Worker menyimpan perubahan di calon SQ yang sama dan meminta sales membuka ulang editor bila revisinya berubah.

Revisi jumlah eksplisit pada satu item memperbarui intake yang sama. Jika ada beberapa item, angka revisi ditampilkan agar sales menentukan item yang benar. Pengulangan balasan AI tidak menambah calon SQ, dan penyimpanan dari editor lama ditolak jika rincian berubah. Konversi dan pengaitan nomor SQ memakai satu transaksi. Permintaan baru pada chat yang sama perlu dinyatakan jelas, misalnya pelanggan menyebut “pesanan baru”.

Worker hanya membaca arsip WhatsApp dan menyimpan calon SQ. Database WA Intake berada di Dashboard_BCM dan foto motif ada di `designs/wa-intake/`, keduanya sudah masuk cakupan backup yang ada.

## Operasional

```bash
systemctl --user link /home/barokah/job/systemd/dashboard-wa-intake.service
systemctl --user enable --now /home/barokah/job/systemd/dashboard-wa-intake.timer
systemctl --user list-timers dashboard-wa-intake.timer
journalctl --user -u dashboard-wa-intake.service -n 20
npm run test:wa-intake
php tests/wa-quote-intake.test.php --mysql
WA_INTAKE_PUPPETEER=/home/barokah/whatsapp/node_modules/puppeteer npm run test:wa-intake:browser
```

Jika badge menampilkan tanda gagal atau tidak berubah, cek timer dan jurnal worker. Tes MariaDB menggunakan tabel sementara yang hilang ketika koneksi berakhir. Tes tersebut tidak mengubah antrean atau SQ produksi.
