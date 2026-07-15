<?php
/**
 * Changelog / Log Pembaruan API
 *
 * GET  /japi/changelog.php       → list semua log (authenticated)
 * POST /japi/changelog.php       → tambah log (admin only)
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

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$pdo = getDB();
enforceInternetAccess($pdo, $payload);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $rows = $pdo->query("SELECT * FROM LogUpdate ORDER BY created_at DESC")->fetchAll();
    echo json_encode($rows);
    exit;
}

if ($method === 'POST') {
    if (($payload['role'] ?? '') !== 'job_admin') jsonErr('Hanya admin', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $version     = trim($body['version']     ?? '');
    $title       = trim($body['title']       ?? '');
    $description = trim($body['description'] ?? '');
    if (!$version || !$title) jsonErr('version dan title wajib diisi');

    $stmt = $pdo->prepare("INSERT INTO LogUpdate (version, title, description, created_at) VALUES (?, ?, ?, NOW())");
    $stmt->execute([$version, $title, $description]);
    notifySSE('changelog_changed', []);
    echo json_encode(['success' => true, 'id' => $pdo->lastInsertId()]);
    exit;
}

jsonErr('Method not allowed', 405);
