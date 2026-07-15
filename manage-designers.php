<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Kelola DesignerUsers (list, update, delete)
 * Auth: Bearer <admin JWT>
 *
 * GET  ?action=list               → list semua desainer
 * POST {action:update, id, name, username, password} → update (password opsional)
 * POST {action:delete, id}        → hapus desainer
 */


header('Content-Type: application/json');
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
function hasPermission($jwt, string $role): bool {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    return in_array($role, $perms, true);
}

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt) jsonErr('Token tidak valid', 401);
// Hanya admin dashboard
if (($jwt['role'] ?? '') !== 'ADMIN' && !hasPermission($jwt, 'job_admin')) jsonErr('Akses ditolak', 403);

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $jwt);

$method = $_SERVER['REQUEST_METHOD'];
$action = $method === 'GET'
    ? ($_GET['action'] ?? '')
    : (json_decode(file_get_contents('php://input'), true)['action'] ?? '');
$body = $method !== 'GET' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];

// ── list ──────────────────────────────────────────────────────────────────────
if ($method === 'GET' && $action === 'list') {
    $rows = $pdo->query("SELECT id, name, username, plain_password, can_import_dxf, created_at FROM DesignerUsers ORDER BY id")
                ->fetchAll(PDO::FETCH_ASSOC);
    jsonOk(['designers' => $rows]);
}

// ── get (single) ─────────────────────────────────────────────────────────────
if ($method === 'GET' && $action === 'get') {
    $id = (int)($_GET['id'] ?? 0);
    if (!$id) jsonErr('id wajib');
    $stmt = $pdo->prepare("SELECT id, name, username, plain_password, can_import_dxf FROM DesignerUsers WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) jsonErr('Desainer tidak ditemukan', 404);
    // Default password jika belum diubah: username + "123"
    $pw = $row['plain_password'] ?? null;
    jsonOk(['plain_pw' => $pw ?: ($row['username'] . '123'), 'is_default' => !$pw]);
}

// ── update ────────────────────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'update') {
    $id       = (int)($body['id'] ?? 0);
    $name     = trim($body['name']     ?? '');
    $username = trim($body['username'] ?? '');
    $password = trim($body['password'] ?? '');
    $canImportDxf = array_key_exists('can_import_dxf', $body) ? (!empty($body['can_import_dxf']) ? 1 : 0) : null;
    if (!$id || !$name || !$username) jsonErr('id, name, username wajib diisi');

    // Cek username unik (kecuali milik sendiri)
    $ck = $pdo->prepare("SELECT id FROM DesignerUsers WHERE username = ? AND id != ?");
    $ck->execute([$username, $id]);
    if ($ck->fetch()) jsonErr('Username sudah dipakai', 409);

    if ($password) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if ($canImportDxf === null) {
            $pdo->prepare("UPDATE DesignerUsers SET name=?, username=?, password_hash=?, plain_password=? WHERE id=?")
                ->execute([$name, $username, $hash, $password, $id]);
        } else {
            $pdo->prepare("UPDATE DesignerUsers SET name=?, username=?, password_hash=?, plain_password=?, can_import_dxf=? WHERE id=?")
                ->execute([$name, $username, $hash, $password, $canImportDxf, $id]);
        }
    } else {
        if ($canImportDxf === null) {
            $pdo->prepare("UPDATE DesignerUsers SET name=?, username=? WHERE id=?")
                ->execute([$name, $username, $id]);
        } else {
            $pdo->prepare("UPDATE DesignerUsers SET name=?, username=?, can_import_dxf=? WHERE id=?")
                ->execute([$name, $username, $canImportDxf, $id]);
        }
    }
    jsonOk(['updated' => true]);
}

// ── delete ────────────────────────────────────────────────────────────────────
if ($method === 'POST' && $action === 'delete') {
    $id = (int)($body['id'] ?? 0);
    if (!$id) jsonErr('id wajib');
    $pdo->prepare("DELETE FROM DesignerUsers WHERE id=?")->execute([$id]);
    jsonOk(['deleted' => $id]);
}

jsonErr('Action tidak dikenal', 400);
