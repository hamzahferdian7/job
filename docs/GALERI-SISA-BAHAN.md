# Galeri Sisa Bahan

Galeri ini mencatat sisa plat untuk admin dan tim produksi. Ukuran standar awal
adalah 120 × 240 cm. Metadata tersimpan di database `Dashboard_BCM`, sedangkan
screenshot tersimpan di `designs/material-remnants/`; keduanya sudah termasuk
kontrak backup Dashboard BCM.

## Kontrak pencatatan

- **Catat Manual** dipakai untuk stok fisik lama, termasuk plat yang nama
  pelanggan, No. JO, pemilik bahan, atau jenis materialnya sudah tidak
  diketahui. Form manual tidak meminta empat identitas tersebut; nilai kosong
  disimpan sebagai belum diketahui dan tidak boleh diisi dengan tebakan.
- Sebelum mengisi manual, operator dapat mencari **No. JO**, nama pelanggan,
  atau alamat. Server membentuk pola regex dari kata pencarian yang sudah
  di-escape, lalu hanya menampilkan kandidat yang seluruh katanya cocok pada
  No. JO, nama, atau alamat. Input operator tidak pernah dieksekusi sebagai
  regex mentah. Memilih kandidat menampilkan ringkasan nama pelanggan, No. JO,
  pemilik bahan, alamat, serta material di bawah pencarian; operator kemudian
  memilih kombinasi material dan tebal yang sesuai.
- Satu JO dapat memiliki beberapa ketebalan. Karena itu, setiap kombinasi
  material dan tebal dari baris ukuran Nota ditampilkan sebagai pilihan. Sistem
  tidak mengambil tebal dari baris pertama bila pilihan lebih dari satu.
- Plat utuh yang biasa dipakai Barokah CNC Madura berukuran **120 × 240 cm**.
  Catat Manual selalu memakai ukuran ini, sehingga input ukuran plat awal tidak
  ditampilkan dan tidak dapat diubah dari form.
- Operator hanya mengisi lebar dan panjang sisa efektif. Persentase area dihitung
  otomatis dari ukuran tersebut dan ditampilkan di dalam preview plat. Input
  tepian terkecil tidak digunakan pada alur Catat Manual.
- Catatan sisa baru selalu masuk sebagai **Tersedia**. Dari galeri, tombol
  **Tandai terpakai** mengubahnya menjadi terpakai sebagian, lalu tombol
  **Tandai habis** menyelesaikan status saat plat benar-benar habis. Status
  cutting tidak diisi dari Catat Manual.
- Ketebalan wajib mencatat satu lembar plat sisa. Field menerima angka dengan
  satu pemisah desimal koma atau titik, misalnya `1,2` atau `1.2`.
- Tombol **Pilih gambar** pada **Ganti/tambah gambar** memakai chooser bawaan
  Android yang sama dengan tombol **+ Bukti Transaksi** di Cashflow. Dashboard
  tidak membuat menu Kamera/Galeri sendiri. Hanya satu foto JPG, PNG, atau WebP
  yang diterima, lalu tampil sebagai thumbnail dan preview sebelum disimpan.
- Pelacakan otomatis dari DXF hanya memakai **outline terluar bentuk desain**
  untuk menghitung bidang yang terpakai. Motif dan garis detail di dalam bentuk
  tidak ikut dihitung. Data otomatis tetap menjadi bahan pemeriksaan operator.

Pelacakan outline DXF belum diaktifkan pada tahap ini. Ketentuan di atas menjadi
kontrak implementasi agar parser berikutnya tidak memasukkan motif sebagai luas
desain dan tidak mengarang identitas stok.

## Cara bahan tercatat

1. `FILE_LOADED` membuat/memilih sesi plat yang belum dipotong.
2. `ESTIMATE` tetap berarti **Belum cutting**. Ini mengikuti perilaku WinPy rev6.
3. `START`, `PAUSE`, atau `ALARM` berarti sesi sedang/pernah cutting dan perlu
   diperiksa bila proses berhenti.
