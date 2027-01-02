# Backup dan Recovery Dashboard BCM

Dokumen ini adalah runbook resmi. Gunakan bersama `AGENTS.md`. Tujuannya bukan hanya membuat file backup, tetapi membuktikan bahwa salinan lokal dan Google Drive benar-benar dapat dipakai ketika server rusak.

## Cakupan dan target

Pada jalur PC kantor, scheduler memeriksa backup setiap lima menit. Dump SQL per aplikasi dibuat setiap 12 jam. Source baru diarsipkan jika sidik isi berubah. Config dan paket Integrasi mengikuti jadwal masing-masing. Jadwal Media tetap mengatur arsip lokal penuh. Pengiriman media ke Drive berjalan secara incremental.

| Folder di bawah `Backup BCM/` | Cakupan |
|---|---|
| `Job/` | SQL `Dashboard_BCM` dan `JobQueue`, source, config, `designs/`, `payment/`, `audio/`, `voice-messages/`, serta Fiber termasuk paket dan token perangkat |
| `Toko/` | SQL `shop` dan source toko, dengan versi backend Job di inventaris |
| `Cashflow/` | SQL `Cashflow_BCM`, source, config, integrasi, dan lampiran |
| `Mitra/` | SQL `mitra`, source, config, integrasi, dan media pengguna |
| `WhatsApp/` | SQL `whatsapp`, source gateway dan dashboard, skema bawaan, paket integrasi, dan konfigurasi pemulihan |
| `_Pemulihan-Lengkap/Manual/` | Backup manual gabungan yang dibuat operator, untuk pemulihan serentak |

SQL disimpan sebagai `.sql` beserta checksum SHA-256. Arsip baru memakai ZIP tanpa kata sandi. Media incremental mempertahankan nama asli. Jika isi di path yang sama berubah, versi tambahan masuk ke `Media/_VERSI_LAMA/<sha256>/`, dengan path asli di bawahnya. Indeks pemulihan tiap aplikasi berada di `Media/_MANIFEST/latest-media-index.json` setelah file yang dirujuk terverifikasi. Penghapusan lokal tidak diteruskan ke Drive. Folder dan arsip dari jalur sebelumnya tetap bisa dipakai untuk restore.

Arsip config, dump database, serta bukti transfer bersifat privat. Gunakan folder Drive privat dengan akses terbatas, akun dengan verifikasi dua langkah, SSH dengan verifikasi host key, dan direktori kerja PC di luar partisi Drive. File secret di Linux tetap bermode `0660`. Arsip runtime dan kredensial dilarang masuk Git.

## Cadangan lokal tambahan server Job di /srv/bcm-job

Timer sistem `dashboard-backup-local@db.timer` berjalan pukul 00.05, 06.05, 12.05 dan 18.05 WIB. Timer `dashboard-backup-local@files.timer` berjalan pukul 03.35 WIB. Keduanya mengejar jadwal terlewat setelah boot. Jalur ini terpisah dari jadwal Dashboard dan tidak mengubah kontrak Drive. Jangan menganggap status lokal sebagai konfirmasi cloud.

Pasang `tools/bcm-local-backup.py` sebagai `/usr/local/sbin/bcm-local-backup` milik root mode 0755. Salin ketiga unit `systemd/dashboard-backup-local@*` ke `/etc/systemd/system/` mode 0644. Gunakan direktori root privat `/var/backups/dashboard-bcm` mode 0700. Pastikan lokasi aplikasi, pool PHP, kredensial tunnel dan database sesuai sebelum menjalankan sebagai root.

```bash
systemctl daemon-reload
systemctl enable --now dashboard-backup-local@{db,files}.timer
systemctl start dashboard-backup-local@{db,files}.service
systemctl list-timers --all 'dashboard-backup-local*'
journalctl -u 'dashboard-backup-local@*.service' -n 30
```

