<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Minta revisi desain (admin → kirim notif ke WA grup desain, status → SVG_TO_DXF)
 * POST /minta-revisi.php
 * Auth: Bearer <admin JWT>
 * Body: { jobOrderId, pesanRevisi }
 */

define('INVOICE_API', 'http://127.0.0.1:5000');

$waConfig      = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_GROUP_DESAIN = $waConfig['grup_desain']  ?? '';
$WA_API_KEY      = $waConfig['wa_api_key']   ?? '';
$WA_BOT_URL      = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) {
    ob_clean(); http_response_code($code);
    echo json_encode(['error' => $msg]); exit;
}
function jsonOk($data) {
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data)); exit;
}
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
function curlPost($url, $data, $headers = []) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['body' => $resp, 'code' => $code];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);
$rawToken = $m[1];

$body         = json_decode(file_get_contents('php://input'), true);
$jobOrderId   = (int)($body['jobOrderId'] ?? 0);
$pesanRevisi  = trim($body['pesanRevisi'] ?? '');
if (!$jobOrderId)  jsonErr('jobOrderId tidak valid');
if (!$pesanRevisi) jsonErr('Pesan revisi wajib diisi');

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    jsonErr('DB error', 500);
}
enforceInternetAccess($pdo, $payload);

$stmt = $pdo->prepare("SELECT id, order_number, customer_name, status, sales_name FROM JobDetails WHERE id = ?");
$stmt->execute([$jobOrderId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Order tidak ditemukan', 404);
$salesName = trim((string)($job['sales_name'] ?? ''));
$salesLabel = $salesName !== '' ? $salesName : '-';
$preferredSession = findWaSessionForSales($pdo, $salesName);

// Simpan catatan revisi sebagai record khusus di DesignSubmissions (notes: "REVISI:...")
$pdo->prepare(
    "INSERT INTO DesignSubmissions (job_order_id, designer_id, revision_num, notes, wa_sent)
     VALUES (?, 0, 0, ?, 0)"
)->execute([$jobOrderId, 'REVISI:' . $pesanRevisi]);

// Kirim notif ke WA grup desain
$waMsg = "🔄 *REVISI DESAIN — {$job['order_number']}*\n";
$waMsg .= "👤 Pelanggan: {$job['customer_name']}\n\n";
$waMsg .= "📝 *Catatan Revisi:*\n{$pesanRevisi}\n\n";
$waMsg .= "_Sales: {$salesLabel}_";

if ($WA_GROUP_DESAIN && $WA_BOT_URL) {
    sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-message', [
        'number'  => $WA_GROUP_DESAIN,
        'message' => $waMsg,
        '_strict_session' => true,
    ], 'Minta revisi ' . $job['order_number'], $preferredSession);
}

// Update status langsung di DB ke SVG_TO_DXF
// (Tidak pakai advance karena PROSES_DESAIN → advance = REVIEW_DESAIN bukan SVG_TO_DXF)
$actor = $payload['name'] ?? $payload['username'] ?? 'system';
$pdo->prepare("UPDATE JobDetails SET status='SVG_TO_DXF', updatedAt=NOW() WHERE id=?")->execute([$jobOrderId]);
try {
    $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt) VALUES (?,?,?,?,?,NOW())")
        ->execute([$jobOrderId, $job['status'] ?? null, 'SVG_TO_DXF', $actor, 'Minta revisi: ' . $pesanRevisi]);
} catch (PDOException $e) { /* non-fatal */ }
notifySSE('job_changed', ['action' => 'status', 'id' => $jobOrderId, 'status' => 'SVG_TO_DXF']);
shopNotifyWaGroupForJob($pdo, $jobOrderId, 'status', [
    'from_status' => $job['status'] ?? '',
    'to_status' => 'SVG_TO_DXF',
    'actor' => $actor,
    'note' => 'Minta revisi: ' . $pesanRevisi,
]);

jsonOk(['message' => 'Permintaan revisi terkirim ke grup desainer. Status → Convert SVG → DXF.']);
