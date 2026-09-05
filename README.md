# Aplikasi Job Barokah CNC

Repository ini berisi source code dashboard Job Barokah CNC. GitHub dipakai untuk menyimpan kode aplikasi, bukan data upload, database, atau secret server.

## Versi Snapshot

- Versi: `2.26.8-beta`
- Status: **BETA** — snapshot source terbaru untuk pengujian sebelum rilis stabil.
- Tag Git: `v2.26.8-beta`

File [`VERSION`](VERSION) menjadi penanda ringkas versi snapshot yang dicadangkan ke GitHub.

Panduan resmi operasi pencadangan, penyambungan Google Drive, pemeriksaan health, dan disaster recovery ada di [docs/BACKUP-RECOVERY.md](docs/BACKUP-RECOVERY.md). Aturan keras untuk manusia/AI berada di [AGENTS.md](AGENTS.md).

## Isi GitHub

Yang masuk repo:

- Source PHP, HTML, JS, service worker, dan aset icon/logo.
- Modul frontend terpisah di `assets/` serta pengujian mandiri di `tests/`.
- `config.example.php` sebagai contoh config.
- Struktur endpoint `japi/`, `api/`, `shop/`, `desainer/`, `asisten/`, `pelanggan/`.

Yang tidak masuk repo karena besar/sensitif:

- `config.local.php`
- `wa-config.json`
- `gdrive-config.json`
- `gdrive-oauth.json`
- `tiktok-oauth.json`
- `rclone.conf`
- `designs/`
- `payment/`
- `audio/`
- `voice-messages/`
- `backups/`
- file dump database seperti `*.sql`

## Backup Yang Wajib Disimpan

Untuk bisa recovery penuh setelah server install ulang, simpan ini di luar server utama, misalnya Google Drive/USB/server lain:

1. Database `Dashboard_BCM`, `shop`, `mitra`, `JobQueue`, `Cashflow_BCM`, dan `whatsapp`.
2. Folder media:
   - `designs/`
   - `payment/`
   - `audio/`
   - `voice-messages/`
3. File config lokal:
   - `config.local.php`
   - `wa-config.json`
   - `gdrive-config.json`
   - `gdrive-oauth.json`
   - `tiktok-oauth.json`
   - `rclone.conf`
4. Config server:
   - nginx site config, biasanya `/etc/nginx/sites-available/job.conf`
   - PM2 dump, biasanya `/home/barokah/.pm2/dump.pm2`
   - systemd timer backup jika ada
5. Paket `integrations_*.tar.gz` berisi source/config/lampiran Cashflow, Mitra, dan WhatsApp. Cache media/profil browser WhatsApp dipulihkan dengan login QR ulang, bukan disalin sebagai session live.

## Membuat Backup Manual

Jalankan dari server lama sebelum install ulang:

```bash
cd /home/barokah/job
mkdir -p backups/manual

mysqldump -u root -p Dashboard_BCM > backups/manual/backup_Dashboard_BCM.sql

tar -czf backups/manual/media.tar.gz \
  designs payment audio voice-messages

tar -czf backups/manual/config.tar.gz \
  config.local.php wa-config.json gdrive-config.json gdrive-oauth.json \
  tiktok-oauth.json rclone.conf
```

Simpan isi `backups/manual/` ke tempat aman.

## Pengujian Generator Vektor

