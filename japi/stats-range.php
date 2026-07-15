<?php
/**
 * GET  /japi/joborders/stats-range → ambil range dari Settings
 * POST /japi/joborders/stats-range → simpan range ke Settings
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload  = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt) jsonErr('Token tidak valid', 401);

$pdo = getDB();
enforceInternetAccess($pdo, $jwt);
// Gunakan key global agar semua role mengikuti rentang yang sama.
// Admin "Terapkan ke semua" → simpan ke stats_range_global.
// Semua user (termasuk produksi, finishing, dll) baca dari key yang sama.
$key = 'stats_range_global';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key` = ? LIMIT 1");
    $stmt->execute([$key]);
    $val = $stmt->fetchColumn();
    echo json_encode(['range' => $val ?: 'month']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body  = json_decode(file_get_contents('php://input'), true) ?: [];
    $range = $body['range'] ?? 'month';
    $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt)
                   VALUES (?, ?, NOW(), NOW())
                   ON DUPLICATE KEY UPDATE value = VALUES(value), updatedAt = NOW()")
        ->execute([$key, $range]);
    notifySSE('range_changed', ['range' => $range]);
    echo json_encode(['success' => true, 'range' => $range]);
    exit;
}

jsonErr('Method not allowed', 405);
