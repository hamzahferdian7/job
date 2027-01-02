# Log Pembaruan Dashboard BCM

## Belum dirilis

- Persetujuan desain lewat chat WhatsApp mengirim link tracking sebagai pesan terpisah setelah balasan cutting.

- Server Job menyimpan cadangan lokal database setiap enam jam dan berkas setiap hari. Kekurangan database dilaporkan di systemd. Status Google Drive diperiksa terpisah.

- Backup PC kantor menata folder Google Drive per aplikasi. SQL dijadwalkan setiap 12 jam, source diperiksa setiap 5 menit, dan media baru atau berubah dikirim dalam format asli.
- Backup source, konfigurasi, integrasi, dan media manual memakai ZIP tanpa kata sandi. Arsip lama masih dapat dipulihkan. Paket WhatsApp mencakup gateway, dashboard, dan konfigurasi untuk pemulihan.
- Backup & Cloud menunjukkan keberhasilan setelah ukuran dan checksum file diverifikasi di Google Drive.

- Konfirmasi WhatsApp seperti SETUJU, oke setuju, dan STJ mengirim desain ke grup produksi dan menaikkan Nota ke Convert SVG ke DXF. Setelah itu pelanggan mendapat balasan “Baik, kami masukkan ke Antrian cutting”.
- Bot WhatsApp mengirim SVG sebagai dokumen dan mempertahankan file asli.
- Browser TV yang tidak meneruskan cookie login tetap dapat membuka Dashboard Produksi, menerima pembaruan langsung, dan memuat voice note dengan token sesi.
- Bot WhatsApp mendukung penarikan pesan Nota dua arah. Paket desain, produksi dan pelanggan mengikuti tahap Nota, sementara pesan yang ditarik tetap tercatat di riwayat chat.
- Antrean WhatsApp menampilkan pratinjau foto dan tombol unduh lampiran.
- WA Sales menyimpan nomor tujuan titipan per sesi. Saat sesi pemilik offline, WA Utama menitipkan foto QC ke sales pemilik Nota untuk diteruskan ke grup produksi.
- Caption foto QC titipan ke grup tetap utuh. Instruksi penerusan menyusul sebagai chat teks terpisah.
- Surat Penawaran menampilkan alasan saat gateway gagal dan meminta pemeriksaan chat jika WhatsApp belum mengonfirmasi pengiriman.

## 2.34.70

2 Januari 2027

### Foto nota di galeri Mitra

- Galeri Mitra menampilkan foto QC atau desain yang disetujui dari file Job yang tersedia untuk nomor JO yang sama.

## 2.34.69

2 Januari 2027

### Pratinjau tracking dan pembayaran di WhatsApp

- Pratinjau tracking menampilkan mesin laser cutting di bengkel. Pratinjau pembayaran menampilkan ponsel yang memindai kode.
- Kedua gambar memakai logo BCM langsung pada latar, judul bergaya teknologi, dan petunjuk singkat.

## 2.34.68

- Biaya desain nota tempo yang menunggu harga cutting disimpan terpisah. Pemulihan menggabungkan kedua biaya sekali pada JO yang sama.

## 2.34.66

2 Januari 2027

### Pratinjau tautan WhatsApp dengan identitas Barokah CNC Madura

- Tautan tracking memakai ilustrasi laser cutting berwarna merah dan biru dengan logo BCM. Tautan pembayaran QRIS memakai ilustrasi ponsel memindai kode. Kedua pratinjau memuat petunjuk singkat.

## 2.34.65

- Admin dapat menambah biaya desain dari Rincian Orderan Mitra pada nota tempo yang belum dibayar. Job memeriksa ulang harga dan rekap sebelum menyimpan.

## 2.34.64

2 Januari 2027

### Pratinjau tautan tracking dan pembayaran di WhatsApp

- Tautan tracking menampilkan ilustrasi laser cutting. Tautan pembayaran QRIS menampilkan ilustrasi ponsel memindai kode.

## 2.34.63

### Biaya desain pada nota tempo

- Cutting DXF baru menghitung tambahan 2 mm per piercing. Admin bisa mengisi atau memperbarui biaya desain setelah pekerjaan selesai. Perubahan mengikuti nota yang sama di Mitra sebelum masuk rekap.

## 2.34.62

### Pelunasan dari rekap lama Mitra