Periksa folder bertanggal terbaru di `db/` dan `files/`. Abaikan folder sementara. Jalankan `sha256sum -c SHA256SUMS` dari setiap folder bertanggal. Lihat `data/cakupan.txt` untuk daftar MySQL yang tersedia. Saat Cashflow_BCM tidak ditemukan, dump yang tersedia tetap disimpan dan service keluar gagal. Pastikan sumber Cashflow sebelum menyatakan lengkap. WhatsApp di server ini memakai SQLite. Salinan konsisten dibuat dari database aktif beserta transaksi WAL melalui API SQLite. Profil peramban aktif tidak disalin. Login ulang bila diperlukan.

Uji pemulihan dengan mengimpor `data/job.sql` hanya ke instans MySQL kosong terisolasi tanpa jaringan dan event scheduler. Periksa jumlah tabel. Salin SQLite ke lokasi uji dan jalankan `PRAGMA integrity_check`. Salin contoh media dari `data/srv/bcm-job/` dan fiber dari `data/home/barokah/fiber/` lalu cocokkan checksum. Lakukan setiap bulan. Jangan mengedit snapshot karena file identik memakai hard link. Cadangan mencakup source produksi, konfigurasi, integrasi dan kredensial privat. Jangan publikasikan folder tersebut. Pantau kapasitas disk. Proses berhenti di bawah 40 GiB ruang bebas dan tidak menghapus riwayat otomatis. Siapkan salinan luar server untuk risiko kerusakan disk.

## Memasang PC kantor dan mengalihkan produksi

1. Di server, pastikan PHP CLI dan PHP-FPM memuat ekstensi `zip` dan `curl`. Cocokkan folder aplikasi dengan proses produksi sebelum menjalankan scheduler. Default Cashflow dan Mitra berada di sebelah direktori Job. WhatsApp mendukung nama folder `whatsapp` dan `WhatsApp`. Jika berbeda, set `BACKUP_CASHFLOW_ROOT`, `BACKUP_MITRA_ROOT`, dan `BACKUP_WHATSAPP_ROOT` melalui override unit systemd. Unit pengguna WhatsApp, pengaturan akun, dan kredensial layanan yang dikenal masuk ke ZIP privat. Jalur khusus dapat diatur dengan `BACKUP_WHATSAPP_STATE_DIR`, `BACKUP_WHATSAPP_CREDENTIALS_DIR`, dan `BACKUP_WHATSAPP_NODE`. Cantumkan file layanan atau lingkungan tambahan melalui `BACKUP_WHATSAPP_CONFIG_FILES` dengan pemisah titik dua. Pastikan paket WhatsApp berisi `dashboard/server.cjs`, manifest dependensi, skema bawaan dan modul yang dijalankan. Profil browser aktif dan cache pesan WhatsApp dikecualikan. Sesi masuk ulang dengan QR.
2. Siapkan lokasi antrian privat di luar webroot, secara baku `/home/barokah/.job-backup-office`. Jika memakai `BACKUP_OFFICE_ROOT`, pasang nilai yang sama pada scheduler dan forced command. Sediakan kapasitas untuk antrean awal dan kegagalan koneksi. Pastikan server web menolak akses HTTP langsung ke `backups/` dan runtime lain. Operasikan file melalui endpoint backup yang sudah mengautentikasi admin. Beri pengguna PHP-FPM akses sesuai kontrak melalui grup atau ACL yang sudah dipakai pada direktori backup Job, tanpa membuka file secret.
3. Daftarkan public key khusus dari PC ke akun server yang menjalankan timer backup. Pada server, tambahkan key itu ke `authorized_keys` dengan opsi forced command berikut. Isi `<public-key-PC>` dengan public key yang benar. Kunci ini hanya dapat mendaftar dan mengambil file antrean serta melaporkan hasil.

   ```text
   restrict,command="/usr/bin/php /home/barokah/job/tools/backup-office-server.php" <public-key-PC>
   ```

