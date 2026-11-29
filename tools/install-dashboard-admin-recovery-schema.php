<?php
declare(strict_types=1);

/** Caption: schema OTP disiapkan melalui CLI sebelum relay email diaktifkan. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Identity/DashboardAdminRecovery.php';

App\Identity\DashboardAdminRecovery::installSchema(getDB(false));
echo "Tabel DashboardAdminRecovery siap.\n";