4. Hanya `FINISH` yang mengubah status mesin menjadi **Sudah cutting**.
5. Admin/produksi membuka **Sisa Bahan**, memakai pencarian JO bila data masih
   dapat ditelusuri, lalu memeriksa foto dan fisik plat untuk memilih tebal serta
   mengisi ukuran efektif.
6. Sisa baru tersimpan sebagai **Tersedia**. Saat digunakan, operator menekan
   **Tandai terpakai** dari kartu galeri, lalu **Tandai habis** bila plat sudah
   benar-benar tidak tersisa. Keputusan tetap mengikuti kondisi fisik.

Status mesin dan status fisik sengaja dipisah. Contohnya, plat dapat berstatus
`CUT` tetapi masih `AVAILABLE`, atau sudah `USED` walau histori cutting tetap ada.

## Tab Dashboard

Modal **Sisa Bahan** selalu membuka tab **Galeri Sisa Bahan** lebih dahulu. Tab
ini hanya memuat pencarian, filter, ringkasan stok, kartu galeri, dan tombol
**+ Catat Manual**. Filter terakhir dipertahankan ketika operator berpindah tab.

Tab **Monitor XC3000S** mempertahankan preview mesin, progres cutting, aktivitas
tombol, No. JO, sumber file, dan status agent. Status monitor baru diminta ketika
tab tersebut dibuka, sedangkan refresh daftar stok hanya berjalan ketika tab
galeri aktif. Pemisahan ini menjaga galeri cepat dipindai tanpa menghilangkan
alat diagnosis mesin.

Tab dapat dipindah dengan klik, Enter, Space, panah kiri/kanan, Home, dan End.
Escape menutup modal dan fokus kembali ke tombol yang sebelumnya membuka modal.
Saat editor tambah atau ubah dibuka, tab disembunyikan sementara agar fokus tetap
pada pencatatan bahan. Tombol **Batal** mengembalikan operator ke galeri.

## Rencana bantuan AI Vision

AI Vision belum diaktifkan pada perubahan tab ini. Alur berikut menjadi sasaran
tahap penyempurnaan agar hasil ukur tetap dapat diperiksa operator:

1. Operator mengambil satu foto tegak lurus yang memuat sisa bahan dan acuan
   skala sumbu X serta Y.
2. Sistem menyimpan foto melalui field gambar yang sama dengan
   **Ganti/tambah gambar**, lalu Vision mengusulkan kontur, lebar, panjang, luas,
   dan tingkat keyakinan.
3. Hasil Vision tampil sebagai usulan, bukan keputusan final. Operator dapat
   menggeser titik kontur atau mengoreksi ukuran sebelum menyimpan.
4. Kontur yang disetujui disimpan pada `geometry_json`; foto asli tetap menjadi
   bukti visual privat dan ikut kontrak backup.
5. Vision tidak boleh otomatis menetapkan **Waste**, menghapus foto, atau
   mengganti status stok tanpa konfirmasi operator.

## Kesiapan nesting

Screenshot berguna untuk pengecekan visual, tetapi nesting otomatis membutuhkan
kontur vektor. Kolom `geometry_json` sudah disediakan agar WinPy final dapat
mengirim polygon/available regions tanpa migrasi database baru. Selama kontur
belum dikirim, kartu menampilkan **Preview/manual, kontur belum tersedia**.

Untuk sumber DXF, bidang terpakai dihitung dari outline terluar tiap bentuk
desain pada plat standar 120 × 240 cm. Jalur motif, ukiran, dan detail internal
diabaikan agar tidak menambah atau mengurangi footprint bentuk utama.

Format awal yang disarankan untuk WinPy final:

```json
{
  "coordinate_unit": "cm",
  "sheet": { "width": 120, "height": 240 },
  "available_regions": [
    { "points": [[0, 0], [120, 0], [120, 97], [0, 97]] }
  ]
}
```

## Aplikasi operator Windows dengan UI

`xc3000s_operator.py` memadukan pola parser WinPy rev6 dengan integrasi Galeri
Sisa Bahan. Aplikasi memakai `pywinauto` untuk membaca kontrol UI Automation
XC3000S secara **read-only**. Aplikasi tidak memanggil `click`, `type_keys`, atau
fungsi lain yang mengendalikan mesin.

Layar operator menampilkan:

