<?php
/**
 * API untuk mobile nota creation
 *
 * POST {action:'login', username, password}
 *   → verifikasi via WASales (wa_username, wa_password)
 *   → return mobile JWT (24 jam, permissions: job_finance)
 */
ob_start();
require_once __DIR__ . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data = [])         { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }

function makeJwt($payload, $secret) {
    $h   = rtrim(strtr(base64_encode(json_encode(['alg'=>'HS256','typ'=>'JWT'])), '+/', '-_'), '=');
    $p   = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
    $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', "$h.$p", $secret, true)), '+/', '-_'), '=');
    return "$h.$p.$sig";
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$body     = json_decode(file_get_contents('php://input'), true) ?: [];
$action   = $body['action'] ?? '';
$username = trim($body['username'] ?? '');
$password = trim($body['password'] ?? '');

if ($action !== 'login') jsonErr('Action tidak dikenal');
if (!$username || !$password) jsonErr('Username dan password wajib diisi');

$pdo  = getDB();
$stmt = $pdo->prepare("SELECT * FROM WASales WHERE wa_username = ? LIMIT 1");
$stmt->execute([$username]);
$sess = $stmt->fetch();

if (!$sess) jsonErr('Akun tidak terdaftar', 404);
if ((string)$sess['wa_password'] !== (string)$password) jsonErr('Password salah', 401);

$token = makeJwt([
    'id'          => (int)$sess['id'],
    'name'        => $sess['user_name'] ?? $username,
    'username'    => $username,
    'session_id'  => $sess['session_id'],
    'permissions' => ['job_finance'],
    'mobile'      => true,
    'exp'         => time() + 86400,
], JWT_SECRET);

jsonOk([
    'token'      => $token,
    'name'       => $sess['user_name'] ?? $username,
    'session_id' => $sess['session_id'],
]);
