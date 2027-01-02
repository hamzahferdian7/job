# Otomatisasi Verifikasi Pembayaran BRImo

Dokumen ini menjelaskan arsitektur, konfigurasi MacroDroid, kontrak webhook, rekonsiliasi race condition, skema data, serta cara troubleshooting.

## Arsitektur sistem

```mermaid
flowchart LR
    A[Notifikasi BRImo] --> B[MacroDroid]
    B --> C[POST /japi/webhooks/brimo.php]
    R[(WASales + BrimoListeners)] --> C
    C --> S[Parser lokal]
    S -- belum pasti --> T[OpenRouter GPT-4o mini]
    S --> D[(BankTransactions)]
    T --> D

    E[Chat pribadi pelanggan] --> F[Fonnte, WABlas, Evolution, atau bridge lokal]
    F --> G[POST /japi/webhooks/whatsapp.php]
    G --> H{Nomor punya job aktif?}
    H -- Tidak --> I[Abaikan tanpa OCR dan tanpa media]
    H -- Ya --> J[Salin bukti dan baca nominal]
    J --> K[(PaymentProofInbox)]

    D --> L[Matching nominal + waktu + rekening sales]
    K --> L
    L --> M{Satu pasangan unik?}
    M -- Tidak --> N[UNMATCHED atau AMBIGUOUS]
    M -- Ya --> O[(Payments)]
    O --> P[Perbarui DP dan status lunas JobDetails]
    P --> Q[Dashboard rekonsiliasi]
    D --> U[Admin memeriksa sumber dana deposit]
    U --> V[Ledger pembayaran Mitra]
```

Caption arsitektur: `BankTransactions` dan `PaymentProofInbox` menyimpan event. Pembayaran pelanggan masuk `Payments` dan deposit masuk `mitra.pembayaran`. Satu mutasi hanya dapat dipakai oleh satu ledger.

Setiap HP BRImo memiliki token sendiri pada `BrimoListeners` dan terhubung ke satu baris `WASales`. Rekening Ferdian dan Marnoto karena itu tetap terpisah walaupun dua notifikasi memiliki nominal serta waktu yang sama. Nomor rekening penuh tidak disalin ke histori; transaksi hanya menyimpan nama bank dan empat digit terakhir untuk audit.

Identitas perangkat tidak boleh disamakan dengan pemetaan rekening. M. Hamzah Ferdian N memiliki WA Utama berakhiran `877` yang paling sering aktif dan Sales 1 berakhiran `12285` pada HP lain. Konfigurasi uji pertama menampilkan perangkat `HP BRImo WA Utama •••877`, sedangkan label `Sales 1` tetap hanya menjadi pemetaan rekening/job. Dashboard wajib menampilkan kedua nomor itu secara terpisah dan tidak boleh menyebut nomor `877` sebagai Sales 1.

Implementasi memakai PHP karena Dashboard BCM sudah memakai PHP, MySQL, `JobDetails`, dan `Payments`. Menambah service Express terpisah akan membuat dua jalur transaksi keuangan. n8n boleh dipakai sebagai adapter provider WA, tetapi n8n tidak boleh menjadi pemilik state rekonsiliasi.

## Aturan state

