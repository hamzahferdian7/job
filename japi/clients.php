<?php
/**
 * GET /japi/clients/
 * Baca daftar client dari Dashboard_BCM.Clients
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

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
if (!verifyJwt($m[1], JWT_SECRET)) jsonErr('Token tidak valid', 401);

$jwt = verifyJwt($m[1], JWT_SECRET);
$pdo = getDB();
enforceInternetAccess($pdo, $jwt);
$method = $_SERVER['REQUEST_METHOD'];

// PUT ?id=N — update client (toggle reseller, dll)
if ($method === 'PUT' && !empty($_GET['id'])) {
    $id = (int)$_GET['id'];
    $perms = (array)($jwt['permissions'] ?? []);
    if (!in_array('job_admin', $perms)) jsonErr('Hanya admin', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $pdo = getDB();
    $sets = []; $vals = [];
    if (array_key_exists('is_reseller', $body)) {
        $sets[] = 'is_reseller = ?'; $vals[] = (int)$body['is_reseller'];
    }
    if (array_key_exists('name', $body)) {
        $sets[] = 'name = ?'; $vals[] = trim($body['name']);
    }
    if (!$sets) jsonErr('Tidak ada field yang diupdate');
    $sets[] = 'updatedAt = NOW()';
    $vals[] = $id;
    $pdo->prepare("UPDATE Clients SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
    notifySSE('clients_changed', []);
    $row = $pdo->prepare("SELECT id, name, phone, email, address, status, is_reseller, total_nota, total_omset FROM Clients WHERE id = ?");
    $row->execute([$id]);
    echo json_encode(['success' => true, 'client' => $row->fetch()]);
    exit;
}

// POST ?upsert=1 — auto-save client jika nomor belum ada
if ($method === 'POST' && isset($_GET['upsert'])) {
    $body  = json_decode(file_get_contents('php://input'), true) ?: [];
    $phone = trim($body['phone'] ?? '');
    $name  = trim($body['name']  ?? '');
    if (!$phone || !$name) { echo json_encode(['skipped' => true]); exit; }
    $pdo   = getDB();
    $stmt  = $pdo->prepare("SELECT id FROM Clients WHERE phone = ? LIMIT 1");
    $stmt->execute([$phone]);
    if (!$stmt->fetchColumn()) {
        $pdo->prepare("INSERT INTO Clients (name, phone, address, status, createdAt) VALUES (?,?,?,'ACTIVE',NOW())")
            ->execute([$name, $phone, $body['address'] ?? null]);
        notifySSE('clients_changed', []);
    }
    echo json_encode(['success' => true]);
    exit;
}

if ($method !== 'GET') jsonErr('Method not allowed', 405);

$pdo  = getDB();
$q    = trim($_GET['q'] ?? '');
$limit = min((int)($_GET['limit'] ?? 100), 500);

if ($q) {
    $like = '%' . $q . '%';
    $stmt = $pdo->prepare(
        "SELECT id, name, phone, email, address, status, is_reseller, total_nota, total_omset FROM Clients
         WHERE status != 'DELETE' AND (name LIKE ? OR phone LIKE ? OR email LIKE ?)
         ORDER BY name ASC LIMIT $limit"
    );
    $stmt->execute([$like, $like, $like]);
} else {
    $stmt = $pdo->query(
        "SELECT id, name, phone, email, address, status, is_reseller, total_nota, total_omset FROM Clients
         WHERE status != 'DELETE' ORDER BY name ASC LIMIT $limit"
    );
}

echo json_encode(['data' => $stmt->fetchAll()]);
