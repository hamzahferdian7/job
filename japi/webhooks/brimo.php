<?php
declare(strict_types=1);

// Pisahkan jalur dan autentikasi DANA dari perangkat BRImo yang sudah aktif.
if (isset($_GET["dana"])) {
    require dirname(__DIR__, 2) . "/app/PaymentReconciliation/dana-webhook.php";
    exit;
}
// HP membaca satu pengumuman melalui jalur terpisah agar polling tidak dianggap sebagai mutasi.
if (isset($_GET['voice'])) {
    ob_start();
    header('Cache-Control: private, no-store');
    header('Content-Type: text/plain; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit;
    }
    require_once dirname(__DIR__, 2) . '/db.php';
    require_once dirname(__DIR__, 2) . '/app/PaymentReconciliation/BrimoVoice.php';
    try {
        $text = \App\PaymentReconciliation\BrimoVoice::claim(getDB(false), (string)($_SERVER['HTTP_X_BRIMO_VOICE'] ?? ''));
        ob_clean();
        http_response_code($text === null ? 204 : 200);
        echo $text ?? '';
    } catch (Throwable $error) {
        ob_clean();
        http_response_code($error->getCode() === 401 ? 401 : 500);
        if ($error->getCode() !== 401) error_log('[brimo-voice] Gagal membaca antrean suara.');
    }
    exit;
}

/** Caption rute publik: Nginx mengirim jalur japi ke PHP tanpa mengganggu backend invoice pada /api. */
require dirname(__DIR__, 2) . '/api/webhooks/brimo/index.php';