| Kondisi | Hasil |
|---|---|
| Bukti WA tiba lebih dulu | `PaymentProofInbox.WAITING_BANK` |
| BRImo tiba lebih dulu | `BankTransactions.UNMATCHED` |
| Notifikasi memuat `Setor Tunai`, `Setoran Tunai`, atau `Cash Deposit` | Otomatis masuk `BankTransactions.DELETED`/Trash; nominal dan teks tetap disimpan untuk audit, tetapi tidak pernah menjadi pembayaran pelanggan |
| Notifikasi memuat `Transaksi Top Up DANA` | Otomatis menjadi `BankTransactions.IGNORED`; nominal tetap terlihat untuk audit, tetapi transaksi debit tidak masuk pencocokan |
| Notifikasi berbunyi `Transfer dari ...[4 digit rekening listener] dengan nomor rekening tujuan...` | Otomatis menjadi `BankTransactions.IGNORED` karena merupakan transfer keluar dari rekening sendiri; nominal tetap terlihat untuk audit dan rekening tujuan tidak dipakai menentukan arah |
| Nominal sama, rekening sales sama, dan selisih waktu transaksi maksimal 30 menit | Pasangan dapat diproses |
| Notifikasi mentah belum dapat disimpulkan | Disimpan sebagai `IGNORED`; ledger tidak berubah |
| Lebih dari satu mutasi atau bukti sama kuat | Kedua sisi `AMBIGUOUS`, ledger tidak berubah |
| Pengirim tidak memiliki job aktif | Respons diterima, pesan tidak disimpan, OCR tidak dipanggil |
| Penawaran cocok | `SalesQuotations.PENAWARAN` dikonversi menjadi `JobDetails.DP_MASUK` lalu pembayaran dicatat |
| Penawaran cocok dan memiliki referensi desain | Setelah transaksi pembayaran commit, detail serta seluruh referensi dikirim ke grup desain. Status menjadi `PROSES_DESAIN` hanya jika semua kiriman diterima gateway atau buffer WA |
| Penawaran cocok tanpa referensi desain | Nota tetap `DP_MASUK` dan tidak ada kiriman otomatis ke grup desain |
| Pengiriman otomatis ke grup desain gagal | Pembayaran dan konversi Nota tetap sah, status tetap `DP_MASUK`, serta error tersimpan di `DesignAutomationAttempts` untuk audit dan percobaan ulang |
| Nota aktif cocok | Status produksi tidak diturunkan; `Payments` bertambah dan `is_paid` dihitung ulang |
| Total pembayaran di bawah nilai Nota | Dicatat sebagai `DP`; dashboard menampilkan sisa tagihan |
| Total pembayaran sama dengan nilai Nota | Dicatat sebagai `LUNAS`; `JobDetails.is_paid=1` |
| Nominal kredit melebihi sisa tagihan | Bukti dan mutasi masuk pemeriksaan. Admin dapat mengesahkan lebih bayar setelah memastikan seluruh transfer untuk satu Nota |
| Deposit Mitra | Bank dan nomor rekening sumber lengkap yang cocok dengan profil terverifikasi dapat dicatat otomatis. Admin memeriksa mutasi yang sumbernya belum jelas atau bertentangan dengan bukti pelanggan |
| Gambar atau chat grup | Gateway dan backend mengabaikan pesan untuk pembayaran dan tidak mengirim balasan pembayaran |
| Harga, ketebalan, atau diskon Nota berubah setelah pembayaran cocok | Sisa dan status aktif dihitung ulang dari total Nota serta ledger terkini; posisi saat pencocokan tetap ditampilkan sebagai snapshot audit |
| Nota sudah lunas atau selesai | Tidak masuk whitelist |

Status job aktif mencakup `DP_MASUK`, seluruh tahap desain dan produksi, `SIAP_JEMPUT`, serta `DALAM_PENGANTARAN`. Penawaran aktif berasal dari `SalesQuotations.PENAWARAN` karena aplikasi BCM memang memisahkan Penawaran dari Nota.

## Keamanan dan idempotensi

- Token BRImo dibuat per HP oleh superadmin dari Dashboard. Database hanya menyimpan SHA-256 dan enam karakter petunjuk, bukan token mentah.
- Token WhatsApp tetap memakai `WHATSAPP_PAYMENT_WEBHOOK_TOKEN` minimal 32 karakter. Keduanya dikirim melalui `X-Webhook-Token`; `Authorization: Bearer ...` tersedia sebagai fallback.
- Bukti WA hanya dapat bertemu mutasi dengan `sales_identity_key` yang sama. Pengecekan diulang saat transaksi ledger akan dibuat.
- Nomor telepon dinormalisasi menjadi format `62` lalu dibandingkan penuh. Pencocokan berdasarkan empat atau sembilan digit terakhir tidak digunakan.
- Lampiran hanya disimpan setelah whitelist job aktif lolos.
- URL media provider hanya boleh HTTPS dan host-nya harus tercantum pada `PAYMENT_PROOF_MEDIA_HOSTS`. Nilai kosong berarti provider wajib mengirim base64 atau multipart.
- Gateway lokal memanggil preflight `?preflight=1` terlebih dahulu. Hanya nomor dengan Penawaran atau Nota aktif yang boleh meneruskan gambar/base64 ke penyimpanan bukti dan OCR.
- Fingerprint dan `external_id` mencegah retry webhook membuat pembayaran kedua.
- Intent kirim desain dibuat di `DesignAutomationAttempts` dalam transaksi yang sama dengan konversi Penawaran. Panggilan WA baru dijalankan setelah commit sehingga gangguan gateway tidak dapat membatalkan atau menggandakan ledger pembayaran.
- Hash lampiran dan nomor referensi transfer menggabungkan kiriman ulang pelanggan ke satu bukti kanonis. `PaymentProofDeliveries` menyimpan event unik dan dashboard menampilkan `Dikirim Nx`.
- Mutex MySQL dan indeks unik pada `Payments.transaction_id` serta `Payments.proof_inbox_id` melindungi pasangan dari webhook bersamaan.
- Kondisi ambigu berhenti sebelum ledger. Operator dapat melihat alasannya pada dashboard.
- Setor tunai milik pemilik rekening disembunyikan dari filter utama dan tersedia pada filter **Trash**. Aksi **Pulihkan** mengembalikannya sebagai arsip `IGNORED`, bukan sebagai kandidat pencocokan.
- Top Up DANA dan transfer yang bersumber dari empat digit rekening listener sendiri otomatis berstatus **Diabaikan**. Nominal tetap ditampilkan sebagai jejak audit, tetapi status tersebut mengecualikannya dari pencocokan. Aturan lokal ini berjalan sebelum payload kredit atau fallback AI agar pengeluaran tidak masuk antrean pencocokan.
- Untuk gambar, OCR membaca nominal dan waktu transaksi yang benar-benar tercetak. Jika waktu tidak terlihat atau tidak sah, sistem memakai waktu pesan WhatsApp. Dashboard menampilkan sumber waktu acuan agar keputusan dapat diaudit.

