/**
 * Caption modul: SOP seluruh role operasional disimpan sebagai satu sumber data
 * agar tampilan tiap akun, tampilan lengkap Admin, dan hasil cetak selalu sama.
 */
(function attachSopSettings(root, factory) {
  const api = factory(root || globalThis);
  if (typeof module === 'object' && module.exports) module.exports = api;
  if (root) root.BcmSopSettings = api;
})(typeof window !== 'undefined' ? window : globalThis, function createSopSettings(root) {
  'use strict';

  const SOP_REVISION = '12 Oktober 2026 R2';
  const ROLE_ORDER = ['admin', 'sales', 'asisten_sales', 'produksi', 'finishing'];
  const ROLE_LABELS = {
    admin: 'Admin',
    sales: 'Sales',
    asisten_sales: 'Asisten Sales',
    produksi: 'Produksi',
    finishing: 'Finishing',
  };
  const ROLE_ACCESS = {
    job_admin: ROLE_ORDER,
    job_finance: ['sales'],
    job_asisten_sales: ['asisten_sales'],
    job_produksi: ['produksi'],
    job_finishing: ['finishing'],
  };

  /**
   * Caption isi bisnis: setiap butir memakai istilah tombol dan status Dashboard
   * supaya operator dapat berpindah dari instruksi ke tindakan tanpa menebak.
   */
  const SOP_DOCUMENTS = {
    admin: {
      id: 'admin',
      permission: 'job_admin',
      label: 'Admin',
      title: 'SOP Admin Dashboard dan Pengendalian Operasional',
      summary: 'Panduan membuka hari kerja, memeriksa antrean, mengendalikan alur job, menjaga data keuangan, menangani gangguan, dan menutup operasional.',
      statusPath: ['BUKA HARI', 'CEK INBOX', 'PANTAU JOB', 'CEK KEUANGAN', 'CEK SISTEM', 'SERAH TERIMA'],
      quickFlow: [
        'Buka Dashboard dan periksa status merah, deadline, antrean permintaan, serta job yang tidak bergerak.',
        'Validasi data pelanggan, harga, DP, bukti, penanggung jawab, dan kebutuhan desain sebelum menyetujui atau mengubah alur.',
        'Pantau kesesuaian status Dashboard dengan kondisi fisik pada Produksi, Finishing, Pickup, dan Delivery.',
        'Periksa pembayaran, diskon, voucher, WhatsApp, printer, worker, dan backup tanpa menyembunyikan kegagalan.',
        'Catat keputusan khusus, serahkan daftar kendala, lalu pastikan tidak ada data atau akses sensitif yang tertinggal.',
      ],
      sections: [
        {
          id: 'tanggung-jawab-admin',
          title: '1. Tanggung jawab dan batas kewenangan',
          summary: 'Admin menjaga kebenaran alur, akses, data, dan keputusan lintas role. Hak akses lebih tinggi bukan alasan melewati kontrol normal.',
          groups: [
            {
              title: 'Tugas utama',
              type: 'checklist',
              items: [
                'Pantau seluruh job aktif, deadline, antrean permintaan, status pembayaran, pengantaran, serta kendala antar-role.',
                'Pastikan setiap job memiliki pemilik, data pelanggan, spesifikasi, harga, material, qty, deadline, dan metode penyerahan yang jelas.',
                'Kelola akun serta permission sesuai tugas nyata dan cabut akses yang sudah tidak diperlukan.',
                'Jaga pengaturan harga, template, jadwal, hari libur, WhatsApp, printer, backup, dan integrasi tetap dapat diaudit.',
                'Ambil keputusan saat data, proses, keselamatan, pembayaran, atau sistem tidak dapat diselesaikan oleh role pelaksana.',
                'Catat alasan setiap override, koreksi status, diskon, penghapusan, pemulihan, dan keputusan pengecualian.',
              ],
            },
            {
              title: 'Dilarang',
              type: 'bullets',
              tone: 'danger',
              items: [
                'Membagikan password, token, file konfigurasi, database, bukti pembayaran, atau data pelanggan melalui kanal yang tidak sah.',
                'Memakai bypass Admin untuk pekerjaan rutin, memajukan status sebelum kondisi fisik siap, atau menutupi kesalahan operator.',
                'Mengubah kegagalan backup, WhatsApp, printer, audio, atau worker menjadi status berhasil.',
                'Menghapus job, histori, bukti, file pelanggan, atau backup cloud hanya untuk merapikan tampilan.',
                'Mengubah harga, diskon, pembayaran, sales penanggung jawab, atau permission tanpa dasar dan jejak yang jelas.',
              ],
            },
          ],
        },
        {
          id: 'awal-hari-admin',
          title: '2. Pemeriksaan awal hari atau awal shift',
          summary: 'Lakukan pemeriksaan ringkas sebelum tim mulai agar kendala penting ditemukan sebelum menjadi keterlambatan.',
          emphasis: 'warning',
          groups: [
            {
              title: 'Dashboard dan pekerjaan',
              type: 'checklist',
              items: [
                'Pastikan login, data ringkasan, daftar status, dan detail Nota dapat dibuka tanpa error yang menghalangi kerja.',
                'Periksa job terlambat, hampir deadline, status lama tidak bergerak, data custom file yang belum lengkap, dan job aktif dari hari sebelumnya.',
                'Periksa Form Pelanggan, Pengajuan Job Asisten Sales, permintaan eksternal, serta antrean lain yang menunggu keputusan.',
                'Cocokkan pekerjaan prioritas dengan kapasitas desain, mesin, material, Finishing, Driver, dan waktu penyerahan.',
                'Pastikan pengumuman terjadwal hanya aktif untuk akun Produksi asli pada hari yang benar.',
              ],
            },
            {
              title: 'Layanan pendukung',
              type: 'checklist',
              items: [
                'Periksa status WhatsApp Utama dan sesi pemilik nota. Jika offline, ikuti petunjuk fallback yang tampil dan jangan memakai identitas sales lain.',
                'Periksa Print Agent sebelum dokumen penting dicetak. Antrean offline harus tetap terlihat sampai agent aktif kembali.',
                'Periksa status backup terakhir. Status merah, upload gagal, atau verifikasi gagal wajib diperlakukan sebagai kegagalan.',
                'Periksa worker TTS atau layanan terkait bila ada antrean suara, tetapi jangan melakukan uji bunyi nyata tanpa izin pemilik.',
              ],
            },
          ],
        },
        {
          id: 'inbox-admin',
          title: '3. Memproses inbox dan persetujuan',
          summary: 'Setiap permintaan diperiksa sumber, kelengkapan, pemilik, nominal, dan buktinya sebelum menjadi job.',
          groups: [
            {
              title: 'Form Pelanggan dan permintaan masuk',
              type: 'steps',
              items: [
                'Buka detail permintaan dan cocokkan nama, WhatsApp, alamat, ukuran, qty, material, gambar referensi, metode penyerahan, serta titik tujuan bila diantar.',
                'Jika data cukup, pilih Beri Harga di SQ dan lengkapi harga tanpa mengubah ukuran mentah pelanggan secara diam-diam.',
                'Jika permintaan tidak dilanjutkan, gunakan Abaikan dengan alasan operasional yang jelas. Data tidak boleh dihapus untuk menyembunyikan permintaan.',
                'Untuk Pengajuan Job Asisten Sales, periksa SQ, sales tujuan, total, DP, metode, bukti, dan identitas asisten sebelum menekan ACC.',
                'Jika Admin mengambil alih persetujuan milik sales lain, baca peringatan override dan pastikan sales tujuan mengetahui keputusan tersebut.',
              ],
            },
            {
              title: 'Sebelum Nota dibuat',
              type: 'checklist',
              items: [
                'Semua baris harga terisi dan total, diskon, biaya tambahan, serta grand total sudah dihitung ulang.',
                'DP yang dicatat sesuai nominal dan bukti yang benar untuk pelanggan tersebut.',
                'Sales, Asisten Sales bila ada, metode Pickup atau Delivery, alamat, dan jadwal sudah benar.',
                'Referensi desain, catatan, material, sumber bahan, tebal, ukuran, dan qty tidak tertukar.',
              ],
            },
          ],
        },
        {
          id: 'kontrol-alur-admin',
          title: '4. Pengendalian alur job dan pengecualian',
          summary: 'Status adalah cermin kondisi kerja. Admin mengoreksi ketidaksesuaian, bukan menjadikan status pengganti pekerjaan fisik.',
          groups: [
            {
              title: 'Pemantauan',
              type: 'checklist',
              items: [
                'Pantau urutan DP Masuk, Proses Desain, Review Desain, SVG ke DXF, Antri Cutting, Proses Cutting, Finishing, QC, Siap Jemput, Dalam Pengantaran, dan Selesai.',
                'Tindak lanjuti desain yang lama menunggu review, file yang belum terhubung, material yang belum tersedia, mesin error, hasil HOLD, dan tagihan yang belum jelas.',
                'Pastikan job Delivery hanya berpindah melalui alur Driver dan bukti penerimaan, bukan diselesaikan dari meja Admin.',
                'Pastikan job Pickup baru selesai setelah pembayaran serta penyerahan fisik dikonfirmasi.',
              ],
            },
            {
              title: 'Jika perlu override',
              type: 'steps',
              items: [
                'Buka detail dan pastikan penyebab alur normal tidak dapat digunakan.',
                'Periksa dampak pada WhatsApp, bukti status, pembayaran, stok, desain, Produksi, Finishing, dan Driver.',
                'Konfirmasi kepada role yang terdampak sebelum menjalankan bypass.',
                'Catat alasan, waktu, job, kondisi sebelum dan sesudah, serta siapa yang memberi keputusan.',
                'Periksa ulang daftar dan detail setelah aksi untuk memastikan tidak ada duplikasi atau status loncat yang salah.',
              ],
            },
          ],
          note: {
            tone: 'danger',
            title: 'Override bukan jalan pintas',
            text: 'Jika alur normal gagal karena bug atau layanan mati, simpan bukti error dan perbaiki penyebabnya. Jangan terus memakai bypass sebagai kebiasaan kerja.',
          },
        },
        {
          id: 'keuangan-admin',
          title: '5. Kontrol harga, pembayaran, dan voucher',
          summary: 'Semua perubahan nominal harus dapat dilacak ke Nota, bukti, pelanggan, dan keputusan yang sah.',
          groups: [
            {
              title: 'Pemeriksaan wajib',
              type: 'checklist',
              items: [
                'Cocokkan harga per baris, biaya tambahan, diskon, total, DP, riwayat pembayaran, sisa tagihan, dan status lunas.',
                'Buka bukti pembayaran dan pastikan nama, nominal, waktu, serta order tidak tertukar sebelum mengonfirmasi.',
                'Jika ada lebih bayar, gunakan alur alokasi yang tersedia dan periksa hasilnya. Jangan mengubah angka langsung untuk menghilangkan selisih.',
                'Voucher ulasan hanya diterbitkan setelah bukti dan akun Google diperiksa, serta hanya dipakai satu kali pada job yang benar.',
                'Periksa daftar tagihan dan omzet dengan rentang tanggal yang sesuai sebelum membuat keputusan atau laporan.',
              ],
            },
          ],
        },
        {
          id: 'pengaturan-admin',
          title: '6. Pengaturan, akses, dan kesehatan sistem',
          summary: 'Perubahan pengaturan dilakukan satu per satu, diverifikasi, dan tidak boleh menurunkan perlindungan data maupun operasi.',
          groups: [
            {
              title: 'Akun dan konfigurasi',
              type: 'checklist',
              items: [
                'Buat akun dengan permission minimum sesuai tugas. Hindari satu akun bersama untuk beberapa orang.',
                'Gunakan View-As untuk memeriksa tampilan role, lalu kembali ke sesi Admin sebelum melakukan tindakan khusus Admin.',
                'Setelah mengubah harga, template, jadwal, hari libur, komisi, atau pesan otomatis, uji pada data yang aman dan periksa hasilnya.',
                'Jangan menampilkan secret, token, database, atau bukti transfer pada layar umum, dokumentasi publik, dan repositori source.',
              ],
            },
            {
              title: 'Backup dan gangguan layanan',
              type: 'steps',
              items: [
                'Jika backup merah atau verifikasi cloud gagal, catat pesan error dan waktu kejadian. Jangan nyatakan backup berhasil.',
                'Pertahankan salinan lokal dan histori cloud. Jangan meneruskan penghapusan lokal menjadi penghapusan histori cloud.',
                'Jika WhatsApp, printer, audio, atau worker gagal, hentikan aksi berulang yang berpotensi menduplikasi kiriman atau pekerjaan.',
                'Simpan screenshot, ID job, akun aktif, waktu, dan langkah terakhir sebelum eskalasi teknis.',
                'Setelah pulih, uji fungsi yang terdampak dengan cara aman dan cocokkan kembali data sebelum melanjutkan antrean.',
              ],
            },
          ],
        },
        {
          id: 'akhir-hari-admin',
          title: '7. Penutupan dan serah terima',
          summary: 'Akhir hari harus meninggalkan gambaran yang jelas bagi orang berikutnya, bukan sekadar Dashboard tanpa notifikasi.',
          groups: [
            {
              title: 'Checklist penutupan',
              type: 'checklist',
              items: [
                'Cocokkan job prioritas, terlambat, HOLD, menunggu desain, menunggu pembayaran, Siap Jemput, dan Delivery dengan kondisi aktual.',
                'Pastikan pembayaran hari itu masuk ke job yang benar dan bukti dapat dibuka.',
                'Periksa permintaan serta antrean yang belum diproses dan tulis siapa yang harus menindaklanjuti.',
                'Catat gangguan mesin, sistem, WhatsApp, printer, backup, serta keputusan khusus yang belum selesai.',
                'Kunci layar atau logout dari perangkat bersama dan jangan meninggalkan data pelanggan terbuka.',
              ],
            },
          ],
        },
      ],
      escalation: {
        title: 'Jika ada data, pembayaran, atau sistem yang meragukan',
        text: 'Tahan tindakan yang mengubah status atau nilai. Simpan bukti kondisi, cocokkan dengan pemilik proses, lalu minta keputusan pemilik usaha jika dampaknya menyentuh data keuangan, penghapusan, akses, atau komunikasi pelanggan.',
      },
    },
    sales: {
      id: 'sales',
      permission: 'job_finance',
      label: 'Sales',
      title: 'SOP Sales dari Pelanggan sampai Serah Terima',
      summary: 'Panduan menerima kebutuhan, membuat penawaran, mencatat DP, mengawal desain, memberi informasi, menagih, dan menutup job milik sendiri.',
      statusPath: ['PENAWARAN', 'DP_MASUK', 'PROSES_DESAIN', 'REVIEW_DESAIN', 'SIAP_JEMPUT', 'SELESAI'],
      quickFlow: [
        'Kumpulkan identitas pelanggan, spesifikasi, referensi, deadline, serta cara penyerahan.',
        'Buat dan periksa SQ, lalu kirim penawaran dari akun pemiliknya.',
        'Setelah deal, catat DP dan bukti, buat Nota, lalu kirim ke Joko bila desain diperlukan.',
        'Kawal revisi dan persetujuan pelanggan sebelum job dilepas ke Produksi.',
        'Pantau sampai Siap Jemput atau Delivery, selesaikan tagihan, kirim informasi, dan tutup dengan bukti yang benar.',
      ],
      sections: [
        {
          id: 'tanggung-jawab-sales',
          title: '1. Tanggung jawab dan batas kerja',
          summary: 'Sales menjadi pemilik komunikasi dan ketepatan data komersial untuk job yang ditangani.',
          groups: [
            {
              title: 'Tugas utama',
              type: 'checklist',
              items: [
                'Pastikan nama, nomor WhatsApp, alamat, kebutuhan, material, sumber bahan, ukuran, tebal, qty, referensi, deadline, dan penyerahan tercatat.',
                'Hitung serta periksa harga, biaya tambahan, diskon, DP, total, sisa tagihan, dan bukti pembayaran job milik sendiri.',
                'Jelaskan batas pekerjaan, jadwal, revisi desain, Pickup atau Delivery, serta syarat pembayaran kepada pelanggan.',
                'Pantau job milik sendiri pada setiap status Sales dan jawab pertanyaan dari Desain, Produksi, Finishing, Admin, serta pelanggan.',
                'Gunakan tombol kirim pada Dashboard agar identitas pengirim, fallback, dan histori mengikuti pemilik Nota.',
              ],
            },
            {
              title: 'Dilarang',
              type: 'bullets',
              tone: 'danger',
              items: [
                'Menjanjikan harga, hasil, material, toleransi, atau deadline yang belum dikonfirmasi.',
                'Membuat Nota dengan harga kosong, DP tanpa bukti, data pelanggan fiktif, atau referensi yang tidak jelas.',
                'Mengirim desain ke Produksi sebelum pelanggan menyetujui revisi yang benar.',
                'Mengubah status, pembayaran, diskon, atau qty agar terlihat selesai padahal kondisi fisik atau buktinya belum sesuai.',
                'Mengirim langsung memakai sesi sales lain ketika sesi pemilik Nota offline.',
              ],
            },
          ],
        },
        {
          id: 'penerimaan-sales',
          title: '2. Penerimaan kebutuhan pelanggan',
          summary: 'Data lengkap di awal mengurangi salah harga, salah desain, dan revisi berulang.',
          groups: [
            {
              title: 'Pertanyaan wajib',
              type: 'checklist',
              items: [
                'Siapa nama pelanggan, nomor WhatsApp aktif, dan alamatnya?',
                'Apa jenis material, sumber bahan, ketebalan, ukuran, jumlah, bentuk, dan catatan tiap item?',
                'Apakah ada gambar referensi, file desain, motif, orientasi, pasangan kiri atau kanan, atau detail khusus?',
                'Kapan dibutuhkan dan apakah jadwal sudah mempertimbangkan desain, material, antrean mesin, Finishing, serta hari libur?',
                'Barang dijemput atau diantar? Untuk Delivery, pastikan alamat, titik tujuan, dan jadwal dapat diverifikasi.',
              ],
            },
            {
              title: 'Permintaan dari Form Pelanggan',
              type: 'steps',
              items: [
                'Buka Form Pelanggan dan tinjau ukuran mentah, referensi, lokasi, dan metode penyerahan.',
                'Jika data belum jelas, hubungi pelanggan sebelum memberi harga. Jangan menebak ukuran atau material.',
                'Pilih Beri Harga di SQ, lengkapi harga serta catatan, kemudian periksa kembali data hasil pemindahan.',
                'Gunakan Abaikan hanya bila permintaan memang tidak dilanjutkan. Jangan menghapus data untuk membersihkan inbox.',
              ],
            },
          ],
        },
        {
          id: 'penawaran-sales',
          title: '3. Membuat dan mengirim Surat Penawaran',
          summary: 'SQ adalah sumber kesepakatan sebelum Nota dibuat. Nilai dan spesifikasinya harus dapat dibaca ulang tanpa chat tambahan.',
          groups: [
            {
              title: 'Urutan kerja',
              type: 'steps',
              items: [
                'Buat Surat Penawaran dan isi data pelanggan, metode penyerahan, material, sumber bahan, jenis motif, ukuran, tebal, qty, serta referensi.',
                'Periksa harga per item, harga per pcs, biaya tambahan, baris info saja, diskon, dan grand total.',
                'Pastikan Sales yang Menangani adalah diri sendiri atau sales tujuan yang benar untuk SQ bantuan Asisten Sales.',
                'Simpan SQ, buka detail, lalu cocokkan kembali nomor penawaran, pelanggan, spesifikasi, nilai, dan rekening pembayaran.',
                'Gunakan Kirim ke Pelanggan atau Cetak. Periksa toast hasil dan tindak lanjuti bila kiriman masuk antrean atau perlu diteruskan manual.',
                'Edit hanya saat status masih Penawaran. Tandai Expired bila masa penawaran berakhir dan Gunakan Kembali bila disepakati ulang.',
              ],
            },
          ],
        },
        {
          id: 'dp-nota-sales',
          title: '4. Deal, DP, dan pembuatan Nota',
          summary: 'Nota baru dibuat setelah kesepakatan, penanggung jawab, dan pembayaran awal dapat dibuktikan.',
          emphasis: 'warning',
          groups: [
            {
              title: 'Sebelum Jadikan Nota atau ACC pengajuan',
              type: 'checklist',
              items: [
                'Pelanggan menyetujui harga, spesifikasi, deadline, dan metode penyerahan.',
                'Nominal DP, metode pembayaran, dan bukti sesuai dengan pelanggan serta SQ yang sama.',
                'Semua baris harga terisi dan total setelah diskon tidak negatif atau berbeda dari kesepakatan.',
                'Alamat, titik Delivery, jadwal, sales tujuan, nama Asisten Sales, dan referensi tidak tertukar.',
              ],
            },
            {
              title: 'Pengajuan dari Asisten Sales',
              type: 'steps',
              items: [
                'Buka Pengajuan Job dan pastikan nama Anda adalah sales tujuan.',
                'Periksa SQ, pelanggan, total, DP, metode, bukti, dan catatan asisten.',
                'Jika benar, tekan ACC satu kali dan tunggu konfirmasi nomor Nota. Jangan membuat Nota kedua secara manual.',
                'Jika ada perbedaan, tahan persetujuan dan minta Asisten Sales memperbaiki data atau minta Admin membantu.',
              ],
            },
          ],
        },
        {
          id: 'desain-sales',
          title: '5. Mengawal desain dan persetujuan pelanggan',
          summary: 'Sales menjaga agar versi desain yang disetujui pelanggan sama dengan versi yang diteruskan ke Produksi.',
          groups: [
            {
              title: 'Urutan kerja',
              type: 'steps',
              items: [
                'Pada DP Masuk, pilih kirim ke Joko bila desain dibutuhkan. Naikkan tanpa kirim hanya jika keputusan tersebut memang disengaja.',
                'Pastikan referensi desain lengkap dan pesan pertama singkat serta jelas agar mudah diteruskan.',
                'Saat desain tersedia, periksa identitas job dan kirim versi yang benar ke pelanggan.',
                'Catat revisi secara spesifik. Jangan mengandalkan pesan lisan yang tidak masuk ke catatan job.',
                'Setelah pelanggan menyetujui, gunakan Kirim ke Produksi pada versi yang sudah final.',
                'Jika WhatsApp offline atau kiriman buffered, ikuti instruksi handoff dan jangan mengulang kirim berkali-kali.',
              ],
            },
          ],
        },
        {
          id: 'monitor-sales',
          title: '6. Pemantauan, komunikasi, dan perubahan',
          summary: 'Sales tetap bertanggung jawab menjawab pelanggan walaupun pekerjaan sudah masuk tim lain.',
          groups: [
            {
              title: 'Checklist harian',
              type: 'checklist',
              items: [
                'Periksa job milik sendiri yang hampir deadline, tertahan, menunggu review, Siap Jemput, Delivery, dan belum lunas.',
                'Jawab pertanyaan Tanya Sales dari Finishing setelah memeriksa pembayaran dan bukti, bukan berdasarkan ingatan.',
                'Jika pelanggan meminta perubahan setelah produksi berjalan, tahan janji dan koordinasikan dampak biaya, waktu, serta pengerjaan dengan Admin.',
                'Gunakan Kirim Tracking hanya pada job milik sendiri dan pastikan nomor tujuan benar.',
                'Untuk voucher ulasan, verifikasi bukti dan akun sesuai aturan sebelum menerbitkan atau memakai voucher.',
              ],
            },
          ],
        },
        {
          id: 'serah-terima-sales',
          title: '7. Pembayaran, serah terima, dan akhir hari',
          summary: 'Job ditutup berdasarkan pembayaran dan penyerahan nyata, bukan karena pelanggan mengatakan akan mengambil.',
          groups: [
            {
              title: 'Pickup atau Delivery',
              type: 'steps',
              items: [
                'Saat Siap Jemput, cocokkan total, diskon, seluruh pembayaran, sisa tagihan, dan bukti.',
                'Tambahkan pembayaran melalui alur + Pembayaran atau Konfirmasi Pembayaran. Jangan menandai lunas tanpa penerimaan yang sah.',
                'Untuk Pickup, pastikan barang benar-benar diserahkan dan bukti yang diwajibkan tersimpan sebelum Selesai.',
                'Untuk Delivery, pantau aplikasi Driver dan jangan menutup job sebelum bukti penerimaan tersedia.',
                'Kirim Nota atau Tracking dari detail job bila diperlukan dan periksa hasil kirimnya.',
              ],
            },
            {
              title: 'Akhir hari',
              type: 'checklist',
              items: [
                'Tindak lanjuti penawaran aktif, pengajuan Asisten Sales, revisi, pertanyaan Finishing, tagihan, dan pelanggan yang menunggu kabar.',
                'Pastikan catatan chat penting, perubahan, pembayaran, dan janji deadline sudah masuk ke job atau disampaikan kepada Admin.',
                'Serahkan daftar kendala dan prioritas esok hari, lalu logout dari perangkat bersama.',
              ],
            },
          ],
        },
      ],
      escalation: {
        title: 'Jika harga, desain, pembayaran, atau janji pelanggan belum jelas',
        text: 'Jangan meneruskan status atau membuat janji baru. Simpan bukti percakapan, cocokkan data pada Dashboard, lalu minta keputusan Admin atau pemilik proses terkait.',
      },
    },
    asisten_sales: {
      id: 'asisten_sales',
      permission: 'job_asisten_sales',
      label: 'Asisten Sales',
      title: 'SOP Asisten Sales dan Pengajuan Job',
      summary: 'Panduan memilih sales tujuan, mencatat kebutuhan pelanggan, membuat penawaran, mengajukan job dengan bukti DP, dan memantau hasil serta komisi.',
      statusPath: ['PENAWARAN', 'AJUKAN JOB', 'MENUNGGU ACC', 'DEAL', 'KOMISI'],
      quickFlow: [
        'Pilih sales yang sedang dibantu sebelum membuat Penawaran Baru.',
        'Isi data pelanggan, material, ukuran, qty, biaya, catatan, dan referensi dengan lengkap.',
        'Simpan lalu periksa detail dan cetak RAB bila perlu.',
        'Setelah pelanggan deal dan DP diterima, unggah bukti lalu Ajukan Job ke sales tujuan.',
        'Pantau status ACC, Nota, dan komisi tanpa membuat job kedua atau menghubungi pelanggan memakai identitas sales lain.',
      ],
      sections: [
        {
          id: 'tanggung-jawab-asisten',
          title: '1. Tanggung jawab dan batas kerja',
          summary: 'Asisten Sales membantu pencatatan dan penawaran, tetapi persetujuan job tetap berada pada sales tujuan atau Admin.',
          groups: [
            {
              title: 'Tugas utama',
              type: 'checklist',
              items: [
                'Pilih sales tujuan yang benar untuk setiap penawaran dan pastikan nama tersebut terlihat pada detail.',
                'Catat data pelanggan, ukuran, material, harga, biaya tambahan, catatan, dan referensi sesuai informasi yang diterima.',
                'Periksa hasil perhitungan dan cetak RAB dari penawaran yang sudah tersimpan bila diperlukan.',
                'Ajukan job hanya setelah DP diterima dan bukti pembayaran tersedia.',
                'Pantau status Penawaran, Menunggu ACC, Deal, serta informasi komisi pada portal.',
              ],
            },
            {
              title: 'Batas akses',
              type: 'bullets',
              tone: 'danger',
              items: [
                'Tidak mengirim WhatsApp pelanggan dari Dashboard utama, tidak membuat Nota langsung, dan tidak menyetujui pengajuan sendiri.',
                'Tidak menebak harga, diskon, rekening, deadline, material, atau spesifikasi yang belum diberikan sales tujuan.',
                'Tidak membagikan nomor pelanggan, bukti DP, gambar, password, atau akun portal kepada orang yang tidak berwenang.',
                'Tidak membuat penawaran atau pengajuan ganda ketika layar lambat. Periksa daftar terlebih dahulu.',
                'Tidak mengubah atau menghapus penawaran setelah Deal. Hubungi sales tujuan jika ada koreksi.',
              ],
            },
          ],
        },
        {
          id: 'pilih-sales-asisten',
          title: '2. Memilih sales yang dibantu',
          summary: 'Pemilihan sales menentukan pemilik komunikasi, Nota, rekening, dan pihak yang memberi ACC.',
          emphasis: 'warning',
          groups: [
            {
              title: 'Urutan kerja',
              type: 'steps',
              items: [
                'Tekan Penawaran Baru dan pilih nama pada pertanyaan Sekarang kamu jadi asisten sales siapa.',
                'Pastikan nama sales sesuai arahan kerja hari itu. Jika ragu, batal dan konfirmasi sebelum mengisi data pelanggan.',
                'Setelah form terbuka, periksa label Asisten untuk di bagian atas.',
                'Jangan memakai satu penawaran untuk dua sales. Buat penawaran terpisah hanya jika memang ada pelanggan atau kebutuhan berbeda.',
              ],
            },
          ],
        },
        {
          id: 'data-asisten',
          title: '3. Menerima dan mencatat kebutuhan pelanggan',
          summary: 'Informasi dicatat apa adanya dan bagian yang belum jelas dikonfirmasi, bukan diisi dengan perkiraan.',
          groups: [
            {
              title: 'Data wajib',
              type: 'checklist',
              items: [
                'Nama pelanggan dan nomor HP aktif.',
                'Alamat bila tersedia dan metode penyerahan yang disepakati dengan sales tujuan.',
                'Material, sumber bahan, panjang, tinggi atau lebar, tebal, qty, serta catatan tiap ukuran.',
                'Gambar referensi atau motif yang benar dan cukup jelas untuk menghindari salah tafsir.',
                'Harga per cm persegi atau nilai lain yang diberikan sistem atau sales, biaya tambahan, dan catatan penawaran.',
              ],
            },
            {
              title: 'Kamera atau Galeri AI',
              type: 'steps',
              items: [
                'Gunakan Kamera AI atau Galeri AI hanya untuk membantu membaca ukuran dari gambar.',
                'Periksa setiap angka hasil baca, satuan, tebal, dan qty. Hasil AI bukan persetujuan harga atau spesifikasi.',
                'Jika AI tidak tersedia atau hasilnya meragukan, masukkan data manual setelah dikonfirmasi.',
              ],
            },
          ],
        },
        {
          id: 'sq-asisten',
          title: '4. Membuat, memeriksa, dan mencetak penawaran',
          summary: 'Penawaran harus dapat diperiksa ulang sebelum dipakai untuk meminta DP atau mengajukan job.',
          groups: [
            {
              title: 'Urutan kerja',
              type: 'steps',
              items: [
                'Isi baris ukuran dan harga. Gunakan Tambah Baris atau Biaya Tambahan hanya sesuai kebutuhan nyata.',
                'Untuk biaya yang hanya menjadi informasi, matikan pilihan Dihitung dan pastikan grand total tidak ikut bertambah.',
                'Isi catatan serta unggah referensi, lalu tekan Simpan satu kali dan tunggu notifikasi berhasil.',
                'Buka detail Penawaran dan cocokkan pelanggan, sales tujuan, material, ukuran, qty, total, catatan, dan gambar.',
                'Gunakan Cetak RAB bila dokumen perlu diperlihatkan. Pastikan penawaran yang dicetak adalah revisi terbaru.',
                'Saat masih Penawaran, gunakan Edit untuk koreksi. Hapus hanya bila penawaran memang salah dan belum diajukan.',
              ],
            },
          ],
        },
        {
          id: 'pengajuan-asisten',
          title: '5. Mengajukan job setelah deal',
          summary: 'Pengajuan mengubah penawaran menjadi permintaan persetujuan. DP dan buktinya wajib cocok.',
          emphasis: 'critical',
          groups: [
            {
              title: 'Sebelum mengirim',
              type: 'checklist',
              items: [
                'Pelanggan menyetujui penawaran dan sales tujuan mengetahui kesepakatan penting.',
                'Nama sales tujuan pada detail sudah benar.',
                'Nominal DP lebih dari nol dan benar-benar sudah diterima oleh pihak yang dicatat.',
                'Metode Transfer atau Tunai sesuai kejadian sebenarnya.',
                'Foto bukti DP jelas, milik pelanggan yang sama, dan nominalnya dapat diperiksa.',
              ],
            },
            {
              title: 'Kirim Pengajuan',
              type: 'steps',
              items: [
                'Buka detail Penawaran lalu pilih Ajukan Job.',
                'Periksa kembali SQ, pelanggan, total, dan sales tujuan.',
                'Isi nominal DP, pilih metode, unggah bukti, dan tambahkan catatan bila ada informasi penting.',
                'Tekan Kirim Pengajuan satu kali. Tunggu pesan bahwa pengajuan terkirim.',
                'Pastikan kartu berubah menjadi Menunggu ACC. Jika tidak, segarkan daftar sebelum mencoba lagi.',
              ],
            },
          ],
          note: {
            tone: 'danger',
            title: 'Jangan membuat pengajuan ganda',
            text: 'Jika tombol lambat atau koneksi putus, buka kembali daftar dan periksa status. Hubungi sales tujuan atau Admin bila status tidak jelas.',
          },
        },
        {
          id: 'setelah-pengajuan-asisten',
          title: '6. Setelah pengajuan dikirim',
          summary: 'Asisten memantau dan menjawab koreksi, sedangkan ACC serta pembuatan Nota dilakukan sales tujuan atau Admin.',
          groups: [
            {
              title: 'Tindak lanjut',
              type: 'checklist',
              items: [
                'Beri tahu sales tujuan bahwa pengajuan sudah dikirim bila perlu, tanpa mengirim ulang data sensitif ke grup yang tidak terkait.',
                'Jika diminta koreksi, cocokkan data yang salah dan koordinasikan perubahan sebelum pengajuan disetujui.',
                'Setelah Deal, periksa nomor Nota yang muncul dan jangan membuat Penawaran baru untuk pekerjaan yang sama.',
                'Pantau status komisi: nilai estimasi belum sama dengan komisi yang sudah tercatat atau dibayar.',
                'Gunakan filter Belum Cair dan Sudah Cair untuk pengecekan, lalu laporkan selisih kepada Admin dengan nomor Nota.',
              ],
            },
          ],
        },
        {
          id: 'akhir-hari-asisten',
          title: '7. Akhir hari dan keamanan data',
          summary: 'Daftar kerja ditinggalkan dalam keadaan dapat dilanjutkan tanpa membocorkan data pelanggan.',
          groups: [
            {
              title: 'Checklist',
              type: 'checklist',
              items: [
                'Periksa Penawaran yang belum selesai, Menunggu ACC, Deal, dan komisi yang perlu ditanyakan.',
                'Serahkan daftar pelanggan atau pengajuan yang perlu ditindaklanjuti kepada sales tujuan.',
                'Jangan menyimpan bukti DP atau data pelanggan di perangkat umum lebih lama dari kebutuhan kerja.',
                'Tutup modal, logout, dan pastikan akun tidak tertinggal pada perangkat bersama.',
              ],
            },
          ],
        },
      ],
      escalation: {
        title: 'Jika sales tujuan, harga, DP, atau data pelanggan belum jelas',
        text: 'Jangan simpan data tebakan dan jangan ajukan job. Batal dari proses, simpan informasi yang sudah pasti, lalu minta konfirmasi sales tujuan atau Admin.',
      },
    },
    produksi: {
      id: 'produksi',
      permission: 'job_produksi',
      label: 'Produksi',
      title: 'SOP Tim Produksi dan Operator Mesin',
      summary: 'Panduan menerima file, memeriksa mesin, melakukan cutting, menangani gangguan, dan menyerahkan hasil ke Finishing.',
      statusPath: ['SVG_TO_DXF', 'ANTRI_CUTTING', 'PROSES_CUTTING', 'FINISHING'],
      quickFlow: [
        'Baca Nota, file, material, tebal, jumlah, dan deadline.',
        'Lakukan pemeriksaan awal mesin dan cek diagonal material.',
        'Pastikan DXF terhubung, lakukan frame atau dry-run, lalu mulai cutting.',
        'Awasi proses, isi progress cutting, dan hentikan bila ada kondisi tidak normal.',
        'Hitung serta periksa hasil, pisahkan sisa bahan, lalu serahkan ke Finishing.',
      ],
      sections: [
        {
          id: 'tanggung-jawab-produksi',
          title: '1. Tanggung jawab dan batas kerja',
          summary: 'Produksi bertanggung jawab atas kesiapan file potong, mesin, material, proses cutting, jumlah hasil, dan pencatatan status.',
          groups: [
            {
              title: 'Tugas utama',
              type: 'checklist',
              items: [
                'Cocokkan nomor order, pelanggan, jenis material, ketebalan, ukuran, jumlah, catatan, prioritas, dan deadline.',
                'Pastikan file DXF yang dipakai adalah revisi terakhir yang sudah terhubung ke Nota.',
                'Jaga material setiap order tetap berlabel dan tidak tercampur dengan order lain.',
                'Operasikan mesin hanya sesuai pelatihan, parameter kerja yang disetujui, dan manual pabrikan.',
                'Isi progress cutting per item dan ubah status hanya saat kondisi fisik pekerjaan memang sudah sesuai.',
                'Laporkan selisih data, material tidak sesuai, file rusak, hasil gagal, dan gangguan mesin secepatnya.',
              ],
            },
            {
              title: 'Dilarang',
              type: 'bullets',
              tone: 'danger',
              items: [
                'Membypass pintu pengaman, interlock, alarm, sensor, limit, atau emergency stop.',
                'Masuk, meraih, membersihkan, atau mengambil benda ketika mesin masih aktif atau sumbu masih dapat bergerak.',
                'Mengubah parameter commissioning, servo, pin I/O, logika alarm, fokus, atau tekanan gas tanpa wewenang.',
                'Menjalankan file yang belum jelas revisinya atau memindahkan status demi mengejar tampilan Dashboard.',
                'Meninggalkan mesin ketika laser sedang memotong.',
              ],
            },
          ],
        },
        {
          id: 'awal-shift-produksi',
          title: '2. Pemeriksaan wajib sebelum mulai shift',
          summary: 'Pemeriksaan dilakukan sebelum mesin dinyalakan untuk produksi dan diulang setelah mesin lama berhenti, listrik padam, atau maintenance.',
          emphasis: 'warning',
          groups: [
            {
              title: 'Area dan keselamatan',
              type: 'checklist',
              items: [
                'Gunakan APD sesuai aturan bengkel dan pastikan hanya operator berwenang berada di area mesin.',
                'Pastikan jalur evakuasi, tombol emergency stop, panel utama, dan alat pemadam tidak terhalang.',
                'Bersihkan bed dari potongan lepas, slag berlebih, alat, kain, cairan, dan bahan mudah terbakar.',
                'Pastikan cover, pintu pengaman, grounding, kabel, selang, regulator, dan konektor terlihat utuh.',
                'Pastikan exhaust atau dust removal siap dan area tidak dipenuhi asap sisa.',
              ],
            },
            {
              title: 'Utilitas dan mesin',
              type: 'checklist',
              items: [
                'Periksa chiller: daya, level atau sirkulasi, suhu, dan tidak ada alarm atau kebocoran.',
                'Periksa kompresor serta gas bantu: jenis gas benar, suplai cukup, regulator dan selang tidak bocor.',
                'Periksa sistem pelumasan dan selesaikan reminder maintenance sesuai manual.',
                'Periksa nozzle, ceramic, cutting head, dan protective lens secara visual. Pembersihan hanya oleh petugas terlatih.',
                'Lepaskan emergency stop hanya setelah area dipastikan aman, lalu hidupkan mesin sesuai urutan manual.',
                'Baca status XC3000S, log, dan alarm. Alarm merah harus diselesaikan sebelum proses berjalan.',
                'Lakukan homing atau zero sesuai prosedur mesin dan pastikan gerak sumbu normal tanpa bunyi atau getaran aneh.',
              ],
            },
            {
              title: 'Keputusan mulai',
              type: 'steps',
              items: [
                'Jika seluruh pemeriksaan lulus, lanjutkan ke cek diagonal material.',
                'Jika ada kebocoran, alarm, pengaman rusak, utilitas tidak stabil, atau kondisi meragukan, jangan mulai cutting.',
                'Pasang penanda mesin tidak boleh dipakai dan laporkan kondisi kepada kepala produksi atau Admin.',
              ],
            },
          ],
        },
        {
          id: 'cek-diagonal-produksi',
          title: '3. Cek diagonal wajib sebelum cutting pertama pada setiap lembar',
          summary: 'Cek diagonal memastikan setiap lembar material berada siku terhadap bidang kerja sehingga hasil tidak miring dan tidak keluar dari lembar.',
          emphasis: 'critical',
          groups: [
            {
              title: 'Cara cek',
              type: 'steps',
              items: [
                'Pastikan mesin berhenti, laser tidak aktif, dan tidak ada orang di area gerak.',
                'Letakkan material rata dan stabil pada bed. Tentukan empat sudut: A, B, C, dan D.',
                'Ukur diagonal pertama dari A ke C, lalu diagonal kedua dari B ke D dengan alat ukur dan titik acuan yang sama.',
                'Hitung selisih diagonal: nilai mutlak diagonal A-C dikurangi diagonal B-D.',
                'Bandingkan selisih dengan toleransi kerja yang sudah ditetapkan kepala produksi untuk ukuran material tersebut.',
                'Jika tidak lulus, atur ulang posisi material dan ukur kembali. Dilarang mengoreksi kemiringan hanya dari software.',
                'Setelah lulus, lakukan frame atau outline tanpa menyalakan laser sesuai manual untuk memastikan seluruh jalur berada di atas material.',
              ],
            },
            {
              title: 'Hasil pemeriksaan',
              type: 'checklist',
              items: [
                'Diagonal A-C sudah diukur.',
                'Diagonal B-D sudah diukur.',
                'Selisih masih dalam toleransi internal.',
                'Material rata, tidak goyang, dan tidak menabrak head.',
                'Frame atau outline berada penuh di dalam material.',
              ],
            },
          ],
          note: {
            tone: 'danger',
            title: 'Jangan lanjut jika tidak lulus',
            text: 'Nilai toleransi tidak boleh ditebak. Jika standar toleransi belum ditetapkan atau alat ukur tidak tersedia, hentikan persiapan dan minta keputusan kepala produksi.',
          },
        },
        {
          id: 'persiapan-job-produksi',
          title: '4. Persiapan setiap job',
          summary: 'Pemeriksaan ini diulang setiap ganti Nota, material, ketebalan, file, atau parameter proses.',
          groups: [
            {
              title: 'Data dan file',
              type: 'checklist',
              items: [
                'Buka detail Nota dan cocokkan nomor order, pelanggan, deadline, material, ketebalan, ukuran, dan qty.',
                'Pastikan status berada pada SVG_TO_DXF atau ANTRI_CUTTING sesuai kondisi nyata.',
                'Buka preview SVG atau DXF dan pastikan bentuk, skala, lubang, arah, jumlah, serta revisi benar.',
                'Jika file belum terhubung, gunakan alur Hubungkan atau Import DXF. Jangan memilih file berdasarkan nama yang mirip saja.',
                'Jika detail file pelanggan belum lengkap, hentikan dan minta Admin melengkapi data.',
              ],
            },
            {
              title: 'Material dan simulasi',
              type: 'checklist',
              items: [
                'Cocokkan label material fisik dengan Nota, termasuk ketebalan dan kondisi permukaan.',
                'Ulangi cek diagonal setiap memasang, mengganti, atau menggeser lembar material.',
                'Pastikan nesting, jarak tepi, arah serat atau permukaan, serta posisi clamp aman.',
                'Pilih parameter cutting yang sudah disetujui untuk material dan ketebalan tersebut.',
                'Lakukan frame atau dry-run sesuai manual dan periksa tidak ada potensi head menabrak material, clamp, atau scrap.',
                'Siapkan tempat hasil, label order, dan wadah scrap sebelum cutting dimulai.',
              ],
            },
          ],
        },
        {
          id: 'proses-cutting-produksi',
          title: '5. Saat cutting berlangsung',
          summary: 'Operator tetap berada di area kendali dan memantau hasil pertama sebelum membiarkan urutan berlanjut.',
          groups: [
            {
              title: 'Urutan kerja',
              type: 'steps',
              items: [
                'Ubah status ke PROSES_CUTTING ketika mesin benar-benar mulai mengerjakan job.',
                'Amati piercing dan potongan awal. Pastikan api, percikan, suara, asap, dan gerak head normal.',
                'Periksa satu hasil awal atau bagian aman untuk memastikan potongan tembus, ukuran, dan kualitas tepi sesuai.',
                'Pantau tekanan gas, chiller, exhaust, nozzle, posisi material, dan tampilan alarm selama proses.',
                'Isi progress cutting per item sesuai jumlah fisik yang selesai. Jangan menghitung part gagal sebagai selesai.',
                'Pause jika kualitas turun atau kondisi berubah. Lanjut hanya setelah penyebab diketahui dan aman.',
              ],
            },
            {
              title: 'Hentikan segera bila',
              type: 'bullets',
              tone: 'danger',
              items: [
                'Muncul api tidak terkendali, asap berlebihan, bau gas, kebocoran, atau percikan keluar area aman.',
                'Head menyentuh material, nozzle lepas, material terangkat, scrap menghalangi, atau gerak sumbu tidak terkendali.',
                'Chiller, laser source, servo, gas, safety door, limit, atau sistem kontrol memberi alarm merah.',
                'Suara, getaran, warna potongan, atau kualitas hasil berbeda dari kondisi normal.',
              ],
            },
          ],
        },
        {
          id: 'error-produksi',
          title: '6. Penanganan error dan kondisi darurat',
          summary: 'Tujuan pertama adalah membuat orang dan mesin aman, bukan secepatnya menghilangkan alarm.',
          emphasis: 'critical',
          groups: [
            {
              title: 'Langkah umum',
              type: 'steps',
              items: [
                'Tekan Pause atau Stop. Gunakan emergency stop jika ada api, benturan, gerak tidak terkendali, kebocoran gas, atau risiko terhadap orang.',
                'Amankan area. Matikan laser dan isolasi sumber energi sesuai prosedur lockout atau tagout sebelum pemeriksaan fisik.',
                'Jangan langsung Reset. Baca dan foto pesan alarm, kode, indikator panel, posisi sumbu, nomor order, waktu, dan tindakan terakhir.',
                'Periksa penyebab yang boleh ditangani operator sesuai kategori di bawah. Jangan membuka panel listrik atau bagian bertegangan.',
                'Reset hanya setelah penyebab ditemukan, area aman, dan prosedur manual mengizinkan. Jika alarm kembali, hentikan dan eskalasi.',
                'Sebelum produksi dilanjutkan, lakukan homing bila diwajibkan, frame atau dry-run, lalu uji pada scrap jika disetujui kepala produksi.',
                'Catat hasil penanganan dan koreksi progress Dashboard. Part gagal wajib dipisahkan serta tidak dihitung selesai.',
              ],
            },
            {
              title: 'Panduan per kategori',
              type: 'bullets',
              items: [
                'Alarm chiller atau suhu: matikan emisi laser, periksa status, aliran, level, kebocoran, dan suhu. Jangan cutting sampai status normal.',
                'Alarm gas atau kompresor: hentikan cutting, tutup atau isolasi sumber bila bocor, lalu pastikan jenis dan tekanan mengikuti parameter yang disetujui.',
                'Head collision atau touch plate: hentikan mesin, periksa material terangkat, nozzle, ceramic, dan posisi head. Komponen bengkok atau retak wajib diganti oleh petugas berwenang.',
                'Alarm sumbu, limit, atau home: hentikan gerak, isolasi energi sebelum mengambil penghalang, lalu lakukan homing sesuai manual. Dilarang memaksa jog melewati limit.',
                'Laser tidak menyala atau potongan tidak tembus: pause, periksa alarm, suplai gas, nozzle, lens, fokus, dan kalibrasi hanya dalam batas wewenang. Jangan menaikkan daya secara coba-coba.',
                'Aplikasi atau jaringan putus: amankan proses mesin lebih dahulu, catat posisi job, pulihkan koneksi, lalu cocokkan ulang status dan progress sebelum melanjutkan.',
                'Api atau asap tidak terkendali: hentikan emisi, gunakan emergency stop, putuskan energi jika aman, lakukan pemadaman hanya bila terlatih, dan evakuasi bila kondisi tidak terkendali.',
              ],
            },
            {
              title: 'Wajib eskalasi dan mesin tidak boleh dipakai',
              type: 'checklist',
              items: [
                'Alarm yang sama muncul kembali setelah penyebab diperiksa.',
                'Interlock, safety door, emergency stop, grounding, sensor, atau limit tidak berfungsi.',
                'Ada benturan head, kerusakan mekanik, kabel terbakar, kebocoran gas, kebocoran chiller, atau bau listrik.',
                'Operator tidak memahami kode alarm atau solusi mengharuskan perubahan parameter teknisi.',
                'Kondisi aman tidak dapat dibuktikan dengan pemeriksaan dan dry-run.',
              ],
            },
          ],
          note: {
            tone: 'danger',
            title: 'Aturan reset',
            text: 'Reset bukan perbaikan. Satu error yang berulang berarti proses dihentikan sampai kepala produksi atau teknisi menyatakan mesin aman.',
          },
        },
        {
          id: 'serah-terima-produksi',
          title: '7. Setelah cutting dan serah terima',
          summary: 'Job baru boleh masuk Finishing ketika jumlah fisik, identitas, dan kondisi hasil sudah diperiksa.',
          groups: [
            {
              title: 'Sebelum status Finishing',
              type: 'checklist',
              items: [
                'Pastikan mesin berhenti aman sebelum mengambil hasil dan scrap.',
                'Hitung hasil per item serta cocokkan dengan qty Nota dan progress cutting.',
                'Pisahkan part bagus, part gagal, scrap, dan sisa bahan. Beri label nomor order pada semua hasil.',
                'Periksa sampling ukuran, kelengkapan lubang atau bentuk, hasil tembus, burr, deformasi, dan permukaan.',
                'Catat sisa material yang masih layak pada alur Sisa Bahan dan simpan di lokasi yang benar.',
                'Jika ada kekurangan atau rework, jangan pindahkan seluruh job ke Finishing tanpa penjelasan yang jelas.',
                'Ubah status ke FINISHING hanya setelah seluruh hasil yang disyaratkan siap diserahkan.',
              ],
            },
            {
              title: 'Akhir shift',
              type: 'checklist',
              items: [
                'Pastikan semua job fisik sama dengan status dan progress di Dashboard.',
                'Beri label pada job tertunda, material terpasang, part gagal, dan sisa bahan.',
                'Bersihkan area, bed, alat ukur, dan tempat hasil sesuai prosedur aman.',
                'Matikan mesin, gas, kompresor, exhaust, chiller, dan daya sesuai urutan manual pabrikan.',
                'Serahkan catatan error, maintenance, dan job tertunda kepada shift berikutnya atau kepala produksi.',
              ],
            },
          ],
        },
      ],
    },
    finishing: {
      id: 'finishing',
      permission: 'job_finishing',
      label: 'Finishing',
      title: 'SOP Tim Finishing dan Quality Control',
      summary: 'Panduan menerima hasil cutting, melakukan finishing, QC per lembar, mengemas, memeriksa pembayaran, dan menyerahkan pesanan.',
      statusPath: ['FINISHING', 'QC', 'SIAP_JEMPUT', 'SELESAI'],
      quickFlow: [
        'Terima dan cocokkan hasil fisik dengan Nota serta jumlah dari Produksi.',
        'Kerjakan proses finishing yang tertulis tanpa mencampur order.',
        'Lakukan QC ukuran, kebersihan, jumlah, visual, dan keamanan tepi.',
        'Ambil foto selesai, verifikasi pembayaran serta metode serah-terima.',
        'Kemas, serahkan ke pelanggan atau Driver, lalu tutup status dengan bukti yang benar.',
      ],
      sections: [
        {
          id: 'tanggung-jawab-finishing',
          title: '1. Tanggung jawab dan batas kerja',
          summary: 'Finishing menjadi pagar terakhir agar barang salah, kurang, tajam, kotor, rusak, atau belum jelas pembayarannya tidak diserahkan.',
          groups: [
            {
              title: 'Tugas utama',
              type: 'checklist',
              items: [
                'Terima hasil dari Produksi dan cocokkan nomor order, nama pelanggan, material, ukuran, qty, catatan, dan deadline.',
                'Kerjakan deburring, pembersihan, penghalusan, perakitan, atau proses lain hanya jika tercantum pada Nota atau instruksi sah.',
                'Jaga hasil setiap order terpisah, berlabel, dan terlindung dari goresan, benturan, karat, serta kehilangan.',
                'Lakukan QC per item atau per lembar dan simpan checklist pada Dashboard.',
                'Ambil foto produk selesai yang jelas dan pastikan status pembayaran serta metode serah-terima sudah diperiksa.',
                'Tahan barang yang gagal QC dan laporkan kekurangan tanpa menyembunyikan atau mengurangi qty.',
              ],
            },
            {
              title: 'Dilarang',
              type: 'bullets',
              tone: 'danger',
              items: [
                'Mencampur part, label, foto, pembayaran, atau kemasan milik order berbeda.',
                'Menyatakan QC lulus hanya karena barang terlihat rapi tanpa mengukur dan menghitung.',
                'Mengubah harga, diskon, atau status lunas tanpa bukti dan alur pembayaran yang sah.',
                'Memindahkan barang ke SIAP_JEMPUT jika masih ada item gagal, kurang, tajam, kotor, atau belum difoto.',
                'Menandai SELESAI sebelum barang benar-benar diserahkan atau diterima oleh alur pengantaran.',
              ],
            },
          ],
        },
        {
          id: 'penerimaan-finishing',
          title: '2. Penerimaan dari Produksi',
          summary: 'Selisih harus ditemukan saat serah-terima internal, bukan setelah pelanggan datang.',
          emphasis: 'warning',
          groups: [
            {
              title: 'Checklist penerimaan',
              type: 'checklist',
              items: [
                'Cocokkan label fisik dengan nomor order dan nama pelanggan pada Dashboard.',
                'Hitung qty tiap item dan bandingkan dengan Nota serta progress cutting.',
                'Cocokkan material, ketebalan, ukuran, bentuk, pasangan kiri atau kanan, dan arah permukaan.',
                'Pisahkan serta tandai part yang tidak tembus, salah bentuk, bengkok, tergores, atau rusak.',
                'Pastikan instruksi finishing, pengelasan, coating, packing, dan deadline terbaca jelas.',
                'Jika ada selisih, tahan job pada area HOLD, foto kondisinya, dan hubungi Produksi atau Admin.',
              ],
            },
          ],
        },
        {
          id: 'proses-finishing',
          title: '3. Proses finishing',
          summary: 'Kerjakan sesuai urutan aman dan lindungi identitas order dari awal sampai packing.',
          groups: [
            {
              title: 'Urutan kerja',
              type: 'steps',
              items: [
                'Siapkan satu area kerja untuk satu order dan pasang label order yang terlihat.',
                'Periksa alat, pelindung, meja kerja, serta bahan finishing sebelum digunakan.',
                'Hilangkan burr dan tepi tajam tanpa mengubah ukuran atau bentuk fungsional.',
                'Lakukan penghalusan, pembersihan, perakitan, atau proses khusus sesuai catatan Nota.',
                'Lindungi permukaan yang mudah tergores dan jangan menumpuk part tanpa separator bila berisiko rusak.',
                'Hitung kembali setelah tiap proses, lalu pindahkan part ke area menunggu QC dengan label yang sama.',
              ],
            },
            {
              title: 'Jika menemukan cacat',
              type: 'steps',
              items: [
                'Hentikan proses pada item tersebut dan beri label HOLD atau JANGAN KIRIM.',
                'Foto cacat dan catat jenis, jumlah, serta tahap saat cacat ditemukan.',
                'Pisahkan dari barang lulus agar tidak ikut terkemas.',
                'Laporkan ke Produksi atau Admin untuk keputusan rework, potong ulang, atau tindakan lain.',
                'Setelah perbaikan, ulangi QC dari awal. Status lulus lama tidak boleh dipakai.',
              ],
            },
          ],
        },
        {
          id: 'qc-finishing',
          title: '4. Quality Control per item atau lembar',
          summary: 'Gunakan tombol QC Lembar atau Foto Selesai pada Dashboard. Centang hanya hasil yang benar-benar sudah diperiksa.',
          emphasis: 'critical',
          groups: [
            {
              title: 'Pemeriksaan wajib',
              type: 'checklist',
              items: [
                'Identitas: nomor order, pelanggan, label, dan item sesuai.',
                'Jumlah: qty fisik sama dengan Nota dan counter QC.',
                'Ukuran: panjang, lebar, diameter, lubang, slot, jarak, sudut, atau diagonal sesuai gambar dan toleransi kerja.',
                'Material: jenis, ketebalan, sisi permukaan, dan arah sesuai pesanan.',
                'Visual: potongan tembus, bentuk lengkap, tidak bengkok berlebihan, tidak retak, dan tidak ada kerusakan yang tidak disetujui.',
                'Finishing: burr, slag, minyak, debu, bekas marker, serta tepi tajam sudah ditangani.',
                'Fungsi dan pasangan: komponen yang berpasangan, kiri atau kanan, serta orientasi sudah cocok.',
                'Catatan khusus: proses tambahan, marking, packing, dan instruksi pelanggan sudah dipenuhi.',
              ],
            },
            {
              title: 'Foto dan status',
              type: 'steps',
              items: [
                'Susun produk agar qty dan kondisi terlihat, lalu pastikan tidak ada order lain masuk dalam foto.',
                'Ambil foto terang, fokus, dan cukup dekat untuk membuktikan hasil. Gunakan beberapa sudut jika satu foto tidak cukup.',
                'Untuk pengantaran bertahap, simpan kelulusan melalui QC Lembar sesuai qty yang benar-benar lulus.',
                'Setelah seluruh item lulus, unggah foto final melalui Foto Selesai.',
                'Pindahkan ke SIAP_JEMPUT hanya setelah checklist lengkap, qty cocok, foto tersimpan, dan barang sudah dikemas.',
              ],
            },
          ],
          note: {
            tone: 'danger',
            title: 'QC gagal',
            text: 'Jangan centang, jangan foto sebagai produk selesai, dan jangan naikkan status. Pisahkan barang, tandai HOLD, lalu jalankan alur rework.',
          },
        },
        {
          id: 'pembayaran-finishing',
          title: '5. Pemeriksaan pembayaran',
          summary: 'Finishing memeriksa status dan bukti, tetapi tidak membuat keputusan harga atau diskon sendiri.',
          groups: [
            {
              title: 'Urutan verifikasi',
              type: 'steps',
              items: [
                'Buka detail Nota dan lihat total, DP, diskon, riwayat pembayaran, serta sisa tagihan.',
                'Jika pembayaran sudah diterima, gunakan alur pembayaran yang tersedia dan unggah bukti yang benar untuk order tersebut.',
                'Jika nominal belum jelas, gunakan Tanya Sales. Jangan menyatakan lunas berdasarkan chat lisan atau perkiraan.',
                'Jika Sales memberi keputusan diskon atau pelunasan, pastikan perubahan tercatat pada sistem sebelum barang diserahkan.',
                'Cocokkan kembali nama pelanggan, nomor order, nominal, metode, dan bukti agar tidak tertukar.',
              ],
            },
          ],
        },
        {
          id: 'packing-finishing',
          title: '6. Packing dan status Siap Jemput atau Antar',
          summary: 'Kemasan harus menjaga barang tetap lengkap dan aman sampai diterima pelanggan atau Driver.',
          groups: [
            {
              title: 'Checklist packing',
              type: 'checklist',
              items: [
                'Hitung ulang qty dan cocokkan dengan checklist QC.',
                'Lindungi tepi tajam, permukaan halus, bagian kecil, dan komponen yang mudah bengkok.',
                'Satukan item kecil dalam wadah tertutup dan tulis jumlahnya pada label.',
                'Pasang label nomor order, pelanggan, jumlah paket, metode Pickup atau Delivery, dan catatan penanganan.',
                'Simpan di area Siap Jemput atau Antar yang sesuai, tidak bercampur dengan barang HOLD.',
                'Pastikan alamat dan instruksi pengantaran pada Dashboard dapat dibaca sebelum diserahkan ke Driver.',
              ],
            },
          ],
        },
        {
          id: 'serah-terima-finishing',
          title: '7. Serah terima dan penutupan job',
          summary: 'Status akhir mengikuti kejadian fisik. Barang siap tidak sama dengan barang sudah diterima.',
          groups: [
            {
              title: 'Pelanggan mengambil',
              type: 'steps',
              items: [
                'Cocokkan nomor order dan identitas penerima sebelum mengeluarkan barang.',
                'Pastikan pembayaran sudah jelas dan seluruh paket serta item dihitung bersama penerima.',
                'Gunakan alur konfirmasi jemput dan bukti serah-terima yang tersedia pada aplikasi.',
                'Ubah ke SELESAI hanya setelah barang benar-benar diserahkan dan bukti tersimpan.',
              ],
            },
            {
              title: 'Barang diantar',
              type: 'steps',
              items: [
                'Cocokkan Driver, alamat, nomor order, jumlah paket, qty, dan catatan khusus.',
                'Serahkan barang kepada Driver melalui alur muat. Jangan mengubah sendiri ke Dalam Pengantaran.',
                'Pastikan kemasan aman di kendaraan dan barang bertahap hanya berisi lembar yang sudah lulus QC.',
                'Biarkan aplikasi Driver mengelola status perjalanan dan bukti penerimaan.',
              ],
            },
            {
              title: 'Akhir shift',
              type: 'checklist',
              items: [
                'Pastikan posisi fisik setiap job sama dengan status di Dashboard.',
                'Pisahkan dan labeli job belum selesai, menunggu pembayaran, HOLD, Siap Jemput, dan Siap Antar.',
                'Rapikan alat, meja, bahan finishing, kemasan, serta area penyimpanan.',
                'Serahkan daftar job tertunda, cacat, pembayaran belum jelas, dan deadline dekat kepada shift berikutnya atau Admin.',
              ],
            },
          ],
        },
      ],
    },
  };

  const state = {
    role: null,
    isAdmin: false,
    canPrint: false,
    activeScope: 'all',
    container: null,
  };

  /** Caption keamanan HTML: seluruh data SOP tetap di-escape agar modul aman saat isi diedit kemudian. */
  function escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  /** Caption akses: Admin melihat semua SOP, sedangkan pengguna lain hanya melihat SOP permission aktifnya. */
  function allowedDocumentIds(role, isAdmin = false) {
    if (isAdmin || role === 'job_admin') return [...ROLE_ORDER];
    return [...(ROLE_ACCESS[role] || [])];
  }

  /** Caption butir: checklist tampil sebagai kotak baca, bukan input palsu yang seolah menyimpan audit. */
  function renderList(group, printMode = false) {
    const tag = group.type === 'steps' ? 'ol' : 'ul';
    const classes = ['sop-list', `sop-list--${group.type || 'bullets'}`];
    if (group.tone) classes.push(`sop-list--${group.tone}`);
    const items = group.items.map(item => `<li>${group.type === 'checklist' ? '<span class="sop-check" aria-hidden="true"></span>' : ''}<span>${escapeHtml(item)}</span></li>`).join('');
    return `<section class="sop-group"><h4>${escapeHtml(group.title)}</h4><${tag} class="${classes.join(' ')}"${printMode ? '' : ''}>${items}</${tag}></section>`;
  }

  /** Caption bagian: detail native menjaga SOP panjang cepat dipindai dan tetap dapat dibuka dengan keyboard. */
  function renderSection(section, index, printMode = false) {
    const classes = ['sop-section'];
    if (section.emphasis) classes.push(`sop-section--${section.emphasis}`);
    const groups = section.groups.map(group => renderList(group, printMode)).join('');
    const note = section.note
      ? `<aside class="sop-note sop-note--${escapeHtml(section.note.tone || 'info')}" role="note"><strong>${escapeHtml(section.note.title)}</strong><p>${escapeHtml(section.note.text)}</p></aside>`
      : '';
    if (printMode) {
      return `<section class="${classes.join(' ')}"><h3>${escapeHtml(section.title)}</h3><p class="sop-section-summary">${escapeHtml(section.summary)}</p>${groups}${note}</section>`;
    }
    return `<details class="${classes.join(' ')}" ${index < 2 ? 'open' : ''}>
      <summary><span>${escapeHtml(section.title)}</span><small>${escapeHtml(section.summary)}</small></summary>
      <div class="sop-section-body">${groups}${note}</div>
    </details>`;
  }

  /** Caption dokumen: aksen role mengikuti warna Dashboard agar pemilik setiap SOP cepat dibedakan. */
  function renderDocument(document, printMode = false) {
    const quickFlow = document.quickFlow.map(item => `<li>${escapeHtml(item)}</li>`).join('');
    const statusPath = document.statusPath.map(status => `<span>${escapeHtml(status)}</span>`).join('<b aria-hidden="true">›</b>');
    const sections = document.sections.map((section, index) => renderSection(section, index, printMode)).join('');
    const escalation = document.escalation || {
      title: 'Jika kondisi lapangan berbeda dari SOP',
      text: 'Hentikan pekerjaan, amankan barang dan mesin, lalu minta keputusan kepala produksi atau Admin. Manual pabrikan dan aturan K3 lokasi selalu menjadi acuan keselamatan utama.',
    };
    return `<article class="sop-role-sheet sop-role-sheet--${escapeHtml(document.id)}" data-sop-role="${escapeHtml(document.id)}">
      <header class="sop-role-head">
        <div>
          <span class="sop-role-label">${escapeHtml(document.label)}</span>
          <h2>${escapeHtml(document.title)}</h2>
          <p>${escapeHtml(document.summary)}</p>
        </div>
        <div class="sop-revision"><span>Revisi</span><strong>${escapeHtml(SOP_REVISION)}</strong></div>
      </header>
      <div class="sop-status-path" aria-label="Alur status ${escapeHtml(document.label)}">${statusPath}</div>
      <section class="sop-quick" aria-labelledby="sopQuick-${escapeHtml(document.id)}">
        <h3 id="sopQuick-${escapeHtml(document.id)}">Urutan cepat</h3>
        <ol>${quickFlow}</ol>
      </section>
      <div class="sop-sections">${sections}</div>
      <footer class="sop-role-foot">
        <strong>${escapeHtml(escalation.title)}</strong>
        <p>${escapeHtml(escalation.text)}</p>
      </footer>
    </article>`;
  }

  /** Caption filter Admin: seluruh role dapat dibaca lengkap atau difokuskan sebelum dicetak. */
  function visibleDocumentIds() {
    const allowed = allowedDocumentIds(state.role, state.isAdmin);
    if (!state.isAdmin || state.activeScope === 'all') return allowed;
    return allowed.includes(state.activeScope) ? [state.activeScope] : allowed;
  }

  /** Caption toolbar: cetak sengaja hanya dirender untuk Admin asli dan bukan mode View-As. */
  function renderToolbar() {
    if (!state.isAdmin) return '';
    const scopeOptions = [['all', 'Semua SOP'], ...ROLE_ORDER.map(id => [id, ROLE_LABELS[id]])];
    const scopeButtons = scopeOptions.map(([scope, label]) => `<button type="button" class="sop-filter${state.activeScope === scope ? ' is-active' : ''}" aria-pressed="${state.activeScope === scope ? 'true' : 'false'}" onclick="BcmSopSettings.showScope('${scope}')">${escapeHtml(label)}</button>`).join('');
    const focusedPrint = state.activeScope !== 'all'
      ? `<button type="button" class="btn btn-ghost" onclick="BcmSopSettings.printScope('${escapeHtml(state.activeScope)}')">Cetak ${escapeHtml(ROLE_LABELS[state.activeScope] || 'SOP tampil')}</button>`
      : '';
    const printButtons = state.canPrint
      ? `<div class="sop-print-actions" aria-label="Pilihan cetak SOP"><button type="button" class="btn btn-primary" onclick="BcmSopSettings.printScope('all')">Cetak semua</button>${focusedPrint}</div>`
      : '';
    return `<div class="sop-admin-tools">
      <div class="sop-filter-group" role="group" aria-label="Filter SOP">${scopeButtons}</div>
      ${printButtons}
    </div>`;
  }

  /** Caption state akses: pemanggilan manual oleh role lain tetap menghasilkan penolakan yang terlihat. */
  function renderCurrentState() {
    if (!state.container) return '';
    const ids = visibleDocumentIds();
    if (!ids.length) {
      state.container.innerHTML = '<div class="sop-access-error" role="alert"><strong>SOP tidak tersedia untuk role ini.</strong><span>Masuk dengan akun Admin, Sales, Asisten Sales, Produksi, atau Finishing.</span></div>';
      return state.container.innerHTML;
    }
    const title = state.isAdmin ? 'Pusat SOP Operasional' : `SOP ${SOP_DOCUMENTS[ids[0]].label}`;
    const intro = state.isAdmin
      ? 'Admin melihat SOP lengkap seluruh role dan dapat mencetak semua atau memilih satu role untuk briefing serta penempatan di area kerja.'
      : 'Gunakan urutan cepat saat bekerja dan buka bagian rinci ketika memeriksa langkah atau menangani masalah.';
    const documents = ids.map(id => renderDocument(SOP_DOCUMENTS[id])).join('');
    state.container.innerHTML = `<section class="sop-settings" aria-labelledby="sopSettingsTitle">
      <header class="sop-settings-head">
        <div><h1 id="sopSettingsTitle">${escapeHtml(title)}</h1><p>${escapeHtml(intro)}</p></div>
        <div class="sop-safety-key"><strong>STOP</strong><span>jika kondisi tidak aman atau data tidak cocok</span></div>
      </header>
      ${renderToolbar()}
      <div class="sop-documents">${documents}</div>
    </section>`;
    return state.container.innerHTML;
  }

  /** Caption entrypoint: konfigurasi akses diberikan Dashboard, sedangkan modul hanya merender role yang diizinkan. */
  function render(options = {}) {
    state.role = options.role || null;
    state.isAdmin = options.isAdmin === true || state.role === 'job_admin';
    state.canPrint = state.isAdmin && options.canPrint === true;
    state.activeScope = state.isAdmin ? (options.scope || state.activeScope || 'all') : 'all';
    state.container = options.container || root.document?.getElementById(options.containerId || 'settingsContent') || null;
    return renderCurrentState();
  }

  /** Caption interaksi filter: fokus role mengubah isi modal tanpa request jaringan atau kehilangan sumber data. */
  function showScope(scope) {
    if (!state.isAdmin || !['all', ...ROLE_ORDER].includes(scope)) return;
    state.activeScope = scope;
    renderCurrentState();
  }

  /** Caption cetak: dokumen mandiri memakai hitam putih agar terbaca dan hemat tinta pada printer kantor. */
  function buildPrintDocument(scope = 'all') {
    const ids = scope === 'all' ? ROLE_ORDER : ROLE_ORDER.filter(id => id === scope);
    const title = scope === 'all' ? 'SOP Operasional Seluruh Role' : SOP_DOCUMENTS[ids[0]]?.title || 'SOP Operasional';
    const documents = ids.map(id => renderDocument(SOP_DOCUMENTS[id], true)).join('');
    return `<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${escapeHtml(title)}</title>
      <style>
        @page{size:A4;margin:14mm}*{box-sizing:border-box}body{margin:0;color:#111;background:#fff;font-family:Arial,sans-serif;font-size:10.5pt;line-height:1.45}h1,h2,h3,h4,p{margin-top:0}.print-title{padding-bottom:9mm;border-bottom:2px solid #111}.print-title h1{margin-bottom:2mm;font-size:19pt}.print-title p{margin:0;color:#333}.sop-role-sheet{page-break-before:always}.sop-role-sheet:first-of-type{page-break-before:auto}.sop-role-head{display:flex;justify-content:space-between;gap:10mm;padding:8mm 0 5mm;border-bottom:1px solid #777}.sop-role-label{display:block;margin-bottom:2mm;font-weight:700;text-transform:uppercase;letter-spacing:.04em}.sop-role-head h2{margin-bottom:2mm;font-size:17pt}.sop-role-head p{margin:0;max-width:145mm}.sop-revision{min-width:34mm;text-align:right}.sop-revision span,.sop-revision strong{display:block}.sop-status-path{display:flex;flex-wrap:wrap;gap:2mm;margin:5mm 0}.sop-status-path span{padding:1.5mm 2.5mm;border:1px solid #555;border-radius:2mm;font-size:8.5pt;font-weight:700}.sop-status-path b{padding-top:1mm}.sop-quick{padding:4mm;border:1.5px solid #111}.sop-quick h3{margin-bottom:2mm;font-size:12pt}.sop-quick ol{margin:0;padding-left:6mm}.sop-section{margin-top:6mm;break-inside:avoid}.sop-section h3{margin-bottom:1.5mm;padding-bottom:1.5mm;border-bottom:1px solid #888;font-size:13pt}.sop-section-summary{color:#333}.sop-group{margin-top:3mm}.sop-group h4{margin-bottom:1.5mm;font-size:10.5pt}.sop-list{margin:0;padding-left:6mm}.sop-list li{margin:1.2mm 0}.sop-list--checklist{list-style:none;padding-left:0}.sop-list--checklist li{display:flex;gap:2.5mm}.sop-check{flex:0 0 3.5mm;width:3.5mm;height:3.5mm;margin-top:1mm;border:1px solid #111}.sop-note{margin-top:3mm;padding:3mm;border:1.5px solid #111}.sop-note p{margin:1mm 0 0}.sop-role-foot{margin-top:7mm;padding-top:3mm;border-top:2px solid #111}.sop-role-foot p{margin:1mm 0 0}.sop-section--critical{border-left:3px solid #111;padding-left:4mm}.sop-section--warning{border-left:1.5px solid #555;padding-left:4mm}@media print{.sop-section{break-inside:avoid}.sop-role-sheet{page-break-before:always}.sop-role-sheet:first-of-type{page-break-before:auto}}
      </style></head><body><header class="print-title"><h1>${escapeHtml(title)}</h1><p>Barokah CNC Madura. Revisi ${escapeHtml(SOP_REVISION)}. Cetakan tanpa kontrol revisi, cocokkan kembali dengan SOP di Dashboard sebelum digunakan.</p></header>${documents}</body></html>`;
  }

  /** Caption izin cetak: fungsi publik tetap memeriksa akses walau dipanggil lewat console browser. */
  function printScope(scope = 'all') {
    if (!state.isAdmin || !state.canPrint) {
      root.toast?.('Hanya Admin yang dapat mencetak SOP.', 'error');
      return false;
    }
    if (!['all', ...ROLE_ORDER].includes(scope)) return false;
    const popup = root.open?.('', '_blank');
    if (!popup) {
      root.toast?.('Jendela cetak diblokir browser. Izinkan pop-up lalu coba lagi.', 'error');
      return false;
    }
    // Caption isolasi jendela: handle dipertahankan untuk menulis dokumen, lalu hubungan opener diputus.
    try { popup.opener = null; } catch (_) {}
    popup.document.open();
    popup.document.write(buildPrintDocument(scope));
    popup.document.close();
    popup.focus();
    popup.setTimeout(() => popup.print(), 250);
    return true;
  }

  return {
    SOP_REVISION,
    SOP_DOCUMENTS,
    allowedDocumentIds,
    buildPrintDocument,
    render,
    showScope,
    printScope,
    _state: state,
  };
});
