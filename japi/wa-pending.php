<?php
/**
 * WA Pending Messages API
 *
 * GET    /japi/wa-pending.php              → list pending messages + WA health status
 * POST   /japi/wa-pending.php?action=retry → retry one message (body: {id})
 * POST   /japi/wa-pending.php?action=retry-all → retry all pending
 * DELETE /japi/wa-pending.php              → delete one (body: {id})
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt) jsonErr('Token tidak valid', 401);

// Only admin
$perms = $jwt['permissions'] ?? $jwt['role'] ?? '';
if (is_array($perms)) { if (!in_array('job_admin', $perms)) jsonErr('Hanya admin', 403); }
else { if (!str_contains((string)$perms, 'job_admin')) jsonErr('Hanya admin', 403); }

$pdo = getDB();
enforceInternetAccess($pdo, $jwt);
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// ─── GET: list pending + WA health ─────────────────────────────────────────
if ($method === 'GET') {
    // Pending messages
    $rows = $pdo->query(
        "SELECT id, endpoint, context, attempts, last_error, created_at
         FROM WaPendingMessages WHERE status = 'pending' ORDER BY created_at ASC"
    )->fetchAll();

    // WA health check
    $waConfig = [];
    if (file_exists(SETTINGS_FILE)) $waConfig = json_decode(file_get_contents(SETTINGS_FILE), true) ?: [];
    $botUrl = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
    $apiKey = $waConfig['wa_api_key'] ?? $GLOBALS['jobCfg']('WA_API_KEY', '');

    $sessions = [];
    try {
        $ch = curl_init("{$botUrl}/sessions?api_key=" . urlencode($apiKey));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
        $resp = curl_exec($ch); curl_close($ch);
        $data = $resp ? json_decode($resp, true) : null;
        if ($data && isset($data['sessions'])) $sessions = $data['sessions'];
    } catch (Exception $e) {}

    $allReady = true;
    $readyCount = 0;
    foreach ($sessions as $s) {
        if ($s['isReady'] ?? false) $readyCount++;
        else $allReady = false;
    }

    echo json_encode([
        'pending' => $rows,
        'pendingCount' => count($rows),
        'waHealth' => [
            'sessions' => $sessions,
            'allReady' => $allReady,
            'readyCount' => $readyCount,
            'totalCount' => count($sessions),
        ],
    ]);
    exit;
}

// ─── POST: retry ────────────────────────────────────────────────────────────
if ($method === 'POST') {
    if ($action === 'retry') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $id = (int)($body['id'] ?? 0);
        if (!$id) jsonErr('id wajib');
        $result = retryPendingWa($pdo, $id);
        echo json_encode($result);
        exit;
    }
    if ($action === 'retry-all') {
        $rows = $pdo->query("SELECT id FROM WaPendingMessages WHERE status = 'pending' ORDER BY created_at ASC")->fetchAll();
        $ok = 0; $fail = 0;
        foreach ($rows as $row) {
            $r = retryPendingWa($pdo, $row['id']);
            if ($r['ok']) $ok++; else $fail++;
        }
        echo json_encode(['ok' => true, 'sent' => $ok, 'failed' => $fail]);
        exit;
    }
    jsonErr('action tidak valid');
}

// ─── DELETE ─────────────────────────────────────────────────────────────────
if ($method === 'DELETE') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int)($body['id'] ?? 0);
    if (!$id) jsonErr('id wajib');
    $pdo->prepare("DELETE FROM WaPendingMessages WHERE id = ?")->execute([$id]);
    echo json_encode(['ok' => true]);
    exit;
}

jsonErr('Method not allowed', 405);
