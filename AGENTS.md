# Aturan Keras Pengembangan Dashboard BCM

Dokumen ini berlaku untuk manusia maupun AI/vibe coding.

1. Jangan pernah menghapus, menonaktifkan, atau mengganti kontrak backup tanpa persetujuan pemilik.
2. Data wajib backup: database `Dashboard_BCM`, `shop`, `mitra`, `JobQueue`, `Cashflow_BCM`, `whatsapp`; folder `designs/`, `payment/`, `audio/`, `voice-messages/`; folder fiber; paket Cashflow/Mitra/WA; source; config dan token integrasi.
3. Google Drive harus fail-closed: kegagalan upload/verifikasi wajib menghasilkan exit non-zero dan status merah. Dilarang mengubah error menjadi sukses.
4. Backup Google Drive wajib memakai API langsung dan operasi tambah/perbarui. Dilarang meneruskan penghapusan lokal ke histori cloud.
5. Jangan memasukkan secret, database, bukti transfer, atau upload pelanggan ke Git/GitHub. GitHub hanya untuk source dan dokumentasi.
6. Perubahan backup wajib memperbarui `docs/BACKUP-RECOVERY.md`, tes kontrak, dan Log Pembaruan aplikasi.
7. Jalankan `npm test`, `php tools/check-backup-contract.php`, dan syntax check sebelum handoff.
8. Jangan commit atau push tanpa instruksi eksplisit pemilik. Jangan menyentuh aplikasi invoice.
9. Beri caption/docblock berbahasa Indonesia pada blok kode baru agar tujuan bisnis dan troubleshooting mudah dipahami.
10. Setelah deployment, pastikan timer aktif, jalankan health check, dan lakukan uji restore berkala pada lokasi terpisah.
11. Dependency PHP yang dipanggil endpoint web wajib dapat dibaca/dilintasi `www-data`; jalankan tes kontrak setelah membuat folder source baru. File secret tetap wajib mode `0660` dan tidak boleh dibuat world-readable.
12. Kontrak fallback WA berbasis identitas wajib mengikuti `docs/WHATSAPP-FALLBACK.md`: sesi sales/admin pemilik mengirim ke tujuan; jika offline WA Utama mengirim ke nomor sales; jika WA Utama offline sesi lain yang aktif mengirim ke nomor WA Utama. Dilarang memakai sesi sales lain untuk langsung mengirim ke tujuan akhir seolah-olah menjadi pemilik nota.
13. Caption/instruksi handoff WA harus singkat (maksimal 72 karakter pada baris pertama). Isi order boleh mengikuti di bawahnya dan media memakai caption ringkas agar mudah diteruskan.
14. Setiap perubahan alur fallback WA wajib memperbarui tes kontrak dan dokumentasi. Tes kirim WhatsApp nyata hanya boleh dilakukan dengan izin eksplisit pemilik.
15. Kontrak audio TV wajib selalu hidup setelah pembaruan: bel, nada broadcast, jingle, TTS, dan voice note harus memakai koordinator audio bersama, membuka Web Audio serta pemutar media dalam gesture yang sama, mempertahankan re-arm saat refresh versi, dan menampilkan status gagal (fail-visible). Dilarang menghapus, membypass, atau menganggap audio siap ketika hanya salah satu kanal aktif. Setiap perubahan `index.html`, `sw.js`, alur reload/update, SSE/polling suara, `/assets/js/tv-audio.js`, `/japi/voice.php`, `/japi/bell.php`, folder `audio/`, atau `voice-messages/` wajib menjalankan tes kontrak audio TV dan verifikasi manual bel + voice note pada perangkat TV setelah deployment.
16. Pengumuman terjadwal hanya boleh berbunyi pada akun produksi asli; admin, finance, finishing, dan mode View-As wajib senyap. Jadwal wajib menghormati hari pilihan dan kalender Libur, maksimal sekali per tanggal+revisi, mengantre tanpa memotong voice note, serta menyiapkan MP3 secara fail-closed sebelum konfigurasi disimpan. File audio wajib berada di `voice-messages/` agar ikut backup dan tidak boleh dihapus otomatis. Perubahan endpoint, scheduler, kalender, role, reload/update, atau antrean audio wajib menjalankan `tests/tv-announcement-contract.test.js` dan `tests/announcement-schedule.test.php`. Uji bunyi nyata pada TV hanya boleh dengan izin eksplisit pemilik.
17. Kontrak performa dashboard wajib dipertahankan: GET identik harus memakai single-flight, event SSE yang menyentuh jobs/stats harus melalui debounce gabungan, pembuatan TTS voice wajib lewat worker `dashboard-voice-tts.service`, dan rekaman mikrofon wajib diunggah sebagai multipart biner (bukan base64). Dilarang mengembalikan unduhan TTS eksternal ke request PHP-FPM. Perubahan pada kontrak ini wajib menjalankan `tests/dashboard-request-coordinator.test.js`, `tests/voice-queue-contract.test.js`, health worker TTS, dan memastikan slowlog PHP-FPM tetap aktif.
18. Kartu detail Nota wajib memberi respons visual sebelum request jaringan. Setelah data utama Nota diterima, HTML kartu wajib dirender tanpa menunggu voucher, bukti status, pembayaran, media tambahan, atau snapshot DXF; semuanya harus mengisi bagian masing-masing secara asinkron sesudah render. Scan fiber harus single-flight dan hasil kosong wajib dianggap sebagai snapshot valid agar nota tanpa DXF tidak memindai ulang seluruh folder. Perubahan alur detail/fiber wajib menjalankan `tests/job-detail-performance-contract.test.js`.
19. Startup Dashboard hanya boleh menahan splash untuk state rentang DB dan data ringkasan. Dilarang memuat seluruh detail Nota pada startup, polling, atau event SSE. Daftar wajib lazy-load per status/tanggal/scope dan detail lengkap hanya per ID. Filter waktu hanya boleh memangkas histori `SELESAI`; seluruh job aktif wajib tetap terlihat walau lebih tua dari rentang. Query status/rentang wajib memakai indeks dan perubahan kontrak ini wajib menjalankan `tests/dashboard-lazy-loading-contract.test.js`.
20. Setiap pembuatan atau perubahan tombol input gambar/foto pada UI web wajib memakai skill global `system-image-picker`. Gunakan chooser bawaan sistem seperti `+ Bukti Transaksi` Cashflow; jangan membuat menu Kamera/Galeri di dalam halaman kecuali pengguna meminta kamera langsung, galeri langsung, atau menyetujui fallback.
21. Dashboard dan panel kerja seperti Pengaturan harus memakai lebar dan tinggi area layar secara proporsional sesuai `antislop-layoutmobile`. Gunakan ruang desktop untuk kolom yang relevan, susun ulang di layar sempit, dan pastikan tab serta tombol tutup tetap terjangkau ketika isi panjang bergulir. Uji layar lebar, HP tegak dan mendatar, serta jendela pendek dan pembesaran teks. Dialog konfirmasi tetap mengikuti ukuran isinya.

