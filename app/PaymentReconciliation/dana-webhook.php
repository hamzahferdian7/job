<?php
/** Jalur khusus DANA memakai token terpisah. Tidak menerima token BRImo atau menulis pembayaran. */
use App\PaymentReconciliation\DanaBusiness;
use App\PaymentReconciliation\PaymentReconciliationException;
require_once dirname(__DIR__,2) . '/db.php';
require_once __DIR__ . '/PaymentReconciliationException.php';
require_once __DIR__ . '/WebhookInput.php';
require_once __DIR__ . '/DanaBusiness.php';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new PaymentReconciliationException('Gunakan POST.',405);
    DanaBusiness::authorize((string)($_SERVER['HTTP_X_DANA_DEVICE'] ?? ''));
    $db = getDB(false);
    if ($_GET['dana'] === 'ping') {
        DanaBusiness::ping($db);
        exit('HP terhubung. Periksa login DANA di aplikasi.');
    }
    if ($_GET['dana'] !== 'payment') throw new PaymentReconciliationException('Jalur tidak dikenal.',404);
    $raw = file_get_contents('php://input',false,null,0,1025);
    if (!$raw || strlen($raw)>1024) throw new PaymentReconciliationException('Notifikasi tidak valid.');
    $result = DanaBusiness::receive($db, DanaBusiness::parse($raw));
    DanaBusiness::ping($db);
    if (!$result['duplicate']) notifySSE('payment_reconciliation_changed',['source'=>'dana','transaction_id'=>$result['id']]);
    echo $result['duplicate'] ? 'Sudah diterima.' : 'Masuk rekonsiliasi. Periksa RRN dan bukti WA.';
} catch (PaymentReconciliationException $error) {
    http_response_code($error->httpStatus);
    echo $error->getMessage();
} catch (Throwable $error) {
    http_response_code(500);
    echo 'Gagal memproses DANA. Periksa riwayat.';
}
