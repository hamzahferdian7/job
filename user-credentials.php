<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Simpan & ambil plain-text password user dashboard
 * Auth: Bearer <admin JWT>
 *
 * GET  ?action=get&userId=X&username=Y  → {plain_pw}  (default: username+"123")
 * POST {action:set, userId, plainPw}    → {success}
 */


header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data)  { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }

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

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt || ($jwt['role'] ?? '') !== 'ADMIN') jsonErr('Akses ditolak', 403);

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $jwt);

$method = $_SERVER['REQUEST_METHOD'];
$body   = $method !== 'GET' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
$action = $method === 'GET' ? ($_GET['action'] ?? '') : ($body['action'] ?? '');

// ── get ───────────────────────────────────────────────────────────────────────
if ($method === 'GET' && $action === 'get') {
    $userId   = (int)($_GET['userId']   ?? 0);
    $username = trim($_GET['username']  ?? '');
    if (!$userId || !$username) jsonErr('userId dan username wajib');

    $stmt = $pdo->prepare("SELECT plain_pw FROM AdminInfo WHERE user_id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    // Default jika belum pernah diubah: username + "123"
    $pw = $row ? $row['plain_pw'] : ($username . '123');
    jsonOk(['plain_pw' => $pw, 'is_default' => !$row]);
}

// ── set ───────────────────────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'set') {
    $userId  = (int)($body['userId']  ?? 0);
    $plainPw = trim($body['plainPw'] ?? '');
    if (!$userId || !$plainPw) jsonErr('userId dan plainPw wajib');

    $pdo->prepare("INSERT INTO AdminInfo (user_id, plain_pw) VALUES (?,?)
                   ON DUPLICATE KEY UPDATE plain_pw=VALUES(plain_pw), updated_at=NOW()")
        ->execute([$userId, $plainPw]);
    jsonOk(['saved' => true]);
}

jsonErr('Action tidak dikenal', 400);
