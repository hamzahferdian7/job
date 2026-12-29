# Integrasi Undo Nota dengan gateway WhatsApp

Paket ini berisi modul Undo WA untuk gateway Barokah. Gateway berjalan terpisah dari repo Job. Profil sesi WhatsApp, database, antrean runtime, dan konfigurasi privat tetap berada di mesin gateway.

## Gateway `whatsapp-barokah.service`

Source integrasi berada di `/home/barokah/WhatsApp/dashboard`. Gateway memuat modul dari direktori instalasi Dashboard, relatif terhadap script pada `WA_JOB_STAGE_BRIDGE`. Pada server BCM nilainya `/srv/bcm-job/tools/job-wa-stage-bridge.php`. Pastikan modul dari direktori ini ikut deployment Dashboard. Antrean konfirmasi memakai direktori state privat layanan.

Server BCM memakai akun MySQL lokal `bcm_job_wa_stage` melalui `auth_socket` untuk pengguna layanan `barokah`. Konfigurasi koneksi CLI berada di drop-in `job-stage-undo.conf`. Flag web `JOB_WA_STAGE_UNDO` berada di pool PHP-FPM Dashboard. Akun gateway hanya mendapat izin tabel dan kolom yang dipakai bridge.

Jalankan pemasangan skema dari dokumentasi Dashboard. Dengan konfigurasi privat dan pengguna yang sama seperti layanan gateway, panggil `printf '%s' '{"action":"health"}' | php /srv/bcm-job/tools/job-wa-stage-bridge.php`. Hasil `{"ok":true}` memverifikasi koneksi database dan tiga tabel Undo WA tanpa mengirim pesan atau mengambil pekerjaan dari antrean.

## Gateway lama dengan `app.js` di root

Pada checkout gateway lama yang versinya cocok, periksa patch sebelum memasangnya.

```bash
cd /home/barokah/whatsapp
git apply --check /home/barokah/job/integrations/whatsapp-gateway/job-stage-undo.patch
install -D -m 0644 /home/barokah/job/integrations/whatsapp-gateway/src/integrations/job-stage-undo.js src/integrations/job-stage-undo.js
git apply /home/barokah/job/integrations/whatsapp-gateway/job-stage-undo.patch
node --check app.js
node --test /home/barokah/job/integrations/whatsapp-gateway/test/job-stage-undo.test.js
```

Jika pemeriksaan patch gagal, jalankan `git apply --reverse --check` dengan file patch yang sama untuk memastikan integrasi sudah terpasang. Bila kedua pemeriksaan gagal, cocokkan versi gateway sebelum menerapkan perubahan.

Urutan migrasi, aktivasi, dan rollback ada di [kontrak WhatsApp Job](../../docs/WHATSAPP-FALLBACK.md#undo-status-dan-tarik-paket-chat-wa). Tes Node memakai data simulasi dan transport tiruan.
