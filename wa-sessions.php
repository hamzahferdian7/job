<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Proxy manajemen sesi WA (multi-session) untuk admin dashboard
 * Auth: Bearer <admin JWT>
 *
 * GET  ?action=list                       → list semua sesi
 * POST {action:add, sessionId, label, userName}  → tambah sesi baru
 * POST {action:delete, sessionId}          → hapus sesi
 * GET  ?action=qr&sessionId=X             → QR image (PNG)
 * GET  ?action=status&sessionId=X         → status sesi
 * POST {action:updateUser, sessionId, userName} → update mapping finance username
 * POST {action:updateHandoffPhone, sessionId, phone} → simpan nomor sales untuk titipan
 */

define('INVOICE_API', 'http://127.0.0.1:5000');

$waConfig   = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_API_KEY = $waConfig['wa_api_key']  ?? '';
$WA_BOT_URL = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');

header('Content-Type: application/json');
header('Cache-Control: private, no-store, max-age=0');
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
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$jwtPayload = verifyJwt($m[1], JWT_SECRET);
if (!$jwtPayload) jsonErr('Token tidak valid', 401);
$rawToken = $m[1];

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $jwtPayload);

$method = $_SERVER['REQUEST_METHOD'];
$action = $method === 'GET' ? ($_GET['action'] ?? '') : (json_decode(file_get_contents('php://input'), true)['action'] ?? '');
$body   = $method !== 'GET' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];

// Caption: admin mengelola sesi; pemilik sales hanya mengambil QR miliknya saat menyambungkan ulang.
$permissions = $jwtPayload['permissions'] ?? [];
if (is_string($permissions)) $permissions = json_decode($permissions, true);
$isWaAdmin = is_array($permissions) && in_array('job_admin', $permissions, true);
if (!$isWaAdmin && $method !== 'GET') jsonErr('Pengelolaan sesi WA hanya untuk admin.', 403);
if (!$isWaAdmin && in_array($action, ['qr', 'credentials'], true)) {
    $sid = (string)($_GET['sessionId'] ?? '');
    $ownerStmt = $pdo->prepare('SELECT user_name FROM WASales WHERE session_id = ?');
    $ownerStmt->execute([$sid]);
    $owner = trim((string)$ownerStmt->fetchColumn());
    $actor = trim((string)($jwtPayload['name'] ?? $jwtPayload['username'] ?? ''));
    if ($owner === '' || strcasecmp($owner, $actor) !== 0) jsonErr('Sesi WA ini milik akun lain.', 403);
}

// ── Helper: call WA bot ───────────────────────────────────────────────────────
function waBotGet($path) {
    global $WA_BOT_URL, $WA_API_KEY;
    $ch = curl_init($WA_BOT_URL . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
                             CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => ['X-API-Key: ' . $WA_API_KEY]]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headers    = substr($resp, 0, $headerSize);
    $bodyStr    = substr($resp, $headerSize);
    curl_close($ch);
    $contentType = '';
    $qrVersion = '';
    foreach (explode("\r\n", $headers) as $h) {
        if (stripos($h, 'content-type:') === 0) $contentType = trim(substr($h, 13));
        if (stripos($h, 'x-wa-qr-version:') === 0) $qrVersion = trim(substr($h, strlen('x-wa-qr-version:')));
    }
    return ['code' => $code, 'body' => $bodyStr, 'contentType' => $contentType, 'qrVersion' => $qrVersion];
}

function waBotPost($path, $data) {
    global $WA_BOT_URL, $WA_API_KEY;
    $data['api_key'] = $WA_API_KEY;
    $ch = curl_init($WA_BOT_URL . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $resp];
}

function waBotDelete($path, $data) {
    global $WA_BOT_URL, $WA_API_KEY;
    $data['api_key'] = $WA_API_KEY;
    $ch = curl_init($WA_BOT_URL . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'DELETE',
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $resp];
}

function apiPost($path, $data, $token = '') {
    $ch = curl_init(INVOICE_API . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => array_filter([
            'Content-Type: application/json',
            $token ? 'Authorization: Bearer ' . $token : null,
        ]),
        CURLOPT_TIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $resp];
}

