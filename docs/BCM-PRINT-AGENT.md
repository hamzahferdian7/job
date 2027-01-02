# BCM Print Agent

BCM Print Agent menghubungkan Job Dashboard di server dengan printer USB yang
terpasang pada komputer Windows kantor. Komputer printer hanya membuat koneksi
keluar melalui HTTPS; tidak ada port Windows yang perlu dibuka.

## Lokasi Paket

Buka folder **BCM Print Agent** di FiberData dari File Explorer. Alamat jaringan
langsungnya `\\192.168.1.254\FiberData\BCM Print Agent`. Jika FiberData sudah
dipetakan sebagai drive, buka folder yang sama lewat huruf drive di komputer itu.

Installer harus membaca file paket dari folder tempat BAT dijalankan. Gunakan
path relatif ke installer untuk file paket, lalu pakai `%LOCALAPPDATA%\BCM Print Agent`
untuk runtime dan pintasan Startup. Jangan mewajibkan huruf drive tertentu.

## Instalasi Pertama

1. Hubungkan printer USB. Di **Settings > Printers & scanners**, jadikan
   printer tujuan sebagai default dan pastikan **Print test page** berhasil.
2. Klik dua kali `INSTALL DAN JALANKAN.bat` dari folder paket.
3. Jika token belum tersimpan di akun Windows ini, masukkan token aktivasi yang
   diberikan secara privat oleh admin Job. Paket FiberData tidak berisi token.
4. Tunggu pemeriksaan koneksi Dashboard, Edge, SumatraPDF, dan printer. Installer
   mencoba memasang Python 3.12 dan SumatraPDF lewat `winget` jika diperlukan.
5. Pastikan agent menampilkan **TERHUBUNG** dan nama printer yang benar.

Installer menyimpan runtime di `%LOCALAPPDATA%\BCM Print Agent` dan memasang
dua pintasan di folder Startup Windows. Tekan **Win+R**, ketik `shell:startup`,
lalu periksa **BCM Print Agent** dan **BCM Print Agent Watchdog**.

Setelah komputer dinyalakan ulang dan akun pemasang masuk ke Windows, agent
mulai dalam keadaan diminimalkan dan watchdog berjalan di latar belakang.
Keduanya memakai file lokal sehingga FiberData tidak perlu tersambung untuk
startup. Printer dan koneksi ke Dashboard diperlukan untuk mencetak.

## Cara Mencetak

1. Buka detail Job pada Dashboard.
2. Klik **Cetak**.
3. Pilih jenis dokumen, template, printer, dan jumlah salinan.
4. Klik **Kirim ke Printer Kantor**.
5. Kartu proses otomatis muncul hanya pada browser/perangkat yang mengirim cetak.
   Kartu menampilkan tahap menunggu, diterima komputer, sedang mencetak, dan selesai.
6. Setelah selesai, kartu menampilkan **Proses cetak selesai. Silakan ambil di
   printer.** Tekan tombol `×` untuk menutup kartu.

Tombol `×` juga tersedia ketika kartu masih menunggu, mencetak, atau menampilkan
error. Pada status aktif tombol itu hanya menyembunyikan kartu dan tidak
membatalkan cetak; kartu akan muncul kembali saat proses berubah menjadi selesai.

Animasi printer dan kertas bergerak selama tahap `Sedang mencetak`. Persentase
yang tampil adalah progres tahap yang diketahui Dashboard, bukan perkiraan jumlah
halaman atau bukti kondisi fisik kertas. Garis bergerak mulus menuju tahap baru
selama 3,2 detik tanpa efek kilau atau kedipan. Elemen progres dipertahankan
berdasarkan ID cetak saat SSE masuk agar animasinya tidak dimulai ulang.

Jika Windows mendeteksi kertas habis/salah masuk, kertas macet, printer offline,
penutup terbuka, tinta habis, atau antrean dijeda, kartu perangkat pengirim berubah
menjadi **Periksa printer** dan menampilkan penyebabnya. Agent tetap menunggu agar
proses dapat dilanjutkan setelah masalah diperbaiki. Bila tidak pulih sampai batas
waktu, antrean berubah menjadi **Gagal**.

Agent versi 1.3.2 membaca status dari `Get-Printer`, WMI, dan .NET PrintQueue.
Job yang hilang dari antrean Windows belum langsung dianggap selesai: printer
harus tetap terdeteksi sehat selama 12 detik. Jika paper-out muncul pada masa ini,
verifikasi selesai dibatalkan dan kartu tetap menampilkan error sampai printer pulih.

Tombol **Riwayat Proses** pada setiap antrean menampilkan waktu dokumen masuk,
diambil komputer, dikirim ke spooler, selesai, gagal, atau kartunya ditutup. Badge
menu **Printer** tetap menghitung hasil selesai yang kartunya belum ditutup.

