<?php
declare(strict_types=1);

/** Caption dashboard: data rekonsiliasi hanya tersedia bagi admin dan sales yang sudah login. */
ob_start();
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentReconciliationException.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/WebhookInput.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/BrimoNotificationParser.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/BrimoListenerRepository.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentProofStorage.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentProofOcr.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentAmbiguity.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/MacroDroidTemplate.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentReconciliationService.php';

use App\PaymentReconciliation\PaymentReconciliationService;
use App\PaymentReconciliation\PaymentReconciliationException;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function reconciliationJson(array $payload, int $status = 200): void
{
    ob_clean();
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Caption unduhan: respons biner tidak boleh di-cache dan nama file hanya berasal dari slug server. */
function reconciliationMacroDownload(array $download): void
{
    $filename = (string)($download['filename'] ?? 'MacroDroid_BRImo.mdr');
    $content = (string)($download['content'] ?? '');
    if ($content === '') reconciliationJson(['error' => 'Setelan MacroDroid kosong.'], 500);
    ob_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($content));
    header('Cache-Control: no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo $content;
    exit;
}

/** Caption JWT: signature dan expiry diperiksa sebelum role keuangan dibaca. */
function reconciliationJwt(): array
{
    $authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $match)) reconciliationJson(['error' => 'Token tidak ada.'], 401);
    $parts = explode('.', $match[1]);
    if (count($parts) !== 3) reconciliationJson(['error' => 'Token tidak valid.'], 401);
    $signature = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $signature)) reconciliationJson(['error' => 'Token tidak valid.'], 401);
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && (int)$payload['exp'] < time())) reconciliationJson(['error' => 'Token kedaluwarsa.'], 401);
    $permissions = $payload['permissions'] ?? [];
    if (is_string($permissions)) $permissions = json_decode($permissions, true) ?: [];
    if (!array_intersect((array)$permissions, ['job_admin', 'job_finance'])) {
        reconciliationJson(['error' => 'Akses hanya untuk admin dan sales.'], 403);
    }
    $payload['_permissions'] = $permissions;
    return $payload;
}

