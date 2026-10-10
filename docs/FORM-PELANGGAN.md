# Form Pelanggan

## Tujuan

Form publik ini mengumpulkan kebutuhan awal pelanggan tanpa menampilkan atau menerima harga. Setiap tautan terikat pada satu `DashboardUsers.id`, sehingga kiriman admin masuk ke inbox admin pemilik link dan kiriman sales masuk ke inbox sales pemilik link.

## Alur operasional

1. Admin atau sales login ke dashboard lalu menekan **Form Pelanggan**.
2. Centang bagian yang perlu tampil: **Data pelanggan**, **Cara penyerahan**, **Bahan dari**, **Catatan per ukuran**, **Gambar referensi**, dan **Kamera**, lalu tekan **Simpan Centang**.
3. Tekan **Salin Link** dan kirim kepada pelanggan. Kode pada link hanya enam karakter.
4. Saat link valid dibuka, di bawah header hanya tampil CTA besar beranimasi **Pesan Plat Cutting**. Form dan izin perangkat belum dibuka pada tahap ini.
5. Setelah CTA ditekan, wizard kartu mengambang dimulai dari **Silakan kirim contoh motif**. Tombol **Kamera** membuka kamera langsung, sedangkan **Galeri** memakai input `image/*` tanpa atribut `capture` agar ponsel membuka photo picker/galeri; minimal satu gambar wajib ada sebelum lanjut.
6. Bila opsi Kamera aktif, tindakan menekan Kamera atau Galeri sekaligus menjadi pemicu izin kamera dan mikrofon realtime. Tidak ada prompt kamera/mikrofon saat link baru dibuka. Admin/sales pemilik link dapat melihat video, menyalakan suara, serta meminta **Kamera Depan** atau **Kamera Belakang** secara realtime melalui **Lihat Kamera**.
7. Setelah motif tersimpan, wizard berpindah ke kartu **Material dan Ketebalan** yang wajib. Galvanis menawarkan 1,2 atau 2 mm; Plat Baja Hitam menawarkan 1,5 atau 2 mm; material lain menerima angka tebal manual.
8. Tahap berikutnya adalah kartu Ukuran. Tombol merah **+ Ukuran** membuka pilihan **Kotak**, **Tangga**, atau **Poligon** sebagai overlay tanpa mendorong isi kartu. Panjang/lebar Kotak dan ukuran Tangga diketik pada diagram; kartu Tangga baru otomatis membuka metode **Diagonal**. Tangga dan Poligon memakai mesin gambar yang sama dengan editor penawaran, sehingga bentuk mengikuti ukuran/titik yang dimasukkan. Titik Poligon dapat digeser. Qty dan Catatan tersedia per ukuran; material/ketebalan global disalin ke setiap item saat dikirim. Ketika ukuran baru ditambahkan, kartu lama yang sudah valid otomatis dilipat; segitiga atas/bawah pada judul dapat membuka atau menutupnya kembali.
9. Data pelanggan mengikuti centang pemilik link, kemudian cara penyerahan berada pada kartu terakhir tepat sebelum **Kirim Formulir**. Pilihan normalnya adalah **Minta diantar**. Jika Data pelanggan dimatikan, identitas dibiarkan kosong untuk diisi manual admin ketika membuat SQ. Jika Bahan dari atau Cara penyerahan dimatikan, server otomatis memakai **bahan perusahaan** dan **dijemput**.
10. Saat pelanggan masuk kartu **Periksa dan kirim** dengan pilihan **Minta diantar**, form otomatis meminta GPS akurasi tinggi. Pelanggan harus memilih **Lokasi presisi/Precise** pada izin perangkat; tombol kirim tetap terkunci sampai pembacaan mencapai akurasi maksimal 100 meter. Jika pelanggan memilih **Saya jemput**, GPS tidak diperlukan dan tombol kirim langsung dapat dipakai. Form tidak pernah meminta akses kontak.
11. Selama request belum berhasil dikirim, material, ketebalan, seluruh geometri ukuran, Qty, catatan, data pelanggan, sumber bahan, cara penyerahan, dan thumbnail referensi disimpan sebagai draft per kode link di `sessionStorage`. Refresh pada tab yang sama memulihkan isian tanpa menyimpan GPS atau stream kamera.
12. Kiriman muncul pada badge **Form Pelanggan** di halaman utama pemilik link.
13. Pemilik membuka detail, memeriksa GPS/referensi, lalu menekan **Beri Harga di SQ**.
14. Editor SQ terbuka dengan data pelanggan, gambar referensi, dan geometri bentuk terisi. Harga baru dihitung atau disunting di editor internal tersebut.
15. Saat SQ disimpan, pembuatan SQ dan perubahan status request menjadi `QUOTED` dilakukan dalam satu transaksi database.

