<?php
/**
 * WA Settings API
 * GET  /wa-settings.php        → return current settings JSON
 * POST /wa-settings.php        → save settings, return updated JSON
 * Header: Authorization: Bearer <token>
 */


header('Content-Type: application/json');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/WhatsApp/DesignerRecipient.php';
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $pad = fn($s) => $s . str_repeat('=', (4 - strlen($s) % 4) % 4);
    $sig = base64_decode(strtr($pad($parts[2]), '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    return hash_equals($expected, $sig) ? json_decode(base64_decode(strtr($pad($parts[1]), '-_', '+/')), true) : false;
}

// Auth
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$jwt = null;
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m) || !($jwt = verifyJwt($m[1], JWT_SECRET))) {
    http_response_code(401); echo json_encode(['error' => 'Unauthorized']); exit;
}
$pdo = getDB();
enforceInternetAccess($pdo, $jwt);

// Load defaults
$defaults = [
    'grup_desain'    => '',   // WA group/number for design team
    // Caption: nomor Joko menjadi default kompatibel untuk instalasi lama;
    // admin dapat menggantinya dengan nomor atau ID grup Desainer BCM.
    'desainer_bcm'   => BCM_DESIGNER_JOKO['number'],
    'grup_produksi'  => '',   // WA group/number for production team
    'grup_shop'      => '',   // WA group/number for web shop order notifications
    'wa_api_key'     => getenv('WA_API_KEY') ?: ($GLOBALS['jobCfg']('WA_API_KEY', '') ?? ''),
    'wa_bot_url'     => 'http://127.0.0.1:3001',
    'base_url'       => 'http://192.168.1.254:3003',
    'send_svg_to_production' => true,
    'openrouter_key' => '',
    'openrouter_model' => 'openai/gpt-4o-mini',
];

$current = $defaults;
if (file_exists(SETTINGS_FILE)) {
    $saved = json_decode(file_get_contents(SETTINGS_FILE), true) ?: [];
    $current = array_merge($defaults, $saved);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Mask api key partially for display
    echo json_encode($current);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    // ─── ACTION: TEST ───────────────────────────────────────────────────────
    if (($body['action'] ?? '') === 'test') {
        $number  = trim($body['number'] ?? $current['grup_desain'] ?? '');
        $botUrl  = rtrim($current['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
        $apiKey  = $current['wa_api_key'] ?? '';
        if (!$number) {
            http_response_code(400);
            echo json_encode(['error' => 'Nomor/ID grup belum diisi']);
            exit;
        }
        $ch = curl_init($botUrl . '/send-message');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'api_key' => $apiKey,
                'number'  => $number,
                'message' => '✅ Test dari Dashboard Barokah CNC. Koneksi WA berhasil!',
            ]),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($err) {
            http_response_code(502);
            echo json_encode(['error' => 'Tidak bisa terhubung ke WA bot: ' . $err]);
        } elseif ($code !== 200) {
            http_response_code(502);
            echo json_encode(['error' => 'WA bot error (' . $code . '): ' . $resp]);
        } else {
            echo json_encode(['success' => true, 'message' => 'Pesan test berhasil dikirim ke ' . $number]);
        }
        exit;
    }

    // ─── ACTION: SAVE ───────────────────────────────────────────────────────
    $allowed = ['grup_desain', 'desainer_bcm', 'grup_produksi', 'grup_shop', 'wa_api_key', 'wa_bot_url', 'base_url', 'openrouter_key', 'openrouter_model'];
    foreach ($allowed as $k) {
        if (isset($body[$k])) {
            $current[$k] = trim($body[$k]);
        }
    }
    if (array_key_exists('send_svg_to_production', $body)) {
        $boolVal = filter_var($body['send_svg_to_production'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $current['send_svg_to_production'] = ($boolVal === null) ? true : $boolVal;
    }

    if (file_put_contents(SETTINGS_FILE, json_encode($current, JSON_PRETTY_PRINT)) === false) {
        http_response_code(500); echo json_encode(['error' => 'Gagal menyimpan pengaturan']); exit;
    }

    echo json_encode(array_merge(['success' => true], $current));
    exit;
}

http_response_code(405); echo json_encode(['error' => 'Method not allowed']);