4. Di Windows, siapkan PHP CLI dengan `curl` dan OpenSSH Client. Verifikasi host key server dan buat alias SSH khusus (misalnya `bcm-backup`). Siapkan staging privat dan salin `tools/backup-office-agent.php`, `app/Backup/GoogleDriveClient.php`, serta `app/Backup/GoogleDriveOAuth.php` dengan struktur folder yang sama. Sediakan JSON pengaturan Drive yang menunjuk folder induk yang dapat dibuka dari partisi Google Drive Desktop, dan JSON OAuth akun tujuan dengan izin file minimum. Pakai ACL Windows yang hanya memberi akses ke akun yang menjalankan tugas dan admin yang berwenang. Gunakan sertifikat CA tepercaya untuk PHP cURL.

   ```json
   {
     "sshHost": "bcm-backup",
     "sshExecutable": "C:/Windows/System32/OpenSSH/ssh.exe",
     "stagingDirectory": "C:/BCMBackup/staging",
     "oauthConfig": "C:/BCMBackup/private/gdrive-oauth.json",
     "driveConfig": "C:/BCMBackup/private/gdrive-config.json"
   }
   ```

5. Jalankan `php.exe C:/BCMBackup/tools/backup-office-agent.php C:/BCMBackup/private/agent.json` dari Task Scheduler setiap menit dengan akun Windows yang sama. Pilih aturan satu instans saja. Agent memeriksa SHA-256 file yang diterima. Hasil unggahan dilaporkan setelah API Drive mengonfirmasi ukuran dan checksum. Kegagalan mengembalikan exit non-zero dan file tetap mengantre. File yang sudah cocok di Drive tidak diunggah ulang saat konfirmasi sebelumnya terputus.
6. Pertahankan jalur lama selama pengujian. Pada tujuan uji yang privat, periksa transfer, verifikasi, retry, dan pemulihan ZIP. Buka `Backup BCM` dari partisi Drive di File Explorer. Setelah lulus, aktifkan timer produksi dengan skrip pemasangan, jalankan satu siklus, periksa health, lalu cocokkan lima folder aplikasi. Pastikan kegagalan yang sengaja disimulasikan menghasilkan status merah dan exit non-zero. Setelah status kembali hijau, jalankan `php japi/backup.php --publish-office-update` satu kali untuk mencatat rilis di Log Pembaruan aplikasi.

## Operasi harian

Lihat status timer:

```bash
systemctl --user list-timers 'dashboard-backup*' --all
systemctl --user status dashboard-backup-scheduler.timer --no-pager
systemctl --user status dashboard-backup-scheduler.service --no-pager
```

Lihat log terbaru:

```bash
journalctl --user -u dashboard-backup-scheduler.service -n 150 --no-pager
```

Lihat health machine-readable:

```bash
cd /home/barokah/job
php japi/backup.php --healthcheck
php tools/backup-watchdog.php
```

Di dashboard, buka `Pengaturan -> Backup & Cloud`. Pada mode produksi, status kuning "Arsip lokal siap diambil PC kantor" berarti artefak server sudah valid tetapi perjalanan ke Google Drive belum boleh dianggap selesai. Jalur aktif ditampilkan sebagai Server, PC kantor, lalu Google Drive. Hijau berarti ukuran dan checksum sudah diverifikasi di Drive. Merah muncul saat backup lokal gagal, pengiriman atau verifikasi gagal, atau PC tidak melapor 30 menit saat antrian berisi file. Status systemd `active timer` saja bukan bukti bahwa upload sukses.

Panel menampilkan satu arsip paling baru untuk setiap jenis utama dalam urutan `Config`, `SQL`, `Source`, `Integrasi`, dan `Media`. Warna label jenis serta tombol aksi dipertahankan sebagai kode operasional, dan motion satu kali membantu mata mengikuti daftar terbaru tanpa animasi berulang. Tombol `Tampilkan semua` membuka histori lengkap, sedangkan backup manual, restore, unduh, dan hapus tetap tersedia.

Bagian `Jadwal backup` menampilkan SQL, Config, Source, Integrasi, dan Media. Pada mode PC kantor, SQL tetap 12 jam dan source dijalankan saat berubah. Pilihan Media mengatur jadwal ZIP lokal, sedangkan file media baru dikirim bertahap. Kontrol OAuth langsung tidak ditampilkan karena jalur produksi memakai PC kantor. Salinan USB tetap tersedia sebagai tindakan manual untuk pemulihan offline; endpoint dan implementasi fallback lain tetap dipertahankan untuk recovery oleh maintainer.

## Menjalankan backup manual

Backup penuh ke Drive API langsung bila akun OAuth server sudah tersambung:

