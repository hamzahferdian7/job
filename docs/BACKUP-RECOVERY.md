# Backup dan Recovery Dashboard BCM

Dokumen ini adalah runbook resmi. Gunakan bersama `AGENTS.md`. Tujuannya bukan hanya membuat file backup, tetapi membuktikan bahwa salinan lokal dan Google Drive benar-benar dapat dipakai ketika server rusak.

## Cakupan dan target

Backup penuh berjalan setiap hari pukul 00:00 WIB dan mencakup:

| Kelompok | Isi | Tujuan Google Drive |
|---|---|---|
| Database | `Dashboard_BCM`, `shop`, `mitra`, `JobQueue`, `Cashflow_BCM`, `whatsapp`; termasuk trigger, event, routine, dan data teks | `SQL/` |
| Media | `designs/`, `payment/`, `audio/`, `voice-messages/`; termasuk gambar dan bukti transfer | `Media/` |
| Fiber | `/home/barokah/fiber`; termasuk paket/token `Property/BCM Print Agent` dan `Property/XC3000S Monitor`; copy incremental tanpa menghapus histori cloud | `Media/FIBER/` |
| Integrasi | Source/config Cashflow, Mitra, WhatsApp; lampiran Cashflow dan media user Mitra | `Integrations/` |
| Source | Source aplikasi saat ini, tanpa data runtime dan secret | `Source/` |
| Config | Config lokal, WA, Google Drive OAuth, TikTok, nginx, PM2, systemd, dan dokumen | `Config/` |
| Manifest | Hasil, waktu, ukuran, error, dan SHA-256 setiap artefak | `Manifests/` |

Target operasional:

- RPO: maksimal kehilangan perubahan sejak backup harian terakhir (sekitar 24 jam).
- Salinan lokal: retensi normal SQL 7, media 3, source 3, config 7.
- Saat cloud gagal: retensi lokal otomatis diperpanjang agar kegagalan tidak langsung menghapus jaring pengaman.
- Backup dianggap aman hanya jika artefak lokal valid dan ukuran file di Google Drive terverifikasi.

Mode produksi dapat memakai `BACKUP_REMOTE_MODE=office-gateway` ketika OAuth server dinonaktifkan. Dalam mode ini backup lokal keluar sukses dengan status menunggu PC kantor, sedangkan handoff dipantau oleh `/home/barokah/backup-gateway/server/bin/check-health.php`. Petunjuk Samba, Windows Scheduled Task, batas file, dan pemeriksaan Google Drive Desktop berada di `/home/barokah/backup-gateway/README.md`.

Folder `/home/barokah/whatsapp/media` (cache pesan sekitar puluhan GB) dan profil browser `auth_wasession` tidak dianggap data kanonik Dashboard. Keduanya aktif berubah dan tidak aman dijadikan restore session. Database/config WA tetap dicadangkan; setelah recovery lakukan scan QR ulang. Bukti transfer kanonik berada di media Job dan lampiran Cashflow.

Catatan keamanan: arsip config berisi secret pemulihan. Folder Google Drive harus privat, akun Google wajib memakai verifikasi dua langkah, dan akses perangkat lama harus dicabut. Jangan unggah config tersebut ke GitHub atau mengirimkannya melalui chat.

## Operasi harian

Lihat status timer:

```bash
systemctl --user list-timers 'dashboard-backup*' --all
systemctl --user status dashboard-backup.service --no-pager
systemctl --user status dashboard-backup-dxf.service --no-pager
```

Lihat log terbaru:

```bash
journalctl --user -u dashboard-backup.service -n 150 --no-pager
journalctl --user -u dashboard-backup-dxf.service -n 150 --no-pager
```

Lihat health machine-readable:

```bash
cd /home/barokah/job
php japi/backup.php --healthcheck
php tools/backup-watchdog.php
```

Di dashboard, buka `Pengaturan -> Backup & Cloud`. Status hijau hanya muncul bila run terakhir selesai. Status systemd `active timer` saja bukan bukti bahwa upload sukses.

## Menjalankan backup manual

Backup penuh dan upload terverifikasi:

```bash
cd /home/barokah/job
php japi/backup.php --cron-backup
```

