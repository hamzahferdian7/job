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
require_once dirname(__DIR__) . '/app/WhatsApp/PendingMessagePresenter.php';

header('Content-Type: application/json');
header('Cache-Control: private, no-store');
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

$pdo = getDB();
enforceInternetAccess($pdo, $jwt);
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// Caption akses antrean: admin mengelola seluruh pesan, sedangkan sales hanya
// boleh membaca dan memproses pesan yang memakai sesi WA miliknya sendiri.
$rawPerms = $jwt['permissions'] ?? $jwt['role'] ?? [];
$perms = is_array($rawPerms) ? array_map('strval', $rawPerms) : preg_split('/\s*,\s*/', (string)$rawPerms, -1, PREG_SPLIT_NO_EMPTY);
$isAdmin = in_array('job_admin', $perms, true);
$isSales = in_array('job_finance', $perms, true);
if (!$isAdmin && !$isSales) jsonErr('Hanya admin atau sales', 403);
$actorName = trim((string)($jwt['name'] ?? $jwt['username'] ?? ''));
$salesSession = $isAdmin ? null : findWaSessionForSales($pdo, $actorName);
if (!$isAdmin && !$salesSession) jsonErr('Sesi WA untuk akun sales ini belum terhubung', 403);

function waPendingPayloadSession(array $row): string {
    $payload = json_decode((string)($row['payload'] ?? ''), true);
    return is_array($payload) ? trim((string)($payload['_preferred_session'] ?? '')) : '';
}

function waPendingCanAccess(array $row, bool $isAdmin, ?string $salesSession): bool {
    return $isAdmin || ($salesSession !== null && hash_equals($salesSession, waPendingPayloadSession($row)));
}

/** Caption query aman: payload dibaca untuk kepemilikan dan presenter, tetapi payload mentah tidak pernah dikirim ke browser. */
function waPendingRowsForActor(PDO $pdo, bool $isAdmin, ?string $salesSession): array {
    $rows = $pdo->query(
        "SELECT id, endpoint, payload, context, attempts, last_error, created_at
         FROM WaPendingMessages WHERE status = 'pending' ORDER BY created_at ASC, id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
    return array_values(array_filter($rows, fn(array $row): bool => waPendingCanAccess($row, $isAdmin, $salesSession)));
}

function waPendingRequireOwned(PDO $pdo, int $id, bool $isAdmin, ?string $salesSession): array {
    $stmt = $pdo->prepare("SELECT id, payload FROM WaPendingMessages WHERE id=? AND status='pending' LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) jsonErr('Pesan tertunda tidak ditemukan', 404);
    if (!waPendingCanAccess($row, $isAdmin, $salesSession)) jsonErr('Pesan ini bukan milik sesi WA Anda', 403);
    return $row;
}

// Caption: browser mengambil lampiran lewat ID antrean dan pemeriksaan akses yang sama dengan kirim ulang.
if ($method === 'GET' && $action === 'media') {
    $id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) jsonErr('ID antrean tidak valid.', 400);
    $row = waPendingRequireOwned($pdo, $id, $isAdmin, $salesSession);
    $payload = json_decode($row['payload'], true) ?: [];
    $waConfig = is_file(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
    $publicHost = strtolower((string)parse_url($waConfig['base_url'] ?? 'https://job.barokahcncmadura.my.id', PHP_URL_HOST));
    $content = waPendingMediaContent(waPendingMediaSource($payload), JOB_ROOT, ['127.0.0.1', 'localhost', $publicHost]);
    if (!$content) jsonErr('Lampiran tidak tersedia di Dashboard.', 404);
    $download = ($_GET['download'] ?? '') === '1';
    if (!$download && !waPendingRasterPreview($content['mime'])) jsonErr('Lampiran ini tersedia sebagai unduhan.', 415);
    $filename = rawurlencode(waPendingMediaName($payload) ?: 'lampiran');
    $disposition = $download ? 'attachment' : 'inline';
    header('Content-Type: ' . ($download ? 'application/octet-stream' : $content['mime']));
    header("Content-Disposition: {$disposition}; filename*=UTF-8''{$filename}");
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . $content['size']);
    if (isset($content['file'])) readfile($content['file']);
    else echo $content['bytes'];
    exit;
}

// ─── GET: list pending + WA health ─────────────────────────────────────────
if ($method === 'GET') {
    // Pending messages
    $rows = waPendingRowsForActor($pdo, $isAdmin, $salesSession);
    $publicRows = array_map(static function(array $row) use ($pdo): array {
        $payload = json_decode((string)($row['payload'] ?? ''), true);
        $payload = is_array($payload) ? $payload : [];
        // Caption: pratinjau jadwal dinamis memakai perakit yang sama dengan proses retry.
        $displayPayload = isset($payload['_ready_pickup_job_id'])
            ? readyPickupPrepareWaPayload($pdo, $payload)
            : $payload;
        $item = waPendingPresentRow($row, $displayPayload);
        $item['qc_production'] = waQcProductionOrder($row['endpoint'], (string)$row['context'], $payload) !== null;
        return $item;
    }, $rows);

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
    if (!$isAdmin) {
        $sessions = array_values(array_filter($sessions, static fn(array $session): bool =>
            (string)($session['sessionId'] ?? '') === (string)$salesSession
        ));
    }

    $allReady = true;
    $readyCount = 0;
    foreach ($sessions as $s) {
        if ($s['isReady'] ?? false) $readyCount++;
        else $allReady = false;
    }

    echo json_encode([
        'pending' => $publicRows,
        'pendingCount' => count($publicRows),
        'jobStageActivity' => jobWaStageUndo($pdo)?->publicRows(null,$isAdmin ? null : $actorName) ?? [],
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
        waPendingRequireOwned($pdo, $id, $isAdmin, $salesSession);
        $result = retryPendingWa($pdo, $id);
        echo json_encode($result);
        exit;
    }
    if ($action === 'retry-all') {
        $rows = waPendingRowsForActor($pdo, $isAdmin, $salesSession);
        $ok = 0; $fail = 0; $forwarded = 0; $skipped = 0; $buffered = 0;
        foreach ($rows as $row) {
            $r = retryPendingWa($pdo, $row['id']);
            if (!$r['ok']) $fail++;
            elseif (!empty($r['buffered'])) $buffered++;
            elseif (!empty($r['manual_forward'])) $forwarded++;
            elseif (!empty($r['skipped'])) $skipped++;
            else $ok++;
        }
        echo json_encode(['ok' => true, 'sent' => $ok, 'forwarded' => $forwarded, 'skipped' => $skipped, 'failed' => $fail, 'buffered' => $buffered]);
        exit;
    }
    jsonErr('action tidak valid');
}

// ─── DELETE ─────────────────────────────────────────────────────────────────
if ($method === 'DELETE') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int)($body['id'] ?? 0);
    if (!$id) jsonErr('id wajib');
    waPendingRequireOwned($pdo, $id, $isAdmin, $salesSession);
    $pdo->prepare("DELETE FROM WaPendingMessages WHERE id = ?")->execute([$id]);
    echo json_encode(['ok' => true]);
    exit;
}

jsonErr('Method not allowed', 405);
