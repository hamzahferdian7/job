<?php
declare(strict_types=1);

use App\WhatsApp\QuoteIntakeStore;
use App\WhatsApp\QuoteIntakeSync;

// Caption: rute sinkron hanya dapat dijalankan sistem, tanpa aksi kirim pesan ke WhatsApp.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/WhatsApp/QuoteIntakeMessage.php';
require_once dirname(__DIR__) . '/app/WhatsApp/QuoteIntakeStore.php';
require_once dirname(__DIR__) . '/app/WhatsApp/QuoteIntakeSync.php';

try {
    $pdo = getDB(false);
    $store = new QuoteIntakeStore($pdo);
    $worker = new QuoteIntakeSync($pdo, $store, dirname(__DIR__, 2) . '/whatsapp/media', dirname(__DIR__) . '/designs', JWT_SECRET);
    $changed = $worker->run();
    if ($changed > 0) {
        notifySSE('wa_quote_intake_changed');
        fwrite(STDOUT, "WA Intake diperbarui ({$changed} perubahan).\n");
    }
} catch (Throwable $error) {
    // Caption: jurnal hanya mencatat jenis kegagalan, tanpa isi chat atau nomor pelanggan.
    fwrite(STDERR, '[wa-quote-intake] ' . get_class($error) . ' (' . $error->getCode() . ") pada " . basename($error->getFile()) . ':' . $error->getLine() . "\n");
    exit(1);
}
