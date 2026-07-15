<?php
/**
 * POST /japi/auth/login
 * Body: { username, password }
 * Returns: { token, user: { id, name, username, permissions, role } }
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

function makeJwt($payload, $secret) {
    $h   = rtrim(strtr(base64_encode(json_encode(['alg'=>'HS256','typ'=>'JWT'])), '+/', '-_'), '=');
    $p   = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
    $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', "$h.$p", $secret, true)), '+/', '-_'), '=');
    return "$h.$p.$sig";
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

    $pdo = getDB();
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

$perms = json_decode($user['permissions'] ?? '[]', true) ?: [];
$isAdmin = in_array('job_admin', $perms);

// ── Cek akses internet per user ─────────────────────────────────────────────
// Tidak langsung blokir — tetap kembalikan token agar frontend bisa retry
// jika user pindah ke WiFi bengkel (IP publik cocok → diizinkan)
$jwtStub = ['id' => $user['id'], 'permissions' => $perms];
$internetAccessAllowed = checkInternetAccess($pdo, $jwtStub);

// Buat JWT dengan permissions baru + role backward-compat
// User dengan internet toggle OFF → token tidak expire (sesi permanen, akses hanya LAN)
// Cek langsung dari Settings apakah toggle internet = OFF untuk user ini
$noExpire = false;
if (!$isAdmin) {
    $intKey = "internet_user_{$user['id']}";
    $intStmt = $pdo->prepare("SELECT value FROM Settings WHERE `key` = ?");
    $intStmt->execute([$intKey]);
    $intVal = $intStmt->fetchColumn();
    if ($intVal === '0') $noExpire = true; // toggle OFF → sesi permanen
}
$jwtPayload = [
    'id'          => $user['id'],
    'name'        => $user['name'],
    'username'    => $user['username'],
    'permissions' => $perms,
    'role'        => $isAdmin ? 'ADMIN' : ($perms[0] ?? 'user'),
];
if (!$noExpire) $jwtPayload['exp'] = time() + 8 * 3600;
$token = makeJwt($jwtPayload, JWT_SECRET);

// Ambil info rekening dari WASales berdasarkan name/username user
$bankInfo = null;
try {
    $bStmt = $pdo->prepare("SELECT bank_name, bank_account, bank_holder FROM WASales WHERE user_name = ? OR user_name = ? LIMIT 1");
    $bStmt->execute([$user['name'], $user['username']]);
    $bankInfo = $bStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    // Fallback: admin pakai rekening Ferdian
    if (!$bankInfo && $isAdmin) {
        $bStmt2 = $pdo->prepare("SELECT bank_name, bank_account, bank_holder FROM WASales WHERE user_name = 'Ferdian' LIMIT 1");
        $bStmt2->execute();
        $bankInfo = $bStmt2->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} catch (Exception $e) { /* kolom belum ada, lanjut */ }

// internet_access = hasil checkInternetAccess (sudah memperhitungkan port, IP publik, dan setting)
$internetAccess = $internetAccessAllowed;

// Kembalikan format kompatibel dengan dashboard JS (currentUser = data.user)
$userObj = [
    'id'          => $user['id'],
    'name'        => $user['name'],
    'username'    => $user['username'],
    'permissions' => $perms,
    'role'        => $isAdmin ? 'ADMIN' : ($perms[0] ?? 'user'),
    'bank'        => $bankInfo,
    'internet_access' => $internetAccess,
];

echo json_encode([
    'token' => $token,
    'user'  => $userObj,
    // flat fields untuk backward compat
    'name'        => $user['name'],
    'username'    => $user['username'],
    'permissions' => $perms,
]);