- Job membaca alokasi pada rincian cutting dan desain yang sudah dipasangkan dengan nota lama. Pembatalan rekap membuka kembali tagihan terkait tanpa membuat penerimaan kas tambahan.

## 2.34.61

### Pembayaran tempo melalui Mitra

- Pesanan tempo Helmi bisa diselesaikan saat dijemput. Sisa tagihan tetap terlihat sampai deposit dicocokkan di Mitra. Pembatalan alokasi memperbarui tagihan kembali.

## 2.34.60

### Kirim nota manual untuk Helmi

- Tombol Kirim Nota bisa digunakan untuk Helmi, termasuk saat WhatsApp harus mencoba ulang. Job tetap melewati nota otomatis saat Siap Jemput.

## 2.34.59

### Nota otomatis setelah foto Siap Jemput

- Job membuat gambar nota di server dan mengirimnya setelah foto Siap Jemput jika nota belum pernah dikirim. Pengiriman otomatis memeriksa riwayat dan antrean WhatsApp untuk mencegah kiriman ganda.

## 2.34.58

### Petunjuk pelunasan dan logo QRIS

- Tracking menjelaskan cara melunasi pesanan dan mengirim bukti lewat WhatsApp. Logo BCM dan nominal tampil di tengah QRIS pada tracking, nota, serta gambar yang disimpan atau dibagikan.

## 2.34.57

### Pelunasan QRIS dengan nominal yang sama seperti DP

- Job membedakan DP yang sudah tercatat dari pembayaran berikutnya pada Nota yang sama. Foto atau referensi yang sama dan beberapa notifikasi yang belum cocok tetap diperiksa.
- Jika pembaca lokal tidak memberi hasil, Job mencoba sekali lagi sebelum menahan bukti QRIS.

## 2.34.56

### Deadline Nota dari pembayaran RAB

- Nota baru dari rekonsiliasi pembayaran RAB mendapat deadline empat hari kalender setelah tanggal masuk. Jika ada model, Job meneruskan referensi ke grup desain setelah pembayaran tercatat.

## 2.34.55

### Verifikasi bukti QRIS DANA

- Bukti DANA tanpa tulisan QRIS dapat dicocokkan melalui PAN merchant dan RRN. Job memberi tahu pengirim foto lewat WhatsApp jika pembayaran tercatat atau masih diperiksa.

## 2.34.54

2027-01-02

### Isi merah pada kotak material
Latar kotak Material dan Bahan Dari berwarna merah sampai semua baris yang ditandai mendapat harga.

## 2.34.53

### Simpan dan bagikan QRIS

- Halaman pembayaran RAB menampilkan logo BCM dan nominal di tengah QRIS. Simpan QRIS dan Bagikan QRIS memakai gambar PNG yang sama.
- Pengingat di WhatsApp dan halaman pembayaran meminta pelanggan mengirim bukti transfer ke WhatsApp ini.

## 2.34.52

2027-01-02

### Garis merah pada tiap kotak material
Kotak Material dan Bahan Dari masing-masing bergaris merah sampai semua baris yang ditandai mendapat harga.

## 2.34.51

### Cara pembayaran RAB

- RAB menampilkan keterangan pembayaran melalui QRIS tanpa gambar QR, petunjuk pindai atau rentang nominal. Tautan pembayaran tetap dikirim lewat WhatsApp.

## 2.34.50

### Grand Total RAB

- Halaman pilihan QRIS menampilkan Grand Total RAB dengan nilai akhir penawaran.

## 2.34.49

### Pembayaran Melalui QRIS

- Halaman menampilkan logo BCM, tombol DP 50% oranye, Lunasi hijau dan Nominal lain biru.
- Kolom nominal memakai satuan Rp dan titik ribuan otomatis. QRIS tetap menerima nilai rupiah utuh.

## 2.34.48

### Validasi langsung nominal QRIS

- Kolom Nominal lain menampilkan batas pembayaran dan alasan penolakan saat diketik. Buat QRIS hanya aktif untuk nilai yang sesuai.

## 2.34.47

### Pilih nominal langsung dari tautan RAB

- Setelah gambar RAB, WhatsApp mengirim satu tautan QRIS tanpa perintah chat.
- Tautan langsung membuka pilihan DP 50%, Bayar penuh dan Nominal lain. DP dan pelunasan langsung menampilkan QRIS sesuai nominal pilihan.
- Pesan WhatsApp dan halaman QRIS mengingatkan pelanggan untuk mengirim bukti transfer ke WhatsApp sales.

