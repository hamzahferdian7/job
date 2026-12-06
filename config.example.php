<?php
return [
    'DB_HOST' => 'localhost',
    'DB_USER' => 'root',
    'DB_PASS' => 'change-me',
    'DB_NAME' => 'Dashboard_BCM',
    'JWT_SECRET' => 'change-me-long-random-secret',
    // Caption: isi origin HTTPS resmi setelah skema dan dependensi passkey siap.
    'JOB_PASSKEY_ORIGIN' => '',
    // Caption: hanya akun dan kotak masuk terpilih ini yang dapat memakai pemulihan email.
    'JOB_ADMIN_RECOVERY_USERNAME' => '',
    'JOB_ADMIN_RECOVERY_EMAIL' => '',
    'JOB_ADMIN_RECOVERY_SMTP_URL' => '',
    'JOB_ADMIN_RECOVERY_SMTP_USERNAME' => '',
    'JOB_ADMIN_RECOVERY_SMTP_PASSWORD' => '',
    'JOB_ADMIN_RECOVERY_SMTP_FROM' => '',
    'SHOP_DB_NAME' => 'shop',
    // Caption: token ini hanya mengizinkan sinkronisasi kalender Kerjo dari server lokal.
    'JOB_HOLIDAY_TOKEN' => '',
    'JOB_HOLIDAY_TOKEN_FILE' => '/home/barokah/.barokah-credentials/izin-cepat-job-holiday.token',
    'CASHFLOW_JOB_SYNC_KEY' => '',
    // Caption konsumsi: endpoint ini hanya dipanggil server Job melalui jaringan lokal.
    'KERJO_CONSUMPTION_URL' => 'http://127.0.0.1:3009/api/integrations/job/consumption',
    'WA_API_KEY' => '',
    // Caption: aktifkan setelah tabel undo dipasang dan gateway WA memakai versi yang mencatat ID pesan.
    'JOB_WA_STAGE_UNDO' => 'false',
    'MITRA_IMAGE_API_KEY' => '',
    'BUFFER_API_KEY' => '',
    'BUFFER_ORGANIZATION_ID' => '',
    'BUFFER_CHANNEL_IDS' => '',
    'BUFFER_DEFAULT_MODE' => 'shareNow',
    'BUFFER_PUBLIC_BASE_URL' => 'https://job.barokahcncmadura.my.id',
    // Caption: samakan dengan environment Windows BCM_GALERI_WEBHOOK_TOKEN; jangan commit nilai aslinya.
    'MATERIAL_REMNANT_WEBHOOK_TOKEN' => '',
    // Caption webhook pembayaran: token BRImo dibuat per perangkat dari dashboard superadmin.
    // Caption parser BRImo: model kecil dipakai hanya jika regex tidak memperoleh hasil pasti.
    'BRIMO_PARSER_MODEL' => 'openai/gpt-4o-mini',
    'WHATSAPP_PAYMENT_WEBHOOK_TOKEN' => '',
    // Caption rekonsiliasi: host media kosong berarti webhook wajib mengirim base64 atau multipart.
    'PAYMENT_MATCH_WINDOW_MINUTES' => '30',
    'PAYMENT_PROOF_MEDIA_HOSTS' => '',
    'PAYMENT_OCR_MODEL' => 'openai/gpt-4o-mini',
    'PAYMENT_TESSERACT_BINARY' => '/usr/bin/tesseract',
    'PAYMENT_TESSERACT_LANG' => 'ind+eng',
    'PAYMENT_RECONCILIATION_AUTO_CONVERT_QUOTES' => 'true',
];
