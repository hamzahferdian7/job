# CLAUDE.md — Aturan Arsitektur Dashboard Barokah CNC
# Dibaca otomatis oleh Claude Code setiap kali bekerja di direktori ini.
# ⚠️  SEBELUM MENGUBAH ATURAN DI BAWAH: konfirmasi ulang ke user dengan menyebutkan
#     "Aturan yang tertanam sekarang: [sebutkan aturan]. Tetap ingin mengubahnya?"

---

## ATURAN KERAS — JANGAN UBAH TANPA KONFIRMASI EKSPLISIT

### 1. STATS-RANGE: KEY GLOBAL, BUKAN PER-USER
**File**: `japi/stats-range.php`

```php
$key = 'stats_range_global'; // WAJIB — JANGAN ubah ke per-user
```

- Key HARUS `stats_range_global` untuk semua role (admin, produksi, finishing, dll)
- Default HARUS `'month'` (BUKAN `'90d'` atau nilai lain)
- Admin "Terapkan ke semua" → simpan ke key ini → semua user ikut
- **ALASAN**: Jika per-user, TV/produksi tidak punya key sendiri → dapat `'90d'` → fallback ke
  `unique[0]` = `'day'` → TV selalu tampil "Hari Ini" tanpa bisa diubah admin

### 2. DONUT CHART: IKUT RANGE (DATA DARI API, SAMA DENGAN STATS STRIP)
**File**: `index.html` — fungsi `loadStats()`

- **Donut ikut range yang dipilih** — data dari API (`s.statusBreakdown`), sama dengan stats strip
- Tidak ada sync dari `jobs` array untuk donut
- **JANGAN** tambahkan sync block `if (jobs.length > 0) { STATUSES.forEach... }` di `loadStats()`
- **JANGAN** buat ulang fungsi `_syncDonutFromJobs()` — sudah dihapus
- `drawDonut()` dipanggil DUA KALI: (1) langsung setelah `sr.innerHTML` untuk responsivitas, (2) setelah SQ stats dengan data lengkap
- Kotak stat PAUSE/ALARM/ERROR (CNC) **DIHAPUS** — JANGAN buat kembali untuk role apapun
- Kotak "Arsip" (hanya admin): `arsipCount = deletedCount + missingDxfCount`, klik → `showArsivedJobs()`
- `japi/stats.php` return `missingDxfCount` + `missingDxfJobIds` (FiberFolders path yang `!is_dir()`)
- **ALASAN**: User ingin donut dan stats strip konsisten. Kotak PAUSE/ALARM/ERROR tidak dibutuhkan lagi.

### 3. RANGE PROPAGATION: `_lastKnownGlobalRange` + DUAL TIMER
**File**: `index.html` — variabel `_lastKnownGlobalRange`, fungsi `loadAdminRange()`, timer `_rangePollTimer`

```javascript
// WAJIB — deteksi perubahan global range
let _lastKnownGlobalRange = null;

async function loadAdminRange() {
  // Hanya override currentRange jika global range BERUBAH dari DB
  if (adminRange !== _lastKnownGlobalRange) {
    _lastKnownGlobalRange = adminRange;
    currentRange = adminRange; // update SEMUA role
  }
}
```

- **SSE (Server-Sent Events)** menggantikan polling sebagai mekanisme utama propagasi:
  - PHP `stats-range.php` POST → `notifySSE('range_changed', ['range' => $range])`
  - Frontend `initSSE()` mendengarkan event `range_changed` → langsung update `currentRange` + reload
  - Delay hanya ~0 detik (real-time, bukan 1 detik polling)
- **Fallback polling tetap ada**: jika SSE mati, polling 30 detik range + 60 detik data (di `_adjustPollingForSSE()`)
- Logika tetap sama: user bebas pilih range sendiri, tapi "Terapkan ke semua" override semua window

### 4. TOMBOL PESAN/BEL/SUARA: DI DALAM MENU ⚙
**File**: `index.html` — `#settingsMenu`

- `btnBroadcast`, `btnBell`, `btnVoiceRecord` HARUS berada di dalam `#settingsMenu` (dropdown ⚙)
- **JANGAN** pindahkan kembali ke header bar
- **ALASAN**: Header terlalu penuh → overflow keluar layar