## 2.34.46

2027-01-02

### Garis merah sampai harga terisi
Bagian Material, Bahan Dari, dan Jenis Motif tetap bergaris merah sampai semua baris yang ditandai mendapat harga. Goyangan tetap singkat.

## 2.34.45

### Pilihan QRIS di WhatsApp setelah RAB

- Gateway mencoba menampilkan DP 50%, Bayar penuh dan Nominal lain pada pesan setelah RAB. Titipan manual tetap memakai tautan.
- Job memeriksa nomor pelanggan, status SQ, diskon dan batas nominal sebelum membalas dengan QRIS. Memilih nominal tidak mencatat pembayaran.

## 2.34.44

2027-01-02

### Garis merah pada pilihan material
Bagian Material, Bahan Dari, dan Jenis Motif bergoyang dengan garis merah saat ada ukuran yang belum mendapat tarif.

## 2.34.43

### Tautan pembayaran RAB terpisah di WhatsApp

- Pesan QRIS dikirim terpisah setelah gambar RAB. Kode pendek memakai tiga huruf konsonan kapital dan tiga angka terakhir nomor pelanggan.
- Pelanggan dapat memilih nominal saat SQ aktif dan melihat sisa saat menjadi JO. Pembayaran ditutup saat SQ kedaluwarsa atau dihapus, serta saat JO lunas atau selesai.

## 2.34.42

2027-01-02

### Penanda harga di Surat Penawaran
Bagian Material, Bahan Dari, dan Jenis Motif bergoyang singkat saat ada ukuran yang belum mendapat tarif. Pengaturan kurangi gerakan menampilkan sorotan singkat.

## 2.34.41

### Pencatatan otomatis pembayaran QRIS DANA
Job mencatat pembayaran QRIS Hamzah dan melampirkan foto WhatsApp saat notifikasi DANA, bukti pelanggan dan nota cocok secara unik. Tesseract dan Free LLM lokal memeriksa bukti. Pasangan ambigu tetap perlu diperiksa admin.

## 2.34.40

### Satu impor MacroDroid untuk Hamzah Ferdian
Menu dashboard dan rekonsiliasi menyediakan satu file berisi empat makro dalam kategori BRImo Hamzah dan DANA Hamzah. Unduh ulang tetap memakai kunci aktif. Terbitkan ulang hanya jika kunci BRImo dan suara perlu diganti.

## 2.34.39

### Pintasan unduhan DANA di menu dashboard
Superadmin dapat langsung mengunduh setelan MacroDroid DANA Hamzah Ferdian dari menu roda gigi, tepat di bawah Rekonsiliasi BRImo.

## 2.34.38

### Unduh setelan MacroDroid DANA
Superadmin dapat mengunduh ulang setelan DANA Bisnis Hamzah Ferdian dari Rekonsiliasi tanpa mengganti kunci HP atau mengubah setelan BRImo.

## 2.34.37

### Rekonsiliasi DANA Bisnis
Notifikasi pembayaran DANA Bisnis Hamzah masuk ke Perlu diperiksa. Admin mencocokkan bukti WhatsApp dan memeriksa RRN di DANA sebelum mencatat pembayaran QRIS. Panel menampilkan koneksi MacroDroid dan menyediakan input dari riwayat untuk transaksi yang terlewat saat logout.

## 2.34.36

### Pilihan nominal pembayaran RAB
Pindai QR di bagian Cara Pembayaran pada RAB admin atau buka tautan WhatsApp. Pilih nominal mulai dari 50% harga setelah diskon hingga total tagihan, sesuai batas QRIS. RAB sales tanpa QRIS hanya memakai rekening sales pemilik penawaran.

## 2.34.35

### Cap LUNAS diagonal
Cap LUNAS pada nota dan SQ kini berbingkai hijau dan melintang dari kiri atas ke kanan bawah. Tracking memakai ukuran lebih kecil agar nominal tetap terbaca di ponsel.

## 2.34.34

### QRIS pada tracking dan nota
Tracking, Nota dan gambar Siap Jemput menampilkan QRIS sesuai sisa pembayaran untuk rekening Hamzah. SQ aktif menampilkan QRIS DP 50% dan tautan di WhatsApp untuk membayar hingga lunas. Konfigurasi QRIS dicadangkan terpisah dalam arsip terenkripsi. Dokumen lunas menampilkan tanda LUNAS hijau tanpa QRIS. Verifikasi pembayaran tetap melalui alur yang sudah ada.

