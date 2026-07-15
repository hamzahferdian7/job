<?php
/**
 * POST /arsip-nyasar.php
 * Arsipkan (sembunyikan dari donat) file nyasar tanpa menghapus file fisik.
 * Membutuhkan verifikasi password admin.
 *
 * Body: {
 *   type     : 'fiber' | 'cnc',
 *   path     : '/home/barokah/fiber/...'   (fiber only)
 *   cncJobId : N                           (cnc only)
 *   password : 'admin_password'
 * }
 */
ob_start();
require_once __DIR__ . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data = [])         { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }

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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

// Verifikasi JWT
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$perms = (array)($payload['permissions'] ?? []);
if (!in_array('job_admin', $perms)) jsonErr('Hanya admin yang bisa mengarsipkan', 403);

$body     = json_decode(file_get_contents('php://input'), true) ?: [];
$type     = $body['type']     ?? '';
$password = $body['password'] ?? '';
$path     = trim($body['path']     ?? '');
$cncJobId = (int)($body['cncJobId'] ?? 0);

if (!$password) jsonErr('Password admin wajib diisi');

// Verifikasi password admin
$pdo = getDB();
enforceInternetAccess($pdo, $payload);
$username = $payload['username'] ?? '';
$userStmt = $pdo->prepare("SELECT password_hash FROM DashboardUsers WHERE username = ? LIMIT 1");
$userStmt->execute([$username]);
$user = $userStmt->fetch();
if (!$user || !password_verify($password, $user['password_hash'])) {
    jsonErr('Password salah', 401);
}

if ($type === 'fiber') {
    if (!$path) jsonErr('path wajib diisi');

    // Keamanan: path harus di dalam FIBER_BASE
    $realPath = realpath($path);
    if (!$realPath || strpos($realPath, realpath(FIBER_BASE) . '/') !== 0) {
        jsonErr('Path tidak valid', 400);
    }

    // Insert atau update: tandai archived=1
    $pdo->prepare(
        "INSERT INTO FiberDxfAlerts (dxf_path, archived)
         VALUES (?, 1)
         ON DUPLICATE KEY UPDATE archived = 1"
    )->execute([$realPath]);

    notifySSE('fiber_changed', ['action' => 'archived', 'type' => 'fiber', 'path' => $realPath]);
    jsonOk(['path' => $realPath]);

} elseif ($type === 'cnc') {
    if (!$cncJobId) jsonErr('cncJobId wajib diisi');

    // Update client_name di JobQueue.Jobs supaya tidak muncul di nyasar lagi
    try {
        $jq = getJobQueueDB();
        $jq->prepare("UPDATE Jobs SET client_name = 'ARSIP' WHERE id = ? AND (client_name IS NULL OR client_name = '')")
           ->execute([$cncJobId]);
    } catch (Exception $e) {
        jsonErr('Gagal update CNC job: ' . $e->getMessage(), 500);
    }

    notifySSE('fiber_changed', ['action' => 'archived', 'type' => 'cnc', 'cncJobId' => $cncJobId]);
    jsonOk(['cncJobId' => $cncJobId]);

} else {
    jsonErr('type tidak valid (harus fiber atau cnc)');
}