Tombol **Cetak dari perangkat ini** tetap tersedia sebagai fallback browser.

Sales Quotation yang sudah disimpan memakai alur yang sama: buka detail SQ,
klik **Cetak**, lalu pilih **Kirim ke Printer Kantor** atau fallback lokal.
Admin dapat mencetak semua SQ; sales hanya dapat mencetak SQ miliknya.

Menu **Printer** pada header hanya tampil untuk admin. Hak role lain untuk
mencetak dari detail Job/SQ tetap mengikuti aturan dokumennya masing-masing.
Tombol tersebut berwarna hijau penuh ketika agent online dan merah penuh ketika
agent offline, sehingga kondisi printer terlihat tanpa membuka panel.

Jika role selain admin mengirim cetak saat agent offline, antrean tetap disimpan
dan kartu pada perangkat pengirim menampilkan **Tunggu Print Agent dihidupkan
oleh admin**. Dashboard admin menerima kartu permintaan yang menyebut nama
pencetak dan dokumennya. Jika watchdog tersedia, admin dapat menekan **Hidupkan
Printer** langsung dari kartu; permintaan menghilang setelah agent mengambil
antrean atau antrean dibatalkan.

## Kontrol Jarak Jauh Admin

Setelah paket versi 1.3.0 atau lebih baru dijalankan sekali melalui `INSTALL DAN
JALANKAN.bat`, watchdog tersembunyi tetap aktif ketika jendela Print Agent
ditutup. Watchdog hanya membuat koneksi HTTPS keluar dan tidak membuka port
komputer kantor.

- Saat agent offline tetapi watchdog aktif, admin dapat menekan **Bangunkan
  Agent** pada menu **Printer**.
- Admin dapat menekan **Perbarui Agent** untuk menyiapkan paket server,
  mengunduh file terbaru, memverifikasi SHA-256, mengganti source lokal secara
  atomik, lalu membuka agent kembali.
- Jika versi agent lebih lama dari paket server, tombol **Printer** memakai
  warna hijau-kuning saat online atau merah-kuning saat offline tanpa teks versi
  agar header tetap ringkas. Kartu **Printer Kantor** tetap menampilkan
  **Pembaruan Print Agent tersedia** dan tombol **Perbarui Agent ke v...**.
  Penanda kuning hilang otomatis setelah heartbeat melaporkan versi terbaru.
- Jika watchdog juga offline, tombol remote tidak digunakan dan Dashboard
  meminta operator menjalankan `INSTALL DAN JALANKAN.bat` sekali di komputer
  kantor.
- Menutup jendela Print Agent tidak mematikan watchdog. Log kontrol berada di
  `%LOCALAPPDATA%\BCM Print Agent\bcm-print-agent-watchdog.log`.

## Arti Status

| Status Dashboard | Arti operasional |
| --- | --- |
| Menunggu printer | Snapshot aman tersimpan di database dan menunggu agent. |
| Diambil komputer | Agent telah mengunci job agar tidak diambil dua kali. |
| Sedang mencetak | PDF telah dibuat dan sedang dikirim/dipantau di spooler. |
| Selesai | Proses pada Print Agent selesai; pengguna dipersilakan mengambil hasil di printer. |
| Selesai · ditutup | Pengguna menutup kartu proses pada Dashboard. |
| Gagal | Agent berhenti fail-closed dan menampilkan penyebab. |
| Dibatalkan | Job belum aktif dan dibatalkan dari Dashboard. |

Driver printer USB umumnya hanya dapat memastikan proses pada Windows Print
Spooler sudah selesai. Karena itu Dashboard tidak menyatakan kertas benar-benar
keluar dan tidak meminta konfirmasi kondisi fisik kertas.

## Hak Akses

API mengulang aturan role, bukan hanya mempercayai tombol browser:

- Admin dapat mencetak seluruh dokumen Job.
- Sales hanya dapat mencetak Nota miliknya.
- Produksi hanya dapat mencetak Gambar Teknik pada tahap produksi.
- Finishing hanya dapat mencetak Checklist QC pada tahapnya.
- Saat Job `SIAP_JEMPUT`, role Dashboard dapat mencetak Surat Jalan.
- Quotation hanya dapat dicetak admin atau sales pemiliknya.
- Dokumen Job dengan harga baris yang belum lengkap ditolak server.

## Keamanan dan Ketahanan

