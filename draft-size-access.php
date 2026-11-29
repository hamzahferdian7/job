<?php

ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/WhatsApp/DraftSizeAccess.php';

/**
 * Resolver kode pendek untuk download PDF +Mal atau DXF ukuran.
 * Caption: URL tidak membawa job_id; login, role, rate limit, dan status job
 * diverifikasi sebelum satu payload ukuran dikirim ke generator browser.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

/** Caption: respons gagal dibuat seragam agar kode aktif tidak mudah di-oracle. */
function draftSizeJsonError(string $message, int $status): void
{
    ob_clean();
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Caption: JWT diverifikasi tanda tangan dan masa berlakunya sebelum lookup kode. */
function draftSizeVerifyJwt(string $token, string $secret)
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $signature = base64_decode(strtr($parts[2], '-_', '+/'), true);
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true);
    if (!is_string($signature) || !hash_equals($expected, $signature)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') draftSizeJsonError('Method tidak diizinkan.', 405);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $match)) draftSizeJsonError('Login diperlukan.', 401);
$jwt = draftSizeVerifyJwt($match[1], JWT_SECRET);
if (!$jwt) draftSizeJsonError('Sesi login tidak valid.', 401);

$permissions = $jwt['permissions'] ?? [];
if (is_string($permissions)) $permissions = json_decode($permissions, true) ?: [$permissions];
if (!is_array($permissions)) $permissions = [];
$isDesigner = ($jwt['role'] ?? '') === 'desainer';
$isAllowedRole = $isDesigner || (bool)array_intersect($permissions, ['job_admin', 'job_produksi', 'job_desainer']);
if (!$isAllowedRole) draftSizeJsonError('Akun tidak memiliki akses download ukuran.', 403);

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    enforceInternetAccess($pdo, $jwt);
    $actorIdentity = implode('|', [
        (string)($jwt['role'] ?? ''),
        (string)($jwt['id'] ?? ''),
        (string)($jwt['username'] ?? $jwt['name'] ?? ''),
    ]);
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $actorHash = hash_hmac('sha256', $actorIdentity, JWT_SECRET);
    $ipHash = hash_hmac('sha256', $ip, JWT_SECRET);
    $guards = draftSizeAccessAcquireGuards($pdo, $actorHash, $ipHash);
    if (!$guards) {
        draftSizeJsonError('Terlalu banyak permintaan bersamaan. Coba lagi.', 429);
    }
    if (draftSizeAccessRateLimited($pdo, $actorHash, $ipHash)) {
        draftSizeAccessReleaseGuards($pdo, $guards);
        draftSizeJsonError('Terlalu banyak percobaan. Coba lagi 15 menit.', 429);
    }

    $result = draftSizeAccessResolve($pdo, (string)($_GET['c'] ?? ''));
    if (($result['state'] ?? '') === 'invalid') {
        draftSizeAccessRecordFailure($pdo, $actorHash, $ipHash);
    }
    draftSizeAccessReleaseGuards($pdo, $guards);
    if (($result['state'] ?? '') === 'expired') {
        draftSizeJsonError('Link ukuran sudah direset karena job selesai.', 410);
    }
    if (($result['state'] ?? '') !== 'ok') {
        draftSizeJsonError('Link ukuran tidak valid.', 404);
    }

    ob_clean();
    echo json_encode(['success' => true, 'job' => $result['job']], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    draftSizeJsonError('Link ukuran tidak dapat diproses.', 500);
}
