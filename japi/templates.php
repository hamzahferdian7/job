<?php
/**
 * PDF Templates API
 *
 * GET    /japi/templates/?type=nota  → list templates by type
 * GET    /japi/templates/            → list all templates
 * POST   /japi/templates/            → create custom template (admin only)
 * PUT    /japi/templates/?id=X       → update template (admin only)
 * DELETE /japi/templates/?id=X       → delete custom template (admin only)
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

function requireAuth() {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
    $jwt = verifyJwt($m[1], JWT_SECRET);
    if (!$jwt) jsonErr('Token tidak valid', 401);
    return $jwt;
}

function hasPermission($jwt, array $roles) {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    foreach ($roles as $r) { if (in_array($r, $perms)) return true; }
    return false;
}

$method = $_SERVER['REQUEST_METHOD'];
$jwt    = requireAuth();
$pdo    = getDB();
enforceInternetAccess($pdo, $jwt);
$id     = (int)($_GET['id'] ?? 0);

// ─── GET active templates ─────────────────────────────────────────────────────
if ($method === 'GET' && isset($_GET['active'])) {
    // Ambil semua setting active_tpl_*
    $stmt = $pdo->query("SELECT `key`, `value` FROM Settings WHERE `key` LIKE 'active_tpl_%'");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $result = [];
    foreach ($rows as $r) {
        $tplType = str_replace('active_tpl_', '', $r['key']);
        $result[$tplType] = $r['value'];
    }
    echo json_encode(['data' => $result]);
    exit;
}

// ─── PUT active template ──────────────────────────────────────────────────────
if ($method === 'PUT' && isset($_GET['active'])) {
    if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $tplType = $body['type'] ?? '';
    $tplId   = $body['tpl_id'] ?? '';
    $validKeys = ['nota', 'quotation', 'gambar_teknik', 'checklist_qc', 'surat_jalan'];
    if (!in_array($tplType, $validKeys)) jsonErr('type tidak valid');
    if (!$tplId) jsonErr('tpl_id wajib diisi');

    $key = 'active_tpl_' . $tplType;
    $stmt = $pdo->prepare("SELECT id FROM Settings WHERE `key` = ?");
    $stmt->execute([$key]);
    if ($stmt->fetchColumn()) {
        $pdo->prepare("UPDATE Settings SET `value` = ?, updatedAt = NOW() WHERE `key` = ?")->execute([$tplId, $key]);
    } else {
        $pdo->prepare("INSERT INTO Settings (`key`, `value`, createdAt, updatedAt) VALUES (?, ?, NOW(), NOW())")->execute([$key, $tplId]);
    }
    notifySSE('templates_changed', []);
    echo json_encode(['success' => true, 'type' => $tplType, 'tpl_id' => $tplId]);
    exit;
}

// ─── GET ──────────────────────────────────────────────────────────────────────
if ($method === 'GET') {
    $type = $_GET['type'] ?? null;
    $validTypes = ['sq', 'nota', 'gambar_teknik', 'checklist_qc', 'surat_jalan'];
    if ($type && !in_array($type, $validTypes)) jsonErr('type tidak valid');

    if ($type) {
        $stmt = $pdo->prepare("SELECT * FROM PdfTemplates WHERE type = ? ORDER BY id ASC");
        $stmt->execute([$type]);
    } else {
        $stmt = $pdo->query("SELECT * FROM PdfTemplates ORDER BY type, id ASC");
    }
    echo json_encode(['data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    exit;
}

// ─── POST ─────────────────────────────────────────────────────────────────────
if ($method === 'POST') {
    if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    if (empty($body['type']))    jsonErr('type wajib diisi');
    if (empty($body['name']))    jsonErr('name wajib diisi');
    if (empty($body['content'])) jsonErr('content wajib diisi');
    $validTypes = ['sq', 'nota', 'gambar_teknik', 'checklist_qc', 'surat_jalan'];
    if (!in_array($body['type'], $validTypes)) jsonErr('type tidak valid');

    try {
        $pdo->prepare("INSERT INTO PdfTemplates (type, name, content, is_default) VALUES (?,?,?,0)")
            ->execute([$body['type'], $body['name'], $body['content']]);
        $newId = (int)$pdo->lastInsertId();
        notifySSE('templates_changed', []);
        $stmt  = $pdo->prepare("SELECT * FROM PdfTemplates WHERE id = ? LIMIT 1");
        $stmt->execute([$newId]);
        echo json_encode($stmt->fetch(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        jsonErr('Nama template sudah ada untuk type ini');
    }
    exit;
}

// ─── PUT ──────────────────────────────────────────────────────────────────────
if ($method === 'PUT') {
    if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);
    if (!$id) jsonErr('id wajib ada');
    $stmt = $pdo->prepare("SELECT * FROM PdfTemplates WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $tpl = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$tpl) jsonErr('Template tidak ditemukan', 404);

    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $sets = []; $vals = [];
    if (isset($body['name']))    { $sets[] = 'name = ?';    $vals[] = $body['name']; }
    if (isset($body['content'])) { $sets[] = 'content = ?'; $vals[] = $body['content']; }
    if (!$sets) jsonErr('Tidak ada field yang diupdate');
    $sets[] = 'updatedAt = NOW()';
    $vals[] = $id;
    $pdo->prepare("UPDATE PdfTemplates SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
    notifySSE('templates_changed', []);
    $stmt->execute([$id]);
    echo json_encode($stmt->fetch(PDO::FETCH_ASSOC));
    exit;
}

// ─── DELETE ───────────────────────────────────────────────────────────────────
if ($method === 'DELETE') {
    if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);
    if (!$id) jsonErr('id wajib ada');
    // is_default=1 templates tidak bisa dihapus
    $pdo->prepare("DELETE FROM PdfTemplates WHERE id = ? AND is_default = 0")->execute([$id]);
    notifySSE('templates_changed', []);
    echo json_encode(['success' => true]);
    exit;
}

jsonErr('Method not allowed', 405);