Exit code harus `0`. Jika muncul `GOOGLE DRIVE GAGAL`, backup lokal mungkin tersedia tetapi kondisi belum aman.

Copy fiber/DXF:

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
4. Login dashboard sebagai admin dan buka `Pengaturan -> Backup & Cloud`.
5. Pada bagian Google Drive, pilih `Login Google`.
6. Klik login, pilih akun Drive tujuan, lalu klik `Izinkan`.
7. Kembali ke tab Backup & Cloud dan klik `Test Koneksi`.

Nilai Branding publik yang dipakai proyek OAuth:

- Homepage: `https://job.barokahcncmadura.my.id/oauth-app.html`
- Privacy Policy: `https://job.barokahcncmadura.my.id/privacy-policy.html`
- Terms of Service: `https://job.barokahcncmadura.my.id/terms-of-service.html`
- Authorized domain: `barokahcncmadura.my.id`

Nomor awal OAuth Client di Google Cloud harus sama dengan Client ID yang tampil pada tab Backup & Cloud. Saat runbook ini diperbarui, konfigurasi aktif aplikasi diawali `275197937550`; mengubah Branding/Audience pada proyek dengan Client ID berbeda tidak memengaruhi token aplikasi.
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

Jika source GitHub tertinggal, ambil `Source/source_*.tar.gz` terbaru dari Google Drive lalu extract ke `/home/barokah`.

### 3. Ambil satu set backup yang waktunya sama

Dari Google Drive, ambil SQL, Media, Integrations, Config, Source, checksum `.sha256`, dan manifest dengan timestamp yang sama. Jangan otomatis memilih file terbesar atau tertua.

Verifikasi checksum:

```bash
cd /lokasi/backup
php /home/barokah/job/tools/verify-backup-set.php TIMESTAMP /lokasi/backup

# Atau periksa manual:
sha256sum -c backup_Dashboard_BCM_TIMESTAMP.sql.sha256
sha256sum -c media_TIMESTAMP.tar.gz.sha256
sha256sum -c integrations_TIMESTAMP.tar.gz.sha256
sha256sum -c source_TIMESTAMP.tar.gz.sha256
sha256sum -c config_TIMESTAMP.tar.gz.sha256
```

Jika checksum gagal, jangan restore. Ambil salinan/timestamp lain.

### 4. Pulihkan config secara terkontrol

Jangan extract config langsung ke `/`. Lihat isi lebih dulu:

```bash
mkdir -p /tmp/bcm-config-review
tar -xzf config_TIMESTAMP.tar.gz -C /tmp/bcm-config-review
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
tar -xzf /lokasi/backup/media_TIMESTAMP.tar.gz
mkdir -p backups
sudo chown -R www-data:www-data designs payment audio voice-messages backups
sudo chmod -R u=rwX,g=rwX,o= designs payment audio voice-messages backups
```

Untuk fiber, gunakan copy dari `Media/FIBER/` ke `/home/barokah/fiber`. Jangan gunakan sync dua arah selama recovery. Pastikan file `SYSTEM JOB DASHBOARD/Property/BCM Print Agent/.bcm-print-agent-token`, `bcm-print-agent.json`, dan `Property/XC3000S Monitor/.xc3000s-webhook-token` ikut pulih dengan permission privat.

### 7. Pulihkan paket integrasi

Paket integrasi memakai path relatif dari root. Selalu extract ke staging lebih dulu:

```bash
mkdir -p /tmp/bcm-integrations-review
tar -xzf /lokasi/backup/integrations_TIMESTAMP.tar.gz -C /tmp/bcm-integrations-review
find /tmp/bcm-integrations-review -maxdepth 4 -type f -print | less
```

Setelah ditinjau, salin direktori Cashflow, Mitra, dan WhatsApp yang diperlukan ke `/home/barokah/`. Jangan menimpa aplikasi aktif tanpa snapshot. Install dependency masing-masing dari `package-lock.json`, pulihkan PM2 setelah path ditinjau, lalu scan QR WhatsApp ulang. Profil browser dan cache media WhatsApp sengaja tidak ada di archive.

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
