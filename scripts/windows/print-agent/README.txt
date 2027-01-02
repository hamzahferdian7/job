BCM PRINT AGENT - CARA PAKAI

1. Hubungkan printer USB dan jadikan sebagai printer default Windows.
2. Buka Y:\BCM Print Agent dan klik dua kali "INSTALL DAN JALANKAN.bat".
3. Jika diminta, masukkan token aktivasi yang diberikan privat oleh admin Job.
4. Tunggu pemeriksaan, lalu pastikan aplikasi menampilkan TERHUBUNG.
5. Buka Job Dashboard lalu pilih Cetak > Kirim ke Printer Kantor.

Agent dan watchdog otomatis berjalan setelah akun pemasang masuk ke Windows.
Untuk memeriksa pintasan, tekan Win+R, ketik shell:startup, lalu cari
BCM Print Agent dan BCM Print Agent Watchdog.
Aplikasi memakai %LOCALAPPDATA%\BCM Print Agent saat drive Y: terputus.
Jika status merah, klik Buka Log pada aplikasi.

Status SELESAI berarti proses Print Agent selesai. Ambil hasil di printer;
kartu proses pada perangkat pengirim dapat ditutup dengan tombol silang.
Error seperti kertas habis, macet, atau printer offline akan tampil pada agent
dan kartu Dashboard. Perbaiki printer; proses akan dilanjutkan bila status pulih.

Versi 1.3.2 memasang watchdog tersembunyi dan absen ringan setiap 1 detik.
Jika agent ditutup normal status offline langsung dikirim; bila proses crash,
Dashboard mendeteksinya sekitar 5 detik. Sesudah BAT dijalankan sekali, admin
dapat memakai menu Printer di Dashboard untuk Bangunkan atau Perbarui Agent.
Jika watchdog ikut offline, jalankan BAT kembali secara manual.

Sebelum menyatakan selesai, agent membaca Get-Printer, WMI, dan .NET PrintQueue,
lalu memastikan status printer tetap sehat selama 12 detik. Kertas habis atau
macet tetap berstatus Sedang Mencetak/Periksa Printer sampai masalah dipulihkan.