### 5. NYASAR BLINK: INLINE STYLE, BUKAN CSS ANIMATION
**File**: `index.html` — `drawDonut()`, legenda "File Nyasar"

```javascript
const _nc = _nyasarFlip ? '#22c55e' : '#6b7280';
// Gunakan inline style — JANGAN CSS animation class
legendHtml += `<span style="color:${_nc}">⚠️ File Nyasar</span>`;
```

- Timer `_nyasarTimer` interval: **500ms** (JANGAN ubah ke 700ms atau lainnya)
- CSS animation `nyasarBlink`: **1s step-end** (JANGAN smooth/ease/linear)
- **ALASAN**: Setiap kali `drawDonut()` reset `innerHTML`, CSS `@keyframes` restart dari 0%
  (abu-abu) → legend selalu abu-abu tidak sinkron. Inline style langsung dari `_nyasarFlip`
  dijamin sinkron dengan canvas arc

### 6. DEADLINE PANEL TV (PRODUKSI): EXCLUDE SIAP_JEMPUT
**File**: `index.html` — `renderDeadlineAlerts()`

```javascript
// WAJIB — exclude SIAP_JEMPUT dan SELESAI dari deadline panel
const active = jobs.filter(j => j.status !== 'SELESAI' && j.status !== 'SIAP_JEMPUT');
```

- SIAP_JEMPUT dan SELESAI TIDAK ditampilkan di panel deadline TV
- **TAPI** deadline text di kartu/baris job TETAP merah jika overdue, apapun statusnya
  (termasuk SIAP_JEMPUT dan SELESAI) — cek: `const overdue = j.deadline && dd < 0`

### 7. FOLDER FIBER: WAJIB DIBUAT DI BACKEND + SET file_dxf + AUTO-MOVE DXF
**File**: `db.php` — `createFiberFolder()`, `moveDxfToJobFolder()`, `japi/jobs.php` POST

```
Struktur: /home/barokah/fiber/SYSTEM JOB DASHBOARD/{finance}/{customer-address}/{Bulan Tahun}/
```

- Folder WAJIB dibuat **inline di backend** (`japi/jobs.php` POST) via `createFiberFolder()` — bukan fire-and-forget dari frontend
- `file_dxf` di JobDetails WAJIB berisi path folder DXF (dari FiberFolders) — JANGAN NULL
- Dedup by phone: jika nomor HP pelanggan sama → reuse folder level pelanggan
- **JANGAN** andalkan `_createFiberFolder()` frontend (fire-and-forget, bisa gagal diam-diam)
- **AUTO-RENAME DXF**: SEMUA DXF yang terhubung ke job WAJIB di-rename dengan **prefix kode JO** (contoh: `JO-20260305-002_namafile.dxf`)
- **MULTI-PART LABEL**: Part 2 dst diberi label `_Part2`, `_Part3` (contoh: `JO-20260305-002_Part2_namafile.dxf`)
- **AUTO-MOVE DXF**: DXF WAJIB dipindahkan ke folder tempat SVG berada (1 folder dengan SVG)
- Berlaku di **SEMUA** mekanisme koneksi DXF:
  - `designer-import-dxf.php`: import via portal desainer → rename prefix JO + Part label + `moveDxfToJobFolder()`
  - `get-fiber-dxf.php`: saat scan → auto-match by JO → `moveDxfToJobFolder()`
  - `connect-fiber-dxf.php`: saat "Hubungkan" manual → `moveDxfToJobFolder()`
  - Helper `moveDxfToJobFolder()` di `db.php`: rename (prefix JO) + move + update DB (cek duplikat agar tidak double prefix)
- **ALASAN**: DXF harus 1 folder dengan SVG agar produksi mudah akses. Nama file dengan kode JO memudahkan identifikasi.

---

## ARSITEKTUR SINGKAT

```
Browser → Nginx
  ├── /api/    → Express invoice backend port 5000 (JANGAN DIUBAH)
  ├── /japi/   → PHP-FPM → MySQL Dashboard_BCM
  ├── /sse/    → Node.js SSE server port 3005 (real-time push)
  └── /*.php   → PHP-FPM → MySQL Dashboard_BCM
```