- Token agent terpisah dari akun pengguna.
- Database hanya menyimpan SHA-256 token.
- Token asli berada pada `.bcm-print-agent-token` dan dipasang dengan ACL Windows.
- HTML dibersihkan dari script, iframe, form, handler event, dan URL JavaScript.
- Checksum snapshot diverifikasi sebelum PDF dibuat.
- Claim database atomik mencegah dua agent mengambil job yang sama.
- Hasil callback disimpan lokal bila koneksi putus; agent tidak mengambil job baru
  sampai hasil sebelumnya berhasil disinkronkan.
- Retry cetak gagal harus dikonfirmasi karena hasil sebelumnya mungkin sudah
  sempat keluar dari printer.
- Tabel antrean berada di database `Dashboard_BCM`, sehingga ikut backup database
  wajib yang telah ada. Token pada folder Fiber ikut backup folder Fiber.

## Troubleshooting

### Status online/offline

- Agent mengirim absen ringan setiap 1 detik tanpa mengirim ulang daftar printer.
- Jika aplikasi ditutup melalui tombol **Tutup**, status offline dikirim langsung.
- Jika proses dipaksa mati atau crash, Dashboard menandainya offline setelah sekitar
  5 detik tanpa absen.
- Selama menu **Printer** terbuka, Dashboard memeriksa status perangkat setiap 1
  detik dan hanya merender ulang panel bila status benar-benar berubah.

### Agent menunjukkan TERPUTUS

- Pastikan komputer mempunyai internet dan dapat membuka Job Dashboard.
- Jalankan kembali `INSTALL DAN JALANKAN.bat` dari folder **BCM Print Agent** di FiberData.
- Installer menampilkan penyebab pemeriksaan secara langsung; foto pesan lengkap
  tersebut bila masih gagal sebelum jendela agent terbuka.
- Klik **Buka Log** pada agent.

### Installer menampilkan HTTP 401 dengan halaman Nginx

- Periksa aturan `bcm_job_print_machine_route` di konfigurasi Nginx Job.
  Permintaan mesin yang sesuai harus sampai ke PHP untuk validasi token agent.
- Uji `GET /japi/print-agent.php?agent=1&action=health` lewat domain Job.
  Token agent yang sah menghasilkan HTTP 200. Token salah dengan format benar
  menghasilkan HTTP 401 dalam JSON. Uji ini tidak membuat antrean cetak.
- Periksa juga bahwa aksi Dashboard pada endpoint yang sama tetap meminta
  autentikasi Dashboard.

### Dashboard menolak token aktivasi

Jalankan kembali installer dari FiberData. Jika API menyatakan token lama tidak
valid, installer meminta token Printer Kantor secara tersembunyi dan
memeriksanya sebelum mengganti token lama. Admin server mengambil token dari
folder paket privat di server dan menyerahkannya langsung kepada operator.

### Printer tidak ditemukan

- Pastikan printer tampil di **Printers & scanners** dan dapat mencetak test page.
- Jadikan printer sebagai default Windows.
- Klik **Printer** pada agent.
- Jalankan `bcm_print_agent.ps1 -Check` dari PowerShell untuk pemeriksaan tanpa
  menjalankan worker bila teknisi membutuhkan diagnosis ulang.
- Jangan mengubah nama printer Windows saat masih ada antrean untuk nama lama.

### Access denied pada `.bcm-print-agent-token`

- Masuk ke akun Windows yang memasang Print Agent.
- Minta admin memeriksa akses token lokal bila Windows tetap menolak. Token yang
  sudah ada dipakai kembali saat installer dijalankan ulang.

### SumatraPDF belum terpasang

- Jalankan installer ketika internet aktif.
- Jika `winget` tidak tersedia, pasang SumatraPDF secara manual lalu jalankan
  installer lagi.

### Python diarahkan ke Microsoft Store

- Gunakan paket terbaru di folder **BCM Print Agent** di FiberData.
- Alias `python.exe` bawaan Windows akan ditolak bila bukan runtime Python asli;
  installer kemudian memasang Python 3.12 otomatis melalui `winget`.
- Tidak perlu membuka Microsoft Store atau mengubah alias secara manual.

### Dokumen gagal atau terpotong

- Periksa ukuran kertas dan margin pada preferensi driver printer.
- Buka log di `%LOCALAPPDATA%\BCM Print Agent\bcm-print-agent.log`.
- Dari menu Cetak Dashboard, baca pesan merah dan gunakan **Coba Lagi** hanya
  setelah memastikan printer tidak mengeluarkan salinan sebelumnya.

## Update

Untuk memasang atau memperbaiki Startup Windows, jalankan kembali
`INSTALL DAN JALANKAN.bat` dari folder **BCM Print Agent** di FiberData. Pembaruan runtime
tersedia melalui **Printer > Perbarui Agent ke v...** saat watchdog online dan
Dashboard menawarkan versi baru. Setelan printer dan token lokal dipakai
kembali saat instalasi ulang.