Jika aturan ini bertentangan dengan permintaan perubahan biasa, keselamatan data keuangan menang dan perubahan harus dihentikan untuk dikonfirmasi.

## Deployment Dashboard Job

- Kode kerja berada di `/home/barokah/job-new`. Situs `https://job.barokahcncmadura.my.id` memakai `/srv/bcm-job`. Untuk perbaikan aplikasi yang diminta langsung berlaku, lanjutkan sampai deployment dan verifikasi produksi, kecuali pemilik membatasi pekerjaan pada lokal atau pratinjau.
- Jalankan pengujian sesuai perubahan. Bandingkan berkas tujuan dengan versi dasar dan lindungi perubahan lain di produksi. Cadangkan berkas yang akan diganti di luar direktori web. Pasang hanya berkas terkait, pertahankan kepemilikan dan izin yang sesuai, lalu perbarui referensi HTML setelah aset berversi tersedia. Jangan menyalin seluruh repositori.
- Di server BCM, gunakan `~/.local/share/job-release/client DIREKTORI_RILIS` untuk rilis frontend tanpa prompt. Klien memanggil `sudo -n /usr/local/sbin/bcm-job-release` dengan paket melalui stdin. Ikuti format paket di `plugins/job-dashboard-bcm/skills/job-fullstack/references/operasional.md`. Pemasang mencadangkan berkas dan mencatat LogUpdate. Jangan menulis log kedua. Izin ini hanya untuk rilis Dashboard Job yang diminta. Perubahan backend umum dan konfigurasi server tetap memerlukan otorisasi terpisah.
- Gunakan autentikasi sudo interaktif bila diperlukan. Jangan menyimpan kata sandi di aturan, memori, skrip, log, atau Git.
- Cocokkan checksum berkas terpasang dengan hasil pengujian. Periksa layanan dan timer terkait, lalu verifikasi aset dari domain publik serta perilaku halaman sejauh akses mengizinkan. Hormati autentikasi. Laporkan batas verifikasi dan bedakan hasil lokal, terpasang, dan terverifikasi di situs. Jika deployment terhambat, jelaskan penyebabnya sebelum menyatakan pekerjaan selesai.