- lebar dan panjang plat terdeteksi dalam cm; `1200 × 2400 mm` otomatis
  dinormalisasi menjadi `120 × 240 cm`;
- status koneksi jendela XC3000S, sumber pembacaan, serta koneksi webhook;
- status mesin dan riwayat tombol Start, Pause, Resume, serta Stop;
- tabel event, sumber event, dan status terkirim/antre;
- konfigurasi data job aktif serta tab inspeksi kontrol `pywinauto`;
- log lokal berotasi dan antrean offline yang dicoba ulang otomatis.

## Agent background dan keamanan saat UI ditutup

Monitoring dan UI berjalan sebagai dua proses terpisah. `--agent` memiliki lock
single-instance, sehingga membuka launcher berkali-kali tidak menggandakan
pengiriman event. Menutup tombol **X** hanya menutup UI; agent tetap membaca
XC3000S, mengirim/retry webhook, dan memperbarui heartbeat.

Data operasional lokal berada di folder komputer operator:

- `debug\xc3000s-agent.log`: log agent berotasi;
- `debug\xc3000s-events.jsonl`: histori event lokal maksimal sekitar 5 MB;
- `.state\xc3000s-agent-status.json`: heartbeat, status koneksi, ukuran, tombol,
  dan 250 event terakhir untuk memulihkan tampilan UI;
