# Kontrak Audio TV Dashboard BCM

Dokumen ini menjelaskan pagar pengaman suara TV agar pembaruan dashboard tidak
diam-diam mematikan bel, broadcast, jingle, TTS, atau voice note.

## Kontrak runtime

- `assets/js/tv-audio.js` adalah satu-satunya koordinator aktivasi audio TV.
- Web Audio dipakai untuk bel, broadcast, dan jingle. Elemen `Audio` bersama
  dipakai untuk MP3/WebM voice note dan TTS dari server.
- Kedua kanal harus dimulai dalam task gesture yang sama, sebelum `await`.
- Status siap hanya boleh hijau jika kedua kanal aktif. Kegagalan salah satu
  kanal harus tetap menampilkan tombol aktivasi beserta alasan ringkas.
- Klik refresh pada banner pembaruan wajib menjalankan re-arm lebih dahulu dan
  menandai pemulihan untuk halaman versi baru.
- Voice note yang tertahan disimpan pada `pendingVoiceIds` dan hanya satu pesan
  tertahan yang boleh diputar setelah aktivasi berhasil.
- Pengumuman terjadwal memakai pemutar media yang sama. Selama pengumuman
  berjalan, voice note baru wajib ditahan agar rekaman tidak saling memotong.
- Endpoint `voice.php`, `bell.php`, dan `broadcast.php` memakai koneksi database
  ringan. DDL/migrasi hanya berjalan saat mutasi atau fallback skema lama, bukan
  pada setiap polling TV.
- Publish TTS voice hanya menambah baris `PENDING`. Worker user-systemd
  `dashboard-voice-tts.service` membuat MP3, melakukan retry terbatas, lalu
  mengirim event `voice_changed` setelah status `READY`.
- Rekaman mikrofon dikirim sebagai multipart biner dengan batas 8 MB. Browser
  tidak boleh mengubah Blob menjadi base64 karena ukuran dan memori membesar.
- Polling voice memiliki guard single-flight. GET dashboard identik berbagi satu
  Promise, sedangkan event SSE jobs/stats digabung selama 180 ms.

## Operasional worker dan PHP-FPM

Pasang atau pulihkan worker TTS dengan:

```bash
bash /home/barokah/job/scripts/install-voice-tts-service.sh
php /home/barokah/job/tools/process-voice-tts.php --health
systemctl --user status dashboard-voice-tts.service --no-pager
```

Health normal menunjukkan `pending`, `processing`, dan `failed` bernilai nol.
Jika `failed` bertambah, lihat log dengan
`journalctl --user -u dashboard-voice-tts.service -n 100 --no-pager` dan periksa
akses internet server. Jangan memindahkan unduhan TTS kembali ke endpoint web.

Konfigurasi PHP-FPM Dashboard disimpan di `config/php-fpm-dashboard.conf` dan
dipasang sebagai root dengan:

```bash
sudo bash /home/barokah/job/scripts/install-dashboard-php-fpm.sh
```

Konfigurasi menetapkan 8 worker, recycle setelah 400 request, upload 10 MB, dan
slowlog untuk request lebih dari 2 detik di
`/var/log/php8.3-fpm-dashboard-slow.log`.

## Troubleshooting operator

1. Pastikan volume TV dan keluaran HDMI/speaker tidak mute.
2. Klik **Aktifkan Suara**. Dua nada pendek berarti Web Audio sudah aktif.
3. Buka Console browser dan cari prefix `[tv-audio]` bila tombol tetap kuning.
4. Pastikan URL pada `/voice-messages/` menghasilkan HTTP 200 dan file terbaru
   dapat dibaca oleh `www-data`.
5. Uji tombol bel dan satu voice note. Pengujian ini tidak mengirim WhatsApp.

## Checklist setelah deployment

1. Jalankan `node tests/tv-audio-contract.test.js`,
   `node tests/tv-announcement-contract.test.js`,
   `node tests/dashboard-request-coordinator.test.js`,
   `node tests/voice-queue-contract.test.js`, dan `npm test`.
2. Refresh dashboard melalui banner pembaruan, bukan menutup paksa browser.
3. Pastikan indikator suara pulih otomatis; jika kebijakan autoplay browser
   meminta gesture baru, tombol kuning wajib terlihat jelas.
4. Uji bel, broadcast, TTS, dan voice note pada perangkat TV sebenarnya.
5. Catat hasil uji deployment; jangan menyatakan audio sehat hanya berdasarkan
   test unit karena test unit tidak dapat memverifikasi speaker/HDMI fisik.
6. Pastikan worker TTS `active`, health bersih, dan PHP-FPM lulus `php-fpm8.3 -t`.
