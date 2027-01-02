# Kontrak Fallback Sesi WhatsApp

Dokumen ini adalah sumber aturan wajib untuk pengiriman WhatsApp yang membawa identitas sales/admin. Tujuannya mencegah aplikasi mengirim langsung ke tujuan akhir memakai akun sales lain ketika akun pemilik nota sedang offline.

## Pengecualian Pelanggan

Untuk nomor resmi Helmi, Job melewati nota otomatis Siap Jemput dan pesan ulasan/voucher. Tombol **Kirim Nota** tetap tersedia. Kiriman manual dan titipan ke sales memakai penanda `nota_manual` agar bisa dicoba ulang saat sesi kembali aktif. Nota otomatis dan antrean nota lama tanpa penanda manual tetap diblokir. Foto QC, bukti pengantaran, dan notifikasi operasional tetap berjalan.

## Urutan yang Wajib

Untuk kiriman Desainer BCM/Joko, urutannya selalu:

1. Jika sesi WA sales/admin pemilik nota aktif, sesi itu mengirim langsung ke tujuan **Desainer BCM**.
2. Jika sesi sales offline dan sesi **WA Utama** aktif, WA Utama mengirim paket order ke **nomor pribadi sales pemilik nota**. Instruksi singkatnya meminta sales meneruskan ke Joko.
3. Jika sesi sales dan WA Utama sama-sama offline, satu sesi WA lain yang aktif mengirim paket order ke **nomor WA Utama**. Instruksi singkatnya meminta WA Utama meneruskan ke Joko.
4. Jika tidak ada sesi aktif, nomor sales tidak tersedia pada tingkat kedua, atau nomor WA Utama tidak tersedia pada tingkat ketiga, pengiriman harus gagal dengan pesan troubleshooting yang jelas. Status tidak boleh mengaku terkirim langsung ke Joko.

```text
Sesi pemilik aktif ── ya ──> pemilik ──> Desainer BCM/Joko
        │
      tidak
        v
WA Utama aktif ───── ya ──> WA Utama ──> nomor sales ──> Joko
        │
      tidak
        v
sesi lain aktif ──── ya ──> sesi aktif ──> nomor WA Utama ──> Joko
        │
      tidak
        v
      GAGAL
```

## Aturan Identitas

- M. Hamzah Ferdian N memiliki dua nomor dan dua jabatan yang berbeda: sesi `main` adalah **WA Utama** berakhiran `877` dan paling sering aktif; sesi `sales1` adalah **Sales 1** berakhiran `12285` pada HP terpisah. Nomor `877` tidak boleh diberi label Sales 1.
- Sesi pengganti **tidak boleh** mengirim langsung ke Joko seolah-olah menjadi sales pemilik nota.
- Pemilik pengiriman diambil dari `sales_name` pada nota. Admin dipetakan ke sesi `main` oleh `findWaSessionForSales()`.
- Nomor sales untuk handoff harus berasal dari baris `WASales` dengan `session_id` yang sama.
- Nomor WA Utama diambil dari status sesi `main`; `wa_main_phone` boleh menjadi fallback config bila tersedia. Nomor valid terakhir juga dicache pada `Settings.wa_main_phone_cached` agar fallback tetap memiliki tujuan setelah bot restart dalam keadaan offline.
- Tujuan Joko/Desainer BCM berasal dari `desainer_bcm` pada `wa-config.json`, bukan dari nomor bebas yang dikirim browser.
- Tombol grup desain dan tombol segitiga Desainer BCM adalah dua alur berbeda dan tidak boleh disatukan kembali.

## Fallback Grup Desain

Grup desain adalah kanal operasional, bukan pengiriman langsung ke pelanggan atau Joko. Karena itu, pengiriman draft dan unggahan hasil desain memakai urutan terbatas berikut:

1. Sesi WA sales pemilik nota mencoba mengirim ke grup desain.
2. Jika sesi tersebut tidak siap atau bukan anggota grup, hanya sesi `main` (WA Utama/Admin) yang boleh mengambil alih.
3. Sesi sales lain tidak boleh menjadi fallback grup desain.
4. Jika dua sesi itu gagal, pesan masuk antrean dengan kandidat sesi yang sama agar retry tidak berubah menjadi pengirim sales lain.

Instruksi dan SVG produksi tetap memakai sesi sales pemilik nota secara ketat. Rifki dapat mengirim ke grup produksi selama sesi Rifki memang anggota grup tersebut.

## Foto QC untuk grup produksi

