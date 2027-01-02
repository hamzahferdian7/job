<?php
declare(strict_types=1);

/** Caption endpoint: filter nomor aktif berjalan sebelum penyimpanan media dan biaya OCR. */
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

/** Caption respons: provider mendapat HTTP sukses untuk pesan yang sengaja diabaikan whitelist. */
function whatsappWebhookJson(array $payload, int $status): void
{
    ob_clean();
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function whatsappWebhookToken(): string
{
    $token = trim((string)($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? ''));
    if ($token !== '') return $token;
    $authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    return preg_match('/^Bearer\s+(.+)$/i', $authorization, $match) ? trim($match[1]) : '';
}

/** Caption payload: provider boleh mengirim JSON atau multipart dengan field proof. */
function whatsappWebhookPayload(): array
{
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'multipart/form-data')) return $_POST;
    $decoded = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($decoded)) throw new PaymentReconciliationException('Payload WhatsApp tidak valid.');
    return $decoded;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') whatsappWebhookJson(['error' => 'Method not allowed.'], 405);

try {
    PaymentReconciliationService::assertWebhookToken(WHATSAPP_PAYMENT_WEBHOOK_TOKEN, whatsappWebhookToken());
    $service = new PaymentReconciliationService(getDB(false));
    $payload = whatsappWebhookPayload();
    // Pilihan QRIS hanya membaca penawaran. Jangan catat sebagai bukti atau pembayaran.
    if (($payload['type'] ?? '') === 'sq_qris_choice') {
        require_once dirname(__DIR__, 3).'/app/Order/SqPaymentLink.php';
        $payment = SqPaymentLink::chat(getDB(false), $payload);
        whatsappWebhookJson(['payment'=>$payment], 200);
    }
    $input = WebhookInput::whatsapp($payload);

    /** Caption preflight: balasan ringan mencegah gateway mengirim base64 untuk nomor di luar whitelist dinamis. */
    $preflight = filter_var($payload['preflight'] ?? $_GET['preflight'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($preflight) {
        $eligibility = $service->whatsappEligibility($input);
        whatsappWebhookJson([
            'success' => true,
            'eligible' => (bool)$eligibility['eligible'],
            'status' => $eligibility['eligible'] ? 'ELIGIBLE' : 'IGNORED',
            'reason' => $eligibility['reason'],
        ], 200);
    }

    $result = $service->receiveWhatsapp(
        $input,
        isset($_FILES['proof']) && is_array($_FILES['proof']) ? $_FILES['proof'] : null,
        filter_var($payload['approval_only'] ?? false, FILTER_VALIDATE_BOOLEAN)
    );
    $accepted = (bool)($result['accepted'] ?? false);
    /** Caption realtime: persetujuan desain sudah mengirim event job sendiri dan tidak boleh menyamar sebagai bukti pembayaran. */
    if (
        $accepted
        && empty($result['duplicate'])
        && ($result['workflow'] ?? '') !== 'design_approval'
        && function_exists('notifySSE')
    ) {
        notifySSE('payment_reconciliation_changed', [
            'source' => 'whatsapp',
            'proof_id' => (int)($result['id'] ?? 0),
            'status' => $result['status'] ?? 'WAITING_BANK',
        ]);
    }
    whatsappWebhookJson([
        'success' => true,
        'accepted' => $accepted,
        'proof_id' => isset($result['id']) ? (int)$result['id'] : null,
        'status' => $result['status'] ?? 'IGNORED',
        'matched_transaction_id' => isset($result['matched_transaction_id']) ? (int)$result['matched_transaction_id'] : null,
        'duplicate' => (bool)($result['duplicate'] ?? false),
        'workflow' => $result['workflow'] ?? 'payment_reconciliation',
        'job_id' => isset($result['job_id']) ? (int)$result['job_id'] : null,
        'submission_id' => isset($result['submission_id']) ? (int)$result['submission_id'] : null,
        'reason' => $result['reason'] ?? $result['match_note'] ?? $result['last_error'] ?? null,
        'qris_reply' => $result['qris_reply'] ?? null,
        'reply_text' => $result['reply_text'] ?? null,
        'approval_reply' => $result['approval_reply'] ?? null,
    ], $accepted && empty($result['duplicate']) ? 201 : 202);
} catch (PaymentReconciliationException $error) {
    whatsappWebhookJson(['error' => $error->getMessage()], $error->httpStatus);
} catch (Throwable $error) {
    error_log('[whatsapp-payment-webhook] ' . $error->getMessage());
    whatsappWebhookJson(['error' => 'Webhook WhatsApp gagal diproses. Detail teknis sudah dicatat.'], 500);
}
