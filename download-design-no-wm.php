<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/design-image-lib.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
    http_response_code(204);
    exit;
}

function noWmErr(string $msg, int $code = 400): void {
    if (ob_get_length()) ob_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['error' => $msg]);
    exit;
}

function noWmJwt(string $token) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD, OPTIONS');
    noWmErr('Method not allowed', 405);
}

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) noWmErr('Token tidak ada', 401);
$jwt = noWmJwt($m[1]);
if (!$jwt) noWmErr('Token tidak valid', 401);
$perms = $jwt['permissions'] ?? [];
if (is_string($perms)) $perms = json_decode($perms, true) ?: [$perms];
if (!is_array($perms) || !in_array('job_admin', $perms, true)) noWmErr('Hanya admin yang bisa download tanpa WM', 403);

$submissionId = (int)($_GET['submissionId'] ?? $_GET['id'] ?? 0);
if ($submissionId <= 0) noWmErr('submissionId tidak valid');

try {
    $pdo = getDB();
    enforceInternetAccess($pdo, $jwt);
    designImageEnsureColumns($pdo);
    $stmt = $pdo->prepare(
        "SELECT ds.id, ds.jpg_clean_path, jo.order_number
         FROM DesignSubmissions ds
         JOIN JobDetails jo ON jo.id = ds.job_order_id
         WHERE ds.id = ?
         LIMIT 1"
    );
    $stmt->execute([$submissionId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    noWmErr('DB error', 500);
}

if (!$row) noWmErr('Submission tidak ditemukan', 404);
$cleanPath = designImageSafePath($row['jpg_clean_path'] ?? null);
if (!$cleanPath) noWmErr('Versi tanpa WM belum tersedia untuk kiriman ini.', 404);

$full = realpath(JOB_ROOT . $cleanPath);
if (!$full || !is_file($full)) noWmErr('File tanpa WM tidak ditemukan', 404);

$orderSlug = preg_replace('/[^A-Za-z0-9\-]+/', '-', (string)($row['order_number'] ?? 'desain'));
$filename = trim($orderSlug, '-') . '-tanpa-wm.jpg';
if ($filename === '-tanpa-wm.jpg') $filename = 'desain-tanpa-wm.jpg';

if (ob_get_length()) ob_clean();
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($full));
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, max-age=0, must-revalidate');
header('X-Content-Type-Options: nosniff');
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') readfile($full);
exit;