- Saat pemilik Nota aktif, sesinya mengirim foto QC langsung ke grup produksi.
- Saat sesi sales offline, WA Utama mengirim foto dan caption asli ke **Nomor tujuan titipan** pada baris sesi sales tersebut di **Pengaturan → WA Sales**. Admin dapat menetapkan nomor ini walau sesi offline. Nomor perangkat tertaut mengisi kolom yang masih kosong.
- Saat sesi pemilik dan WA Utama offline, sesi lain yang aktif hanya boleh menitipkan foto ke nomor WA Utama.
- Pada kedua rute titipan grup, foto memakai caption yang persis sama dengan kiriman langsung. Setelah gateway mengonfirmasi ID foto, sesi pengirim mengirim `Teruskan ke grup produksi • {nomor_order}` sebagai chat teks terpisah ke penerima yang sama. Jika chat teks tertahan, antrean dapat mencoba chat itu sendiri. Titipan foto QC untuk pelanggan memuat petunjuk penerusan dan nomor pelanggan di bawah caption asli.
- Jika nomor tujuan belum valid, WhatsApp menolak nomor titipan, identitas Nota belum terpetakan, atau tidak ada sesi yang siap, kiriman tetap tertahan. Percobaan berikutnya membaca nomor tujuan titipan yang tersimpan saat itu.
- Kirim ulang menerapkan urutan yang sama pada foto QC baru dan antrean lama `Foto QC JO-…`. Antrean mempertahankan tujuan grup dan identitas pemilik awal. Hasil titipan ditampilkan sebagai titipan.

### Kiriman otomatis setelah rekonsiliasi DP

Saat rekonsiliasi mengubah Penawaran menjadi Nota, sistem hanya memulai kiriman grup desain bila Penawaran memiliki referensi motif yang sah. Satu referensi dikirim sebagai gambar tunggal. Dua referensi atau lebih dirangkai menjadi satu kolase tanpa crop. Rincian order ditempatkan pada caption media yang sama. Paket tunggal ini harus diterima gateway atau masuk buffer WA sebelum status berubah dari `DP_MASUK` ke `PROSES_DESAIN`.

Penawaran tanpa referensi tetap menjadi `DP_MASUK`. Jika gateway atau buffer menolak salah satu bagian paket, pembayaran tetap tercatat dan Nota juga tetap `DP_MASUK`. Kegagalan disimpan pada `DesignAutomationAttempts`; tombol kirim draft tetap dapat dipakai setelah koneksi diperbaiki.

## Persetujuan desain dari pelanggan

Balasan pelanggan diproses otomatis hanya untuk Nota berstatus `REVIEW_DESAIN` dan revisi terakhir yang terbukti dikirim langsung ke nomor pelanggan. Handoff ke sales yang masih berstatus `MANUAL_PENDING` tidak cukup sebagai bukti pelanggan menerima desain.

Pesan persetujuan maksimal dua kata dan harus memuat kata utuh `setuju`, `stj`, atau `stju` dalam kombinasi huruf besar dan kecil apa pun. Contoh yang diterima untuk satu Nota adalah `SETUJU`, `oke setuju`, `setuju mas`, dan `STJ`. Negasi seperti `tidak setuju`, `kurang setuju`, atau `blm stj` selalu ditolak. Bila satu nomor memiliki beberapa Nota dalam peninjauan, kata kedua harus berupa nomor order utuh, misalnya `SETUJU JO-20261117-001`. Pesan yang dibuat sebelum revisi dikirim tidak berlaku untuk revisi tersebut.

Gateway meneruskan kandidat dari pesan teks baru di chat pribadi ke `/api/webhooks/whatsapp/` dengan `approval_only: true`. Set `WHATSAPP_JOB_APPROVAL_URL` pada layanan gateway ke URL webhook itu dan muat credential systemd `job-approval-token` yang nilainya sama dengan `WHATSAPP_PAYMENT_WEBHOOK_TOKEN` di Dashboard. Simpan token dalam konfigurasi privat server. Salinan riwayat dan edit chat tidak memicu persetujuan. Jika webhook gagal, log gateway mencatat status HTTP tanpa isi chat.

Setelah persetujuan sah, sesi WA sales/admin pemilik Nota mengirim detail produksi, gambar desain approved, dan SVG ke grup produksi. Kiriman ini memakai sesi pemilik secara ketat tanpa fallback ke identitas sales lain. Status baru berubah menjadi `SVG_TO_DXF` setelah semua bagian wajib diterima gateway atau buffer.

Setelah status berubah, Dashboard mengirim “Baik, kami masukkan ke Antrian cutting” lewat sesi pemilik. Jika sesi pemilik offline, WA Utama menitipkan pesan ke sales. Jika WA Utama juga offline, satu sesi aktif menitipkannya ke nomor WA Utama. Tanpa rute titipan, balasan mengantre untuk sesi pemilik. Undo status membatalkan balasan yang masih mengantre. Kegagalan balasan dicatat tanpa mengirim ulang paket produksi.