- **Dashboard_BCM** = DB utama dashboard
- **JobQueue** = DB invoice backend (baca CNC Jobs read-only saja)
- `index.html` = satu file besar, semua UI + JS
- `db.php` = shared config DB + JWT_SECRET + `notifySSE()` helper
- `sse-server.js` = Node.js SSE server (PM2: `sse-dashboard-bcm`, port 3005)
  - `GET /stream?token=JWT` → SSE stream untuk browser
  - `POST /notify` → internal, PHP kirim event setelah mutasi data
  - `GET /status` → monitoring (jumlah client, eventId)

### 8. DETEKSI INTERNET: PAKAI HEADER CF-CONNECTING-IP, BUKAN SERVER_PORT
**File**: `db.php` — fungsi `checkInternetAccess()`

```php
// WAJIB — deteksi internet berdasarkan Cloudflare header
$cfIp = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
$isInternet = !empty($cfIp);
if (!$isInternet) return true; // LAN langsung → selalu boleh

// WiFi bengkel: jika IP publik client = IP publik server → izinkan
$serverIp = _getServerPublicIp($pdo);
if ($serverIp && $cfIp === $serverIp) return true;
```

- **JANGAN** pakai `$_SERVER['SERVER_PORT']` untuk deteksi internet vs LAN
- Cloudflared tunnel proxy ke port **3003** (bukan 80) → `SERVER_PORT` selalu `3003` → tidak bisa dipakai
- Satu-satunya cara deteksi: ada/tidaknya header `CF-Connecting-IP` dari Cloudflare
- WiFi bengkel (IP publik sama): `_getServerPublicIp()` cache 1 jam di Settings → bandingkan dengan `CF-Connecting-IP`
- Admin selalu boleh (return true di awal fungsi)
- Setting per user: `internet_user_{id}` / `internet_designer_{id}` di tabel Settings
- **JIKA ADA FITUR BARU yang menyentuh `checkInternetAccess()`, routing Cloudflare/nginx, atau deteksi jaringan → KONFIRMASI KE USER dulu dampaknya**
- **ALASAN**: Bug fatal — cloudflared ke port 3003 membuat SERVER_PORT=3003 → semua user lolos blokir internet

### 9. GOOGLE DRIVE BACKUP: API LANGSUNG, TANPA RCLONE
<!-- (renumbered from 8) -->
**File**: `index.html` (tab Backup), `gdrive-callback.php`, `japi/backup.php`

- Admin menghubungkan Google Drive hanya melalui Login Google (OAuth).
- Upload, verifikasi, dan copy fiber memakai Google Drive API langsung.
- Token privat disimpan di `gdrive-oauth.json`; file ini tidak boleh masuk GitHub.
- File besar wajib memakai upload resumable dan diverifikasi size serta checksum cloud.
- **ALASAN**: pemilik pada 2026-09-05 meminta dependency dan config rclone dihapus dari Dashboard.

#### Kontrak backup fail-closed (WAJIB)

- Katalog resmi: `app/Backup/BackupCatalog.php`; runbook: `docs/BACKUP-RECOVERY.md`
- Database wajib: `Dashboard_BCM`, `shop`, `mitra`, `JobQueue`, `Cashflow_BCM`, `whatsapp`
- Media wajib: `designs/`, `payment/`, `audio/`, `voice-messages/`, serta copy fiber
- Integrasi wajib: paket source/config/lampiran Cashflow, Mitra, dan WhatsApp; cache WA/profil browser live tidak dianggap data kanonik
- Setiap artefak wajib punya checksum SHA-256 dan upload harus diverifikasi
- Kegagalan Google Drive wajib menghasilkan exit non-zero; dilarang menelan error
- Dilarang memakai operasi cloud yang meneruskan penghapusan lokal ke histori backup
- Perubahan wajib lulus `php tools/check-backup-contract.php`
- **ALASAN**: status sukses semu pernah menyembunyikan token `invalid_grant` berbulan-bulan