```bash
cd /home/barokah/job
php japi/backup.php --cron-backup
```

Exit code harus `0`. Jika muncul `GOOGLE DRIVE GAGAL`, backup lokal mungkin tersedia tetapi kondisi belum aman.

Backup SQL/config ringan:

```bash
BACKUP_REMOTE_MODE=office-gateway php japi/backup.php --cron-light
```

Jalankan keputusan scheduler per jenis dan antrian PC seperti timer produksi:

```bash
BACKUP_REMOTE_MODE=office-gateway php japi/backup.php --cron-scheduled
```

Pemeriksaan bisa berakhir tanpa artefak baru jika belum ada perubahan atau jadwal jatuh tempo. `--healthcheck` mengembalikan 0 saat hijau, 2 selama konfirmasi cloud masih ditunggu, dan 1 saat gagal.

Fallback copy Fiber/DXF melalui API langsung hanya ketika OAuth server sudah sehat:

```bash
php japi/backup.php --cron-dxf
```

Upload ulang seluruh artefak lokal:

```bash
php japi/backup.php --sync-existing
```

## Menyambungkan ulang Google Drive secara langsung (opsional)

Gejala token rusak biasanya `invalid_grant`. Ini berarti token dicabut, kedaluwarsa, password/izin akun berubah, atau aplikasi OAuth tidak lagi diizinkan.

Metode A—Login Google dari dashboard:

1. Di Google Cloud Console, buka `Google Auth Platform -> Audience`.
2. Di `Data Access`, deklarasikan scope minimum `https://www.googleapis.com/auth/drive.file`. Jangan memakai scope penuh `.../auth/drive` karena memberikan akses ke seluruh Drive dan memerlukan verifikasi restricted-scope.
3. Untuk aplikasi External, tambahkan akun Drive sebagai `Test user` untuk pengujian awal. Setelah Branding lengkap, klik `Publish app` hingga publishing status menjadi `In production`; token mode `Testing` kedaluwarsa sekitar 7 hari.
4. Hentikan perubahan jadwal produksi dan lakukan reconnect sebagai prosedur maintenance; kontrol OAuth sengaja tidak ditampilkan di panel operasional.
5. Pulihkan `gdrive-config.json` dan `gdrive-oauth.json` dari arsip Config yang sah, atau gunakan endpoint OAuth terautentikasi oleh maintainer untuk membuat token baru.
6. Login memakai akun Drive tujuan, klik `Izinkan`, lalu pastikan token privat tersimpan dengan mode `0660`.
7. Jalankan tes koneksi dan backup penuh dari server sebelum menganggap jalur API aman.

Nilai Branding publik yang dipakai proyek OAuth:

- Homepage: `https://job.barokahcncmadura.my.id/oauth-app.html`
- Privacy Policy: `https://job.barokahcncmadura.my.id/privacy-policy.html`
- Terms of Service: `https://job.barokahcncmadura.my.id/terms-of-service.html`
- Authorized domain: `barokahcncmadura.my.id`

Nomor awal OAuth Client di Google Cloud harus sama dengan Client ID di file konfigurasi privat. Saat runbook ini diperbarui, konfigurasi aktif aplikasi diawali `275197937550`; mengubah Branding/Audience pada proyek dengan Client ID berbeda tidak memengaruhi token aplikasi.
8. Jalankan backup penuh manual. Pastikan semua baris menyatakan lokal dan Google Drive OK.

Dashboard mengunggah langsung melalui Google Drive API. Tidak ada executable atau token config alternatif. Setelah reconnect, validasi dari server:

```bash
php /home/barokah/job/japi/backup.php --cron-backup
```

Jangan menyalin token ke issue GitHub, commit, screenshot publik, atau chat.

## GitHub sebagai backup source

GitHub menyimpan source dan dokumentasi, bukan database/media/secret. Status source belum aman bila perubahan lokal masih `modified` atau `untracked`.

Pemeriksaan sebelum commit:

```bash
cd /home/barokah/job
git status --short
npm test
php tools/check-backup-contract.php
```

Guardrail lokal dipasang dengan:

```bash
bash scripts/install-git-guardrails.sh
```

