<?php
/**
 * POST /tanya-tagihan.php
 * Kirim pertanyaan ke grup produksi: apakah sisa tagihan sudah terbayar?
 * Auth: job_finishing atau job_admin
 * Body: { jobId: int }
 */
require_once __DIR__ . '/db.php';

$waConfig    = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_API_KEY  = $waConfig['wa_api_key']    ?? '';
$WA_BOT_URL  = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
$WA_GRP_PROD = $waConfig['grup_produksi'] ?? '';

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
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload  = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

function curlPost($url, $data) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $resp = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['body' => $resp, 'code' => $code];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$perms = (array)($payload['permissions'] ?? []);
if (!array_intersect($perms, ['job_admin', 'job_finishing'])) jsonErr('Tidak ada izin', 403);

$body  = json_decode(file_get_contents('php://input'), true) ?: [];
$jobId = (int)($body['jobId'] ?? 0);
if (!$jobId) jsonErr('jobId tidak valid');

$pdo  = getDB();
enforceInternetAccess($pdo, $payload);
$stmt = $pdo->prepare(
    "SELECT customer_name, order_number, sales_name, total_price, diskon, dp_amount
     FROM JobDetails WHERE id = ? LIMIT 1"
);
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job tidak ditemukan', 404);

$sisa = (float)($job['total_price'] ?? 0)
      - (float)($job['diskon']      ?? 0)
      - (float)($job['dp_amount']   ?? 0);
if ($sisa <= 0) jsonErr('Tidak ada sisa pembayaran untuk ditanyakan');

function fmtRp($n) { return 'Rp ' . number_format(round($n), 0, ',', '.'); }

$salesName = $job['sales_name']    ?: 'Sales';
$custName  = $job['customer_name'] ?: '-';
$orderNum  = $job['order_number']  ?: '-';
$sisaFmt   = fmtRp($sisa);

$templateKey = $sisa <= 50000 ? 'tanya_tagihan_kecil' : 'tanya_tagihan_besar';
$msg = getMsgTemplate($templateKey, [
    'nama_sales'    => $salesName,
    'nama_pelanggan'=> $custName,
    'nomor_order'   => $orderNum,
    'sisa_tagihan'  => $sisaFmt,
]);

// Cari WA session milik sales (agar pesan tampak dari akun sales bersangkutan)
$usedSession = 'main';
if ($salesName && $salesName !== 'Sales') {
    try {
        $sStmt = $pdo->prepare("SELECT session_id FROM WASales WHERE user_name = ? LIMIT 1");
        $sStmt->execute([$salesName]);
        $sid = $sStmt->fetchColumn();
        if ($sid) {
            $statusResp = @file_get_contents(
                $WA_BOT_URL . '/sessions/' . urlencode($sid) . '/status?api_key=' . urlencode($WA_API_KEY)
            );
            $statusData = $statusResp ? json_decode($statusResp, true) : null;
            if ($statusData && ($statusData['isReady'] ?? false)) {
                $usedSession = $sid;
            }
        }
    } catch (PDOException $e) { /* fallback main */ }
}

if (!$WA_GRP_PROD || !$WA_API_KEY) jsonErr('Konfigurasi WA grup produksi belum diset', 500);

$r = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-message', [
    'number'      => $WA_GRP_PROD,
    'message'     => $msg,
], 'Tanya tagihan ' . $orderNum);

if (!$r['ok'] && !($r['buffered'] ?? false)) jsonErr('Gagal kirim WA: semua session offline', 500);

$resMsg = ($r['buffered'] ?? false) ? 'WA offline — pesan disimpan ke antrian tertunda.' : 'Pertanyaan terkirim ke grup produksi.';
jsonOk(['message' => $resMsg, 'usedSession' => $r['session'] ?? 'buffered', 'buffered' => $r['buffered'] ?? false]);