$pdo = getDB(false);
$jwt = reconciliationJwt();
enforceInternetAccess($pdo, $jwt);
$service = new PaymentReconciliationService($pdo);
$isAdmin = in_array('job_admin', $jwt['_permissions'], true);
$salesScope = $isAdmin ? null : salesIdentityKey((string)($jwt['name'] ?? $jwt['username'] ?? ''));
if (!$isAdmin && $salesScope === '') reconciliationJson(['error' => 'Identitas sales akun belum terhubung.'], 403);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        reconciliationJson(['success' => true, 'data' => $service->dashboard(
            (string)($_GET['status'] ?? 'ALL'),
            (int)($_GET['limit'] ?? 100),
            $salesScope
        )]);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$isAdmin) reconciliationJson(['error' => 'Hanya superadmin yang dapat mengubah perangkat atau rekonsiliasi ulang.'], 403);
        $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $action = (string)($body['action'] ?? '');
        if ($action === 'reconcile') {
            reconciliationJson(['success' => true, 'result' => $service->reconcilePending((int)($body['limit'] ?? 100))]);
        }
        // HP Hamzah menerima satu paket. Permintaan dari tab lama juga tidak boleh merotasi satu kunci saja.
        if (in_array($action, ['download_listener_macro','rotate_listener_token'], true)
            && $service->isHamzahListener((int)($body['listener_id'] ?? 0))) {
            if ($action === 'rotate_listener_token') {
                reconciliationJson(['error'=>'Gunakan Terbitkan ulang paket di kartu Hamzah.'],409);
            }
            $action = 'download_dana_macro';
        }
        if ($action === 'rotate_listener_token') {
            reconciliationJson(['success' => true, 'result' => $service->rotateBrimoListenerToken(
                (int)($body['listener_id'] ?? 0),
                (string)($body['device_label'] ?? '')
            )]);
        }
        // Hanya admin yang lolos pemeriksaan di atas boleh membaca ekspor privat dari luar direktori web.
        if (in_array($action, ['download_dana_macro','renew_hamzah_macro'], true)) {
            header_remove('Access-Control-Allow-Origin');
            reconciliationMacroDownload($service->hamzahMacro($action === 'renew_hamzah_macro'));
        }
        if ($action === 'download_listener_macro') {
            reconciliationMacroDownload($service->createBrimoListenerMacro(
                (int)($body['listener_id'] ?? 0),
                (string)($body['device_label'] ?? '')
            ));
        }
        if ($action === 'set_listener_enabled') {
            reconciliationJson(['success' => true, 'result' => $service->setBrimoListenerEnabled(
                (int)($body['listener_id'] ?? 0),
                filter_var($body['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)
            )]);
        }
        if ($action === 'assign_proof_target') {
            $result = $service->assignProofTarget(
                (int)($body['proof_id'] ?? 0),
                strtoupper(trim((string)($body['target_type'] ?? ''))),
                (int)($body['target_id'] ?? 0)
            );
            if (function_exists('notifySSE')) {
                notifySSE('payment_reconciliation_changed', [
                    'source' => 'dashboard',
                    'proof_id' => (int)($body['proof_id'] ?? 0),
                    'status' => $result['status'] ?? 'WAITING_BANK',
                ]);
            }
            reconciliationJson(['success' => true, 'result' => $result]);
        }
        // Riwayat terlewat masuk pemeriksaan admin, tanpa mengubah ledger atau status koneksi HP.
        if ($action === 'dana_review') {
            if (!is_bool($body['needed'] ?? null)) reconciliationJson(['error'=>'Status tidak valid.'],422);
            \App\PaymentReconciliation\DanaBusiness::review($pdo, $body['needed']);
            notifySSE('payment_reconciliation_changed', ['source'=>'dana']);
            reconciliationJson(['success'=>true]);
        }
        if ($action === 'dana_history') {
            $result = \App\PaymentReconciliation\DanaBusiness::receive(
                $pdo, \App\PaymentReconciliation\DanaBusiness::history($body)
            );
            if (!$result['duplicate']) notifySSE('payment_reconciliation_changed', ['source'=>'dana','transaction_id'=>$result['id']]);
            reconciliationJson(['success'=>true,'result'=>$result]);
        }
        if ($action === 'assign_bank_target') {
            $result = $service->assignBankTarget(
                (int)($body['bank_id'] ?? 0),
                (int)($body['proof_id'] ?? 0),
                strtoupper(trim((string)($body['target_type'] ?? ''))),
                (int)($body['target_id'] ?? 0),
                ($body['confirm_overpayment'] ?? false) === true,
                trim((string)($body['dana_rrn'] ?? ''))
            );
            if (function_exists('notifySSE')) {
                notifySSE('payment_reconciliation_changed', [
                    'source' => 'dashboard',
                    'bank_id' => (int)($body['bank_id'] ?? 0),
                    'proof_id' => (int)($body['proof_id'] ?? 0),
                    'status' => $result['status'] ?? 'MATCHED',
                ]);
            }
            reconciliationJson(['success' => true, 'result' => $result]);
        }
        if ($action === 'assign_mitra_deposit') {
            if (($body['confirmed_source'] ?? false) !== true) {
                reconciliationJson(['error' => 'Pastikan sumber dana dan tujuan deposit sudah diperiksa.'], 422);
            }
            $result = $service->assignMitraDeposit(
                (int)($body['bank_id'] ?? 0),
                (int)($body['mitra_user_id'] ?? 0),
                (string)($jwt['username'] ?? $jwt['name'] ?? '')
            );
            if (function_exists('notifySSE')) {
                notifySSE('payment_reconciliation_changed', [
                    'source' => 'dashboard',
                    'bank_id' => $result['id'],
                    'status' => $result['status'],
                ]);
            }
            reconciliationJson(['success' => true, 'result' => $result]);
        }
        // Caption pemulihan Trash: hanya superadmin dapat mengembalikan mutasi sebagai arsip diabaikan.
        if ($action === 'restore_bank_transaction') {
            $result = $service->restoreBankTransaction((int)($body['bank_id'] ?? 0));
            if (function_exists('notifySSE')) {
                notifySSE('payment_reconciliation_changed', [
                    'source' => 'dashboard',
                    'bank_id' => (int)($body['bank_id'] ?? 0),
                    'status' => $result['status'] ?? 'IGNORED',
                ]);
            }
            reconciliationJson(['success' => true, 'result' => $result]);
        }
        if ($action === 'dismiss_proof') {
            $result = $service->dismissProof((int)($body['proof_id'] ?? 0));
            if (function_exists('notifySSE')) {
                notifySSE('payment_reconciliation_changed', [
                    'source' => 'dashboard',
                    'proof_id' => (int)($body['proof_id'] ?? 0),
                    'status' => 'DELETED',
                ]);
            }
            reconciliationJson(['success' => true, 'result' => $result]);
        }
        if ($action === 'delete_proof_permanently') {
            $result = $service->deleteProofPermanently((int)($body['proof_id'] ?? 0));
            if (function_exists('notifySSE')) {
                notifySSE('payment_reconciliation_changed', [
                    'source' => 'dashboard',
                    'proof_id' => (int)($body['proof_id'] ?? 0),
                    'status' => 'PERMANENTLY_DELETED',
                ]);
            }
            reconciliationJson(['success' => true, 'result' => $result]);
        }
        reconciliationJson(['error' => 'Action tidak dikenal.'], 422);
    }
    reconciliationJson(['error' => 'Method not allowed.'], 405);
} catch (PaymentReconciliationException $error) {
    reconciliationJson(['error' => $error->getMessage()], $error->httpStatus);
} catch (Throwable $error) {
    error_log('[payment-reconciliation-api] ' . $error->getMessage());
    reconciliationJson(['error' => 'Data rekonsiliasi gagal diproses. Detail teknis sudah dicatat.'], 500);
}
