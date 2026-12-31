# Aturan backup BCM ke Google Drive

Panduan untuk pemilik dan pengelola server Job. Pemeriksaan terakhir pada 29 Desember 2026. Semua waktu memakai WIB.

> **Google Drive belum terhubung.** Kedua timer lokal aktif. Salinan berkas berhasil, tetapi hasil database masih merah karena `Cashflow_BCM` belum ditemukan. Jangan menganggap cadangan lengkap sampai data tersebut ditemukan, unggahan terverifikasi dan uji pemulihan berhasil.

## 1. Mulai dari sini

1. **Pemilik** memilih akun Google milik usaha, mengaktifkan verifikasi dua langkah dan memastikan akses pemulihan akun tersedia. Siapkan ruang melebihi 18 GB untuk salinan awal beserta pertumbuhan dan versi lama. Periksa [ruang yang tersedia](https://one.google.com/storage).
2. **Pemilik dan pengelola** memastikan lokasi database serta lampiran Cashflow yang aktif. Jangan membuat database kosong untuk menghilangkan peringatan.
3. **Pengelola** menyiapkan akses API, pengiriman dari server dan pemeriksaan hasil sesuai bagian 4–6. Pemilik login dan memberi izin di halaman resmi Google.
4. **Pemilik** memeriksa folder tujuan dan meminta bukti uji pemulihan sebelum mengandalkan Drive. Simpan cadangan lokal selama seluruh proses.

Jalur yang disarankan adalah server BCM langsung ke Google Drive API. PC kantor dapat membuka Drive atau menyimpan salinan tambahan. PC tidak perlu menyala untuk jalur langsung setelah pengirim server terpasang.

## 2. Jadwal dan lokasi

| Pekerjaan | Jadwal WIB | Keadaan saat pemeriksaan |
|---|---|---|
| Database lokal | 00.05, 06.05, 12.05, 18.05 | Timer aktif. Hasil terakhir parsial |
| Berkas lokal, termasuk media, fiber, source, konfigurasi dan integrasi | Setiap hari 03.35 | Timer aktif. 9.200 berkas lolos verifikasi awal |
| Unggah database ke Drive | Usulan setelah setiap hasil lokal terverifikasi | Belum aktif |
| Unggah media baru atau berubah, source, konfigurasi dan integrasi | Usulan setelah snapshot harian terverifikasi | Belum aktif |
| Periksa antrean gagal | Usulan setiap 5 menit dengan jeda bertambah saat gagal berulang | Belum aktif |
| Uji pemulihan | Setiap bulan dan setelah perubahan besar | Pengelola menjadwalkan dan mencatat hasil |

Server menyimpan cadangan privat di `/var/backups/dashboard-bcm/`. Folder `db/YYYYMMDD-HHMMSS/` dan `files/YYYYMMDD-HHMMSS/` berisi `data/` dan `SHA256SUMS`. Baca `data/cakupan.txt` pada setiap cadangan database. Abaikan folder sementara. Timer menggunakan waktu server dan mengejar jadwal yang terlewat setelah boot.

Salinan berada pada disk yang sama dengan aplikasi. Pantau ruang bebas setiap hari. Skrip lokal berhenti jika ruang bebas kurang dari 40 GiB saat mulai. Jangan mengedit snapshot karena berkas yang sama dapat memakai hard link. Jangan menghapus riwayat secara otomatis. Bila ruang menipis, siapkan kapasitas tambahan dan laporkan kepada pemilik.

## 3. Susunan folder tujuan

Gunakan satu folder privat `Backup BCM` seperti pada pratinjau. Buat subfolder sesuai isi tiap aplikasi. Nama dan huruf besar-kecil harus konsisten.

```text
Backup BCM/
├── Job/
│   ├── SQL/
│   ├── Source/
│   ├── Config/
│   └── Media/
│       ├── designs/
│       ├── payment/
│       ├── audio/
│       ├── voice-messages/
│       ├── FIBER/
│       ├── _MANIFEST/
│       └── _VERSI_LAMA/
├── Toko/
├── Cashflow/
├── Mitra/
├── WhatsApp/
└── _Pemulihan-Lengkap/
    └── Manual/
```

| Folder | Isi yang wajib dipetakan |
|---|---|
| Job | Database Dashboard_BCM dan JobQueue, source, konfigurasi, desain, bukti bayar, audio, pesan suara dan seluruh fiber termasuk token perangkat |
| Toko | Database shop dan source toko, berikut konfigurasi terkait |
| Cashflow | Database Cashflow_BCM, source, konfigurasi, paket integrasi dan Media/attachments |
| Mitra | Database mitra, source, konfigurasi, paket integrasi dan media pengguna |
| WhatsApp | Database whatsapp bila memakai MySQL, snapshot konsisten whatsapp.sqlite dan login-sessions.sqlite yang aktif di server ini, gateway, dashboard, konfigurasi dan integrasi |
| _Pemulihan-Lengkap/Manual | Paket gabungan yang dibuat manual untuk pemulihan serentak |

- Gunakan `SQL/` untuk dump MySQL bertanggal, `Source/` untuk kode aplikasi, `Config/` untuk konfigurasi privat dan `Integrations/` untuk paket integrasi termasuk snapshot SQLite WhatsApp. Pisahkan secret dari arsip source. Sertakan checksum SHA-256 untuk SQL dan arsip. Contoh nama berkas adalah `backup_Job_2026-12-29_180500.sql`.
- Pertahankan nama dan susunan asli file dalam `Media/`. Contohnya, desain di server masuk ke `Job/Media/designs/` dan folder fiber ke `Job/Media/FIBER/`.
- Sebelum memperbarui file dengan nama sama, pastikan versi sebelumnya dapat dipulihkan. Simpan versi berbeda di `Media/_VERSI_LAMA/<sha256>/<jalur-asli>`. Perbarui `Media/_MANIFEST/latest-media-index.json` hanya sesudah semua file yang dirujuk terverifikasi.
- Hanya tambah atau perbarui lewat Drive API. Penghapusan lokal tidak boleh menghapus riwayat Drive. Jangan memakai sinkronisasi cermin yang meneruskan penghapusan.

## 4. Menyiapkan Google Cloud dan OAuth

Langkah ini memerlukan akun Google pemilik. Gunakan proyek lama yang sesuai jika sudah ada agar akses file lama tetap terjaga.

1. Buka [Google Cloud Console](https://console.cloud.google.com/projectcreate). Pilih proyek yang sesuai atau buat proyek bernama **Backup BCM**. Pastikan proyek itu terpilih pada bilah atas.
2. Buka [Google Drive API](https://console.cloud.google.com/apis/library/drive.googleapis.com) dan pilih **Enable** atau **Aktifkan**.
3. Buka **Google Auth Platform → Branding**. Jika diminta, pilih **Get started**. Isi nama aplikasi, email dukungan dan email kontak yang dipantau.
4. Di **Audience**, pilih **External** untuk Gmail biasa. Untuk organisasi Google Workspace, gunakan **Internal** bila semua pengguna berasal dari organisasi yang sama dan opsi tersedia. Saat menguji aplikasi External, masukkan akun tujuan ke **Test users**.
5. Di **Data Access → Add or remove scopes**, pilih hanya `https://www.googleapis.com/auth/drive.file`. Izin ini membatasi akses ke file yang dibuat atau dipilih untuk aplikasi. Jangan memberi akses seluruh Drive.
6. Di **Clients → Create client**, pilih **Web application**. Gunakan nama **BCM Job Backup**. Tambahkan alamat berikut persis pada **Authorized redirect URIs**, lalu simpan.

   ```text
   https://job.barokahcncmadura.my.id/gdrive-callback.php
   ```

7. Simpan Client ID dan Client Secret di tempat privat. Masukkan melalui sarana admin yang aman. Jangan mengirim kata sandi, OTP, kode otorisasi, token, JSON kredensial atau Client Secret melalui chat, tangkapan layar, log atau Git.
8. Setelah uji berhasil, untuk aplikasi External selesaikan persyaratan Google dan pilih **Publish app** agar berstatus **In production**. Saat masih **Testing**, refresh token dengan izin Drive dapat kedaluwarsa setelah tujuh hari. Periksa ulang akses setelah perubahan status.

Rujukan Google untuk [layar persetujuan](https://developers.google.com/workspace/guides/configure-oauth-consent), [pembuatan klien](https://developers.google.com/workspace/guides/create-credentials), [izin Drive](https://developers.google.com/workspace/drive/api/guides/api-specific-auth) dan [masa berlaku token](https://developers.google.com/identity/protocols/oauth2#expiration).

## 5. Menghubungkan aplikasi dengan aman

Bagian ini untuk pengelola server. Tombol OAuth dapat tersembunyi di panel operasional. Gunakan sesi admin resmi melalui HTTPS. Jangan menaruh secret dalam URL, perintah terminal atau riwayat browser.

1. Periksa akses callback, validasi sesi dan perlindungan permintaan OAuth sebelum membuka alur login. Pastikan parameter `state` acak terikat sesi dan diperiksa saat kembali dari Google. Jika belum tersedia, perbaiki dahulu. Tinjau juga perilaku callback lama yang dapat menyalin token ke konfigurasi Cashflow bila file tujuannya ada. Pastikan akses tersebut memang diizinkan.
2. Konfigurasi aplikasi memakai `/srv/bcm-job/gdrive-oauth.json` untuk kredensial dan token, serta `/srv/bcm-job/gdrive-config.json` untuk pengaturan tujuan. Keduanya belum ditemukan saat pemeriksaan. Siapkan melalui admin server dengan pemilik dan grup layanan yang tepat, mode `0660` dan akses HTTP langsung ditolak. Pastikan layanan bisa menulis pembaruan token tanpa membuka izin seluruh direktori web.
3. Gunakan operasi admin berikut pada `/japi/backup.php`. Periksa respons setiap tahap. Jika konfigurasi tidak tersimpan, hentikan dan perbaiki hak akses.

| Urutan | Metode dan parameter | Tindakan |
|---|---|---|
| 1 | POST `?gdrive=oauth-config` | Simpan `client_id` dan `client_secret` melalui formulir admin privat |
| 2 | GET `?gdrive=oauth-config` | Pastikan `hasCredentials` bernilai benar |
| 3 | GET `?gdrive=oauth-url` | Buka URL persetujuan Google pada sesi yang sama. Pemilik memilih akun tujuan dan mengizinkan akses offline |
| 4 | POST `?gdrive=settings` | Atur `folderId` dan `enabled` setelah memastikan tujuan benar |
| 5 | POST `?gdrive=test` | Periksa respons kapasitas akun dan ruang bebas |
| 6 | GET `?gdrive=settings` | Periksa kembali pengaturan yang tersimpan tanpa menampilkan token |

4. Pastikan refresh token tersedia untuk proses otomatis. Callback lama dapat mengaktifkan pengaturan Drive segera setelah login. Siapkan tujuan uji privat sebelum menghubungkan dan jangan menjalankan pengiriman massal sampai jalur benar.
5. `folderId` menunjuk induk yang dapat diakses aplikasi. Dengan izin `drive.file`, memasukkan ID folder sembarang belum tentu memberi akses. Gunakan folder yang dibuat aplikasi atau dipilih melalui mekanisme Google yang didukung. Bila ID kosong, klien saat ini membuat folder dasar `Dashboard Barokah CNC Madura`. Pengirim PC kantor sudah menambahkan `Backup BCM` sendiri. Pastikan hasil akhirnya tidak bertingkat ganda seperti `Backup BCM/Backup BCM/`.

Panduan resmi untuk [OAuth aplikasi web dan akses offline](https://developers.google.com/identity/protocols/oauth2/web-server).

## 6. Mengaktifkan pengiriman dari server

**Login Google saja belum mengirim snapshot lokal.** Fitur lama di `/srv/bcm-job/japi/backup.php` membaca `/srv/bcm-job/backups/`. Timer lokal menulis ke `/var/backups/dashboard-bcm/`. Jangan mengandalkan `--sync-existing` untuk membaca folder timer lokal. Jangan menautkan direktori privat ke webroot.

Sebelum mengaktifkan pengiriman langsung, pengelola perlu memasang dan menguji pengirim yang memenuhi syarat berikut.

- Baca hanya snapshot selesai dan periksa `SHA256SUMS` serta `cakupan.txt`. Pisahkan hasil per aplikasi sesuai bagian 3. Saat ini `job.sql` menggabungkan beberapa database. Buat dump per aplikasi dari sumber yang sah atau dari hasil restore terisolasi. Jangan sekadar mengganti nama dump gabungan menjadi dump Job.
- Kirim data yang sudah valid meski aplikasi lain belum lengkap. Pertahankan status merah untuk bagian yang hilang dan hasil keseluruhan. Setiap kegagalan upload atau verifikasi harus menghasilkan kode keluar non-nol. Simpan antrean untuk dicoba lagi tanpa menggandakan file.
- Gunakan Drive API langsung. Setelah upload, baca kembali metadata berdasarkan ID file. Cocokkan ukuran dan `md5Checksum` untuk file biner sesuai klien saat ini. Saat uji pemulihan, cocokkan SHA-256 hasil unduh dengan manifest lokal. Status hijau memerlukan bukti seluruh cakupan wajib terverifikasi.
- Jalankan pengiriman setelah snapshot selesai dan cegah dua pengirim memproses antrean yang sama. Jangan mengubah jadwal atau mengganti kontrak backup yang ada tanpa persetujuan pemilik.

**Alternatif PC kantor.** Bila dipilih, ikuti [panduan pemasangan agen kantor](docs/BACKUP-RECOVERY.md#memasang-pc-kantor-dan-mengalihkan-produksi). Jalur ini memakai antrean privat server, SSH terbatas dan agen Windows yang memanggil Drive API. Rancangan agen memeriksa antrean setiap menit, scheduler setiap lima menit dan SQL setiap 12 jam. Jadwal ini terpisah dari timer lokal. Saat PC mati, pengiriman tertunda. Sesuaikan jalur lama dengan lokasi produksi sebelum mengaktifkan agen.

## 7. Pemeriksaan rutin dan pemulihan

Perintah berikut hanya membaca status. Gunakan terminal server dengan kewenangan yang sesuai. Jangan bagikan log mentah yang memuat informasi privat.

```bash
systemctl list-timers --all --full 'dashboard-backup-local*'
systemctl is-enabled dashboard-backup-local@{db,files}.timer
systemctl is-active dashboard-backup-local@{db,files}.timer
systemctl show dashboard-backup-local@{db,files}.service -p Id -p Result -p ExecMainStatus
sudo journalctl -u 'dashboard-backup-local@*.service' -n 30 --no-pager
df -h /var/backups
sudo ls -1 /var/backups/dashboard-bcm/{db,files}/
```

Untuk memeriksa snapshot, buka terminal admin di dalam folder bertanggal yang dipilih. Jalankan `sha256sum --quiet -c SHA256SUMS` dan pastikan kode keluar nol. Pada folder database, baca `cat data/cakupan.txt`. Timer aktif hanya membuktikan penjadwalan. Periksa juga waktu hasil, kelengkapan, kode keluar dan arsip aktual.

### Sebelum menyatakan Google Drive siap

- [ ] Unggah file uji tanpa informasi pribadi ke tujuan privat. Cocokkan akun, lokasi, ukuran dan checksum setelah unduh.
- [ ] Ubah file uji dan pastikan versi sebelumnya bisa dipulihkan. Hapus hanya salinan lokal file uji dan pastikan riwayat Drive tetap ada.
- [ ] Simulasikan kegagalan di lingkungan uji. Pastikan status merah, kode keluar non-nol dan percobaan ulang berhasil.
- [ ] Periksa satu siklus otomatis lengkap, termasuk pembaruan token tanpa login manual. Cocokkan semua aplikasi dengan daftar wajib di bagian 3.
- [ ] Pulihkan dari Drive ke lokasi uji terpisah. Impor SQL hanya ke MySQL kosong tanpa jaringan dan event scheduler. Bandingkan tabel serta sampel data. Jalankan `PRAGMA integrity_check` pada salinan SQLite. Buka sampel desain, bukti pembayaran, audio dan DXF secara privat.
- [ ] Catat tanggal, ID snapshot, cakupan, hasil verifikasi dan penguji. Jangan menyertakan isi data pelanggan. Ulangi uji setiap bulan.

| Gejala | Tindakan pertama |
|---|---|
| `CAKUPAN BELUM LENGKAP Cashflow_BCM` | Cari server database aktif dan lampirannya. Pertahankan hasil parsial dan status merah |
| `redirect_uri_mismatch` | Cocokkan HTTPS, domain dan jalur callback persis dengan bagian 4 |
| `invalid_grant` | Periksa status Testing, izin akun dan masa berlaku token. Ulangi persetujuan melalui admin |
| Folder tidak ditemukan atau akses ditolak | Periksa akun, izin aplikasi dan ID induk. Jangan memperluas izin seluruh Drive |
| Kuota habis atau checksum berbeda | Tahan status merah, lindungi salinan lokal, perbaiki kapasitas atau koneksi lalu ulangi dan verifikasi |
| Tes koneksi berhasil tetapi folder kosong | Periksa pengirim, antrean, lokasi snapshot dan jadwal pada bagian 6 |

Dokumen ini tidak memuat kredensial. Perubahan pengaturan produksi harus dicatat dan diuji sesuai [kontrak pemulihan BCM](docs/BACKUP-RECOVERY.md).
