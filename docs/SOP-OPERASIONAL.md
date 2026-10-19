# SOP Operasional per Role

## Tujuan

Modul ini menempatkan SOP pada **Pengaturan > SOP** supaya setiap role dapat
membaca urutan kerja tanpa keluar dari Dashboard. Asisten Sales memakai tombol
**SOP** pada topbar portal `/asisten/` karena role tersebut tidak masuk ke
Dashboard utama.

- Admin melihat SOP Admin, Sales, Asisten Sales, Produksi, dan Finishing.
- Admin dapat mencetak seluruh SOP atau memilih satu role lalu mencetak SOP
  yang sedang ditampilkan.
- Akun Sales hanya melihat SOP Sales.
- Akun Asisten Sales hanya melihat SOP Asisten Sales dan tidak mendapat tombol
  cetak.
- Akun Produksi hanya melihat SOP Produksi.
- Akun Finishing hanya melihat SOP Finishing.
- Mode View-As mengikuti role yang sedang dilihat dan tidak menampilkan tombol
  cetak. Admin dapat kembali ke sesi Admin untuk mencetak.

## Ruang lingkup isi

- SOP Admin mencakup pemeriksaan awal hari, inbox, persetujuan, pengendalian
  status, keuangan, akses, backup, WhatsApp, printer, gangguan, dan serah terima.
- SOP Sales mencakup penerimaan pelanggan, SQ, DP, Nota, desain, komunikasi,
  pembayaran, Pickup, Delivery, voucher, dan penutupan pekerjaan.
- SOP Asisten Sales mencakup pemilihan sales tujuan, pembuatan SQ, pemeriksaan
  RAB, pengajuan job dengan bukti DP, pemantauan ACC, dan komisi.
- SOP Produksi mencakup pemeriksaan mesin, cek diagonal, cutting, error, dan
  serah terima ke Finishing.
- SOP Finishing mencakup penerimaan hasil, proses finishing, QC, pembayaran,
  packing, dan penyerahan.

## Sumber data dan pemeliharaan

Isi, aturan akses murni, dan template cetak berada di
`assets/js/sop-settings.js`. Gaya responsif berada di
`assets/css/sop-settings.css`. `index.html` memasang aset, menampilkan tab, dan
meneruskan role aktif kepada modul. `asisten/index.html` memasang sumber yang
sama pada modal portal Asisten Sales.

Jika isi SOP diubah:

1. Ubah data `SOP_DOCUMENTS` pada modul, bukan HTML hasil render.
2. Naikkan `SOP_REVISION` agar cetakan lama dapat dikenali.
3. Perbarui tes `tests/sop-settings-contract.test.js` bila kontrak bisnis berubah.
4. Pastikan istilah status dan tombol masih sama dengan Dashboard.
5. Jalankan `npm test`, pemeriksaan kontrak backup, serta syntax check sebelum
   handoff.

SOP Admin memuat aturan fail-closed backup sebagai pengingat operasional.
Perubahan kontrak backup tetap wajib mengikuti `docs/BACKUP-RECOVERY.md` dan
tidak boleh dilakukan hanya dengan mengubah teks SOP.

## Prinsip keselamatan mesin

SOP internal adalah panduan kerja cepat dan tidak menggantikan manual mesin,
pelatihan operator, prosedur lockout atau tagout, maupun aturan K3 lokasi.

Dokumen resmi produsen menegaskan bahwa operator tidak boleh memasukkan anggota
tubuh ke mesin aktif, perbaikan dan maintenance dilakukan setelah daya mati,
alarm merah harus diselesaikan sebelum proses, serta input emergency stop,
limit, laser alarm, dan low oil perlu diverifikasi. Halaman unduhan resmi:

<https://www.empower.cn/AT-pingmian/>

Karena toleransi diagonal bergantung pada ukuran material, alat ukur, proses,
dan standar mutu usaha, aplikasi tidak menetapkan angka buatan. Kepala produksi
wajib menentukan toleransi kerja yang sah. Selama angka tersebut belum ada,
hasil cek diagonal tidak boleh dinyatakan lulus.

## Dasar keputusan visual

- Warna: merah untuk Admin, cyan untuk Sales, ungu untuk Asisten Sales, oranye
  untuk Produksi, dan merah muda untuk Finishing. Warna tersebut adalah kode
  role yang stabil dan selalu disertai label teks.
- Tata letak: urutan cepat selalu terlihat, sedangkan rincian memakai elemen
  `details` agar SOP panjang tetap cepat dipindai.
- Tipografi: modul mewarisi tipografi Dashboard supaya operator tidak menghadapi
  gaya baca baru.
- Spasi: kelompok langkah diberi jarak rapat tetapi terpisah jelas supaya cocok
  untuk modal desktop, tablet, dan ponsel.
- Cetak: versi kertas memakai hitam putih, kotak checklist kosong, dan penanda
  revisi agar hemat tinta serta mudah digunakan di area kerja.

Dial visual mengikuti `DESIGN.md`: ENERGY 2, RHYTHM 2, MOTION 2. Motion hanya
dipakai pada kedatangan dokumen dan perubahan buka atau tutup bagian, dengan
dukungan `prefers-reduced-motion`.

## Troubleshooting

| Gejala | Pemeriksaan |
|---|---|
| Tab SOP Dashboard tidak muncul | Pastikan permission akun adalah `job_admin`, `job_finance`, `job_produksi`, atau `job_finishing`, lalu login ulang. |
| SOP Asisten Sales tidak muncul | Buka portal `/asisten/`, pastikan aset SOP berhasil dimuat, lalu tekan tombol SOP pada topbar. |
| Tab terbuka tetapi modul gagal | Periksa respons `/assets/js/sop-settings.js` dan cache browser, lalu muat ulang. |
| Tampilan tanpa gaya | Periksa respons `/assets/css/sop-settings.css` dan versi cache pada `index.html`. |
| Tombol cetak tidak muncul | Pastikan sesi adalah Admin asli, bukan mode View-As. |
| Hanya ingin mencetak satu role | Pilih role pada filter Admin, lalu tekan tombol Cetak sesuai nama role tersebut. |
| Jendela cetak tidak terbuka | Izinkan pop-up untuk domain Dashboard dan coba lagi. |
| Isi cetak berbeda | Cocokkan tanggal revisi dan hapus cache aset Dashboard. |