Setelah balasan cutting, Dashboard mengirim pesan terpisah “Pantau Progres Pesanan anda di link ini {link tracking}” ke chat yang sama. Pesan ini hanya dipicu oleh persetujuan dalam chat pelanggan. Sales dan admin tetap bisa memakai tombol Kirim Tracking dengan pesan yang sudah ada. Jika balasan cutting mengantre, tracking baru boleh dikirim setelah balasan tercatat terkirim. Saat dititipkan, kedua pesan menyertakan instruksi penerusan. Undo membatalkan pesan tracking yang masih mengantre.

Gateway mengirim SVG sebagai dokumen biner dengan nama `.svg` dan mempertahankan isi file asli. Antrean SVG yang masih tertunda memakai format ini saat dikirim ulang.

## Caption Handoff

Caption/instruksi handoff harus ringkas, maksimal 72 karakter pada baris pertama.

- Ke sales: `Teruskan ke Joko • {nomor_order}`
- Ke WA Utama: `Teruskan ke Joko • {nomor_order} • {nama_sales}`

Isi draft order asli ditempatkan utuh di bawah instruksi pendek sebagai caption gambar atau kolase. Dengan bentuk ini, penerima dapat meneruskan satu chat tanpa memisahkan gambar dari rincian job. Bila job Joko lama belum memiliki referensi, sistem tetap mengirim rincian sebagai chat teks agar kontrak lama tidak terputus.

## Tampilan Antrean Operasional

- Tombol **Antrean WA** tersedia untuk admin dan sales. Admin melihat seluruh kiriman, sedangkan sales hanya melihat kiriman yang memakai sesi miliknya.
- Setiap kartu wajib memperlihatkan tujuan, jenis konten, sesi pemilik, pesan, caption, nama lampiran, waktu antre, jumlah percobaan, dan alasan terakhir kiriman tertahan. Foto raster tampil langsung di kartu. Dokumen dan media lainnya dapat diunduh jika sumber masih tersedia.
- Browser hanya menerima ringkasan operasional yang sudah dinormalisasi. Payload mentah, API key, URL media lokal, dan marker kebijakan internal tidak boleh dikirim ke browser.
- Akses pratinjau dan unduhan memeriksa ID antrean dengan aturan akses admin dan pemilik sesi. Dashboard membaca file dari folder media yang diizinkan atau dari data media dalam antrean. Sumber eksternal dan file yang hilang menampilkan status lampiran tidak tersedia.
- Pesan dengan jadwal dinamis, seperti notifikasi Siap Jemput, wajib memakai perakit yang sama dengan proses retry agar pratinjau menunjukkan isi terbaru yang akan dikirim.
- Endpoint dan ID antrean tetap tersedia di bagian **Detail troubleshooting**, tetapi tidak boleh menjadi informasi utama yang menggantikan isi kiriman.
- Menghapus antrean wajib meminta konfirmasi dan menjelaskan bahwa kiriman tidak akan diproses otomatis lagi.

## Implementasi dan Pengujian

Untuk pengiriman langsung Surat Penawaran, Dashboard menampilkan status antrean ketika gateway menerima kiriman untuk diproses kemudian. Konfirmasi kirim memerlukan ID pesan dari gateway. Kegagalan gateway dikembalikan sebagai respons JSON agar Dashboard dapat membedakan masalah nomor, akses sesi, lampiran, atau hasil kirim yang belum terkonfirmasi.

- Resolver penerima: `app/WhatsApp/DesignerRecipient.php`
- Planner dan pemeriksa fallback: `app/WhatsApp/DesignerDeliveryFallback.php`
- Paket foto QC dan pengenalan antrean lama: `app/WhatsApp/QcProductionDelivery.php`
- Penyusun gambar tunggal dan kolase: `app/WhatsApp/DraftReferenceMedia.php`
- Kandidat fallback grup desain: `app/WhatsApp/GroupDeliveryFallback.php`
- Layanan grup desain bersama: `app/Design/DesignDraftDeliveryService.php`
- Layanan grup produksi bersama: `app/Design/ProductionDeliveryService.php`
- Parser persetujuan pelanggan: `app/Design/CustomerDesignApproval.php`
- Endpoint pengiriman: `send-draft.php`, `kirim-pelanggan.php`, dan `kirim-produksi.php`
- Pengaturan tujuan: `wa-settings.php` dan tab WhatsApp pada `index.html`
- Tes urutan fallback: `tests/designer-delivery-fallback.test.php`
- Tes persetujuan pelanggan: `tests/design-approval.test.php`
- Tes otomasi desain: `tests/design-workflow-contract.test.js`
- Tes kontrak UI/backend: `tests/wa-draft-gate.test.js`
- Tes presenter dan UI antrean: `tests/wa-pending-presenter.test.php` dan `tests/wa-pending-ui.test.js`

