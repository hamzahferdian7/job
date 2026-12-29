# Login passkey Dashboard BCM

Masuk dengan password, lalu buka **Pengaturan → Profil Saya → Passkey**. Beri nama yang mudah dikenali, masukkan password akun, dan pilih **Tambah passkey**. Ikuti verifikasi bawaan perangkat. Saat masuk berikutnya, tekan ikon sidik jari di sebelah kanan tombol **Masuk**. Perangkat dapat menawarkan sidik jari, pengenalan wajah, atau PIN. Data biometrik tetap berada di perangkat.

Jika HP menampilkan **Tidak ada kunci sandi tersedia**, buka Dashboard lewat alamat HTTPS resmi pada HP itu dan masuk dengan password untuk mendaftarkan passkey. Setelah pendaftaran, pastikan nama passkey terlihat di **Profil Saya** sebelum keluar.

## Login di TV Produksi

Sebagian browser TV mengirim token login tanpa cookie. Nginx memeriksa token tersebut lewat pemeriksaan sesi Dashboard untuk API, koneksi SSE, dan unduhan rekaman. Pemeriksaan tetap memakai aturan WiFi akun. Aset tracking tersedia sebagai skrip statis, sedangkan akses data tetap memakai pemeriksaan masing-masing endpoint.

Pada server BCM, pasang `config/nginx-job-token-map.conf` pada konteks HTTP dan `config/nginx-job-token-auth.conf` pada virtual host Job. Virtual host memakai `$bcm_job_access_decision` untuk menentukan akses, meneruskan nilainya ke `$bcm_job_verify_token`, dan meneruskan `$bcm_job_auth_header` ke `$bcm_job_gate_authorization` sebelum `auth_request /__bcm_job_verify_token`. URL verifikasi hanya dapat dipakai sebagai subpermintaan internal. Uji token sah, token palsu, dan permintaan tanpa token sebelum menyelesaikan deployment.

Pilih **Masuk** untuk membuka formulir password saat memakai perangkat baru atau jika verifikasi passkey gagal. Jika HP hilang, masuk dengan password di perangkat lain dan pilih **Cabut** di samping passkey terkait. Cabut mencegah login berikutnya dengan passkey tersebut. Bila masih ada kekhawatiran sesi lama sudah terbuka di HP yang hilang, hubungi admin. Ganti atau reset password membatalkan seluruh passkey lama akun. Daftarkan kembali passkey yang dibutuhkan setelah reset.

## Pemasangan

1. Jalankan `composer install --no-dev --no-interaction --no-plugins --no-scripts`. Composer memasang WebAuthn satu tingkat di atas document root, di `.bcm-dashboard-vendor`. PHP-FPM perlu akses baca dan lintas ke direktori tersebut serta ekstensi `openssl`, `mbstring`, dan `pdo_mysql`.
2. Jalankan `php tools/install-dashboard-passkey-schema.php` di server dengan konfigurasi Dashboard BCM dan akun DB yang punya izin membuat tabel. `DashboardPasskeys` berada di DB `Dashboard_BCM` dan ikut dump DB yang sudah ada. Simpan juga `composer.json` dan `composer.lock` bersama source agar dependensi dapat dipasang ulang saat pemulihan.
3. Tambahkan `JOB_PASSKEY_ORIGIN` di `config.local.php` dengan origin HTTPS persis, misalnya `https://job.barokahcncmadura.my.id`. Gunakan host yang sama dari HP, komputer, dan PWA. Jangan pakai garis miring di akhir. Layanan memerlukan `JWT_SECRET` acak minimal 32 karakter. Akses HTTP lewat IP LAN tetap menggunakan password.
4. Periksa login password, daftar/cabut passkey, dan login melalui passkey di browser HP. Pada perangkat TV, jalankan verifikasi bel dan voice note sesuai kontrak audio setelah pemilik mengizinkan uji bunyi. Cek health Dashboard dan timer backup.

Biarkan `JOB_PASSKEY_ORIGIN` kosong untuk menonaktifkan passkey tanpa mengubah akses password atau tabel. Perubahan domain atau rotasi `JWT_SECRET` mengharuskan pengguna mendaftar ulang. Server hanya menyimpan identitas kredensial, kunci publik, dan metadata penggunaan. Untuk diagnosa, cari `[dashboard-passkey]` di error log PHP-FPM. Jika status kembali tidak tersedia, periksa origin konfigurasi, dependensi, tabel, dan direktori sesi PHP-FPM.

Status passkey di layar login hanya bergantung pada kesiapan layanan. Daftar passkey membutuhkan sesi Dashboard dan operasi tambah/cabut juga membutuhkan password akun. Sesi yang sudah terbit mengikuti aturan Dashboard yang sama dengan login password, termasuk batas akses jaringan.

Uji regresi browser ada di `tests/dashboard-passkey-browser.test.cjs`. Jalankan dengan Playwright/Chromium dan server PHP lokal di `127.0.0.1:8080`, memakai database uji terpisah. Fixture memakai origin `https://localhost:8443`, akun `operator` ID 1 dengan izin `job_admin`, serta password dan kunci dummy yang tercantum di tes. Autentikator virtual menguji pendaftaran, login, dan penolakan setelah pencabutan. Verifikasi sensor HP tetap dilakukan di perangkat fisik.

## Pemulihan password admin lewat email

Di layar login HTTPS, pilih **Lupa password admin? → Kirim kode email**. Masukkan kode 8 digit dari kotak masuk pemulihan, lalu isi dan konfirmasi password baru. Kode berlaku 10 menit dan hanya bisa dipakai sekali. Server membatasi pengiriman menjadi tiga kali per jam dan percobaan verifikasi menjadi lima kali per kode. Login kembali dengan password baru dan daftarkan ulang passkey setelah reset.

Siapkan tabel dengan `php tools/install-dashboard-admin-recovery-schema.php`. Di `config.local.php` yang tetap bermode `0660`, atur `JOB_ADMIN_RECOVERY_USERNAME` dan `JOB_ADMIN_RECOVERY_EMAIL` untuk satu akun admin dan kotak masuk pemilik. Atur `JOB_ADMIN_RECOVERY_SMTP_URL` ke relay `smtp://host:587` (STARTTLS wajib) atau `smtps://host:465`, lalu isi `JOB_ADMIN_RECOVERY_SMTP_USERNAME`, `JOB_ADMIN_RECOVERY_SMTP_PASSWORD`, dan `JOB_ADMIN_RECOVERY_SMTP_FROM` dengan identitas pengirim yang diizinkan penyedia. Gunakan kredensial SMTP khusus dari penyedia dan masukkan langsung di server. Jika pengirim belum lengkap atau relay menolak pesan, Dashboard menampilkan bahwa kode belum tersedia. Log PHP-FPM memakai prefix `[dashboard-admin-recovery]` tanpa isi email, kode, atau password.

Uji batas dan transaksi pemulihan dengan `BCM_RECOVERY_FIXTURE=1 DB_NAME=DashboardAdminRecoveryFixture php tests/dashboard-admin-recovery.test.php` pada MySQL lokal yang terisolasi. Buat database fixture kosong terlebih dahulu. Tes mengganti password akun dummy dengan transport email simulasi.