## Struktur teknis

- Halaman publik: `form-pelanggan/index.html`
- Mesin gambar Tangga/Poligon bersama: `assets/js/vector-design.js` dan `assets/css/vector-design.css`
- Endpoint publik dan dashboard: `japi/customer-requests.php`
- Endpoint gambar referensi: `japi/customer-request-media.php`
- Signaling kamera realtime WebRTC: `japi/customer-request-webrtc.php`
- Repository dan migrasi idempoten: `app/CustomerRequest/CustomerRequestRepository.php`
- Integrasi inbox dan editor SQ: `index.html`
- Integrasi transaksi konversi: `japi/sq.php`

Tabel baru `CustomerFormLinks` dan `CustomerRequests` berada di database `Dashboard_BCM`. Backup SQL yang sudah diwajibkan proyek mengambil seluruh database tersebut. Gambar referensi permanen disimpan di `designs/customer-requests/`, sehingga ikut kontrak backup folder `designs/`. Folder tersebut wajib dimiliki grup `www-data`, bermode setgid `2770`, dan dapat disiapkan dengan `mkdir -p designs/customer-requests && chgrp www-data designs/customer-requests && chmod 2770 designs/customer-requests`. Video kamera tidak disimpan di server; hanya offer/answer SDP sementara yang berada di direktori temp sistem dan dibersihkan otomatis.

## Keamanan dan privasi

- Token publik berupa enam karakter acak huruf kecil/angka dan tidak memuat ID/nama user. Collision ditolak constraint database dan generator mencoba kembali.
- Karena kode sengaja dibuat ringkas, tebakan kode gagal dibatasi per fingerprint perangkat: maksimal 25 kegagalan dalam 10 menit.
- URL yang disalin memakai HTTPS publik agar Geolocation tetap tersedia walau dashboard dibuka dari LAN HTTP. Domain dapat dioverride melalui `Settings.customer_form_public_base_url`.
- Detail inbox selalu difilter menggunakan `owner_user_id` dari JWT, bukan nama dari browser.
- GPS presisi wajib hanya untuk **Minta diantar**. Browser menunggu beberapa pembacaan `watchPosition` dengan `enableHighAccuracy`, menerima galat maksimal 100 meter, dan URL Maps tetap dibuat ulang oleh server dari latitude/longitude. Pesanan **Saya jemput** dikirim tanpa koordinat dan kolom lokasi disimpan `NULL`.
- Nomor WhatsApp diketik manual; tidak ada pemanggilan Contacts API.
- Field harga dari payload publik dibuang dan diganti nol di server.
- Jenis motif selalu menjadi `standar`, pengerjaan selalu memakai kontrak internal `bahan`, dan Catatan Tambahan global dibuang oleh server walau payload dimanipulasi.
- Bagian yang tidak dicentang dibuang lagi oleh server, bukan sekadar disembunyikan oleh JavaScript.
- Field Tangga diteruskan melalui whitelist. Bounding box, luas, dan keliling Poligon dihitung ulang dari titik oleh server; Poligon yang menyilang ditolak.
- Gambar referensi divalidasi dari MIME/dimensi, dibatasi lima path resmi, lalu hanya path di bawah `designs/customer-requests/` yang boleh masuk request. Setelah upload, wizard tetap pada langkah motif agar thumbnail dapat diperiksa dan diketuk untuk diperbesar.
- Kamera dan mikrofon hanya diminta setelah gesture pada tombol Kamera/Galeri. Media mengalir peer-to-peer melalui WebRTC; server PHP hanya menukar offer/answer signaling dan tidak menerima frame maupun audio.
- Pesan error izin media milik aplikasi diterjemahkan menjadi **Akses gagal** beserta petunjuk singkat. Teks pada popup izin native tetap ditentukan browser/sistem operasi dan tidak dapat diganti oleh halaman web.
- Draft refresh hanya berada di `sessionStorage` tab pelanggan dan dipisahkan berdasarkan token link. GPS, stream kamera, mikrofon, dan kredensial tidak disimpan; draft dibersihkan setelah submit berhasil.
- Signaling dashboard memakai JWT dan `owner_user_id`, sehingga sales lain tidak dapat bergabung ke sesi kamera. SDP dan kandidat jaringan tidak masuk database/backup.
- ICE memakai STUN resmi Cloudflare `stun.cloudflare.com:3478`. Jaringan simetris atau firewall ketat mungkin memerlukan TURN dengan kredensial sementara milik perusahaan; kredensial TURN tidak boleh ditanam langsung di JavaScript.
- Token tidak dikirim sebagai `Referer` saat pelanggan membuka Google Maps.
- Rate limit memakai fingerprint HMAC; IP mentah pelanggan tidak disimpan.
- Tombol **Ganti Link** memutus link lama, tetapi tidak menghapus histori kiriman.

