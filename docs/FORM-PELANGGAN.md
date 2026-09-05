# Form Pelanggan

## Tujuan

Form publik ini mengumpulkan kebutuhan awal pelanggan tanpa menampilkan atau menerima harga. Setiap tautan terikat pada satu `DashboardUsers.id`, sehingga kiriman admin masuk ke inbox admin pemilik link dan kiriman sales masuk ke inbox sales pemilik link.

## Alur operasional

1. Admin atau sales login ke dashboard lalu menekan **Form Pelanggan**.
2. Tekan **Salin Link** dan kirim kepada pelanggan.
3. Pelanggan mengetik nama, WhatsApp, alamat, material, dan ukuran secara manual.
4. Koordinat perangkat dibaca otomatis di latar belakang tanpa panel atau tombol GPS pada form. Form tidak pernah meminta akses kontak.
5. Kiriman muncul pada badge **Form Pelanggan** di halaman utama pemilik link.
6. Pemilik membuka detail, memeriksa GPS, lalu menekan **Beri Harga di SQ**.
7. Editor SQ terbuka dengan data pelanggan terisi. Harga baru dihitung atau disunting di editor internal tersebut.
8. Saat SQ disimpan, pembuatan SQ dan perubahan status request menjadi `QUOTED` dilakukan dalam satu transaksi database.

## Struktur teknis

- Halaman publik: `form-pelanggan/index.html`
- Endpoint publik dan dashboard: `japi/customer-requests.php`
- Repository dan migrasi idempoten: `app/CustomerRequest/CustomerRequestRepository.php`
- Integrasi inbox dan editor SQ: `index.html`
- Integrasi transaksi konversi: `japi/sq.php`

Tabel baru `CustomerFormLinks` dan `CustomerRequests` berada di database `Dashboard_BCM`. Backup SQL yang sudah diwajibkan proyek mengambil seluruh database tersebut, sehingga kedua tabel ikut tercakup tanpa mengubah kontrak backup.

## Keamanan dan privasi

- Token publik berupa 256-bit random dan tidak memuat ID/nama user.
- URL yang disalin memakai HTTPS publik agar Geolocation tetap tersedia walau dashboard dibuka dari LAN HTTP. Domain dapat dioverride melalui `Settings.customer_form_public_base_url`.
- Detail inbox selalu difilter menggunakan `owner_user_id` dari JWT, bukan nama dari browser.
- GPS wajib dan URL Maps dibuat ulang oleh server dari latitude/longitude.
- Nomor WhatsApp diketik manual; tidak ada pemanggilan Contacts API.
- Field harga dari payload publik dibuang dan diganti nol di server.
- Token tidak dikirim sebagai `Referer` saat pelanggan membuka Google Maps.
- Rate limit memakai fingerprint HMAC; IP mentah pelanggan tidak disimpan.
- Tombol **Ganti Link** memutus link lama, tetapi tidak menghapus histori kiriman.

## Troubleshooting

| Gejala | Pemeriksaan |
|---|---|
| Link tidak valid | Pemilik mungkin menekan **Ganti Link**; salin link terbaru dari dashboard. |
| Data perangkat belum siap | Pastikan layanan lokasi browser tidak diblokir, lalu tekan **Kirim Permintaan** lagi. Tidak ada tombol lokasi khusus di form. |
| Kiriman tidak muncul | Pastikan dashboard login memakai akun yang membuat link; cek respons `GET /japi/customer-requests.php?stats=1`. |
| Form gagal submit | Periksa log PHP-FPM/Nginx dan prefix log `[customer-request]`. |
| Klik ganda membuat masalah | Cek `CustomerRequests.converted_sq_id`; unique key dan row lock mencegah dua SQ dari satu request. |
| Endpoint 500 setelah deploy | Pastikan folder `app/CustomerRequest/` dapat dilintasi dan file PHP dapat dibaca `www-data`. |

## Verifikasi setelah deployment

1. Buat link dari satu akun admin dan satu akun sales.
2. Submit contoh dari masing-masing link dengan dua titik GPS berbeda.
3. Pastikan setiap kiriman hanya muncul pada akun pemilik link yang benar.
4. Beri harga pada salah satu kiriman dan simpan sebagai SQ.
5. Pastikan badge berkurang, SQ muncul di Penawaran, dan klik simpan kedua tidak membuat SQ ganda.
6. Jalankan `npm test`, `php tools/check-backup-contract.php`, dan syntax check PHP.
