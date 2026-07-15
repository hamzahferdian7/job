<?php
/**
 * GET  /japi/msg-templates  — Ambil semua template (default merge dengan yang tersimpan)
 * PUT  /japi/msg-templates  — Simpan template yang diedit admin
 *
 * Auth: job_admin only
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data)              { echo json_encode(array_merge(['success' => true], $data)); exit; }

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload  = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

function hasPermission($jwt, array $perms): bool {
    return (bool)array_intersect((array)($jwt['permissions'] ?? []), $perms);
}

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt) jsonErr('Token tidak valid', 401);
if (!hasPermission($jwt, ['job_admin'])) jsonErr('Hanya admin', 403);

$pdo = getDB();
enforceInternetAccess($pdo, $jwt);
$method = $_SERVER['REQUEST_METHOD'];

// ─── GET ─────────────────────────────────────────────────────────────────────
if ($method === 'GET') {
    $defaults = getMsgTemplateDefaults();
    $saved    = [];
    if (file_exists(MSG_TEMPLATES_FILE)) {
        $saved = json_decode(file_get_contents(MSG_TEMPLATES_FILE), true) ?: [];
    }

    $result = [];
    foreach ($defaults as $key => $def) {
        $result[$key] = [
            'label'   => $def['label'],
            'vars'    => $def['vars'],
            'default' => $def['text'],
            'text'    => $saved[$key]['text'] ?? $def['text'],
            'custom'  => isset($saved[$key]['text']),
        ];
    }
    echo json_encode(['success' => true, 'templates' => $result]);
    exit;
}

// ─── PUT ─────────────────────────────────────────────────────────────────────
if ($method === 'PUT') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    // $body['templates'] = { key: { text: '...' }, ... }
    $incoming = $body['templates'] ?? [];
    if (!is_array($incoming) || empty($incoming)) jsonErr('Payload tidak valid');

    $defaults = getMsgTemplateDefaults();
    $saved    = [];
    if (file_exists(MSG_TEMPLATES_FILE)) {
        $saved = json_decode(file_get_contents(MSG_TEMPLATES_FILE), true) ?: [];
    }

    foreach ($incoming as $key => $val) {
        if (!isset($defaults[$key])) continue; // abaikan key tidak dikenal
        $text = trim($val['text'] ?? '');
        if ($text === '' || $text === $defaults[$key]['text']) {
            // reset ke default → hapus dari saved
            unset($saved[$key]);
        } else {
            $saved[$key] = ['text' => $text];
        }
    }

    $json = json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $ok   = file_put_contents(MSG_TEMPLATES_FILE, $json);
    if ($ok === false) {
        // Coba buat dulu dengan touch lalu set permission
        @touch(MSG_TEMPLATES_FILE);
        @chmod(MSG_TEMPLATES_FILE, 0666);
        $ok = file_put_contents(MSG_TEMPLATES_FILE, $json);
    }
    if ($ok === false) jsonErr('Gagal menyimpan file template', 500);

    jsonOk(['message' => 'Template berhasil disimpan.']);
}

jsonErr('Method not allowed', 405);