### 10. LOG PEMBARUAN (CHANGELOG): WAJIB UPDATE SETIAP PERUBAHAN
**File**: `japi/changelog.php` — tabel `LogUpdate`

- Catatan user 2026-05-02: aplikasi job punya fitur **Log Pembaruan / catat log**; setiap perubahan di aplikasi ini harus dicatat di sana.
- **WAJIB** insert entry ke tabel `LogUpdate` setiap kali ada perubahan fitur/fix/update
- Format: `INSERT INTO LogUpdate (version, title, description, created_at) VALUES (?, ?, ?, NOW())`
- Versi mengikuti **semver**: patch (fix kecil) = x.y.Z+1, minor (fitur baru) = x.Y+1.0, major = X+1.0.0
- Description: daftar bullet menggunakan `•` (bullet unicode), pisahkan antar baris dengan `\n`
- **JANGAN** selesaikan task tanpa meng-insert log pembaruan
- **ALASAN**: User ingin semua perubahan tercatat. Ini aturan wajib — bukan opsional.

### 11. PETUNJUK RECOVERY: WAJIB UPDATE JIKA ADA PERUBAHAN SISTEM
**File**: `Petunjuk Recovery.txt`

- File `Petunjuk Recovery.txt` berisi panduan lengkap disaster recovery
- **WAJIB** diperbarui jika ada perubahan: struktur direktori, tabel DB, config file, prasyarat sistem, alur backup/restore
- File ini ter-backup otomatis (masuk di source backup + config backup)
- **ALASAN**: Petunjuk harus selalu akurat agar recovery bisa dilakukan kapan saja

### 12. VISIBILITAS MENU BERDASARKAN ROLE — ATURAN KETAT
**File**: `index.html` — bagian init role visibility

| Menu/Fitur | Siapa yang boleh lihat |
|---|---|
| Log Pembaruan (`btnChangelog`) | **Admin only** |
| Rekam Suara (`btnVoiceRecord`) | **Admin only** |
| Pengaturan WA / tab `wakeuangan` | **Admin only** |
| Pesan Berjalan (`btnBroadcast`) | Admin + Sales |
| Bunyikan Bel (`btnBell`) | Admin + Sales |
| Tombol WA Offline (merah) | Admin (semua session) / Sales (hanya session miliknya) |
| + Nota, + Penawaran | Admin + Sales (fungsi `canCreate()`) |

- **JANGAN** menambahkan menu/tombol admin (Log Pembaruan, Pengaturan WA, dsb) yang visible untuk semua role
- **SELALU** cek `isAdmin` atau permission yang sesuai sebelum menampilkan tombol/menu baru
- Jika ragu apakah fitur baru harus admin-only → **TANYA USER dulu**
- **ALASAN**: Sales/produksi/finishing tidak boleh lihat data internal seperti changelog, konfigurasi WA, dll

### 13. AUDIO TV DAN PENGUMUMAN TERJADWAL — WAJIB TETAP HIDUP
**File**: `index.html`, `assets/js/tv-audio.js`, `assets/js/tv-announcements.js`, `japi/announcements.php`

- Bel, broadcast, jingle, voice note, dan alarm wajib memakai koordinator audio bersama serta mempertahankan mekanisme re-arm setelah pembaruan halaman.
- Status suara hanya boleh dianggap siap bila Web Audio dan pemutar media sama-sama aktif; kegagalan wajib terlihat pada tombol aktivasi.
- Pengumuman terjadwal hanya boleh berbunyi pada akun `job_produksi` asli. Admin, Sales/Finance, Finishing, dan View-As wajib senyap.
- Jadwal wajib menghormati hari pilihan serta kalender Libur, maksimal sekali per `tanggal + ID + revisi`, dan tidak boleh memotong voice note.
- Server wajib menyiapkan MP3 sebelum menyimpan jadwal (fail-closed). MP3 berada di `voice-messages/`, ikut backup, dan tidak boleh dihapus otomatis.
- Setiap perubahan audio, role, kalender, polling/SSE, service worker, atau alur update wajib menjalankan `tests/tv-audio-contract.test.js`, `tests/tv-announcement-contract.test.js`, dan `tests/announcement-schedule.test.php`.
- Uji speaker/TV nyata hanya dilakukan dengan izin eksplisit pemilik.
- **ALASAN**: pembaruan aplikasi pernah membuat seluruh audio TV berhenti tanpa status kegagalan yang jelas.

