# Integrasi Undo Nota dengan gateway WhatsApp

Paket ini berisi source Undo WA dan patch untuk `app.js` gateway Barokah. Gateway berjalan terpisah dari repo Job. Profil sesi WhatsApp, database, antrean runtime, dan konfigurasi privat tetap berasal dari mesin gateway.

Pada checkout gateway yang versinya cocok, periksa patch sebelum memasangnya. Perintah berikut memakai lokasi server BCM.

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