## Troubleshooting

| Gejala | Pemeriksaan |
|---|---|
| Link tidak valid | Pemilik mungkin menekan **Ganti Link**; salin link terbaru dari dashboard. |
| Kode lama tidak bekerja | Migrasi mengganti token panjang menjadi kode enam karakter; buka Form Pelanggan lalu salin link terbaru. |
| Centang belum berubah di form | Tekan **Simpan Centang**, lalu muat ulang link pelanggan. URL tidak perlu diganti. |
| GPS presisi belum aktif | GPS hanya wajib untuk **Minta diantar**. Pada izin browser/Android/iPhone pilih **Lokasi presisi/Precise**, nyalakan GPS, pindah mendekati area terbuka, lalu tekan **Coba GPS Lagi**. Untuk **Saya jemput**, tombol kirim aktif tanpa GPS. |
| Kamera/mikrofon tidak aktif | Pastikan form dibuka melalui HTTPS, tekan Kamera atau Galeri, izinkan kedua perangkat, dan pastikan tidak ada aplikasi lain yang menguncinya. Memuat link saja memang tidak memunculkan izin. |
| Popup menulis `Permission denied/dismissed` | Teks popup izin berasal dari browser dan tidak dapat diganti aplikasi. Setelah popup ditutup, kartu aplikasi menampilkan **Akses gagal**; buka pengaturan izin situs, izinkan kamera/mikrofon, lalu coba lagi. |
| Kamera tidak terlihat di dashboard | Pastikan pemilik link yang sama sedang login, pelanggan masih membuka form, lalu tekan **Lihat Kamera**. Periksa request ke `customer-request-webrtc.php` dan konektivitas UDP 3478 ke STUN Cloudflare. |
| Kamera depan/belakang tidak berpindah | Pastikan perangkat pelanggan memiliki kamera yang diminta dan browser mengizinkan pergantian `facingMode`. Setelah tombol ditekan, tunggu negosiasi WebRTC baru beberapa detik. |
| Kamera aktif tetapi video gagal tersambung | NAT/firewall jaringan mungkin membutuhkan TURN. Siapkan Cloudflare TURN key dan kredensial sementara server-side sebelum mengaktifkan TURN; jangan memakai token permanen di browser. |
| Tombol Kamera membuka file | Pastikan browser mendukung `getUserMedia` dan halaman HTTPS. Implementasi tidak memakai input file untuk tombol Kamera. |
| Tombol Galeri membuka file manager | Pastikan memakai browser ponsel terbaru. Form memakai input `image/*` tanpa `capture` dan tidak memakai `showOpenFilePicker`; pilihan aplikasi akhir tetap ditentukan sistem operasi. Pada komputer, browser memang menggunakan pemilih file karena tidak tersedia galeri ponsel. |
| Gambar referensi gagal atau foto kamera menghilang | Format yang diterima JPEG/PNG/WebP, maksimal 12 MB per gambar dan lima gambar per request. Pastikan `designs/customer-requests/` ada, grupnya `www-data`, dan modenya `2770`. Thumbnail yang sudah berhasil diunggah dipulihkan dari `sessionStorage` selama tab form belum ditutup atau request belum berhasil dikirim. |
| Isian hilang setelah refresh | Pastikan link dibuka kembali pada tab dan kode token yang sama serta penyimpanan situs tidak diblokir. Draft memakai `sessionStorage`, sehingga tab baru atau pembersihan data browser tidak membawa draft lama. |
| Kiriman tidak muncul | Pastikan dashboard login memakai akun yang membuat link; cek respons `GET /japi/customer-requests.php?stats=1`. |
| Form gagal submit | Periksa log PHP-FPM/Nginx dan prefix log `[customer-request]`. |
| Gambar Tangga/Poligon tidak muncul | Pastikan `assets/js/vector-design.js` dan `assets/css/vector-design.css` terlayani, lalu cek console browser. Form akan menampilkan pesan editor gagal dimuat. |
| Tangga belum dapat dikirim | Isi angka merah pada diagram sampai kartu menampilkan kebutuhan bahan berwarna hijau. Metode Siku membutuhkan AB, AT, lalu BC atau DT; metode Diagonal membutuhkan empat sisi dan dua diagonal. |
| Poligon ditolak | Bentuk awal hanya contoh; seret satu titik atau isi panjang sisi untuk mengonfirmasi. Pastikan minimal tiga titik membentuk bidang tertutup dan tidak ada garis yang menyilang. |
| Klik ganda membuat masalah | Cek `CustomerRequests.converted_sq_id`; unique key dan row lock mencegah dua SQ dari satu request. |
| Endpoint 500 setelah deploy | Pastikan folder `app/CustomerRequest/` dapat dilintasi dan file PHP dapat dibaca `www-data`. |