## 2.34.33

1 Januari 2027

### Rekonsiliasi bukti transfer BRImo

- HP yang mengaktifkan suara MacroDroid membacakan DP atau pelunasan setelah mutasi cocok dengan bukti WhatsApp dan pembayaran tercatat.
- Job memeriksa kecocokan dua arah antara bukti dan mutasi. Pasangan ganda menunggu pemeriksaan admin.
- Pesan rencana transfer atau pembayaran gagal tidak dianggap sebagai konfirmasi pembayaran.
- Pembayaran yang cocok pada Nota DP dengan model ikut mengantrekan draft ke grup desain.

## 2.34.32

1 Januari 2027

### Harga bahan dan jasa di RAB dan Nota

- Harga otomatis mengikuti material, tebal, sumber bahan dan motif. Baris tanpa tarif ditandai agar bisa diperiksa. Harga manual tetap dipakai sampai dikosongkan.
- Asisten Sales bisa memilih motif standar atau rumit, Titanium dan opsi jasa atau bahan per baris campuran.

## 2.34.31

1 Januari 2027

### Animasi tab Pengaturan

- Penanda tab bergerak lebih lambat, dari 270 menjadi 540 milidetik. Sudutnya kini lebih kecil.

## 2.34.30

1 Januari 2027

### Penanda tab Pengaturan

- Penanda meluncur ke tab yang dipilih. Di layar sempit, menu bergulir agar tab aktif terlihat.

## 2.34.29

1 Januari 2027

### Akses portal desainer (fix env)

- Admin membuka portal dengan sesi Job yang sudah aktif.
- Dari dashboard Produksi, pilih Desainer lalu masuk dengan akun desainer. Pilih Kembali ke dashboard untuk membatalkan. Sesi Produksi tetap tersimpan.
- Halaman dashboard tidak lagi menyimpan kata sandi desainer.

## 2.34.28

1 Januari 2027

### Pengingat konsumsi karyawan

- Atur jatah harian dan pemicu pengingat di Pengaturan → Konsumsi.
- Periksa jumlah hari hadir dari Kerjoo sebelum mencatat pembayaran tunai. Bukti dan pengeluaran masuk ke Cashflow setelah dikonfirmasi. Selisih dibawa ke periode berikutnya.

## 2.34.27

1 Januari 2027

### Pilih periode di Ranking Pelanggan

- Ketuk tanggal awal dan akhir di satu kalender untuk menyorot rentang, lalu pilih Terapkan.
- Pencarian nama dan nomor mengikuti periode terpilih. Pilih Semua tanggal untuk menghapus batas tanggal.

## 2.34.26

31 Desember 2026

### Pengecualian promo ulasan WhatsApp

- Job melewati chat otomatis ulasan dan voucher untuk nomor pelanggan yang dikecualikan, termasuk pesan tertunda saat dikirim ulang.

## 2.34.25

31 Desember 2026

### Sesi Dashboard TV

- Setelah masuk di TV, sesi diperbarui otomatis saat TV menyala kembali dan sebelum token habis. Keluar atau Ganti Akun mencabut kunci pembaruan TV. Akses jaringan tetap diperiksa dan mode layar besar di komputer tidak memperpanjang sesi.

## 2.34.24

31 Desember 2026

### Akses desain dan foto referensi pada TV

- Detail Nota dapat memakai sesi Dashboard saat browser tidak mengirim cookie. Foto referensi yang gagal dimuat dicoba sekali lagi dengan token sesi. Validasi akun dan pembatasan jaringan tetap berlaku.

## 2.34.23

31 Desember 2026

### Pertahankan sesi TV saat membuka detail Nota

- Dashboard memeriksa sesi utama ketika akses lampiran ditolak. Kegagalan satu permintaan tidak lagi langsung mengeluarkan pengguna. Sesi kedaluwarsa dan pembatasan jaringan tetap berlaku.

## 2.34.22

29 Desember 2026

### Urutan gambar pada kartu nota

- Kartu di bawah tabel kembali menampilkan Referensi, Desain Disetujui, Foto Siap Jemput dan Foto Selesai sesuai gambar yang tersedia. Nama tahap tetap muncul di Riwayat Status.
- Nota pemulihan dapat menampilkan desain final yang sudah tercatat meski riwayat unggahan desainer tidak tersedia.

## 2.34.21

