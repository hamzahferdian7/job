<?php

declare(strict_types=1);

/** Caption endpoint: pengiriman manual memakai layanan produksi yang sama dengan persetujuan WhatsApp pelanggan. */
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/Design/ProductionDeliveryService.php';

use App\Design\DesignWorkflowException;
use App\Design\ProductionDeliveryService;

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function productionJsonError(string $message, int $status = 400): never
{
    ob_clean();
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function productionJsonOk(array $payload): never
{
    ob_clean();
    echo json_encode(['success' => true] + $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function productionVerifyJwt(string $token): array|false
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $signature = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $signature)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && (int)$payload['exp'] < time())) return false;
    return $payload;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') productionJsonError('Method not allowed', 405);
$authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $match)) productionJsonError('Token tidak ada', 401);
$user = productionVerifyJwt($match[1]);
if (!$user) productionJsonError('Token tidak valid', 401);

$body = json_decode((string)file_get_contents('php://input'), true) ?: [];
$submissionId = (int)($body['submissionId'] ?? 0);
if ($submissionId <= 0) productionJsonError('submissionId tidak valid', 422);

try {
    $pdo = getDB(false);
    enforceInternetAccess($pdo, $user);
    if (jobWaStageUndo($pdo)) {
        $owner = $pdo->prepare('SELECT j.sales_name FROM DesignSubmissions s JOIN JobDetails j ON j.id=s.job_order_id WHERE s.id=?');
        $owner->execute([$submissionId]);
        if (!jobWaStageCanManage($user,(string)$owner->fetchColumn())) productionJsonError('Hanya admin atau sales pemilik Nota yang boleh mengirim ke produksi.',403);
    }
    $config = is_file(SETTINGS_FILE)
        ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: [])
        : [];
    $result = (new ProductionDeliveryService($pdo, $config))->deliver(
        $submissionId,
        (string)($user['name'] ?? $user['username'] ?? 'system')
    );
    productionJsonOk($result);
} catch (DesignWorkflowException $error) {
    productionJsonError($error->getMessage(), $error->httpStatus);
} catch (Throwable $error) {
    error_log('[kirim-produksi] ' . $error->getMessage());
    productionJsonError('Pengiriman ke produksi gagal. Detail teknis sudah dicatat.', 500);
}
