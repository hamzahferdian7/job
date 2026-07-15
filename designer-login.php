<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Designer Login
 * POST /designer-login.php
 * Body: { username, password }
 * Returns: { token, name }
 */


header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) {
    ob_clean();
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function jsonOk($data) {
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data));
    exit;
}

function makeJwt($payload, $secret) {
    $header  = base64_encode(json_encode(['alg'=>'HS256','typ'=>'JWT']));
    $payload = base64_encode(json_encode($payload));
    $sig     = base64_encode(hash_hmac('sha256', "$header.$payload", $secret, true));
    return strtr("$header.$payload.$sig", '+/', '-_');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$body     = json_decode(file_get_contents('php://input'), true);
$username = trim($body['username'] ?? '');
$password = $body['password'] ?? '';

if (!$username || !$password) jsonErr('Username dan password wajib diisi');

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    jsonErr('DB error', 500);
}

$stmt = $pdo->prepare("SELECT * FROM DesignerUsers WHERE username = ?");
$stmt->execute([$username]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user || !password_verify($password, $user['password_hash'])) {
    jsonErr('Username atau password salah', 401);
}

// Cek akses internet per user (soft — tetap kembalikan token agar frontend bisa retry)
$jwtStub = ['id' => $user['id'], 'role' => 'desainer', 'permissions' => []];
$internetAccessAllowed = checkInternetAccess($pdo, $jwtStub);

// Irfan (username=irfan) atau user dengan internet toggle OFF → token tidak expire
$noExpire = !$internetAccessAllowed || strtolower($user['username']) === 'irfan';
$jwtPayload = [
    'id'   => $user['id'],
    'name' => $user['name'],
    'role' => 'desainer',
    'can_import_dxf' => (int)($user['can_import_dxf'] ?? 0),
];
if (!$noExpire) $jwtPayload['exp'] = time() + 8 * 3600;
$token = makeJwt($jwtPayload, JWT_SECRET);

$resp = ['token' => $token, 'name' => $user['name'], 'id' => $user['id'], 'can_import_dxf' => (int)($user['can_import_dxf'] ?? 0)];
if (!$internetAccessAllowed) $resp['internet_access'] = false;
jsonOk($resp);
