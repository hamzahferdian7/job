<?php
ob_start();
require_once __DIR__ . '/shop-lib.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') shopJsonErr('Method not allowed', 405);

$raw = file_get_contents('php://input');
$body = json_decode((string)$raw, true);
if (!is_array($body)) shopJsonErr('Payload webhook tidak valid');

$shop = getShopDB();
if (!$shop) shopJsonErr('Database shop belum tersedia', 500);
$dashboard = getDB();

if (!shopMidtransSignatureValid($dashboard, $body)) {
    shopJsonErr('Signature Midtrans tidak valid', 403);
}

$orderId = trim((string)($body['order_id'] ?? ''));
if ($orderId === '') shopJsonErr('order_id kosong');

$stmt = $shop->prepare("SELECT * FROM payment_intents WHERE provider='midtrans' AND provider_order_id=? LIMIT 1");
$stmt->execute([$orderId]);
$intent = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$intent) shopJsonErr('Payment intent tidak ditemukan', 404);

try {
    $result = shopApplyQrisProviderStatus($shop, $dashboard, $intent, $body, 'Midtrans QRIS');
    $job = $result['job'] ?? null;
    if ($job && empty($job['already_imported']) && !empty($job['job_id'])) {
        notifySSE('job_changed', ['action' => 'created', 'id' => (int)$job['job_id'], 'source' => 'shop']);
        enqueueJobIntegrationSync($dashboard, (int)$job['job_id'], true, false);
        syncClientOmset($dashboard, (int)$job['job_id']);
        shopNotifyWaGroupForJob($dashboard, (int)$job['job_id'], 'created', [
            'event_key' => 'created',
            'note' => 'Pembayaran QRIS terkonfirmasi.',
        ]);
    }
    shopJsonOk($result);
} catch (Throwable $e) {
    shopJsonErr('Gagal memproses QRIS: ' . $e->getMessage(), 500);
}
