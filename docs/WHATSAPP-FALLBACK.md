# Kontrak Fallback Sesi WhatsApp

Dokumen ini adalah sumber aturan wajib untuk pengiriman WhatsApp yang membawa identitas sales/admin. Tujuannya mencegah aplikasi mengirim langsung ke tujuan akhir memakai akun sales lain ketika akun pemilik nota sedang offline.

## Pengecualian Pelanggan

Nomor Helmi `6281999017895` tidak menerima Nota maupun pesan ulasan/voucher. Pengecualian ini berlaku sebelum kiriman langsung, fallback, dan retry antrean lama, tetapi tidak memblokir foto QC, bukti pengantaran, atau notifikasi operasional lain.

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

Grup produksi tidak memakai fallback ini. Sesi sales pemilik nota tetap mengirim secara ketat. Jadi Rifki dapat mengirim ke grup produksi selama sesi Rifki memang anggota grup tersebut.

### Kiriman otomatis setelah rekonsiliasi DP

Saat rekonsiliasi mengubah Penawaran menjadi Nota, sistem hanya memulai kiriman grup desain bila Penawaran memiliki referensi motif yang sah. Satu referensi dikirim sebagai gambar tunggal. Dua referensi atau lebih dirangkai menjadi satu kolase tanpa crop. Rincian order ditempatkan pada caption media yang sama. Paket tunggal ini harus diterima gateway atau masuk buffer WA sebelum status berubah dari `DP_MASUK` ke `PROSES_DESAIN`.

Penawaran tanpa referensi tetap menjadi `DP_MASUK`. Jika gateway atau buffer menolak salah satu bagian paket, pembayaran tetap tercatat dan Nota juga tetap `DP_MASUK`. Kegagalan disimpan pada `DesignAutomationAttempts`; tombol kirim draft tetap dapat dipakai setelah koneksi diperbaiki.

## Persetujuan desain dari pelanggan

Balasan pelanggan diproses otomatis hanya untuk Nota berstatus `REVIEW_DESAIN` dan revisi terakhir yang terbukti dikirim langsung ke nomor pelanggan. Handoff ke sales yang masih berstatus `MANUAL_PENDING` tidak cukup sebagai bukti pelanggan menerima desain.

Pesan persetujuan wajib memuat kata utuh `setuju`, tidak peka huruf besar/kecil, dan maksimal dua kata. Contoh yang diterima untuk satu Nota adalah `SETUJU`, `saya setuju`, dan `setuju kak`. Negasi seperti `tidak setuju`, `kurang setuju`, atau `belum setuju` selalu ditolak. Bila satu nomor memiliki beberapa Nota dalam peninjauan, kata kedua harus berupa nomor order utuh, misalnya `SETUJU JO-20261117-001`.

Setelah persetujuan sah, sesi WA sales/admin pemilik Nota mengirim detail produksi, gambar desain approved, dan SVG ke grup produksi. Kiriman ini memakai sesi pemilik secara ketat tanpa fallback ke identitas sales lain. Status baru berubah menjadi `SVG_TO_DXF` setelah semua bagian wajib diterima gateway atau buffer.

## Caption Handoff

Caption/instruksi handoff harus ringkas, maksimal 72 karakter pada baris pertama.

- Ke sales: `Teruskan ke Joko • {nomor_order}`
- Ke WA Utama: `Teruskan ke Joko • {nomor_order} • {nama_sales}`

Isi draft order asli ditempatkan utuh di bawah instruksi pendek sebagai caption gambar atau kolase. Dengan bentuk ini, penerima dapat meneruskan satu chat tanpa memisahkan gambar dari rincian job. Bila job Joko lama belum memiliki referensi, sistem tetap mengirim rincian sebagai chat teks agar kontrak lama tidak terputus.

## Tampilan Antrean Operasional

- Tombol **Antrean WA** tersedia untuk admin dan sales. Admin melihat seluruh kiriman, sedangkan sales hanya melihat kiriman yang memakai sesi miliknya.
- Setiap kartu wajib memperlihatkan tujuan, jenis konten, sesi pemilik, pesan, caption, nama lampiran, waktu antre, jumlah percobaan, dan alasan terakhir kiriman tertahan.
- Browser hanya menerima ringkasan operasional yang sudah dinormalisasi. Payload mentah, API key, URL media lokal, dan marker kebijakan internal tidak boleh dikirim ke browser.
- Pesan dengan jadwal dinamis, seperti notifikasi Siap Jemput, wajib memakai perakit yang sama dengan proses retry agar pratinjau menunjukkan isi terbaru yang akan dikirim.
- Endpoint dan ID antrean tetap tersedia di bagian **Detail troubleshooting**, tetapi tidak boleh menjadi informasi utama yang menggantikan isi kiriman.
- Menghapus antrean wajib meminta konfirmasi dan menjelaskan bahwa kiriman tidak akan diproses otomatis lagi.
- Perubahan tampilan ini tidak mengubah urutan fallback, tujuan akhir, kepemilikan sesi, maupun aturan identitas pengirim.

## Implementasi dan Pengujian

- Resolver penerima: `app/WhatsApp/DesignerRecipient.php`
- Planner dan pemeriksa fallback: `app/WhatsApp/DesignerDeliveryFallback.php`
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