## Konfigurasi server

Caption config lokal: simpan nilai asli hanya pada `config.local.php` atau environment server.

```php
<?php
return [
    'WHATSAPP_PAYMENT_WEBHOOK_TOKEN' => 'TOKEN_ACAK_MINIMAL_32_KARAKTER',
    'PAYMENT_MATCH_WINDOW_MINUTES' => '30',
    'PAYMENT_PROOF_MEDIA_HOSTS' => 'media.provider-wa.example',
    'PAYMENT_OCR_MODEL' => 'openai/gpt-4o-mini',
    'PAYMENT_TESSERACT_BINARY' => '/usr/bin/tesseract',
    'PAYMENT_TESSERACT_LANG' => 'ind+eng',
    'BRIMO_PARSER_MODEL' => 'openai/gpt-4o-mini',
    'PAYMENT_RECONCILIATION_AUTO_CONVERT_QUOTES' => 'true',
];
```

`OPENROUTER_API_KEY` dipakai sebagai fallback OCR gambar dan fallback parser notifikasi. Bukti gambar dibaca lebih dahulu oleh Tesseract lokal. Jika teks lokal meyakinkan sebagai bukti pembayaran, nominal dipakai tanpa token AI. OCR lokal tidak boleh menolak gambar: hasil kosong, tidak lengkap, atau tampak bukan transaksi tetap diteruskan ke GPT-4o mini untuk keputusan akhir. Aturan ini mencakup foto kamera terhadap layar HP, yang sering membuat teks status berhasil tidak terbaca walaupun nominal dan nomor referensi terlihat. AI vision membedakan bukti pembayaran dari Penawaran, invoice, desain, foto pagar, percakapan, dan gambar biasa. Hanya gambar yang dipastikan AI bukan bukti pembayaran yang dihapus dari folder bukti dan tidak masuk ledger. Jika AI gagal atau tidak tersedia, bukti disimpan dengan status `OCR_FAILED` agar kegagalan tetap terlihat. Parser BRImo juga selalu mencoba regex lokal lebih dahulu. OCR bukti mengembalikan nominal dan waktu transaksi yang terlihat. Jika provider WA sudah menghasilkan nominal, kirim `ocr_amount` agar backend tidak memanggil OCR gambar kedua.

Skema dibuat idempoten oleh `PaymentReconciliationService::ensureSchema()` saat endpoint pertama dipanggil. DDL referensi tersedia di [`docs/sql/brimo-payment-reconciliation.sql`](sql/brimo-payment-reconciliation.sql). Jangan jalankan bagian `ALTER TABLE` berulang kali secara manual.

Nama pada spesifikasi dipetakan ke skema produksi yang sudah ada: `jobs` menjadi `JobDetails`, `bank_transactions` menjadi `BankTransactions`, dan `payments` menjadi `Payments`. Pemetaan ini sengaja mempertahankan satu ledger pembayaran serta menghindari tabel job duplikat.

## Otomatisasi desain setelah DP terverifikasi

Konversi Penawaran selalu membuat Nota pada `DP_MASUK` lebih dahulu. Server lalu memeriksa galeri referensi yang sama dengan tampilan Penawaran dan mengabaikan lampiran +Mal yang bukan referensi motif. Bila sedikitnya satu referensi sah tersedia, layanan bersama mengirim detail order, link ukuran, dan setiap gambar referensi ke grup desain.

Sesi yang dicoba hanya sesi sales pemilik Nota lalu `main`. Sesi sales lain tidak boleh mengambil alih. Kiriman yang masuk buffer dianggap telah diterima untuk diproses, sehingga status boleh naik ke `PROSES_DESAIN`. Bila detail atau salah satu referensi gagal diterima maupun dibuffer, status tidak berubah dari `DP_MASUK`. Operator tetap dapat memakai tombol kirim draft setelah masalah WA diperbaiki.

