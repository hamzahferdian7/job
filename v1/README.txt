CHECKPOINT V1 - Job Dashboard LaserCut Pro
===========================================
Tanggal: 16 Februari 2026

Layout:
- Stats strip compact (Pause/Alarm/Error/Delete kecil, Omzet/Tagihan lebar)
- Donut chart besar (2/3 layar) + Kalender mini (1/3 layar)
- Kalender bisa navigasi bulan (panah kiri/kanan)
- Klik legend status -> muncul daftar job
- Klik tanggal kalender -> muncul agenda hari itu
- Tidak ada tab Tabel/Kanban/Filter
- CNC jobs sinkron (PENDING/IN_PROGRESS/DONE/PAUSE/ALARM/ERROR)
- Login mandiri (independen dari Invoice App)
- Filepath DXF ditampilkan di daftar CNC job

File:
- index.html  -> Frontend dashboard (copy dari /home/barokah/short/job/index.html)
- joborders.js -> Backend route (copy dari /home/barokah/invoice/backend/routes/joborders.js)

Untuk restore v1:
  cp /home/barokah/short/job/v1/index.html /home/barokah/short/job/index.html
  cp /home/barokah/short/job/v1/joborders.js /home/barokah/invoice/backend/routes/joborders.js
  pm2 restart backend-invoice
