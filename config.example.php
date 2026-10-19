<?php
return [
    'DB_HOST' => 'localhost',
    'DB_USER' => 'root',
    'DB_PASS' => 'change-me',
    'DB_NAME' => 'Dashboard_BCM',
    'JWT_SECRET' => 'change-me-long-random-secret',
    'SHOP_DB_NAME' => 'shop',
    'CASHFLOW_JOB_SYNC_KEY' => '',
    'WA_API_KEY' => '',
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