- `.state\pending-ui\`: payload yang menunggu webhook berhasil;
- `.state\xc3000s-operator-state.json`: sesi plat dan urutan event.

PS1 menambahkan `BCM-XC3000S-Agent.vbs` ke Startup akun Windows operator. Setelah
komputer restart/login, agent kembali berjalan otomatis tanpa membuka UI. UI
normal hanya berada di Dashboard web. UI desktop lama hanya dapat dibuka manual
dengan opsi `-DebugUi` untuk troubleshooting pengembang.

Agent juga mengirim heartbeat ringan setiap 5 detik. Bagian dalam donat
Dashboard admin dan produksi menampilkan status XC3000S serta No. JO aktif
dengan tulisan mengikuti lengkungan donat:

- **Proses Cutting**: hijau;
- **Pause**: kuning;
- **Alarm**: merah;
- **Idle**: warna netral Dashboard;
- **Tidak Terhubung**: abu-abu bila aplikasi XC belum ditemukan atau heartbeat
  agent berhenti lebih dari 20 detik.

Heartbeat hanya memperbarui presence mesin; ia tidak membuat kartu sisa bahan
atau histori cutting palsu. Klik status di dalam donat membuka Galeri Sisa Bahan.

Mode sumber disimpan pada `xc3000s.operator.json`; nilai bawaan memakai
`pywinauto` dan pengubahan manual hanya diperlukan saat troubleshooting:

1. `pywinauto`: membaca teks Document/Edit langsung dari jendela XC3000S;
2. `log_file`: membaca AheadLog atau `log.txt` terstruktur sebagai fallback;
3. `hybrid`: memakai keduanya dengan deduplikasi singkat untuk event sama.

## Fiber sebagai lokasi penitipan/master

Folder berikut hanya menjadi **tempat penitipan paket**, bukan lokasi runtime:

`fiber data:\SYSTEM JOB DASHBOARD\Property\XC3000S Monitor`

Tidak ada aplikasi, timer, atau monitor yang dijalankan dari folder Fiber.
Launcher update memasang paket ke folder lokal
`C:\RaytoolSoftware\XC3000S Monitor\`, lalu menjalankannya di komputer mesin.

Paket Fiber sengaja hanya berisi empat file:

- `xc3000s_operator.py`;
- `xc3000s.ps1` sebagai installer, launcher, dan fallback monitor;
- `UPDATE OTOMATIS DAN JALANKAN.vbs` sebagai satu-satunya tombol operator;
- `.xc3000s-webhook-token` sebagai secret terpisah.

Buka folder paket di Fiber lalu double-click
`UPDATE OTOMATIS DAN JALANKAN.vbs`. Pada pemakaian pertama, launcher memverifikasi
SHA-256 empat file lokal, memasangnya ke `C:\RaytoolSoftware\XC3000S Monitor`,
membuat `.venv`, memasang dependency, menjalankan self-test, memulai agent
background tanpa jendela, serta memasang auto-start saat login. Pada pemakaian
berikutnya hanya file dengan hash berbeda yang disalin; bila tidak ada update,
launcher langsung memastikan agent aktif. File VBS yang sama juga dapat diklik
dari folder lokal saat Fiber tidak tersedia. Jangan memakai **Run as
administrator** karena mapped drive dapat berbeda dari sesi operator.
Setelah pemeriksaan selesai, VBS menampilkan notifikasi kecil terhubung/gagal
tanpa console. Jika koneksi belum siap, log diagnosis dibuka otomatis di Notepad.

Mulai versi `2.0.3`, fungsi update dan jalankan digabung menjadi satu VBS. Dua
launcher lama dihapus otomatis dari Fiber dan folder lokal. Mutex updater dan
pemeriksaan PID/fingerprint memastikan double-click berulang maupun pergantian
versi tidak menghasilkan dua agent aktif bersamaan.

Mulai versi `2.0.4`, pembuatan `.venv`, pemasangan dependency, self-test, dan
pemeriksaan agent memakai proses native `CreateNoWindow`. Jalur normal memakai
`pythonw.exe` dan mengembalikan hasil lewat JSON lokal, sehingga kotak
`python.exe` tidak bergantung pada keadaan title bar atau proses cutting. Pola
versi title bar juga menerima pemisah titik, garis miring, garis miring balik,
strip, atau garis bawah, termasuk suffix build seperti `.25133`.

Mulai versi `2.0.5`, pemilihan jendela memberi prioritas pada title bar mesin
yang memuat versi `2.4.24720...` dan menolak Explorer bernama `XC3000S Monitor`
serta UI monitor sendiri. Config dengan endpoint LAN lama `:3003` dimigrasikan
ke endpoint HTTPS Dashboard karena log komputer mesin menunjukkan timeout.
Penulisan status atomik juga mencoba ulang ketika Windows mengunci file sesaat.

Mulai versi `2.1.0`, monitor memprioritaskan data produksi, bukan sekadar preview. Versi `2.1.1`
memilih jendela XC berukuran terbesar agar panel canvas kecil tidak menghalangi pembacaan
persentase, waktu Processing, title DXF, dan log tombol pada jendela utama.

Versi `2.1.2` memakai PID panel yang ditemukan untuk membuka seluruh jendela milik proses XC,
lalu memilih jendela proses terbesar. Judul, ukuran piksel, PID, jumlah kandidat, dan strategi
koneksi ikut dikirim dalam heartbeat agar salah sasaran jendela dapat didiagnosis dari server.

Versi `2.2.0` menolak Notepad, Explorer, PowerShell, terminal, serta file monitor sebagai
kandidat XC. Agent online dan aplikasi XC terhubung ditampilkan sebagai dua keadaan terpisah,
sehingga indikator tetap abu-abu bila hanya agent yang hidup. Urutan dua belas aktivitas tombol
terakhir tampil pada panel **AKTIVITAS TOMBOL** di Galeri Sisa Bahan. Enam aktivitas terakhir
juga tampil pada baris **XC otomatis** di detail JO yang berhasil dicocokkan; `CONTINUE`
ditulis sebagai `RESUME` agar mudah dikenali operator.
Baris `Have select ... object` dan `Pierce Number` menjadi total objek vektor;
nilai `Processing` XC dan waktu proses dibaca langsung. Event tombol Start,
Continue, Pause, dan Stop dari log menjadi penentu status mesin. Canvas nesting
dianalisis lokal untuk mencari jumlah bentuk; hijau biasanya berarti belum
dikerjakan, kuning berarti aktif, dan putih hanya menjadi petunjuk lintasan yang
sudah dilewati. Karena warna XC dapat berubah menurut mode tampilan, warna bukan
sumber utama. Counter selesai direkonsiliasi dengan persen Processing dan log;
selama belum ada event FINISH, Dashboard secara jujur menandainya **Perkiraan**.
Pembacaan tetap read-only dan tidak pernah menekan kontrol mesin.

Relasi mesin ke nota divalidasi terhadap job pada tahap `SVG_TO_DXF`,
`ANTRI_CUTTING`, `PROSES_CUTTING`, atau `FINISHING`. Urutan pencocokannya ialah
No. JO eksplisit, No. JO utuh di nama DXF/title bar, kemudian satu-satunya job
yang sedang `PROSES_CUTTING` bila hasilnya tidak ambigu. Bila ada dua job proses
cutting dan nama DXF tidak membawa JO, sistem tidak menebak. Detail nota
menampilkan baris **XC otomatis** di bawah counter cutting manual; data mesin
tidak menimpa checklist per item karena satu bentuk nesting belum tentu sama
dengan satu baris ukuran pada nota.

Jika launcher gagal, pesan lengkap tetap tersimpan lokal di
`debug\xc3000s-launcher.log`. Kegagalan startup agent juga dapat diperiksa di
`debug\xc3000s-agent.log`. Kirim dua file ini saat troubleshooting; keduanya
tidak memuat nilai token webhook.

Mulai versi `1.3.2`, output self-test hanya memakai karakter yang aman untuk
console Windows lama. Error `charmap codec can't encode character` tidak lagi
membatalkan instalasi setelah dependency selesai dipasang.