Commit dan push hanya setelah pemilik memberi instruksi eksplisit dan hasil `git diff --cached` sudah diperiksa. Di GitHub, aktifkan branch protection untuk `main`: wajib pull request, wajib status check `backup-and-tests`, blok force-push, dan batasi penghapusan branch.

## Recovery penuh dari server kosong

Urutan ini mencegah aplikasi menulis data baru ke database setengah pulih.

### 1. Isolasi dan siapkan server

Jangan arahkan trafik publik ke server baru. Install paket minimum:

```bash
sudo apt update
sudo apt install -y git nginx mysql-server php-fpm php-mysql php-curl php-gd php-mbstring php-xml php-zip
```

### 2. Pulihkan source dari GitHub

```bash
git clone git@github.com:hamzahferdian7/job.git /home/barokah/job
cd /home/barokah/job
```

Jika source GitHub tertinggal, ambil `Source/source_*.tar.gz` terbaru dari Google Drive. Untuk ZIP baru gunakan paket `Job/Source/`. Selalu pulihkan ke direktori uji dahulu.

### 3. Ambil arsip dan media yang diperlukan

Dari Google Drive, ambil SQL, Source, Config, paket Integrations, dan Media dari folder aplikasi. Untuk set lama, ikuti tata letak yang berlaku pada tanggal arsip. Verifikasi checksum arsip lama sebelum membuka dengan `tar -tzf` dan ekstrak ke staging dengan `tar -xzf`. Untuk ZIP baru, gunakan alat restore ZIP yang memeriksa checksum sebelum ekstraksi. Gunakan `Media/_MANIFEST/latest-media-index.json` di bawah tiap folder aplikasi untuk daftar path simpan dan SHA-256. Kolom `originalPath` mencatat lokasi relatif asli jika isi di Drive berada di folder versi. Jangan otomatis memilih file terbesar atau tertua.

Verifikasi checksum:

```bash
cd /lokasi/backup
sha256sum -c backup_Dashboard_BCM_TIMESTAMP.sql.sha256
sha256sum -c integrations_TIMESTAMP.zip.sha256
sha256sum -c source_TIMESTAMP.zip.sha256
sha256sum -c config_TIMESTAMP.zip.sha256

# Verifikasi seluruh folder Media terhadap indeks dari PC kantor:
php /home/barokah/job/tools/verify-media-index.php \
  /lokasi/Media/_MANIFEST/latest-media-index.json \
  /lokasi/Media
```

Jika checksum gagal, jangan restore. Ambil salinan/timestamp lain.

### 4. Pulihkan config secara terkontrol

Jangan extract config langsung ke `/`. Lihat isi lebih dulu:

```bash
mkdir -p /tmp/bcm-config-review
mkdir -m 0700 /tmp/bcm-config-review
php tools/restore-backup-zip.php config_TIMESTAMP.zip /tmp/bcm-config-review
find /tmp/bcm-config-review -maxdepth 2 -type f -print
```

Gunakan `inventory.json` untuk memetakan nama arsip ke path asal. Pulihkan minimal:

- `config.local.php`, `wa-config.json`, `gdrive-config.json`, `gdrive-oauth.json`, dan `tiktok-oauth.json` ke `/home/barokah/job/`.
- nginx `job.conf` ke `/etc/nginx/sites-available/`.
- unit `dashboard-backup*` ke `/home/barokah/.config/systemd/user/`.
- PM2 dump hanya setelah path setiap process ditinjau; jangan menyalakan process asing/basi secara buta.

Set permission secret sehingga hanya pemilik dan web server yang perlu dapat membaca/menulis.

### 5. Pulihkan database

Dump baru dibuat dengan `--databases`, sehingga memuat `Dashboard_BCM`, `shop`, `mitra`, `JobQueue`, `Cashflow_BCM`, dan `whatsapp`.

```bash
mysql -u root -p < backup_Dashboard_BCM_TIMESTAMP.sql
```

Validasi dasar:

```bash
mysql -u root -p -e "SHOW DATABASES; USE Dashboard_BCM; SHOW TABLES; USE shop; SHOW TABLES; USE mitra; SHOW TABLES; USE JobQueue; SHOW TABLES; USE Cashflow_BCM; SHOW TABLES; USE whatsapp; SHOW TABLES;"
```

