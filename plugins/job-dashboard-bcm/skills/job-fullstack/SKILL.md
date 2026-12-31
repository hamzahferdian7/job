---
name: job-fullstack
description: Kerjakan dan tinjau fitur Dashboard Job BCM dari HTML/CSS/JS sampai endpoint PHP, MySQL, integrasi, dan pengujian. Gunakan untuk tugas pada repo Dashboard Job, termasuk Nota/SQ, desain, produksi, pembayaran, panel kerja, audio TV, WhatsApp, dan backup. Cakupan aplikasi mengikuti AGENTS.md.
---

# Pengembangan Dashboard Job BCM

1. Temukan checkout Dashboard Job dari workspace aktif. Baca `AGENTS.md` dan aturan direktori yang berlaku. Buka `package.json`, `git status --short`, serta tes yang terkait. Utamakan source dan tes checkout aktif untuk memverifikasi peta di bawah. Jika repo belum terbuka, minta lokasi proyek.
2. Mulai dari tindakan pengguna atau event yang sedang diperbaiki. Telusuri pemanggil, bentuk request/response, izin per role dan pemilik, service PHP, tabel, serta dampak setelah simpan seperti history, SSE, worker, atau integrasi. Untuk temuan dari produksi, gunakan bukti yang diizinkan dan samarkan isinya.
3. Kerjakan lapisan yang dibutuhkan agar fitur berfungsi dari jalur normal. Pertahankan perilaku caller lama, record historis, aturan bisnis dan pembatasan server. Ikuti arahan `AGENTS.md` tentang antislop, chooser foto sistem, caption/docblock Indonesia, dan batas perubahan aplikasi.
4. Verifikasi kondisi sukses, gagal dan kasus kompatibilitas yang relevan. Jalankan kontrak bagian yang disentuh, syntax check, `npm test`, dan `php tools/check-backup-contract.php`. Laporkan hasil pengujian dan verifikasi produksi yang masih perlu dilakukan jika ada.

5. Untuk rilis Job, ikuti bagian Deployment Dashboard Job di `AGENTS.md`. Sinkronkan versi HTML, aset, `VERSION`, `package.json` dan `CHANGELOG.md`. Setelah pemasangan, pastikan satu entri `LogUpdate` per rilis dan cek tombol Pembaruan tersedia serta Log Pembaruan admin. Pakai klien rilis frontend tanpa prompt di server BCM sesuai [prosedur rilis](references/operasional.md#rilis-dashboard-job).

| Kebutuhan | Referensi |
| --- | --- |
| Temukan panel, endpoint, service dan efek samping suatu fitur | [Peta aplikasi](references/peta-aplikasi.md) |
| CSS, interaksi, panel responsif, role UI, PWA, serta performa daftar dan detail | [Frontend](references/frontend.md) |
| Endpoint PHP, autentikasi, unggahan, mutasi, SSE dan worker | [Backend](references/backend.md) |
| MySQL, kompatibilitas schema/data lama, indeks, transaksi dan rekonsiliasi | [Database](references/database.md) |
| WhatsApp, audio TV, pencadangan dan verifikasi setelah deployment | [Operasional](references/operasional.md) |
| Tes kontrak, pemeriksaan sintaks dan contoh tugas lintas lapisan | [Verifikasi](references/verifikasi.md) |

Untuk refactor, pengujian, atau analisis, gunakan fixture sintetis. Backup, operasi finansial dan integrasi nyata mengikuti kewenangan pemilik pada `AGENTS.md`. Secret, database dan unggahan pelanggan tetap berada di lokasi operasionalnya. Plugin ini bekerja lewat source proyek dan perintah pengembangan lokal.