### Pembaruan setiap rilis Job

- Setiap deploy perubahan aplikasi wajib memberi versi rilis baru yang sama di `VERSION`, `package.json`, atribut `data-release` HTML dan referensi aset yang berubah. Catat perubahan yang benar-benar dipasang di `CHANGELOG.md`. Jangan ikut merilis pekerjaan lokal lain.
- Setelah memverifikasi checksum terpasang, tulis satu entri per rilis di `Dashboard_BCM.LogUpdate` melalui jalur admin yang sah. Cek kembali entri terbaru, versi publik `/version.php`, HTML dan aset. Mengubah berkas Markdown saja tidak mengisi Log Pembaruan admin.
- Uji tab versi lama, kembali dari latar, tombol mengambang **Pembaruan tersedia**, Refresh dengan re-arm audio TV, dan keterjangkauan Log Pembaruan admin di layar pendek. Versi yang sama tidak boleh terus meminta refresh. Jalankan `node tests/dashboard-release.test.js` beserta kontrak terkait.
- Untuk deploy yang sudah diminta, cek hak tulis dan sesi sudo lebih dulu. Kelompokkan instalasi dalam satu sesi autentikasi terminal. Jika akses terhambat, siapkan perintah sekali jalan yang memeriksa versi dasar, membuat cadangan, memasang dan memverifikasi rilis. Jangan minta sandi lewat chat, menyimpannya, atau melonggarkan izin. Laporkan versi yang masih aktif dan langkah yang terhambat.

## Preferensi pemilik untuk Nota Premium

Jika pemilik meminta **Nota Premium**, gunakan template **Nota Premium** bawaan aplikasi **Job** (`nota_premium` di `index.html`). Berikan hasilnya dalam bentuk PDF atau gambar. Jika diminta mengirim lewat WhatsApp, kirim dokumennya sebagai lampiran.

<!-- antislop:start -->
## antislop

Untuk pekerjaan UI, teks, aksesibilitas, layout mobile, atau komentar kode, baca skill global `antislop` sebagai aturan inti lalu skill yang sesuai:

- UI/visual: `antislop-ui`
- Teks/copy: `antislop-copywriting`
- Aksesibilitas: `antislop-human`
- Layout mobile: `antislop-layoutmobile`
- Komentar kode: `antislop-code`
- Kalender periode mengikuti `antislop-kalender`. Gunakan satu kalender Pilih periode dengan dua ketukan dan sorotan rentang inklusif. Pertahankan tanggal tunggal dan tenggat yang berbeda fungsi.

Sebelum mulai, ikuti bagian "Two Usage Modes" pada skill inti. Urutan penentuan mode: instruksi sesi, preferensi global, lalu tanyakan pengguna. Umumkan mode beserta sumbernya sebelum edit pertama. Jalankan Delivery Gate sebelum handoff.
<!-- antislop:end -->
