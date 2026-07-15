<?php
/**
 * Audio playlist for the approved design gallery.
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function musicErr(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function musicJwt(string $token) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

function musicPerms(array $jwt): array {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [$perms];
    return is_array($perms) ? $perms : [];
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') musicErr('Method not allowed', 405);

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) musicErr('Token tidak ada', 401);
$jwt = musicJwt($m[1]);
if (!$jwt) musicErr('Token tidak valid', 401);

$perms = musicPerms($jwt);
$allowed = in_array('job_admin', $perms, true)
    || in_array('job_finance', $perms, true)
    || (($jwt['role'] ?? '') === 'desainer');
if (!$allowed) musicErr('Akses ditolak', 403);

enforceInternetAccess(getDB(), $jwt);

$audioDir = dirname(__DIR__) . '/audio';
$allowedExt = ['mp3', 'ogg', 'wav', 'm4a', 'aac', 'webm'];
$tracks = [];

foreach (glob($audioDir . '/*') ?: [] as $file) {
    if (!is_file($file)) continue;
    $name = basename($file);
    if ($name === '' || $name[0] === '.') continue;
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) continue;

    $title = pathinfo($name, PATHINFO_FILENAME);
    $tracks[] = [
        'url' => '/audio/' . rawurlencode($name),
        'title' => $title,
        'mtime' => (int)filemtime($file),
        'size' => (int)filesize($file),
    ];
}

usort($tracks, fn($a, $b) => strnatcasecmp($a['title'], $b['title']));

header('Cache-Control: no-store');
echo json_encode(['success' => true, 'tracks' => $tracks, 'count' => count($tracks)]);