// ── list ──────────────────────────────────────────────────────────────────────
if ($method === 'GET' && $action === 'list') {
    $r = waBotGet('/sessions');
    $gatewayOnline = $r['code'] === 200;
    $botSessions = $gatewayOnline ? (json_decode($r['body'], true)['sessions'] ?? []) : [];

    // Merge with DB records
    $dbRows = $pdo->query("SELECT session_id, label, user_name, phone, auto_notif_pelanggan FROM WASales")->fetchAll(PDO::FETCH_ASSOC);
    $dbMap  = [];
    foreach ($dbRows as $row) $dbMap[$row['session_id']] = $row;

    // Caption: nomor titipan tetap bisa diedit ketika gateway tidak melaporkan sesi sales.
    $knownSessions = array_column($botSessions, null, 'sessionId');
    foreach ($dbMap as $sid => $row) {
        $knownSessions[$sid] ??= [
            'sessionId' => (string)$sid, 'label' => $row['label'],
            'statusLabel' => $gatewayOnline ? 'Offline' : 'Gateway belum terhubung',
        ];
    }
    $ownSession = $isWaAdmin ? null : findWaSessionForSales($pdo, (string)($jwtPayload['name'] ?? $jwtPayload['username'] ?? ''));
    $seedPhone = $pdo->prepare("UPDATE WASales SET phone=? WHERE session_id=? AND (phone IS NULL OR phone='')");
    $result = [];
    foreach ($knownSessions as $s) {
        $sid = $s['sessionId'];
        $saved = (string)($dbMap[$sid]['phone'] ?? '');
        if ($sid !== 'main' && isset($dbMap[$sid]) && $saved === '' && !empty($s['isReady'])) {
            $connected = waSalesContactPhone((string)($s['phone'] ?? ''));
            if ($connected !== '' && $seedPhone->execute([$connected, $sid]) && $seedPhone->rowCount() > 0) {
                $saved = $connected;
            }
        }
        $result[] = [
            'sessionId' => $sid,
            'label'     => $s['label'] ?? $sid,
            'phone'     => $s['phone'] ?? '',
            'handoffPhone' => ($isWaAdmin || $ownSession === $sid) && $sid !== 'main' ? $saved : null,
            'canEditHandoffPhone' => $isWaAdmin && $sid !== 'main' && isset($dbMap[$sid]),
            'isReady'   => $s['isReady'] ?? false,
            'hasQr'     => $s['hasQr']   ?? false,
            'qrVersion' => $s['qrVersion'] ?? null,
            // Caption: status recovery diteruskan utuh agar UI tidak meminta scan sebelum waktunya.
            'needsScan'   => $s['needsScan'] ?? false,
            'isRecovering' => $s['isRecovering'] ?? false,
            'status'       => $s['status'] ?? (($s['isReady'] ?? false) ? 'connected' : 'initializing'),
            'statusLabel'  => $s['statusLabel'] ?? '',
            'reason'       => $s['reason'] ?? '',
            'lastReadyAt'  => $s['lastReadyAt'] ?? null,
            'userName'          => $dbMap[$sid]['user_name'] ?? $s['ownerName'] ?? ($sid === 'main' ? 'Admin' : ''),
            'autoNotifPelanggan' => (int)($dbMap[$sid]['auto_notif_pelanggan'] ?? 1),
        ];
    }
    jsonOk(['sessions' => $result]);
}

// Caption: nomor terverifikasi admin bertahan saat status perangkat berubah.
if ($method === 'POST' && $action === 'updateHandoffPhone') {
    $sid = (string)($body['sessionId'] ?? '');
    $phone = waSalesContactPhone((string)($body['phone'] ?? ''));
    if ($sid === '' || $sid === 'main') jsonErr('Pilih sesi WA Sales.');
    if ($phone === '') jsonErr('Masukkan nomor WhatsApp sales yang valid.');
    $stmt = $pdo->prepare('SELECT session_id FROM WASales WHERE session_id=? LIMIT 1');
    $stmt->execute([$sid]);
    if (!$stmt->fetchColumn()) jsonErr('Sesi WA Sales belum terdaftar.', 404);
    $pdo->prepare('UPDATE WASales SET phone=? WHERE session_id=?')->execute([$phone, $sid]);
    jsonOk(['handoffPhone' => $phone]);
}

// ── add ───────────────────────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'add') {
    $sessionId     = preg_replace('/[^a-z0-9_]/', '', strtolower($body['sessionId'] ?? ''));
    $label         = trim($body['label']         ?? '');
    $userName      = trim($body['userName']      ?? ''); // display name, matched with JobOrderHistory.changed_by
    $loginUsername = trim($body['loginUsername'] ?? '');
    $password      = trim($body['password']      ?? '');
    if (!$sessionId) jsonErr('sessionId tidak valid');
    if (!$label)     jsonErr('Label wajib diisi');

    $botPayload = ['sessionId' => $sessionId, 'label' => $label, 'ownerName' => $userName];
    if ($loginUsername) $botPayload['wa_username'] = $loginUsername;
    if ($password)      $botPayload['wa_password'] = $password;
    $r = waBotPost('/sessions', $botPayload);
    if ($r['code'] !== 200 && $r['code'] !== 409) {
        jsonErr('Gagal buat sesi WA bot: ' . substr($r['body'], 0, 200), 502);
    }

    // Auto-create user account jika ada loginUsername + password
    $userCreated = false;
    if ($loginUsername && $password) {
        $createName = $userName ?: $label;
        $ur = apiPost('/api/auth/users', [
            'name'        => $createName,
            'username'    => $loginUsername,
            'password'    => $password,
            'role'        => 'EMPLOYEE',
            'permissions' => ['job_finance'],
        ], $rawToken);
        // 201 = created, 409 = already exists (both OK)
        if ($ur['code'] !== 201 && $ur['code'] !== 200 && $ur['code'] !== 409) {
            // Non-fatal: sesi tetap dibuat, user creation gagal
            $userCreated = false;
        } else {
            $userCreated = true;
        }
    }

    // Upsert ke DB
    $pdo->prepare("INSERT INTO WASales (session_id, label, user_name, wa_username, wa_password)
                   VALUES (?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE label=VALUES(label), user_name=VALUES(user_name),
                     wa_username=COALESCE(VALUES(wa_username), wa_username),
                     wa_password=COALESCE(VALUES(wa_password), wa_password)")
        ->execute([$sessionId, $label, $userName ?: null,
                   $loginUsername ?: null, $password ?: null]);

    jsonOk(['sessionId' => $sessionId, 'label' => $label, 'userCreated' => $userCreated]);
}

// ── delete ────────────────────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'delete') {
    $sessionId = $body['sessionId'] ?? '';
    if (!$sessionId || $sessionId === 'main') jsonErr('sessionId tidak valid');

    waBotDelete('/sessions/' . urlencode($sessionId), []);
    $pdo->prepare("DELETE FROM WASales WHERE session_id = ?")->execute([$sessionId]);
    jsonOk(['deleted' => $sessionId]);
}