Setelah mengubah alur WhatsApp, wajib menjalankan:

```bash
npm test
php tools/check-backup-contract.php
```

Lakukan syntax check PHP sebelum handoff. Jangan melakukan tes kirim nyata tanpa izin eksplisit pemilik.

## Undo status dan tarik paket chat WA

Draft grup/Joko, preview pelanggan, instruksi dan SVG produksi, serta foto dan pemberitahuan Siap Jemput memakai catatan siklus per Nota. Titipan dan salinan Nota otomatis ikut paket jika dibuat oleh tahap itu. Story WA, TikTok, dan file sumber di luar paket chat ini.

- Dashboard menyimpan tahap mundur dan permintaan penarikan sekaligus. Pesan yang belum dikirim dibatalkan. Gateway menarik pesan yang sudah keluar hanya lewat sesi asal dan ID asli. Arsip privat menyimpan isi pesan keluar yang sudah tercatat. Tampilan chat mempertahankan baris, pengirim, dan waktu dengan penanda `(dihapus)`. WhatsApp dapat menolak penarikan. Status gagal tetap tampil dan gateway tidak menggantinya dengan Hapus untuk saya.
- Hapus untuk semua orang dari sesi pengirim memicu undo hanya untuk pesan utama atau bagian wajib pada tahap aktif. Kejadian berulang, Hapus untuk saya, titipan, dan revisi lama tidak boleh memundurkan tahap lain.
- Gateway menahan pengulangan otomatis jika hasil pengiriman tidak pasti. Operator dapat membandingkan status per bagian di Riwayat Status dan Antrean WA. Diterima server WA berarti WhatsApp mengakui pesan, sedangkan Sampai ke perangkat membutuhkan ACK perangkat.
- Paket lama tanpa ID terverifikasi dan salinan hasil teruskan manual memerlukan pemeriksaan akun pengirim. Kontak antar akun tetap mengikuti kontrak fallback di atas.

Pemasangan terkoordinasi (fitur mati secara bawaan):

1. Jalankan `php tools/job-wa-stage-bridge.php install` untuk membuat tabel tambahan sebelum transaksi bisnis.
2. Pasang [paket integrasi Undo WA](../integrations/whatsapp-gateway/README.md). Layanan `whatsapp-barokah.service` memakai `WhatsApp/dashboard/server.cjs` dan `WA_JOB_STAGE_BRIDGE=/srv/bcm-job/tools/job-wa-stage-bridge.php`. Gateway generasi lama dengan `app.js` di root memakai patch terpisah.
3. Berikan konfigurasi privat koneksi database kepada PHP CLI bridge, lalu aktifkan `JOB_WA_STAGE_UNDO=true` pada CLI bridge dan PHP web. Jalankan pengecekan bridge tanpa mengirim pesan sebelum memakai fitur. Periksa daftar sesi WA dan log `[job-stage-wa]`. Tes dengan pesan sungguhan memerlukan izin eksplisit.
4. Untuk rollback, nonaktifkan `JOB_WA_STAGE_UNDO`. Pertahankan tabel, laporan riwayat, dan permintaan penarikan. Antrean Dashboard tetap tersimpan, dan worker terjadwal berhenti sebelum mengirim paket yang membutuhkan bridge.

Tes terisolasi: `php tests/wa-stage-undo.test.php` memakai tabel MySQL sementara. Di direktori gateway, `node --test test/job-stage-undo.test.js` memakai transport WA simulasi. Saat mengubah indeks atau panel Dashboard, jalankan tes kontrak audio TV dan lakukan verifikasi bel serta voice note pada perangkat TV setelah deployment sesuai aturan proyek.

### Pembayaran RAB

Pesan berisi tautan QRIS menyusul gambar setelah gateway menerima gambar atau memasukkannya ke antrean. Sesi dan tujuan sama dengan gambar, termasuk saat dititipkan ke sales. Bila sesi belum tersedia atau teks belum terkonfirmasi, periksa chat sebelum mengirim ulang. QR pemilih nominal juga ada pada RAB yang memenuhi syarat.

Pesan baru memakai satu tautan pendek tanpa metadata tombol. Pelanggan langsung memilih nominal di halaman Job. Pesan lama dengan kode masih bisa diproses oleh gateway. Pelanggan wajib mengirim bukti transfer ke WhatsApp sales. Konfirmasi pembayaran tetap melalui rekonsiliasi.
