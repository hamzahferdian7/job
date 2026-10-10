<?php
/**
 * Broadcast / Running Text API
 * GET  /japi/broadcast        → list pesan aktif (semua role)
 * POST /japi/broadcast        → tambah pesan baru (finance/admin)
 * DELETE /japi/broadcast?id=X → hapus pesan (admin)
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jOk($data = [])         { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }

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

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt) jErr('Token tidak valid', 401);

$pdo = getDB(false);
enforceInternetAccess($pdo, $jwt);

/** Caption skema broadcast: DDL dipisahkan dari polling agar nada notifikasi tidak ikut antre migrasi database. */
function ensureBroadcastSchema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS BroadcastMessages (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        author     VARCHAR(100) NOT NULL,
        message    TEXT NOT NULL,
        is_active  TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Caption fallback instalasi: GET tetap self-healing tanpa menjalankan CREATE TABLE pada kondisi normal. */
function fetchActiveBroadcasts(PDO $pdo): array {
    try {
        return $pdo->query("SELECT id, author, message, created_at FROM BroadcastMessages WHERE is_active = 1 ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $error) {
        if ((string)$error->getCode() !== '42S02') throw $error;
        ensureBroadcastSchema($pdo);
        return $pdo->query("SELECT id, author, message, created_at FROM BroadcastMessages WHERE is_active = 1 ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    }
}

$method = $_SERVER['REQUEST_METHOD'];

// ─── GET: list pesan aktif ────────────────────────────────────────────────────
if ($method === 'GET') {
    $rows = fetchActiveBroadcasts($pdo);
    jOk(['messages' => $rows]);
}

// ─── POST: tambah pesan baru ──────────────────────────────────────────────────
if ($method === 'POST') {
    ensureBroadcastSchema($pdo);
    $perms = (array)($jwt['permissions'] ?? []);
    if (!array_intersect($perms, ['job_admin','job_finance'])) jErr('Tidak ada izin', 403);

    $body    = json_decode(file_get_contents('php://input'), true) ?: [];
    $message = trim($body['message'] ?? '');
    if (!$message) jErr('Pesan tidak boleh kosong');
    if (mb_strlen($message) > 500) jErr('Pesan maksimal 500 karakter');

    $author = $jwt['name'] ?? $jwt['username'] ?? 'Sales';
    $pdo->prepare("INSERT INTO BroadcastMessages (author, message) VALUES (?, ?)")->execute([$author, $message]);
    $newId = (int)$pdo->lastInsertId();
    notifySSE('broadcast_changed', ['action' => 'created']);

    $row = $pdo->prepare("SELECT id, author, message, created_at FROM BroadcastMessages WHERE id = ? LIMIT 1");
    $row->execute([$newId]);
    jOk(['message' => $row->fetch(PDO::FETCH_ASSOC)]);
}

// ─── DELETE: hapus pesan ──────────────────────────────────────────────────────
if ($method === 'DELETE') {
    ensureBroadcastSchema($pdo);
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) jErr('id wajib ada');

    $stmt = $pdo->prepare("SELECT author FROM BroadcastMessages WHERE id = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$id]);
    $msg = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$msg) jErr('Pesan tidak ditemukan', 404);

    $perms  = (array)($jwt['permissions'] ?? []);
    $myName = $jwt['name'] ?? $jwt['username'] ?? '';
    if (!in_array('job_admin', $perms) && $msg['author'] !== $myName) {
        jErr('Hanya admin atau pembuat pesan yang bisa menghapus', 403);
    }

    $pdo->prepare("UPDATE BroadcastMessages SET is_active = 0 WHERE id = ?")->execute([$id]);
    notifySSE('broadcast_changed', ['action' => 'deleted']);
    jOk(['deleted_id' => $id]);
}

jErr('Method not allowed', 405);
