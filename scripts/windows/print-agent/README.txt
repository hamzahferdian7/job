BCM PRINT AGENT - CARA PAKAI

1. Pastikan printer USB sudah terpasang dan bisa Test Page dari Windows.
2. Klik dua kali "INSTALL DAN JALANKAN.bat".
3. Izinkan instalasi Python/SumatraPDF bila Windows meminta izin.
4. Installer akan memeriksa token, HTTPS, Edge, printer default, dan koneksi dashboard.
5. Installer menyalin BCM Print Agent.vbs ke Startup Windows dan memverifikasi salinannya.
6. Pastikan status aplikasi menjadi TERHUBUNG.
7. Buka Job Dashboard lalu pilih Cetak > Kirim ke Printer Kantor.

Caption troubleshooting: bila status merah, klik Buka Log pada aplikasi.
Lokasi aplikasi lokal: %LOCALAPPDATA%\BCM Print Agent
Lokasi startup: buka Run, ketik shell:startup, lalu pastikan BCM Print Agent.vbs ada.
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
