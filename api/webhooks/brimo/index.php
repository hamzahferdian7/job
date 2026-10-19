<?php
declare(strict_types=1);

/** Caption endpoint: MacroDroid hanya dapat menulis mutasi setelah token mesin diverifikasi. */
ob_start();
require_once dirname(__DIR__, 3) . '/db.php';
require_once dirname(__DIR__, 3) . '/app/PaymentReconciliation/PaymentReconciliationException.php';
require_once dirname(__DIR__, 3) . '/app/PaymentReconciliation/WebhookInput.php';
require_once dirname(__DIR__, 3) . '/app/PaymentReconciliation/BrimoNotificationParser.php';
require_once dirname(__DIR__, 3) . '/app/PaymentReconciliation/BrimoListenerRepository.php';
require_once dirname(__DIR__, 3) . '/app/PaymentReconciliation/PaymentProofStorage.php';
require_once dirname(__DIR__, 3) . '/app/PaymentReconciliation/PaymentProofOcr.php';
require_once dirname(__DIR__, 3) . '/app/PaymentReconciliation/PaymentAmbiguity.php';
require_once dirname(__DIR__, 3) . '/app/PaymentReconciliation/PaymentReconciliationService.php';

use App\PaymentReconciliation\PaymentReconciliationException;
use App\PaymentReconciliation\PaymentReconciliationService;
use App\PaymentReconciliation\WebhookInput;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Allow: POST');

/** Caption respons: warning PHP dibersihkan agar MacroDroid selalu menerima JSON yang sah. */
function brimoWebhookJson(array $payload, int $status): void
{
    ob_clean();
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Caption autentikasi: Bearer disediakan sebagai fallback untuk klien yang tidak dapat membuat header khusus. */
function brimoWebhookToken(): string
{
    $token = trim((string)($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? ''));
    if ($token !== '') return $token;
    $authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    return preg_match('/^Bearer\s+(.+)$/i', $authorization, $match) ? trim($match[1]) : '';
}

/** Caption kompatibilitas: JSON dipakai integrasi server, sedangkan parameter POST aman untuk teks notifikasi Android. */
function brimoWebhookPayload(): array
{
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $decoded = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($decoded)) throw new PaymentReconciliationException('Payload JSON BRImo tidak valid.');
        return $decoded;
    }
    $payload = array_merge($_GET, $_POST);
    if (!$payload) throw new PaymentReconciliationException('Payload BRImo tidak tersedia.');
    return $payload;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') brimoWebhookJson(['error' => 'Method not allowed.'], 405);

try {
    $service = new PaymentReconciliationService(getDB(false));
    $listener = $service->resolveBrimoListener(brimoWebhookToken());
    $payload = brimoWebhookPayload();

    /** Caption pengujian: koneksi dan token dapat dites tanpa menyimpan mutasi atau memanggil parser AI. */
    if ((string)($payload['dry_run'] ?? '') === '1') {
        brimoWebhookJson([
            'success' => true,
            'status' => 'TEST_ONLY',
            'message' => 'Koneksi MacroDroid berhasil. Tidak ada transaksi yang disimpan.',
            'listener' => $listener['listener_key'] ?? null,
        ], 200);
    }

    $result = $service->receiveBrimo(WebhookInput::brimo($payload), $listener);
    /** Caption realtime: transaksi baru membangunkan dashboard tanpa menunggu polling cadangan. */
    if (empty($result['duplicate']) && function_exists('notifySSE')) {
        notifySSE('payment_reconciliation_changed', [
            'source' => 'brimo',
            'transaction_id' => (int)($result['id'] ?? 0),
            'status' => $result['status'] ?? 'UNMATCHED',
        ]);
    }
    $httpStatus = !empty($result['duplicate']) ? 200 : (($result['status'] ?? '') === 'IGNORED' ? 202 : 201);
    brimoWebhookJson([
        'success' => true,
        'transaction_id' => (int)($result['id'] ?? 0),
        'status' => $result['status'] ?? 'UNMATCHED',
        'listener' => $listener['listener_key'] ?? null,
        'parse_method' => $result['parse_method'] ?? null,
        'parse_note' => $result['parse_note'] ?? null,
        'matched_job_id' => isset($result['matched_job_id']) ? (int)$result['matched_job_id'] : null,
        'duplicate' => (bool)($result['duplicate'] ?? false),
    ], $httpStatus);
} catch (PaymentReconciliationException $error) {
    brimoWebhookJson(['error' => $error->getMessage()], $error->httpStatus);
} catch (Throwable $error) {
    error_log('[brimo-webhook] ' . $error->getMessage());
    brimoWebhookJson(['error' => 'Webhook BRImo gagal diproses. Detail teknis sudah dicatat.'], 500);
}