// ── qr ───────────────────────────────────────────────────────────────────────
if ($method === 'GET' && $action === 'qr') {
    $sessionId = $_GET['sessionId'] ?? '';
    if (!$sessionId) jsonErr('sessionId wajib');
    // Caption: QR versi lama ditolak jika gateway sudah menerbitkan kode pengganti.
    $version = $_GET['v'] ?? null;
    if ($version !== null && (!is_string($version) || !ctype_digit($version))) jsonErr('Versi QR tidak valid.', 400);
    $suffix = $version === null ? '' : '?v=' . urlencode($version);
    $r = waBotGet('/sessions/' . urlencode($sessionId) . '/qr' . $suffix);
    if ($r['code'] === 404 || $r['code'] === 409) jsonErr('QR belum tersedia atau sudah berganti.', $r['code']);
    if ($r['code'] !== 200) jsonErr('Gagal ambil QR', 502);
    // If image/png, relay as PNG; otherwise relay JSON
    if (strpos($r['contentType'], 'image/png') !== false) {
        ob_clean();
        header('Content-Type: image/png');
        if (ctype_digit($r['qrVersion'])) header('X-WA-QR-Version: ' . $r['qrVersion']);
        echo $r['body']; exit;
    }
    ob_clean();
    header('Content-Type: application/json');
    echo $r['body']; exit;
}

// ── status ────────────────────────────────────────────────────────────────────
if ($method === 'GET' && $action === 'status') {
    $sessionId = $_GET['sessionId'] ?? '';
    if (!$sessionId) jsonErr('sessionId wajib');
    $r = waBotGet('/sessions/' . urlencode($sessionId) . '/status');
    if ($r['code'] !== 200) jsonErr('Session tidak ditemukan', 404);
    $data = json_decode($r['body'], true) ?: [];
    // Caption: perangkat tertaut hanya mengisi nomor titipan yang masih kosong.
    if (!empty($data['isReady']) && $sessionId !== 'main') {
        $phone = waSalesContactPhone((string)($data['phone'] ?? ''));
        if ($phone !== '') {
            $pdo->prepare("UPDATE WASales SET phone=? WHERE session_id=? AND (phone IS NULL OR phone='')")
                ->execute([$phone, $sessionId]);
        }
    }
    ob_clean();
    echo $r['body']; exit;
}

// ── updateUser ────────────────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'updateUser') {
    $sessionId = $body['sessionId'] ?? '';
    $userName  = trim($body['userName'] ?? '');
    if (!$sessionId) jsonErr('sessionId wajib');
    $pdo->prepare("UPDATE WASales SET user_name=? WHERE session_id=?")
        ->execute([$userName ?: null, $sessionId]);
    jsonOk(['updated' => true]);
}

// ── credentials ───────────────────────────────────────────────────────────────
if ($method === 'GET' && $action === 'credentials') {
    $sessionId = $_GET['sessionId'] ?? '';
    if (!$sessionId) jsonErr('sessionId wajib');
    $row = $pdo->prepare("SELECT wa_username, wa_password FROM WASales WHERE session_id = ?");
    $row->execute([$sessionId]);
    $cred = $row->fetch(PDO::FETCH_ASSOC);
    if (!$cred) jsonErr('Session tidak ditemukan', 404);
    jsonOk(['wa_username' => $cred['wa_username'], 'wa_password' => $cred['wa_password']]);
}

// ── updateAutoNotif ──────────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'updateAutoNotif') {
    $sessionId = $body['sessionId'] ?? '';
    $val       = (int)($body['value'] ?? 1);
    if (!$sessionId) jsonErr('sessionId wajib');
    $pdo->prepare("UPDATE WASales SET auto_notif_pelanggan = ? WHERE session_id = ?")
        ->execute([$val ? 1 : 0, $sessionId]);
    jsonOk(['updated' => true, 'autoNotifPelanggan' => $val ? 1 : 0]);
}

jsonErr('Action tidak dikenal', 400);
