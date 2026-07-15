# Aplikasi Job Barokah CNC

Repository ini berisi source code dashboard Job Barokah CNC. GitHub dipakai untuk menyimpan kode aplikasi, bukan data upload, database, atau secret server.

## Isi GitHub

Yang masuk repo:

- Source PHP, HTML, JS, service worker, dan aset icon/logo.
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

1. Database `Dashboard_BCM`.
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