Jangan restore ke server produksi aktif tanpa membuat safety backup lebih dahulu.

### 6. Pulihkan media

```bash
cd /home/barokah/job
# Salin kembali isi Media/Job ke direktori yang sesuai.
mkdir -p backups
sudo chown -R www-data:www-data designs payment audio voice-messages backups
sudo chmod -R u=rwX,g=rwX,o= designs payment audio voice-messages backups
```

Untuk fiber, gunakan copy dari `Media/DXF/` ke `/home/barokah/fiber`. Jangan gunakan sync dua arah selama recovery. Versi lama dari file yang pernah berubah berada di `Media/_VERSI_LAMA/`. Pastikan file `SYSTEM JOB DASHBOARD/Property/BCM Print Agent/.bcm-print-agent-token`, `bcm-print-agent.json`, dan `Property/XC3000S Monitor/.xc3000s-webhook-token` ikut pulih dengan permission privat.

### 7. Pulihkan paket integrasi

Paket integrasi memakai path relatif dari root. Selalu extract ke staging lebih dulu:

```bash
mkdir -m 0700 /tmp/bcm-integrations-review
php tools/restore-backup-zip.php /lokasi/backup/integrations_TIMESTAMP.zip /tmp/bcm-integrations-review
find /tmp/bcm-integrations-review -maxdepth 4 -type f -print | less
```

Setelah ditinjau, salin direktori Cashflow, Mitra, dan WhatsApp yang diperlukan ke `/home/barokah/`. Jangan menimpa aplikasi aktif tanpa snapshot. Install dependency masing-masing dari `package-lock.json`, pulihkan PM2 setelah path ditinjau, lalu scan QR WhatsApp ulang. Profil browser dan cache media WhatsApp sengaja tidak ada di archive.

### Pemulihan khusus WhatsApp

1. Ambil `WhatsApp/Source/source_WhatsApp_*.zip`, paket `WhatsApp/Config/`, dan `WhatsApp/SQL/backup_WhatsApp_*.sql` beserta checksum. Paket `WhatsApp/Integrations/` memuat source, config, dan snapshot SQLite dashboard jika tersedia. Snapshot memakai Node yang mendukung `node:sqlite` agar transaksi WAL ikut tercadangkan.
2. Gunakan `php tools/restore-backup-zip.php ARSIP.zip FOLDER_UJI_KOSONG` pada folder terpisah untuk setiap ZIP. Baca inventaris untuk menempatkan kembali source, entrypoint dashboard, dan file layanan. Pertahankan izin `0660` untuk secret. Gunakan versi Node/komponen yang tercatat pada instalasi atau manifest dependensi dan lockfile jika tersedia.
3. Periksa checksum SQL, lalu impor hanya dump WhatsApp ke instance database uji. Jika paket memuat `state/whatsapp.sqlite`, tempatkan snapshot di direktori state uji ketika layanan berhenti. Jangan salin profil browser lama. Jalankan gateway, dashboard, dan modul integrasi pada jaringan/port uji. Periksa proses, pemuatan modul, koneksi database, dan akses dashboard.
4. Setelah recovery produksi disetujui, sambungkan kembali akun dengan QR. Jalankan pengiriman WhatsApp sungguhan hanya setelah izin eksplisit pemilik.

### 8. Pasang kembali timer dan jalankan tes

```bash
cd /home/barokah/job
bash scripts/install-backup-services.sh
bash scripts/install-git-guardrails.sh
php tools/check-backup-contract.php
npm test
php japi/backup.php --cron-backup
php tools/backup-watchdog.php
```

Script instalasi juga memastikan `loginctl` menunjukkan `Linger=yes`, sehingga timer user tetap berjalan setelah reboot meski user belum login.

### 9. Checklist integrasi sebelum membuka trafik