## Suara pembayaran di HP

Berkas untuk perangkat yang diaktifkan memuat dua makro. Impor keduanya dan nonaktifkan listener lama pada HP tersebut. Pilih suara Bahasa Indonesia di pengaturan sintesis suara Android. Nama dan alamat akan terdengar dari keluaran media HP. Nonaktifkan makro suara bila perangkat berada di ruang publik.

Makro suara memeriksa hasil setiap menit melalui POST ke `/japi/webhooks/brimo.php?voice=1` dengan header terpisah `X-Brimo-Voice`. Respons 200 berisi satu kalimat, 204 berarti tidak ada pembayaran baru dan 401 berarti akses ditolak. Hanya pembayaran MATCHED milik perangkat yang sama dalam 15 menit terakhir yang dapat diambil. Setelah diambil, kalimat tidak dikirim ulang meski koneksi putus atau TTS di HP gagal. Periksa ledger untuk kepastian. Rotasi token mutasi membatalkan akses suara lama. Unduh ulang paket melalui Dashboard untuk mempertahankan suara pada perangkat yang sudah diaktifkan.

## MacroDroid untuk BRImo

### Pemasangan cepat per rekening

Superadmin dapat mengunduh file `.mdr` yang sudah terisi URL, payload, dan token khusus rekening dari kartu **Perangkat BRImo dan biodata rekening**.

Untuk Hamzah, ikuti bagian DANA Bisnis Hamzah. Untuk perangkat BRImo terpisah, ikuti langkah berikut.

1. Pada kartu pemilik rekening, tekan **Unduh setelan MacroDroid**. Jika rekening pernah dikonfigurasi, tombol berubah menjadi **Ganti & unduh setelan** dan token lama langsung gugur.
2. Pindahkan file `MacroDroid_BRImo_Nama_1234.mdr` ke HP yang menjalankan BRImo untuk rekening tersebut.
3. Buka MacroDroid, pilih **Ekspor/Impor**, lalu pada bagian **Impor** tekan **Penyimpanan**.
4. Biarkan **Reset variabel saat impor** tidak dicentang, lalu pilih file `.mdr` yang sudah diunduh.
5. Pastikan macro `BRImo Dashboard - Nama` aktif. Berikan akses notifikasi kepada MacroDroid dan izinkan aplikasi berjalan otomatis di latar belakang.
6. Pada HP Xiaomi atau Poco, aktifkan autostart dan ubah penghemat baterai MacroDroid menjadi **Tanpa batasan**.

Satu file hanya boleh dipasang pada HP pemilik rekening yang tertulis pada nama file. Jangan memakai file Marnoto pada HP Ferdian atau sebaliknya. File templat di source tidak memuat token. Server menyuntikkan token sesaat sebelum unduhan dan tidak menyimpannya sebagai berkas statis.

