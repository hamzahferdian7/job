# Frontend, CSS dan PWA

## Cari tambatan yang sudah digunakan

- Ikuti pola Ranking Pelanggan untuk rentang tanggal. Buka **Pilih periode**, ketuk dua tanggal, sorot seluruh rentang termasuk kedua ujungnya dan dukung lintas bulan. Urutkan pilihan terbalik. Sediakan Terapkan, batal dan reset, serta pertahankan pencarian. Uji tanggal 15–20, satu hari, dan layar 320 piksel. Tanggal masuk dan tenggat tetap terpisah.
- Dashboard utama adalah `index.html` dengan markup, state, handler dan style inline. Cari komponen yang aktif serta aturan di `assets/css/` dan `assets/js/` sebelum menambah konvensi baru. Arah visual ada di `DESIGN.md`.
- Untuk board, modal dan Pengaturan, gunakan pola native, CSS token dan kelas tema yang sudah ada. Pakai Grid/Flex untuk pembagian ruang dan kendalikan overflow pada area isi. Uji tab, judul dan tombol tutup ketika isi panjang pada desktop lebar, HP tegak/mendatar, jendela pendek dan teks dibesarkan. Dialog konfirmasi mengikuti isi.
- Verifikasi mode terang/gelap, kontras, fokus keyboard, label input, target sentuh dan `prefers-reduced-motion`. Pastikan perbedaan status tetap terlihat lewat teks. Tangani fokus ketika modal dibuka atau ditutup, error dan empty state, serta respons visual aksi sebelum jaringan selesai.
- Jalankan alur `antislop` sesuai `AGENTS.md`, termasuk pemilihan mode dan Delivery Gate. Tombol input foto mengikuti skill `system-image-picker` dan chooser bawaan sistem seperti `+ Bukti Transaksi` Cashflow. Buat pilihan kamera/galeri di halaman hanya jika pengguna memintanya atau menyetujui fallback.
- Untuk teks/HTML dinamis dan URL media, pakai cara escaping dan pembatasan URL yang berlaku di komponen. Uji role operasional dan View-As yang terpengaruh. Backend tetap memutuskan hak akses.

## Baca daftar dan detail dengan biaya berbeda

- Splash menunggu state rentang DB dan ringkasan. Pakai GET single-flight untuk request identik, dan debounce gabungan saat SSE memicu jobs/stats. Hormati scope/kepemilikan, status, tanggal dan limit pada request daftar.
- Daftar lazy-load per status/tanggal/scope. Rentang memangkas histori `SELESAI` dan job aktif lama tetap tampil. Jangan meminta detail lengkap dari startup, polling atau event SSE.
- `openDetail` segera menampilkan respons visual. Setelah data Nota utama diterima, render HTML kartu. Voucher, bukti status, pembayaran, media tambahan dan fiber/DXF mengisi area masing-masing secara asinkron. Cegah hasil request Nota lama menimpa kartu Nota yang baru dibuka.
- Pertahankan single-flight scan fiber dan perlakukan snapshot kosong sebagai hasil valid.

## Update versi

Telusuri `sw.js`, pemanggilan versi, proses reload dan alur re-arm audio bersama saat menyentuh cache/PWA. Uji cold start dan refresh dari cache lama, termasuk keadaan offline/reconnect yang terkena perubahan. Ikuti [kontrak operasional audio](operasional.md) bila menyentuh file atau alur yang disyaratkan oleh `AGENTS.md`.