- Login aplikasi dan role admin/sales bekerja.
- Data nota, pembayaran, hutang/piutang, serta riwayat job cocok dengan laporan sebelum bencana.
- Bukti transfer lama dapat dibuka dan file baru dapat diupload.
- Database toko, mitra, antrean, Cashflow, dan WhatsApp dapat dibaca.
- WhatsApp: session, target grup, API key, dan pengiriman uji bekerja.
- Google Drive: test koneksi dan backup penuh manual lulus.
- TikTok/Buffer/Cashflow: status token dan satu transaksi uji non-produksi tervalidasi.
- BCM Print Agent: paket/token folder `Property` pulih, installer dijalankan ulang pada komputer printer, heartbeat hijau, dan satu test page non-pelanggan berhasil.
- Nginx/PHP-FPM/PM2/systemd berjalan dari path yang benar.
- Baru setelah seluruh checklist lulus, arahkan trafik publik ke server baru.

## Uji restore berkala

Minimal sebulan sekali, lakukan drill pada VM/folder/database terpisah:

1. Pilih satu set backup acak, bukan hanya yang terbaru.
2. Verifikasi checksum.
3. Restore keenam database ke server uji terisolasi.
4. Hitung jumlah tabel dan sampling nota/pembayaran.
5. Extract media ke direktori sementara dan buka beberapa bukti transfer/gambar.
6. Catat waktu mulai, selesai, file yang gagal, dan tindakan koreksi.
7. Jangan menyatakan backup sehat hanya karena upload selesai; bukti akhirnya adalah restore yang berhasil.

## Troubleshooting singkat

| Gejala | Penyebab umum | Tindakan |
|---|---|---|
| Tab menampilkan `Unexpected end of JSON input` atau respons kosong | PHP-FPM tidak dapat membaca dependency backup | Jalankan `bash scripts/install-backup-services.sh`, lalu `php tools/check-backup-contract.php`; jangan membuat `app/` kembali menjadi mode `0700` |
| `invalid_grant` | Token Google dicabut/kedaluwarsa | Login Google ulang, lalu backup manual |
| Timer hijau tetapi cloud kosong | Kode lama menelan error | Pastikan service baru aktif dan cek `.backup-health.json` |
| SQL gagal | Password/izin MySQL atau database tambahan hilang | Cek `config.local.php`, keenam database wajib, dan journal |
| Media gagal | Disk penuh, permission, atau file berubah saat tar | Cek `df -h`, ownership, ulangi pada jam sepi |
| DXF gagal lama | Token Drive atau koneksi jaringan | Reconnect Drive; jalankan `--cron-dxf` |
| Checksum gagal | File rusak/tidak lengkap | Jangan restore; ambil salinan atau timestamp lain |
| Watchdog merah | Backup error atau lebih tua dari 30 jam | Cek service utama, Drive, disk, lalu jalankan manual |

## Aturan perubahan

Katalog resmi berada di `app/Backup/BackupCatalog.php`. Setiap lokasi upload, database, atau token baru wajib ditambahkan di sana, di dokumen ini, dan di `tools/check-backup-contract.php`. CI dan pre-commit harus tetap aktif. Dilarang mengubah kegagalan menjadi sukses, menghapus checksum, atau mengganti copy menjadi sync.

## QRIS Job

Aplikasi pendamping berada di ~/qris-new. Cadangkan dengan `python3 -I ~/qris-new/backup.py`. Sumber terpilih dan konfigurasi terenkripsi disimpan terpisah di ~/.local/state/bcm-secrets/qris. Unggah ke BCM Backup Drive/qris/backup/source dan config melalui API Drive. Pastikan ukuran serta SHA-256 sesuai dan jangan hapus generasi terdahulu. Kunci pemulihan pengguna BCM harus disimpan terpisah. Cadangan ini merupakan tambahan manual, seluruh jadwal lama tetap berlaku.

Pulihkan di direktori privat terpisah. Ekstrak sumber, dekripsi arsip konfigurasi, pulihkan ~/.config/bcm/secrets/qris.env dengan mode 0600, lalu tautkan ~/qris-new/.env. Jalankan `php ~/qris-new/test.php` dan `php tests/job-qris.test.php` sebelum memasang Qris.php dan checkout.php di /opt/bcm-qris dengan .env mode 0660 khusus proses Job. Periksa satu SQ sintetis, nota lunas dan nota pemilik lain tanpa mengirim pesan atau membayar.
