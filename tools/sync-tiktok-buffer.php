<?php
declare(strict_types=1);

require dirname(__DIR__) . '/db.php';
require dirname(__DIR__) . '/japi/tiktok-lib.php';

$delay = 0;
$allowApi = false;
foreach ($argv as $arg) {
    if (preg_match('/^--delay=(\d+)$/', $arg, $m)) {
        $delay = max(0, min(600, (int)$m[1]));
    }
    if ($arg === '--use-buffer-api') $allowApi = true;
}
if (!$allowApi) {
    fwrite(STDERR, "Refusing to call Buffer API without --use-buffer-api\n");
    exit(2);
}
if ($delay > 0) sleep($delay);

$pdo = getDB();
$result = tiktokSyncBufferStatuses($pdo, 500);
echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