Mulai versi `1.3.3`, output `pip` dan self-test instalasi pertama dipisahkan dari
objek runtime PowerShell. Error `The property 'pythonw' cannot be found` tidak
lagi muncul setelah dependency berhasil dipasang.

Mulai versi `1.3.4`, pola judul bawaan juga mengenali `Normal cutting`. Config
lama dengan pola bawaan dimigrasikan otomatis saat dibaca, sehingga agent tetap
dapat menemukan jendela XC3000S ketika title bar berubah selama proses cutting.

Mulai versi `1.3.5`, kesehatan jendela diperiksa melalui handle dan pembacaan
judul yang tersedia pada `UIAWrapper`. Method `exists()` yang hanya dimiliki
`WindowSpecification` tidak lagi dipanggil, sehingga pembacaan dapat terus
berjalan setelah koneksi pertama.

Mulai versi `2.0.0`, komputer mesin hanya menjalankan agent headless. Agent
mengambil screenshot jendela XC secara read-only setiap 5 detik, mengecilkannya
menjadi JPEG, dan hanya mempertahankan frame terbaru di server. Frame yang sama
tidak dikirim terus-menerus dan antrean jaringan hanya menyimpan satu frame
terbaru. Dashboard admin/produksi menampilkan status, JO, source file, versi
agent, dan preview tersebut; web tidak menyediakan kontrol untuk menekan tombol
mesin.

Perintah PowerShell berikut hanya diperlukan untuk troubleshooting manual:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\xc3000s.ps1
```

Semua config, state, antrean, dan debug dibuat lokal setelah dijalankan, bukan
disimpan dalam paket Fiber.

Mode troubleshooting tersedia tanpa file launcher tambahan:

```powershell
# Pasang dependency dan uji tanpa membuka UI.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\xc3000s.ps1 -InstallUi

# Jalankan UI desktop lama hanya untuk troubleshooting pengembang.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\xc3000s.ps1 -DebugUi

# Jalankan bridge PowerShell lama sebagai fallback.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\xc3000s.ps1 -LegacyMonitor