### 14. KONTRAK PERFORMA REQUEST DAN VOICE — DILARANG MUNDUR
**File**: `index.html`, `japi/voice.php`, `app/Audio/VoiceTtsQueue.php`, `tools/process-voice-tts.php`

- GET identik wajib berbagi satu Promise melalui single-flight agar polling/SSE tidak membuat query paralel yang sama.
- Event SSE jobs/stats dan inbox terkait wajib melalui debounce refresh gabungan.
- Publish TTS voice hanya boleh enqueue; akses layanan TTS eksternal wajib dilakukan worker `dashboard-voice-tts.service`, bukan PHP-FPM.
- Rekaman mikrofon wajib dikirim multipart biner. Dilarang mengembalikan base64 karena menambah ukuran dan beban memori.
- Worker wajib auto-restart, punya health check, retry terbatas, dan hanya menerbitkan `voice_changed` setelah MP3 siap.
- PHP-FPM Dashboard memakai konfigurasi sumber `config/php-fpm-dashboard.conf`: maksimum 8 worker, recycle 400 request, upload 10 MB, dan slowlog 2 detik.
- Perubahan kontrak wajib menjalankan `tests/dashboard-request-coordinator.test.js`, `tests/voice-queue-contract.test.js`, `tests/voice-tts-queue.test.php`, serta `php tools/process-voice-tts.php --health`.
- **ALASAN**: TTS sinkron pernah menahan worker PHP saat beberapa role menggunakan aplikasi dan memicu 504.

### 15. KARTU DETAIL NOTA — WAJIB RESPONS CEPAT
**File**: `index.html`, `get-fiber-dxf.php`

- Klik kartu wajib langsung menampilkan kerangka loading sebelum menunggu jaringan.
- Nota sebelum tahap `SVG_TO_DXF` dilarang menunggu scan folder fiber.
- Scan fiber wajib single-flight dan snapshot kosong tetap dicache; ketiadaan DXF bukan alasan untuk scan ulang ribuan file.
- Setelah data utama Nota diterima, kartu wajib dirender tanpa menunggu voucher, bukti status, pembayaran, media tambahan, atau kebutuhan DXF; data opsional mengisi bagiannya secara asinkron sesudah render.
- Perubahan wajib menjalankan `tests/job-detail-performance-contract.test.js`.
- **ALASAN**: detail Nota tanpa DXF pernah memindai sekitar 7.694 file pada setiap klik sehingga modal terasa lama.

### 16. STARTUP DASHBOARD — RINGKASAN DULU, DETAIL SESUAI KLIK
**File**: `index.html`, `japi/jobs.php`, `japi/stats.php`, `db.php`

- Splash hanya boleh menunggu `stats_range_global` dan ringkasan dashboard.
- Dilarang mengambil ratusan Nota lengkap pada startup, safety polling, atau event SSE.
- Daftar Nota dimuat per status, tanggal, atau scope; detail lengkap hanya dimuat melalui endpoint per ID.
- Rentang Hari/Minggu/Bulan/Tahun membatasi histori `SELESAI`, tetapi tidak boleh menyembunyikan job aktif lama.
- Kalender startup memakai agregat tanggal/status, bukan isi Nota.
- Cache daftar wajib berumur pendek dan dihapus saat SSE memberitakan perubahan job/rentang.
- Perubahan wajib menjalankan `tests/dashboard-lazy-loading-contract.test.js`.
- **ALASAN**: startup pernah mengirim lebih dari 1 MB untuk 414 Nota walau layar awal hanya membutuhkan hitungan.

## LARANGAN GLOBAL

- **DILARANG** tampilkan IP address di output apapun → gunakan `https://job.barokahcncmadura.my.id`
- **DILARANG** edit file di `/home/barokah/invoice/` atau pm2 `backend-invoice`
- **DILARANG** commit/push tanpa instruksi eksplisit dari user