29 Desember 2026

### Foto tahapan di bawah tabel ukuran

- Foto pekerjaan dari Riwayat Status juga tampil di deretan Gambar / Desain Referensi. Ketuk foto untuk memperbesar.
- Foto yang sama pada beberapa tahap tampil sekali. Bukti DP tetap terpisah dari gambar pekerjaan.

## 2.34.20

29 Desember 2026

### Penanda warna pada kalender Job

- Tanggal dan baris nota yang belum lengkap memakai latar merah 50%. Nama pekerjaan tampil tanpa awalan pemeriksaan dan tanggal tanpa tanda seru.
- Baris nota lain pada tanggal yang sama tetap memakai warna biasa.

## 2.34.19

29 Desember 2026

### Kalender menandai nota pemulihan WhatsApp

- Tanggal deadline berwarna merah jika ada nota pemulihan yang masih perlu diperiksa. Ketuk tanggal untuk melihat nota tersebut lebih dulu.
- Tanda tetap ada saat nota diedit sebagian. Setelah data lengkap, centang pemeriksaan pada formulir edit dan simpan.

## 2.34.18

29 Desember 2026

### Status pada detail Nota mengikuti daftar donat

Saat status berubah, Dashboard memuat ulang detail Nota yang bersangkutan. Data lama yang datang terlambat tidak lagi mengembalikan status sebelumnya.

## 2.34.17

29 Desember 2026

### WA Sales dan pemberitahuan pembaruan

- Ketuk ikon panah di WA Sales untuk melihat dan menyimpan nomor titipan. Nomor perangkat dan status koneksi tetap terlihat di daftar.
- Dashboard memeriksa versi saat dibuka dan saat kembali ke tab. Ketuk Refresh pada pemberitahuan untuk memuat versi baru.
- Menu admin menampilkan versi di samping Log Pembaruan dan bisa digulir di layar pendek.

## 2.34.16

6 Desember 2026

### Undo WhatsApp dan Pembaruan Alur Job

- Undo WhatsApp aktif untuk Draft Desain ke grup dan Joko, Ditinjau Pelanggan, Kirim ke Produksi, dan Siap Jemput. Menurunkan status membatalkan antrean dan mencoba menarik pesan. Hapus untuk semua orang dapat memundurkan Nota jika tahap dan revisinya masih aktif. Hasil per pesan tampil di Riwayat Status dan Antrean WA.
- WA Intake menampung rincian permintaan WhatsApp untuk ditinjau sales sebelum dibuat menjadi Penawaran.
- Editor crop referensi dapat menambahkan teks, menggesernya, dan mengubah ukuran dengan cubit di HP. Kursor desktop kembali memakai kursor sistem selama dialog crop terbuka.
- Judul dan tombol aksi Penawaran tetap terjangkau saat isi formulir bergulir di layar pendek.
- Daftar Nota aktif tetap terlihat di luar rentang histori. Galeri memakai thumbnail dan pemindaian DXF dibatasi ke penyimpanan lokal.
- Ringkasan komisi Asisten Sales dan histori pencairan diperjelas. Rekonsiliasi BRImo menambahkan penanganan setoran Mitra, dan akses cetak Nota dari akun finishing mengikuti tahap pekerjaan.
- Backup media menggunakan jadwal malam dan memeriksa keberhasilan cadangan sebelum menghitung slot harian sebagai selesai.

## 2.34.15

29 November 2026

### Login Passkey dan Pembaruan Alur Kerja

- Layar login menyediakan ikon sidik jari di samping tombol Masuk dengan kata sandi. Passkey dapat didaftarkan dan dicabut dari Profil Saya. Pemulihan admin memakai OTP email setelah SMTP pengirim dikonfigurasi.
- Persetujuan desain pelanggan, notifikasi, dan pengiriman ke produksi ditangani dalam satu alur. Dokumen ukuran dengan referensi +Mal tersedia sebagai PDF foto 1:1.
- Pemilih foto memakai chooser bawaan perangkat. Editor crop referensi, gambar perspektif, dan pencatatan galeri sisa bahan diperbarui.
- Rekonsiliasi BRImo membedakan transfer keluar dari pembayaran pelanggan. Rekap komisi menampilkan status pencairan per periode.
- FFmpeg membuat video vertikal dari foto QC untuk Buffer dan Status WhatsApp. Source Remotion disimpan sebagai referensi renderer sebelumnya.
