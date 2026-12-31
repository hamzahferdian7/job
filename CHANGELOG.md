# Log Pembaruan Dashboard BCM

## Belum dirilis

- Backup PC kantor menata folder Google Drive per aplikasi. SQL dijadwalkan setiap 12 jam, source diperiksa setiap 5 menit, dan media baru atau berubah dikirim dalam format asli.
- Backup source, konfigurasi, integrasi, dan media manual memakai ZIP tanpa kata sandi. Arsip lama masih dapat dipulihkan. Paket WhatsApp mencakup gateway, dashboard, dan konfigurasi untuk pemulihan.
- Backup & Cloud menunjukkan keberhasilan setelah ukuran dan checksum file diverifikasi di Google Drive.

- Konfirmasi WhatsApp seperti SETUJU, oke setuju, dan STJ mengirim desain ke grup produksi dan menaikkan Nota ke Convert SVG ke DXF. Setelah itu pelanggan mendapat balasan “Baik, kami masukkan ke Antrian cutting”.
- Bot WhatsApp mengirim SVG sebagai dokumen dan mempertahankan file asli.
- Browser TV yang tidak meneruskan cookie login tetap dapat membuka Dashboard Produksi, menerima pembaruan langsung, dan memuat voice note dengan token sesi.
- Bot WhatsApp mendukung penarikan pesan Nota dua arah. Paket desain, produksi dan pelanggan mengikuti tahap Nota, sementara pesan yang ditarik tetap tercatat di riwayat chat.
- Antrean WhatsApp menampilkan pratinjau foto dan tombol unduh lampiran.
- WA Sales menyimpan nomor tujuan titipan per sesi. Saat sesi pemilik offline, WA Utama menitipkan foto QC ke sales pemilik Nota untuk diteruskan ke grup produksi.
- Caption foto QC titipan ke grup tetap utuh. Instruksi penerusan menyusul sebagai chat teks terpisah.
- Surat Penawaran menampilkan alasan saat gateway gagal dan meminta pemeriksaan chat jika WhatsApp belum mengonfirmasi pengiriman.

## 2.34.25

31 Desember 2026

### Sesi Dashboard TV

- Setelah masuk di TV, sesi diperbarui otomatis saat TV menyala kembali dan sebelum token habis. Keluar atau Ganti Akun mencabut kunci pembaruan TV. Akses jaringan tetap diperiksa dan mode layar besar di komputer tidak memperpanjang sesi.

## 2.34.24

31 Desember 2026

### Akses desain dan foto referensi pada TV

- Detail Nota dapat memakai sesi Dashboard saat browser tidak mengirim cookie. Foto referensi yang gagal dimuat dicoba sekali lagi dengan token sesi. Validasi akun dan pembatasan jaringan tetap berlaku.

## 2.34.23

31 Desember 2026

### Pertahankan sesi TV saat membuka detail Nota

- Dashboard memeriksa sesi utama ketika akses lampiran ditolak. Kegagalan satu permintaan tidak lagi langsung mengeluarkan pengguna. Sesi kedaluwarsa dan pembatasan jaringan tetap berlaku.

## 2.34.16

6 Desember 2026

### Undo WhatsApp dan Pembaruan Alur Job

- Undo WhatsApp aktif untuk Draft Desain ke grup dan Joko, Ditinjau Pelanggan, Kirim ke Produksi, dan Siap Jemput. Menurunkan status membatalkan antrean dan mencoba menarik pesan. Hapus untuk semua orang dapat memundurkan Nota jika tahap dan revisinya masih aktif. Hasil per pesan tampil di Riwayat Status dan Antrean WA.
- WA Intake menampung rincian permintaan WhatsApp untuk ditinjau sales sebelum dibuat menjadi Penawaran.
- Editor crop referensi dapat menambahkan teks, menggesernya, dan mengubah ukuran dengan cubit di HP. Kursor desktop kembali memakai kursor sistem selama dialog crop terbuka.
- Judul dan tombol aksi Penawaran tetap terjangkau saat isi formulir bergulir di layar pendek.
- Daftar Nota aktif tetap terlihat di luar rentang histori. Galeri memakai thumbnail dan pemindaian DXF dibatasi ke penyimpanan lokal.
- Ringkasan komisi Asisten Sales dan histori pencairan diperjelas. Rekonsiliasi BRImo menambahkan penanganan setoran Mitra, dan akses cetak Nota dari akun finishing mengikuti tahap pekerjaan.
- Backup media menggunakan jadwal malam dan memeriksa keberhasilan cadangan sebelum menghitung slot harian sebagai selesai.

## 2.34.15

29 November 2026

### Login Passkey dan Pembaruan Alur Kerja

- Layar login menyediakan ikon sidik jari di samping tombol Masuk dengan kata sandi. Passkey dapat didaftarkan dan dicabut dari Profil Saya. Pemulihan admin memakai OTP email setelah SMTP pengirim dikonfigurasi.
- Persetujuan desain pelanggan, notifikasi, dan pengiriman ke produksi ditangani dalam satu alur. Dokumen ukuran dengan referensi +Mal tersedia sebagai PDF foto 1:1.
- Pemilih foto memakai chooser bawaan perangkat. Editor crop referensi, gambar perspektif, dan pencatatan galeri sisa bahan diperbarui.
- Rekonsiliasi BRImo membedakan transfer keluar dari pembayaran pelanggan. Rekap komisi menampilkan status pencairan per periode.
- FFmpeg membuat video vertikal dari foto QC untuk Buffer dan Status WhatsApp. Source Remotion disimpan sebagai referensi renderer sebelumnya.
