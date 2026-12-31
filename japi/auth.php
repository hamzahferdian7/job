<?php
/**
 * POST /japi/auth/login
 * Body: { username, password }
 * Returns: { token, user: { id, name, username, permissions, role } }
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Identity/DashboardLogin.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

// Caption: kunci TV hanya dikirim dalam badan POST, tanpa cookie dan tanpa parameter rahasia di URL.
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_GET['action'] ?? '', ['tv-renew', 'tv-logout'], true)) {
    $body = json_decode(file_get_contents('php://input'), true);
    [$status, $result] = dashboardTvSession((string)($body['key'] ?? ''), $_GET['action'] === 'tv-logout');
    http_response_code($status);
    echo json_encode($result);
    exit;
}

// ── Check Access (GET) — cek apakah token masih valid dan akses diizinkan ───
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'check-access') {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
    $parts = explode('.', $m[1]);
    if (count($parts) !== 3) jsonErr('Token tidak valid', 401);
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $sig)) jsonErr('Token tidak valid', 401);
    $payload  = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) jsonErr('Token expired', 401);

    // Caption: akses WebView tanpa cookie hanya menerima sesi resmi Dashboard, dengan aturan WiFi yang sama.
    if (($_SERVER['BCM_JOB_BEARER_GATE'] ?? '') === '1'
        && (($payload['aud'] ?? '') !== 'bcm-dashboard' || (int)($payload['id'] ?? 0) < 1)) {
        jsonErr('Token Dashboard diperlukan', 401);
    }
    $pdo = getDB(false);
    if (!checkInternetAccess($pdo, $payload)) {
        jsonErr('internet_blocked', 403);
    }
    echo json_encode(['ok' => true, 'internet_access' => true]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

// ── Change Password ─────────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'change-password') {
    function verifyJwtAuth($token, $secret) {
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
    $jwt = verifyJwtAuth($m[1], JWT_SECRET);
    if (!$jwt) jsonErr('Token tidak valid', 401);

    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $oldPw = $body['old_password'] ?? '';
    $newPw = $body['new_password'] ?? '';
    if (!$oldPw || !$newPw) jsonErr('Password lama dan baru wajib diisi');
    if (strlen($newPw) < 4) jsonErr('Password baru minimal 4 karakter');

    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT id, password_hash FROM DashboardUsers WHERE id = ?");
    $stmt->execute([$jwt['id']]);
    $user = $stmt->fetch();
    if (!$user || !password_verify($oldPw, $user['password_hash'])) jsonErr('Password lama salah', 401);

    $newHash = password_hash($newPw, PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE DashboardUsers SET password_hash = ? WHERE id = ?")->execute([$newHash, $user['id']]);
    echo json_encode(['success' => true, 'message' => 'Password berhasil diganti']);
    exit;
}

$body     = json_decode(file_get_contents('php://input'), true) ?: [];
$username = trim($body['username'] ?? '');
$password = $body['password'] ?? '';
if (!$username || !$password) jsonErr('Username dan password wajib diisi');

$pdo  = getDB();
$stmt = $pdo->prepare("SELECT * FROM DashboardUsers WHERE username = ? LIMIT 1");
$stmt->execute([$username]);
$user = $stmt->fetch();

if (!$user || !password_verify($password, $user['password_hash'])) {
    jsonErr('Username atau password salah', 401);
}

// Caption: kedua cara masuk membentuk sesi lewat aturan yang sama setelah kredensial diverifikasi.
echo json_encode(dashboardLoginResponse($pdo, $user));