# Lihat heartbeat/status agent; exit code 0 berarti agent hidup.
.\.venv\Scripts\python.exe .\xc3000s_operator.py --agent-status
```

Saat ada perbaikan, operator cukup menjalankan
`UPDATE OTOMATIS DAN JALANKAN.vbs` dari Fiber. Launcher mempertahankan data
operasional lokal komputer mesin:

- `xc3000s.operator.json` bila pernah dibuat atau disesuaikan;
- `.venv\`, `.state\`, dan `debug\`.

Token lokal disinkronkan dari token master Fiber agar rotasi kredensial server
tidak membuat agent lama kehilangan koneksi.

Launcher membandingkan nomor versi dan fingerprint SHA-256 source pada heartbeat, meminta
agent lama berhenti, menunggu PID dan lock lama lepas, kemudian baru menjalankan
agent baru. Bila agent lama macet, upgrade dibatalkan dengan error sehingga dua
agent tidak pernah sengaja berjalan bersamaan. Fingerprint membuat perbaikan
tetap terdeteksi walau pengembang lupa menaikkan nomor versi.

## Pemasangan bridge PowerShell fallback

File master/fallback berada di:

`fiber data:\SYSTEM JOB DASHBOARD\Property\XC3000S Monitor\xc3000s.ps1`

Source teruji berada di `scripts/windows/`. File Fiber tidak dijalankan langsung.
Bila permission folder Fiber hanya
memberi akses tulis kepada `www-data`, admin dapat memasangnya melalui aksi
`POST /japi/material-remnants.php?action=install-bridge`; target path dikunci
server dan tidak menerima path dari request.

Konfigurasi `log_path`, URL, pola jendela, dan metadata job memakai default
internal atau `xc3000s.operator.json` pada komputer operator. UI web tidak dapat
mengubah file lokal ini, sehingga perubahan teknis dilakukan hanya saat
troubleshooting. PowerShell fallback juga dapat membaca config tersebut.
Installer server membuat token acak `.xc3000s-webhook-token` dengan mode `0660`;
PowerShell/Python membaca environment lebih dulu lalu memakai file ini.

Token harus sama pada dua sisi dan tidak boleh ditulis di source:

- Server: installer menyimpan hash token di `Dashboard_BCM.Settings`. Nilai
  `MATERIAL_REMNANT_WEBHOOK_TOKEN` pada `config.local.php` atau environment
  tetap dapat dipakai sebagai override.
- Windows: set environment `BCM_GALERI_WEBHOOK_TOKEN` pada akun yang menjalankan
  script.

Contoh pengaturan environment Windows untuk akun aktif:

```powershell
[Environment]::SetEnvironmentVariable(
    "BCM_GALERI_WEBHOOK_TOKEN",
    "GANTI-DENGAN-TOKEN-ACAK-PANJANG",
    "User"
)
```

Tutup dan buka ulang PowerShell setelah mengubah environment. Jalankan bridge:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\xc3000s.ps1
```

Parser dapat diperiksa tanpa mesin, config, atau koneksi webhook:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\xc3000s.ps1 -SelfTest
```

Periksa config aktif dan token tanpa mengirim webhook:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\xc3000s.ps1 -CheckConfig
```

## Troubleshooting

Smoke test server lengkap dapat dijalankan tanpa meninggalkan kartu tes:

```bash
php tools/check-material-remnant-runtime.php
```

- Exit code `2`: config atau environment token belum siap; sinkronisasi sengaja
  dihentikan agar tidak berjalan tanpa autentikasi.
- Tombol **Tes Koneksi Server** memeriksa URL dan token tanpa membuat kartu uji.
- Tombol **Pindai Kontrol XC** menampilkan tipe, teks, dan Automation ID untuk
  membantu penyesuaian saat versi UI XC3000S berubah.
- `python xc3000s_operator.py --self-test` menguji parser, konversi ukuran,
  lifecycle, serta antrean tanpa membuka UI, koneksi mesin, atau webhook.
- `python xc3000s_operator.py --check-config` memeriksa config dan keberadaan
  token tanpa mengirim data.
- `python xc3000s_operator.py --test-server` menguji URL serta autentikasi token
  melalui health-check tanpa membuat kartu galeri.
- Folder `debug\` berisi log berotasi; folder `.state\pending-ui` berisi event
  yang belum diterima server. Nilai token tidak ditulis ke kedua lokasi tersebut.
- Event masuk folder `.state\pending`: jaringan/webhook gagal. File dicoba ulang
  otomatis dan baru dihapus setelah server mengonfirmasi sukses.
- Kartu **Perlu dilengkapi**: nomor JO tidak terbaca dari nama file atau tidak
  ditemukan di `JobDetails`; lengkapi manual di galeri.
- Gambar tidak muncul: cocokkan `capture_window_title` dengan judul jendela
  XC3000S. Event/status tetap tersimpan walau screenshot gagal.
- `ESTIMATE` tidak boleh dibaca sebagai selesai. Periksa event `FINISH` bila
  status **Sudah cutting** tidak pernah muncul.
