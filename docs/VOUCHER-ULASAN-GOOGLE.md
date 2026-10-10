# Voucher Ulasan Google Maps

Fitur ini menyiapkan dua chat terpisah setelah garapan berstatus **Selesai**. Selama pengujian, pengiriman otomatis ke pelanggan dinonaktifkan dan tombol tes selalu dikunci ke nomor `082338512285`.

Tautan formulir ulasan langsung: `https://g.page/r/CQqZbh8y67A1EBM/review`

Tautan langsung dipakai agar pelanggan dapat membuka formulir ulasan melalui aplikasi Google Maps atau browser tanpa bergantung pada penanganan tautan pendek `maps.app.goo.gl` di perangkatnya.

## Pesan Pelanggan

Chat pertama berisi ucapan terima kasih, nomor order, bintang, dan tautan ulasan dengan emoji yang mudah dibaca. Chat kedua menjelaskan voucher diskon Rp50.000 dan cara mengirim screenshot. Bagian S&K tidak ditampilkan pada pesan pelanggan. Kedua pesan tidak digabung dengan foto kendaraan atau foto bukti pengantaran.

## Alur Operasional

1. Operator menyelesaikan garapan seperti biasa dengan foto kendaraan/plat atau foto barang tiba. Bukti selesai tetap dikirim ke grup produksi.
2. Saat masih mode tes, sistem menahan promo pelanggan. Admin atau sales penanggung jawab membuka detail garapan Selesai, memilih **Dapat Voucher Rp50rb**, lalu menekan **Kirim 2 Chat Tes**. Tujuan selalu `082338512285`.
3. Setelah mode produksi disetujui pemilik dan diaktifkan, sistem mengirim dua chat promo ke pelanggan melalui sesi WA sales pemilik nota.
4. Pelanggan mengirim screenshot ulasan ke WhatsApp.
5. Admin atau sales penanggung jawab membuka **Dapat Voucher Rp50rb**, mengisi nama akun Google yang terlihat, mengunggah screenshot, dan mencentang konfirmasi verifikasi.
6. Sistem menyimpan kode voucher, sidik SHA-256 screenshot, akun, order sumber, pelanggan, pemeriksa, waktu, dan status **Aktif**. Notifikasi voucher pelanggan tetap ditahan selama mode tes.
7. Pada garapan berikutnya yang belum selesai, tombol **Gunakan Voucher Rp50rb** hanya muncul jika nomor WhatsApp pelanggan memiliki voucher Aktif yang sah.
8. Saat tombol tersebut ditekan dan dikonfirmasi, diskon bertambah Rp50.000, voucher berubah menjadi **Terpakai**, dan tombol menjadi abu-abu **Voucher Telah Dipakai**. Klik berikutnya hanya menampilkan informasi dan tidak menambah diskon lagi.
   Tombol **Gunakan Voucher** juga tampil langsung pada daftar job utama untuk admin atau sales pemilik job; detail job tidak perlu dibuka lebih dahulu.
9. Ketika garapan pemakai voucher berubah menjadi Selesai, tombolnya berubah menjadi **Dapat Voucher Rp50rb** sehingga garapan tersebut tetap dapat menjadi sumber voucher baru. Jika garapan sudah menerbitkan voucher, tombol abu-abu **Voucher Sudah Didapat** mencegah penerbitan ganda.
10. Pada penyelesaian garapan selanjutnya, sistem tidak mengirim lagi dua chat promo jika nomor WhatsApp pelanggan sudah mempunyai voucher berstatus **Aktif** atau **Terpakai**.

## Otorisasi dan Validitas

- Hanya Super Admin atau sales yang namanya sama dengan `sales_name` pada garapan sumber yang boleh memverifikasi serta menerbitkan voucher.
- Screenshot wajib berupa JPG, PNG, atau WebP maksimal 8 MB.
- Satu garapan sumber, satu nama akun Google yang dinormalisasi, dan satu file screenshot masing-masing hanya dapat dipakai untuk satu voucher.
- Validitas voucher ditunjukkan oleh kode unik, status **Aktif**, bukti screenshot, sidik file, order sumber, nama pemeriksa, dan waktu penerbitan.
- Voucher hanya berlaku untuk nota yang dibuat setelah order sumber dan nomor WhatsAppnya sama.
- Voucher berstatus Aktif maupun Terpakai menjadi penanda bahwa nomor pelanggan tidak perlu menerima ajakan ulasan lagi. Voucher Dibatalkan tidak mengunci ajakan sehingga kasus salah verifikasi masih dapat diperbaiki.
- Jika job pemakai voucher dihapus atau dikembalikan ke Penawaran, voucher kembali **Aktif**, relasi pemakaian dibersihkan, dan potongan voucher dikeluarkan dari diskon job. Diskon biasa tetap dipertahankan.
- Pelanggan Helmi pada nomor `6281999017895` dikecualikan dari ajakan ulasan dan informasi voucher; pelanggan lain tetap mengikuti aturan normal.

## Keuangan

- Nominal selalu Rp50.000, bukan persentase.
- Voucher adalah diskon pelanggan yang **ditanggung perusahaan**, bukan sales.
- Saat voucher dipakai, `JobDetails.diskon` bertambah Rp50.000 dan tabel `ReviewVouchers` mencatat `funded_by=COMPANY`, order tujuan, pemakai, serta waktu pemakaian.
- Perhitungan komisi menambahkan kembali subsidi voucher perusahaan ke dasar komisi. Diskon biasa tetap mengikuti aturan komisi lama.
- Voucher harus dipakai sebelum lunas, tidak boleh membuat DP melebihi tagihan, dan nilai nota setelah diskon lama minimal Rp50.000.

## Data dan Backup

Metadata voucher disimpan pada tabel `ReviewVouchers` di database `Dashboard_BCM`. Screenshot disimpan di `designs/review-proofs/`. Keduanya berada dalam cakupan backup wajib yang sudah ada: database utama dan seluruh folder `designs/`.

Nama akun dan screenshot merupakan data pelanggan. Jangan memasukkannya ke Git/GitHub atau membagikannya di luar kebutuhan verifikasi voucher.

## Mode Tes dan Aktivasi

Setting `Settings.review_voucher_live_enabled` wajib bernilai `disabled` selama pengujian. Pengiriman otomatis baru aktif jika pemilik secara eksplisit menyetujui go-live dan nilainya diubah menjadi `enabled`. Kegagalan membaca setting bersifat fail-closed: promo pelanggan tidak dikirim.

## Troubleshooting

- **Pesan tes tidak masuk:** periksa koneksi sesi WA dan antrean WA; pastikan log tujuan hanya `6282338512285`.
- **Nama akun ditolak:** masukkan nama akun persis seperti yang tampak pada screenshot, minimal dua karakter.
- **Akun atau screenshot pernah dipakai:** cari kode/order sumber di menu **Voucher Ulasan**. Sistem mencegah identitas atau bukti yang sama dipakai kembali.
- **Tombol Gunakan Voucher tidak muncul:** pastikan nomor WhatsApp sama, nota dibuat setelah order sumber, voucher masih Aktif, dan garapan belum Selesai.
- **Tombol berwarna abu-abu:** buka keterangannya. Status ini menandakan voucher sudah menjadi diskon pada garapan tersebut atau garapan sumber sudah menerbitkan voucher.
- **Promo tidak terkirim pada pelanggan lama:** periksa daftar voucher. Ini perilaku normal jika nomor tersebut sudah memiliki voucher Aktif atau Terpakai.
- **Bukti gagal disimpan:** periksa akses `www-data` pada `designs/review-proofs/` dan batas ukuran 8 MB.