Dokumentasi MacroDroid menyatakan trigger Notification dapat dibatasi per aplikasi, mendukung regex, dan menyediakan magic text notifikasi. Action HTTP Request mendukung POST, header, body, query parameter, penyimpanan response, dan HTTP return code. Rujukan: [Notification Trigger](https://www.macrodroidforum.com/wiki/index.php?mobileaction=toggle_view_desktop&title=Trigger%3A_Notification), [HTTP Request Action](https://macrodroidforum.com/wiki/index.php/Action%3A_HTTP_Request), [Text Manipulation Action](https://macrodroidforum.com/wiki/index.php?mobileaction=toggle_view_desktop&title=Action%3A_Text_Manipulation), dan [Magic text](https://macrodroidforum.com/wiki/index.php?mobileaction=toggle_view_desktop&title=Magic_text).

### Trigger

1. Buat macro `BRImo Masuk ke Dashboard`.
2. Pilih `Notification Received`.
3. Batasi aplikasi ke BRImo. Jangan pilih semua aplikasi.
4. Aktifkan pencegahan trigger ganda bila tersedia.
5. Selama tahap belajar, jangan memasang filter teks. Semua notifikasi BRImo dikirim mentah dan backend memastikan transaksi debit tidak masuk ledger.

### Payload mentah untuk tahap belajar

Tidak perlu membuat variabel nominal. Ambil teks melalui tombol Magic Text MacroDroid: gunakan teks notifikasi lengkap/besar bila tersedia, lalu judul dan teks biasa sebagai fallback. Backend mencoba urutan berikut:

1. payload terstruktur bila suatu hari `amount` dan `type` ikut dikirim;
2. regex lokal tanpa biaya token;
3. GPT-4o mini melalui OpenRouter hanya jika hasil lokal belum pasti;
4. simpan sebagai `IGNORED` bila hasil tetap tidak aman.

Caption regex referensi: setelah pola notifikasi asli sudah stabil, filter berikut dapat dipakai di MacroDroid untuk mengurangi request debit. Pada tahap belajar regex ini belum perlu diaktifkan.

```regex
(?is).*(?:uang|dana|transfer|transaksi).*(?:masuk|diterima|kredit|\bCR\b).*
```

Caption regex nominal opsional: backend sudah memakai pola ini, sehingga MacroDroid tidak perlu mengekstrak nominal saat uji satu HP.

```regex
(?i)(?:Rp|IDR)\.?\s*([0-9]{1,3}(?:\.[0-9]{3})+(?:,[0-9]{2})?|[0-9]+(?:,[0-9]{2})?)
```

### HTTP POST

Gunakan URL publik berikut. Jalur `/api/` tetap menjadi milik backend invoice lama pada server ini, sehingga webhook pembayaran wajib melewati `/japi/` yang ditangani PHP-FPM.

```text
https://job.barokahcncmadura.my.id/japi/webhooks/brimo.php
```

Set method `POST`, timeout 15 detik, dan header:

```text
X-Webhook-Token: TOKEN_BRIMO
```

Mode paling aman untuk teks notifikasi adalah Query Params atau form params karena MacroDroid akan menangani encoding karakter. Endpoint tetap menerima JSON untuk pengujian server.

| Parameter | Nilai MacroDroid |
|---|---|
| `source` | `brimo` |
| `event_id` | `brimo-{not_timestamp}` |
| `timestamp` | `{not_timestamp}` |
| `raw_text` | `{not_text_big}` atau `{notification}` |

`{not_timestamp}` adalah epoch milidetik dan langsung diterima backend. Simpan HTTP return code ke variable. Kode `201` berarti mutasi kredit baru, `202` berarti notifikasi tersimpan tetapi sengaja tidak masuk pencocokan, dan `200` berarti retry yang sama sudah pernah diterima. Kode 401 atau 5xx wajib memunculkan notifikasi merah di perangkat dan masuk antrean retry MacroDroid. Jangan mengubah kegagalan HTTP menjadi sukses.

Dashboard menerima event `payment_reconciliation_changed` segera setelah webhook BRImo atau bukti WhatsApp tersimpan. Event yang beruntun digabung selama 250 ms, GET identik tetap single-flight, dan polling 30 detik tetap aktif sebagai cadangan bila koneksi realtime terputus. Saat tab kembali aktif, snapshot langsung dimuat ulang tanpa menunggu interval berikutnya.

### Uji koneksi tanpa membuat transaksi

Tambahkan sementara Query Param `dry_run` dengan nilai `1`, lalu jalankan **Test actions** dari editor makro. Endpoint tetap memverifikasi token perangkat, tetapi mengembalikan status `TEST_ONLY` sebelum parser AI dan penyimpanan transaksi dijalankan. Setelah kode HTTP `200` diterima, hapus parameter `dry_run` agar notifikasi BRImo berikutnya diproses sebagai transaksi sungguhan.

Caption payload JSON: bentuk kanonik untuk curl, n8n, atau pengujian server.

```json
{
  "source": "brimo",
  "event_id": "brimo-1792287600000",
  "timestamp": "2026-10-18 08:40:00",
  "raw_text": "Teks notifikasi BRImo apa adanya"
}
```

## Webhook WhatsApp

Bukti pelanggan hanya diambil dari chat pribadi. Nomor pengirim dipetakan ke pelanggan aktif, sementara mutasi BRImo menentukan dana masuk. Dua endpoint OCR lama, `/wa-payment-check.php` dan `/api/wa-zaini-payment.php` di Mitra, mengembalikan HTTP 410.

Endpoint:

```text
POST /japi/webhooks/whatsapp.php
X-Webhook-Token: TOKEN_WHATSAPP
```

Caption payload bridge lokal atau n8n: `event_id` harus stabil pada retry.

```json
{
  "provider": "evolution",
  "event_id": "MSG-ID-DARI-PROVIDER",
  "direction": "in",
  "sender": "6281234567890",
  "type": "image",
  "timestamp": 1792288800000,
  "message": "Bukti transfer JO-20261018-001",
  "media": {
    "mimetype": "image/jpeg",
    "base64": "BASE64_GAMBAR"
  }
}
```

Adapter juga membaca field umum Fonnte/WABlas seperti `sender`, `phone`, `from`, `message`, `url`, `file`, `media.data`, dan `media.url`. Payload Evolution dapat memakai `data.key.remoteJid`, `data.key.id`, `data.messageTimestamp`, serta `data.message.imageMessage`.

Untuk pesan teks, nominal hanya dibaca bila berdekatan dengan `Rp`, `IDR`, `nominal`, `jumlah`, `transfer`, atau `tf`. Nomor telepon biasa tidak dianggap nominal.

## Matching engine

Caption algoritma: urutan webhook tidak mengubah hasil dan kondisi ganda selalu berhenti.

```text
Saat BRImo masuk:
  identifikasi HP, sales, dan rekening dari token perangkat
  baca teks dengan payload/regex, lalu AI hanya bila perlu
  simpan idempoten sebagai UNMATCHED atau IGNORED
  cari PaymentProofInbox WAITING_BANK milik sales yang sama,
    nominal sama, dan waktu ±30 menit
  jika tepat satu, kunci kedua baris dan catat Payments
  jika lebih dari satu, tandai AMBIGUOUS

Saat WhatsApp masuk:
  normalisasi nomor telepon penuh
  cari Penawaran atau Nota aktif yang belum lunas
  bila kosong, berhenti sebelum media dan OCR
  simpan bukti, nominal, serta identitas sales sebagai WAITING_BANK
  cari BankTransactions UNMATCHED dari rekening sales yang sama,
    nominal sama, dan waktu ±30 menit
  jika tepat satu, kunci kedua baris dan catat Payments
  jika lebih dari satu, tandai AMBIGUOUS
```

Jika gambar yang sama atau bukti dengan nomor referensi serta nominal sama dikirim ulang oleh nomor pelanggan yang sama, backend tidak membuat baris antrean kedua. Event baru ditambahkan ke `PaymentProofDeliveries`, penghitung `delivery_count` dinaikkan, dan ledger yang sudah cocok tidak disentuh.

Pemilihan job memakai urutan berikut:

1. Nomor Nota atau SQ yang disebut pada caption.
2. Satu-satunya job dengan sisa tagihan tepat sama.
3. Satu-satunya job aktif milik nomor tersebut.
4. Selain itu `AMBIGUOUS`.

Jika beberapa job masih mungkin, bot mengurutkan kandidat dengan petunjuk operasional: sisa tagihan tepat, tahap `PENAWARAN` atau `SIAP_JEMPUT`, lalu nominal DP yang mendekati 50% total. Petunjuk ini hanya menentukan urutan, bukan mengesahkan pembayaran. Bot mengirim daftar bernomor berisi nomor SQ/JO, status, dan sisa tagihan tanpa mengulang nama pelanggan. Pelanggan dapat membalas `1`, `No 1`, `Nomor 1`, atau `Pilih 1`. Pilihan hanya berlaku untuk bukti ambigu terbaru dari nomor yang sama selama 24 jam dan diperiksa lagi terhadap job aktif sebelum ledger diubah.

Balasan pilihan tidak pernah dianggap sebagai bukti baru. Setelah pilihan diterima, sistem tetap mewajibkan mutasi BRImo dengan rekening sales yang sama, nominal persis, dan waktu dalam toleransi. Jika mutasi belum ada, bot menyatakan pilihan tersimpan. Jika mutasi sah sudah ada, bot langsung mengonfirmasi bahwa pembayaran tercatat beserta hasil DP, lunas, atau lebih bayar.

Jika pelanggan membalas selain angka ketika pilihan masih menunggu, backend tidak menyimpan teks tersebut sebagai bukti. Bot menampilkan ulang daftar kandidat dan meminta balasan angka. Percakapan biasa dari nomor aktif yang tidak mempunyai pilihan tertunda diabaikan tanpa balasan.

Mutasi boleh tiba sebelum Penawaran dibuat. Baris bank tetap `UNMATCHED`, lalu setelah Penawaran aktif pelanggan dapat mengirim atau mengirim ulang bukti tanpa wajib menulis nomor SQ pada caption. Bukti dari luar whitelist diabaikan. Nominal di bawah sisa tagihan menjadi DP, nominal yang pas menjadi lunas, dan kelebihan ditahan untuk diperiksa admin sebelum ledger ditulis.

## Deposit Mitra

Di Mitra, buka **Kelola User → Profil** untuk menyimpan kontak WhatsApp dan memverifikasi rekening pengirim. Jalankan `php /home/barokah/mitra/scripts/migrate-sender-accounts.php` saat memasang fitur di server. Pencocokan otomatis memerlukan kredit dari listener dengan rekening tujuan yang cocok, serta bank dan nomor rekening pengirim lengkap dari kolom notifikasi sebelum `KET.`. Bukti WhatsApp, nama pada keterangan, dan rekening penerima tidak digunakan untuk memilih Mitra.

Jika sumber belum jelas, pilih **Catat deposit** di daftar mutasi, periksa data bank, pilih akun Mitra, lalu konfirmasi. Jika ada bukti pelanggan yang masih cocok, selesaikan pemeriksaan bukti lebih dulu. Nominal dan tanggal memakai data bank. `BrimoMitraDeposits` menyimpan ID mutasi, pembayaran, akun, dan asal keputusan. Status bank dan saldo Mitra disimpan dalam satu transaksi. Catatan mutasi otomatis memuat ID verifikasi rekening untuk penelusuran.

## Perangkat BRImo per sales

Panel `Perangkat BRImo dan biodata rekening` mengambil rekening dari `WASales`. Instalasi saat ini menyiapkan slot terpisah untuk Ferdian dan Marnoto karena keduanya sudah mempunyai biodata BRI. Superadmin dapat:

- membuat atau mengganti token satu HP;
- menonaktifkan HP tanpa menghapus histori;
- melihat status aktif dan waktu webhook terakhir;
- melihat rekening dalam bentuk empat digit terakhir.

Token baru hanya ditampilkan sekali. Mengganti token langsung membatalkan token lama. Sales biasa hanya dapat membaca perangkat, mutasi, bukti, dan ledger miliknya; superadmin dapat melihat semua sales.

## Dashboard

Halaman monitor tersedia di `/payment-reconciliation/` dan menu `Rekonsiliasi BRImo` pada Dashboard utama. Admin dan sales dapat membaca data. Hanya admin yang dapat menekan `Rekonsiliasi ulang`.

Tampilan menyediakan:

- panel perangkat dan biodata rekening Ferdian/Marnoto;
- tabel mutasi BRImo dengan rekening sumber, metode parser, status, dan mapping pelanggan/Nota;
- antrean bukti WhatsApp, termasuk kegagalan OCR dan kandidat ganda;
- ledger pembayaran ke-n beserta tautan bukti transfer;
- dialog `Pilih job` pada baris mutasi BRImo untuk mengesahkan kandidat bukti ambigu secara manual;
- dialog `Catat deposit` untuk menampilkan asal mutasi sebelum admin memilih Mitra;
- label `Dikirim Nx` pada bukti yang sama yang diteruskan berulang kali;
- aksi `Hapus…` dengan pilihan menyembunyikan baris atau menghapusnya permanen;
- state loading, kosong, dan gagal;
- tema Auto, Terang, dan Gelap yang mengikuti pilihan Dashboard;
- tabel yang berubah menjadi kartu pada layar sempit.

Keputusan UI:

- Warna status dipakai satu banding satu agar operator dapat memindai hasil tanpa mengandalkan warna saja.
- Layout menempatkan transaksi belum cocok sebagai fokus karena itulah keputusan operasional pertama.
- Arial dipakai untuk keterbacaan perangkat kerja, sedangkan monospace hanya untuk waktu agar digit mudah dibandingkan.
- Panel transaksi, bukti, dan ledger memakai ritme berbeda agar hubungan data tetap terbaca tanpa pola kartu berulang.
- Motion singkat hanya menandai baris baru dan perubahan kontrol; `prefers-reduced-motion` mematikannya.
- Dialog deposit mengikuti panel Rekonsiliasi dengan ukuran ringkas. Nama rekening, nominal, dan teks bank tetap terbaca sebelum admin mengesahkan.

`Hapus dari tampilan` mengubah status menjadi `DELETED`, menyembunyikan baris dari antrean aktif, serta mempertahankan database dan lampiran untuk audit. `Hapus permanen` menghapus bukti, seluruh jejak delivery terkait, dan lampiran dari penyimpanan terkelola. Kedua pilihan ditolak bila bukti sudah terhubung ke ledger. Histori backup cloud tetap tidak ikut dihapus.

## Troubleshooting

MacroDroid mengambil notifikasi baru dari HP, sehingga perangkat mati atau notif tidak muncul membuat Dashboard belum mendapat mutasi. Rekonsiliasi ulang memeriksa data yang sudah masuk ke Dashboard. Bila notifikasi kredit menyusul dan memuat tanggal serta jam transfer, waktu asli dari teks bank dipakai untuk mencocokkan bukti. Jika notifikasi tidak muncul, periksa riwayat mutasi resmi di rekening sebelum mencatat secara manual.

| Gejala | Pemeriksaan |
|---|---|
| MacroDroid menerima 401 | Token HP salah, sudah diganti, atau perangkat dinonaktifkan; buat token baru dari panel superadmin |
| Respons 202 / status `IGNORED` | Teks sudah disimpan tetapi parser belum yakin dana masuk; lihat teks mentah dan `parse_note` |
| Pesan WA diabaikan | Pastikan nomor penuh sama dengan pelanggan pada Penawaran/Nota aktif dan Nota belum lunas |
| Gambar diterima tetapi `OCR_FAILED` | Periksa `OPENROUTER_API_KEY`, model, dan keterbacaan gambar |
| URL media ditolak | Tambahkan host provider ke `PAYMENT_PROOF_MEDIA_HOSTS` atau kirim base64/multipart |
| Status `AMBIGUOUS` | Cari nominal kembar, dua bukti yang dikirim ulang, atau beberapa job aktif pada nomor yang sama |
| BRImo tetap `UNMATCHED` | Pastikan pemilik sales sama, lalu bandingkan nominal persis dan timestamp; toleransi default hanya 30 menit |
| Pembayaran tidak muncul di Cashflow | Periksa antrean `JobIntegrationOutbox` dan worker integrasi, jangan mengulang ledger manual sebelum memastikan statusnya |

Data baru berada di database `Dashboard_BCM`; gambar berada di `designs/bukti-tf/`. Keduanya sudah termasuk kontrak backup. Sistem tidak meneruskan penghapusan lokal ke histori cloud. Uji kirim WhatsApp nyata hanya boleh dilakukan setelah pemilik memberi izin eksplisit.

## DANA Bisnis Hamzah

Di menu roda gigi tepat di bawah Rekonsiliasi BRImo, di panel DANA, atau di kartu BRImo Hamzah, unduh **MacroDroid BRImo + DANA**. Ketiganya menghasilkan Hamzah-Ferdian-BRImo-DANA.mdr. Cadangkan makro lain terlebih dahulu karena impor bisa menimpa daftar. Impor sekali di HP Hamzah. Periksa kategori BRImo Hamzah (notifikasi dan suara) dan DANA Hamzah (pembayaran dan koneksi). Aktifkan akses notifikasi serta izin latar. Jalankan Koneksi HP untuk menguji tanpa transaksi.

Unduh ulang mempertahankan kunci. **Terbitkan ulang paket** mengganti kunci BRImo dan suara Hamzah dalam satu transaksi. Paket bank untuk unduhan ulang disimpan terenkripsi di Settings menggunakan sodium secretbox. Kunci acak 32 byte berada di /opt/bcm-qris/hamzah-macro.key, mode 0660 khusus proses Job. Jika kunci hilang, buat kunci baru dan terbitkan ulang paket. Jangan membagikan file atau menyimpannya di Git.

Koneksi HP diperiksa setiap lima menit. Panel admin menampilkan peringatan setelah 15 menit tanpa sinyal. Jam notifikasi terakhir berasal dari pembayaran yang diterima server. MacroDroid tidak dapat memastikan sesi login DANA. Ketika keluar, tekan **Tandai DANA logout**. Masuk kembali di HP dan periksa riwayat DANA Bisnis sejak notifikasi terakhir. Gunakan **Tambahkan transaksi yang terlewat** untuk mencatat transaksi berhasil yang belum ada. Isi waktu WIB, nominal bruto dan RRN 12 digit. Klik **Sudah login dan cek riwayat** setelah selesai. Sinyal koneksi tidak menghapus pengingat logout.

Webhook POST /japi/webhooks/brimo.php?dana=payment menggunakan header X-Dana-Device terpisah. Jalur dana=ping hanya mencatat kontak perangkat. Notifikasi yang cocok masuk BankTransactions dengan sumber dana dan status AMBIGUOUS. Rekonsiliasi otomatis BRImo dan deposit Mitra tidak boleh menggunakan mutasi DANA. Notifikasi tidak memuat RRN. Di **Perlu diperiksa**, periksa waktu, bukti pelanggan dan riwayat DANA Bisnis, pilih job dan masukkan RRN yang benar. Gunakan bukti WA yang cocok dengan pemilik, nominal, dan toleransi waktu yang sama. Tanpa bukti yang sesuai, jangan memaksakan pasangan. Ketika admin mengesahkan, ledger memakai metode qris. Jangan mencatat ulang melalui + Pembayaran.

Untuk rotasi, jalankan php tools/dana-macrodroid.php DIREKTORI_PRIVAT_KOSONG. Pasang pasangan DANA-Bisnis-Hamzah.mdr dan dana-device.sha256 di /opt/bcm-qris/ dengan mode 0660 untuk proses PHP Job. Unduh paket gabungan dari Job setelah rotasi DANA, impor sekali dan verifikasi sinyal HP. Perubahan digest membatalkan file lama tanpa memengaruhi token BRImo. Jika HP hilang, cabut akses dengan memindahkan digest keluar dari jalur tersebut. Token perangkat tidak memberi akses ke saldo, transfer, atau konfirmasi admin.
