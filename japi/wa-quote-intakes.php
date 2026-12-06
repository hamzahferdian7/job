<?php
declare(strict_types=1);

use App\WhatsApp\QuoteIntakeStore;

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/WhatsApp/QuoteIntakeStore.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** Caption: sesi sumber dan ID chat hanya dikirim untuk detail yang dibuka admin atau sales. */
function waQuoteIntakeError(string $message, int $status): never
{
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') waQuoteIntakeError('Metode tidak diizinkan.', 405);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+([^\s]+)$/i', $auth, $match)) waQuoteIntakeError('Token tidak ada.', 401);
$jwt = explode('.', $match[1]);
if (count($jwt) !== 3 || !hash_equals(hash_hmac('sha256', $jwt[0] . '.' . $jwt[1], JWT_SECRET, true),
    (string)base64_decode(strtr($jwt[2], '-_', '+/'), true))) {
    waQuoteIntakeError('Token tidak valid.', 401);
}
$identity = json_decode((string)base64_decode(strtr($jwt[1], '-_', '+/'), true), true);
if (!is_array($identity) || (int)($identity['exp'] ?? 0) < time()) waQuoteIntakeError('Token kedaluwarsa.', 401);
if (!QuoteIntakeStore::canReview($identity)) waQuoteIntakeError('WA Intake hanya untuk admin dan sales.', 403);

try {
    $pdo = getDB(false);
    enforceInternetAccess($pdo, $identity);
    $store = new QuoteIntakeStore($pdo);
    $id = (int)($_GET['id'] ?? 0);
    $result = $id > 0 ? $store->detail($id)
        : (isset($_GET['stats']) ? ['count' => $store->count()] : ['data' => $store->recent()]);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (DomainException $error) {
    waQuoteIntakeError($error->getMessage(), (int)$error->getCode());
} catch (Throwable $error) {
    error_log('[wa-quote-intake] pembacaan gagal (' . $error->getCode() . ')');
    waQuoteIntakeError('WA Intake belum bisa dimuat. Coba lagi atau hubungi admin.', 503);
}
