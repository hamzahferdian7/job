# Daftar Perbaikan dan Debug Performa Dashboard BCM

Dokumen ini menampung pekerjaan lanjutan yang **belum diterapkan**. Urutan di
bawah mengikuti hasil analisis insiden lambat; setiap butir wajib diukur dan
diuji terpisah agar tidak merusak fitur lain.

## 3. Pisahkan pool PHP Dashboard dan Cashflow

Status: belum diterapkan.

- Gunakan socket PHP-FPM berbeda untuk Dashboard dan Cashflow.
- Ukur RSS nyata per worker saat beban normal dan puncak sebelum menentukan
  `pm.max_children`.
- Uji bahwa gangguan Cashflow tidak menghabiskan worker Dashboard.

## 4. Ubah SSE menjadi pembaruan delta

Status: belum diterapkan.

- Event membawa job/revisi yang berubah, bukan memerintahkan semua perangkat
  mengunduh ulang daftar ratusan job.
- Frontend memperbarui state lokal secara terarah.
- Sediakan fallback resync bila revisi event terlewat.

## 5. Hilangkan refresh ganda dan debounce event

Status: belum diterapkan.

- Tetapkan satu pemilik refresh antara handler tombol dan SSE.
- Gabungkan event berulang untuk job yang sama dalam jendela debounce pendek.
- Pastikan perubahan dari perangkat lain tetap muncul tanpa refresh manual.

## 6. Tampilkan detail dari cache lebih dahulu

Status: belum diterapkan.

- Modal/skeleton muncul seketika memakai data job yang sudah ada di memori.
- Voucher, pembayaran, dan data fiber dimuat paralel di belakang.
- Kegagalan satu panel tambahan tidak boleh menutup seluruh modal.

## 7. Ringankan payload dan aset browser

Status: belum diterapkan.

- Tambahkan pagination, field ringkas, atau delta API untuk daftar job.
- Aktifkan kompresi JSON dan JavaScript setelah verifikasi konfigurasi Nginx.
- Lazy-load Tesseract, html2canvas, Leaflet, dan modul editor hanya saat fitur
  terkait dibuka.
- Ukur ukuran transfer dan waktu parse sebelum/sesudah perubahan.

## 8. Pisahkan scan Helmi dari `loadStats()`

Status: belum diterapkan.

- Jalankan scan sebagai proses terjadwal atau event-driven.
- `loadStats()` hanya membaca hasil terakhir yang sudah tersimpan.
- Catat umur hasil scan agar UI dapat membedakan data segar dan data lama.

## 9. Tambahkan observability latency

Status: belum diterapkan.

- Catat `$request_time` dan `$upstream_response_time` di access log Nginx.
- Aktifkan PHP-FPM slowlog dengan ambang yang disepakati.
- Aktifkan slow-query log MySQL secara terukur.
- Bentuk laporan p50, p95, p99 per endpoint sebelum tuning lanjutan.

## Pagar pengaman saat mengerjakan backlog

- Kerjakan satu butir per perubahan dan siapkan cara rollback.
- Uji regresi suara TV, tombol bel, dan voice note; jangan mengubah ketiganya
  tanpa permintaan eksplisit pemilik.
- Jangan menyentuh aplikasi invoice.
- Jangan menjalankan tes kirim WhatsApp nyata tanpa izin eksplisit pemilik.
