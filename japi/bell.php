<?php
/**
 * Bell API — Bel ke TV
 * GET  /japi/bell.php  → cek bel terbaru (semua role)
 * POST /japi/bell.php  → bunyikan bel (admin / finance)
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

/** Caption skema bel: polling TV tidak boleh menjalankan migrasi seluruh dashboard atau DDL berulang. */
function ensureBellSchema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS BellEvents (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        author     VARCHAR(100) NOT NULL,
        rung_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Caption fallback instalasi: tabel bel dibuat hanya bila database lama benar-benar belum memilikinya. */
function fetchLatestBell(PDO $pdo): array|false {
    try {
        return $pdo->query("SELECT id, author FROM BellEvents ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $error) {
        if ((string)$error->getCode() !== '42S02') throw $error;
        ensureBellSchema($pdo);
        return $pdo->query("SELECT id, author FROM BellEvents ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    }
}

$method = $_SERVER['REQUEST_METHOD'];

// ─── GET: cek bel terbaru ────────────────────────────────────────────────────
if ($method === 'GET') {
    $row = fetchLatestBell($pdo);
    if ($row) {
        jOk(['bellId' => (int)$row['id'], 'author' => $row['author']]);
    } else {
        jOk(['bellId' => 0, 'author' => '']);
    }
}

// ─── POST: bunyikan bel ──────────────────────────────────────────────────────
if ($method === 'POST') {
    ensureBellSchema($pdo);
    $perms = (array)($jwt['permissions'] ?? []);
    if (!array_intersect($perms, ['job_admin', 'job_finance'])) jErr('Tidak ada izin', 403);

    $author = $jwt['name'] ?? $jwt['username'] ?? 'Admin';
    $pdo->prepare("INSERT INTO BellEvents (author) VALUES (?)")->execute([$author]);
    $bellId = (int)$pdo->lastInsertId();

    // Bersihkan event lama (>30 menit)
    $pdo->exec("DELETE FROM BellEvents WHERE rung_at < NOW() - INTERVAL 30 MINUTE");

    notifySSE('bell_ring', ['bellId' => $bellId, 'author' => $author]);
    jOk(['bellId' => $bellId, 'author' => $author]);
}

jErr('Method not allowed', 405);