Generator SVG/DXF untuk ukuran Nota dan Penawaran berada di `assets/js/vector-design.js`.
Aturan role dan batas status unduhan dipusatkan di `assets/js/vector-access-policy.js`.
SVG tetap membuat satu bentuk untuk setiap pcs. DXF membuat satu bentuk per baris ukuran dan
menaruh label seperti `3X` pada layer `JUMLAH`. Jarak horizontal dan vertikal antar-bentuk adalah
1/6 tinggi rata-rata. DXF membuka kolom baru di kanan jika penambahan bentuk berikutnya membuat
tinggi visual kolom melewati 150% panjang terpanjang; batas kanan label qty ikut diperhitungkan.
Jarak qty dari sisi kanan serta tinggi font Arial Black-nya tetap 1/8 tinggi ukuran terkait.
Catatan pada setiap baris ukuran ditempatkan di dalam bentuk terkait pada layer anotasi merah.
Tinggi awal catatan adalah 1/8 tinggi ukuran, sama seperti qty. Teks dibungkus dan hanya diperkecil
jika diperlukan supaya tidak keluar dari kotak; pada tangga digunakan bidang aman bagian bawah.
TEXT catatan DXF memakai koordinat kiri/baseline eksplisit agar tetap berada di dalam kotak pada
pembaca DXF lama yang mengabaikan pengaturan alignment tengah.
Setiap ukuran juga memiliki dimensi panjang horizontal dan tinggi vertikal dengan label sentimeter.
Pada DXF, garis dimensi memakai ACI 5 pada layer `DIMENSI_CM` (umumnya dibaca biru oleh Corel dan
biru terang/cyan oleh Aspire), sedangkan angka dan satuan hitam memakai Arial Black pada
`DIMENSI_TEXT_CM`. Perbedaan rona biru berasal dari pemetaan palet ACI tiap aplikasi, bukan font. Keduanya
terpisah dari layer `KOTAK`/`TANGGA` yang menjadi geometri potong;
geometri dan unit dasar file tetap mm.
Item tangga baru memakai profil titik A-B-C-D-T dengan kotak `AB`, `BC`, `CD`, `AT`, dan `DT`.
Maksimal empat nilai menjadi input manual; satu nilai lainnya dihitung dari persamaan profil. Kasus
standar cukup mengisi `AB`, `AT`, dan `BC`; sejak `AB` diisi, `CD` langsung mengikutinya, lalu `DT`
dihitung otomatis saat tinggi dan sisi miring tersedia. Jika `CD` diubah manual, profil boleh tidak
lagi menjadi jajar genjang dan `DT` menyesuaikan. Angka manual
ditandai merah dan hasil hitung abu-abu. Preview memakai satu skala seragam agar perbandingan panjang,
tinggi, serta kemiringannya sesuai bentuk nyata. Kotak putus-putus merah menandai bounding box `P × T`
yang dipakai untuk harga dan masuk ke Nota; garis ukur tegak `AT` berwarna abu-abu. Data tangga lama
tanpa kode profil tetap kompatibel.
Angka dimensi berada di tengah garis dengan padding kosong kecil. Ujung memakai kepala panah jika
ruangnya cukup dan otomatis kembali menjadi tanda miring untuk ukuran yang terlalu sempit.
Zona kosong garis memakai cadangan lebar font tambahan supaya garis tidak menyentuh satuan `cm`.
Teks dimensi menyimpan titik center alignment dan titik kiri fallback. Group-code entitas `TEXT`
ditulis dengan urutan standar DXF R12 supaya Corel dan Aspire membaca pusat serta spasi kiri-kanan
secara lebih konsisten.
Frontend Admin, Produksi, dan Desainer hanya menampilkan tombol DXF ukuran; generator SVG tetap
tersedia sebagai modul internal untuk kompatibilitas data lama, tetapi tidak ditawarkan untuk unduhan.
Nama file mengikuti pola `ukuran-{nama pelanggan}-{no jo}.dxf` agar mudah dicari tim produksi.
Admin juga dapat membuka nama/ikon DXF terhubung pada riwayat Nota. File dibaca melalui
`japi/dxf-viewer-file.php`, lalu `assets/js/dxf-viewer-parser.js` mengubah DXF lokal ke format
kanvas yang sama dengan viewer File Nyasar tanpa membuka akses ke folder server lain.
Jalankan pengujian geometri serta matriks akses dengan:

```bash
npm test
```

## Install Ulang Server Dari Nol

Contoh ini untuk Ubuntu/Debian.

### 1. Install Paket Dasar

```bash
sudo apt update
sudo apt install -y git nginx mysql-server php-fpm php-mysql php-curl php-gd php-mbstring php-xml php-zip unzip curl nodejs npm
sudo npm install -g pm2
```

### 2. Clone Source Dari GitHub

```bash
sudo mkdir -p /home/barokah
sudo chown -R "$USER":"$USER" /home/barokah

git clone git@github.com:hamzahferdian7/job.git /home/barokah/job
cd /home/barokah/job
```

Jika server baru belum punya SSH key GitHub, buat dulu:

```bash
ssh-keygen -t ed25519 -C "hamzahferdian7@users.noreply.github.com"
cat ~/.ssh/id_ed25519.pub
```

Masukkan hasil `cat` ke GitHub:

`Settings -> SSH and GPG keys -> New SSH key`

### 3. Buat Config Lokal

```bash
cd /home/barokah/job
cp config.example.php config.local.php
nano config.local.php
```

Isi sesuai server:

```php
<?php
return [
    'DB_HOST' => 'localhost',
    'DB_USER' => 'root',
    'DB_PASS' => 'password-database',
    'DB_NAME' => 'Dashboard_BCM',
    'JWT_SECRET' => 'secret-panjang-random',
    'SHOP_DB_NAME' => 'shop',
    'CASHFLOW_JOB_SYNC_KEY' => '',
    'WA_API_KEY' => '',
    'MITRA_IMAGE_API_KEY' => '',
    'BUFFER_API_KEY' => '',
    'BUFFER_ORGANIZATION_ID' => '',
    'BUFFER_CHANNEL_IDS' => '',
    'BUFFER_DEFAULT_MODE' => 'shareNow',
    'BUFFER_PUBLIC_BASE_URL' => 'https://job.barokahcncmadura.my.id',
];
```

Kalau punya backup `config.tar.gz`, restore config:

```bash
cd /home/barokah/job
tar -xzf /path/ke/config.tar.gz
```

### 4. Buat Database Dan Restore

```bash
sudo mysql
```

Di prompt MySQL:

```sql
CREATE DATABASE IF NOT EXISTS Dashboard_BCM CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS shop CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
EXIT;
```

Restore dump:

```bash
mysql -u root -p Dashboard_BCM < /path/ke/backup_Dashboard_BCM.sql
```

### 5. Restore Media

```bash
cd /home/barokah/job
tar -xzf /path/ke/media.tar.gz
```

Kalau tidak punya archive, minimal buat folder runtime:

```bash
mkdir -p designs/{submissions,reference,qc-photos,plat-photos,sq-images,sq-reference,bukti-pembayaran,bukti-tf,gallery-cache,nota-images,shop-master-svg,shop-reference}
mkdir -p payment audio voice-messages backups
```

Permission:

```bash
sudo chown -R www-data:www-data /home/barokah/job/designs /home/barokah/job/payment /home/barokah/job/backups /home/barokah/job/audio /home/barokah/job/voice-messages
sudo chmod -R 775 /home/barokah/job/designs /home/barokah/job/payment /home/barokah/job/backups /home/barokah/job/audio /home/barokah/job/voice-messages
```

Jika PHP-FPM berjalan sebagai user lain, sesuaikan `www-data`.

### 6. Setup Nginx

Buat file:

```bash
sudo nano /etc/nginx/sites-available/job.conf
```

Contoh config:

```nginx
server {
    listen 3003;
    server_name _;
    root /home/barokah/job;
    index index.html index.php;
    client_max_body_size 100M;

    location / {
        try_files $uri $uri/ /index.html;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    location /sse/ {
        proxy_pass http://127.0.0.1:3005/;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_buffering off;
        proxy_cache off;
    }
}
```

Cek versi PHP-FPM:

```bash
ls /run/php/
```

Kalau socket bukan `php8.3-fpm.sock`, ubah sesuai hasil di server.

Aktifkan nginx:

```bash
sudo ln -sf /etc/nginx/sites-available/job.conf /etc/nginx/sites-enabled/job.conf
sudo nginx -t
sudo systemctl reload nginx
```

Tes:

```bash
curl -I http://127.0.0.1:3003/
```

Harus menghasilkan `200 OK`.

### 7. Jalankan Service Node

SSE realtime:

```bash
cd /home/barokah/job
pm2 start sse-server.js --name sse-dashboard-bcm
pm2 start health.js --name dashboard-bcm-health
pm2 save
```

Agar PM2 hidup setelah reboot:

```bash
pm2 startup
```

Ikuti perintah yang ditampilkan oleh PM2.

### 8. Service Luar Repo

Aplikasi ini memakai beberapa service/config di luar repo. Restore atau install terpisah jika dipakai:

- WhatsApp bot di port `3001`.
- Cashflow integration di port `3007`.
- Mitra sync di port `3006`.
- Cloudflare tunnel/domain jika dipakai.
- Folder fiber di `/home/barokah/fiber` jika fitur DXF/fiber dipakai.

## Update Kode Dari GitHub

Di server:

```bash
cd /home/barokah/job
git pull
sudo systemctl reload nginx
pm2 restart sse-dashboard-bcm
```

## Simpan Perubahan Kode Ke GitHub

```bash
cd /home/barokah/job
git status
git add .
git commit -m "Jelaskan perubahan"
git push
```

Pastikan data runtime dan secret tetap tidak ikut commit:

```bash
git status --ignored
```

## Cek Setelah Recovery

```bash
cd /home/barokah/job
php -l db.php
php -l japi/jobs.php
node --check sse-server.js
curl -I http://127.0.0.1:3003/
pm2 status
```

Buka dashboard di browser dan tes:

- Login admin.
- Buka galeri.
- Buka buat nota.
- Kirim/lihat pesan WA jika bot sudah aktif.
- Cek data job lama muncul setelah restore database.
