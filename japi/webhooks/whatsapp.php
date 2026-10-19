<?php
declare(strict_types=1);

/** Caption rute publik: provider WA memakai PHP-FPM karena jalur /api tetap milik backend invoice. */
require dirname(__DIR__, 2) . '/api/webhooks/whatsapp/index.php';
