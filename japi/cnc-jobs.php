<?php
/**
 * GET /japi/joborders/cnc-jobs
 * Baca CNC Jobs dari JobQueue.Jobs (read-only)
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

if ($_SERVER['REQUEST_METHOD'] !== 'GET') jsonErr('Method not allowed', 405);

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt) jsonErr('Token tidak valid', 401);
$pdo = getDB();
enforceInternetAccess($pdo, $jwt);

try {
    $jq   = getJobQueueDB();
    $stmt = $jq->query(
        "SELECT id, filename, filepath, status, width, height, thickness, quantity,
                client_name, client_phone, material, duration, preview_image,
                cut_count, createdAt, updatedAt
         FROM Jobs
         WHERE status != 'DELETE'
         ORDER BY
           CASE status WHEN 'IN_PROGRESS' THEN 0 WHEN 'PAUSED' THEN 1 WHEN 'ALARM' THEN 2
                       WHEN 'ERROR' THEN 3 WHEN 'PENDING' THEN 4 ELSE 5 END ASC,
           updatedAt DESC
         LIMIT 200"
    );
    echo json_encode(['data' => $stmt->fetchAll()]);
} catch (Exception $e) {
    echo json_encode(['data' => [], 'error' => 'CNC DB tidak tersedia']);
}