## Verifikasi setelah deployment

1. Buat link dari satu akun admin dan satu akun sales.
2. Uji kombinasi centang aktif/nonaktif dan pastikan field yang tidak dipilih tidak tampil maupun tersimpan.
3. Buka link dan pastikan hanya CTA **Pesan Plat Cutting** yang tampil di bawah header; pastikan belum ada prompt kamera, mikrofon, atau lokasi.
4. Tekan CTA lalu uji Kamera dan Galeri. Pastikan aksi tersebut baru memicu izin kamera/mikrofon, foto tersimpan sebagai thumbnail, dapat diperbesar ketika diketuk, dan baru lanjut ke Material setelah tombol **Lanjut** ditekan.
5. Pilih Galvanis/Baja Hitam lalu pastikan opsi ketebalan sesuai dan wajib. Kirim satu kartu Kotak, Tangga, serta Poligon; pastikan Qty bertahan saat bentuk diubah. Tekan tombol merah **+ Ukuran**, pastikan kartu valid sebelumnya terlipat, lalu uji segitiga atas/bawah untuk membuka dan menutupnya.
6. Isi sebagian material, ketebalan, Kotak/Tangga/Poligon, Qty, catatan, dan data pelanggan lalu refresh tab. Buka kembali wizard dan pastikan semua nilai pulih, sedangkan GPS tetap diminta ulang ketika masuk Periksa dan kirim.
7. Buka **Lihat Kamera** pada akun pemilik link, uji tombol Kamera Depan/Kamera Belakang, aktifkan suara lewat tombol dashboard, lalu pastikan video/suara realtime berhenti setelah wizard atau halaman pelanggan ditutup. Jangan menguji perangkat pelanggan tanpa izin.
8. Submit dan pastikan gambar terlihat di detail lalu ikut terisi di editor SQ.
9. Masuk ke **Periksa dan kirim**, pastikan **Minta diantar** terpilih secara normal, pilih Lokasi presisi pada izin perangkat, dan pastikan tombol submit baru aktif setelah kartu menunjukkan akurasi maksimal 100 meter. Lalu pilih **Saya jemput** dan pastikan tombol kirim langsung aktif tanpa GPS serta detail admin menulis bahwa titik GPS tidak diperlukan.
10. Pastikan setiap kiriman dan sesi WebRTC hanya muncul pada akun pemilik link yang benar.
11. Beri harga pada salah satu kiriman dan pastikan geometri Tangga/Poligon terbuka kembali di SQ.
12. Simpan SQ, lalu pastikan badge berkurang, SQ muncul di Penawaran, dan klik simpan kedua tidak membuat SQ ganda.
13. Jalankan `npm test`, `php tools/check-backup-contract.php`, dan syntax check PHP.
