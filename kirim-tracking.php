<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Kirim tracking link ke pelanggan via WA
 * POST /kirim-tracking.php
 * Auth: Bearer <admin JWT>
 * Body: { jobId, testMode? }
 *   - testMode: true → send to admin's own WA instead of customer
 * Returns: { success, waUrl?, usedSession, fallback, manualForward, customerPhone }
 */

$waConfig      = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_API_KEY    = $waConfig['wa_api_key']  ?? '';
$WA_BOT_URL    = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
$BASE_URL      = rtrim($waConfig['base_url']   ?? 'https://job.barokahcncmadura.my.id', '/');

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data) { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }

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
$jwtPayload = verifyJwt($m[1], JWT_SECRET);
if (!$jwtPayload) jsonErr('Token tidak valid', 401);

$body     = json_decode(file_get_contents('php://input'), true);
$jobId    = (int)($body['jobId'] ?? 0);
$testMode = (bool)($body['testMode'] ?? false);

if (!$jobId) jsonErr('jobId tidak valid');

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $jwtPayload);

// Get job details
$stmt = $pdo->prepare("SELECT id, public_key, order_number, customer_name, customer_phone, job_name, material_type, bahan_dari, status, deadline, date_in, createdAt, total_price, diskon, dp_amount, is_paid, sales_name, assistant_name FROM JobDetails WHERE id = ? AND status != 'DELETE'");
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job tidak ditemukan', 404);
if (!$job['customer_phone']) jsonErr('Nomor HP pelanggan belum diisi', 422);

// Normalize customer phone
$custPhone = preg_replace('/[^0-9]/', '', $job['customer_phone']);
if (str_starts_with($custPhone, '0')) $custPhone = '62' . substr($custPhone, 1);

// Build tracking URL using public_key
$trackUrl = "{$BASE_URL}/tracking.php?key={$job['public_key']}";

// Format deadline
$months = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
$deadlineFmt = '-';
if ($job['deadline']) {
    $t = strtotime($job['deadline']);
    $deadlineFmt = date('d',$t).' '.$months[(int)date('n',$t)-1].' '.date('Y',$t);
}

// Status label
$statusLabels = [
    'DP_MASUK' => 'DP Diterima', 'PROSES_DESAIN' => 'Proses Desain',
    'REVIEW_DESAIN' => 'Review Desain', 'SVG_TO_DXF' => 'Konversi File',
    'ANTRI_CUTTING' => 'Antri Cutting', 'PROSES_CUTTING' => 'Proses Cutting',
    'FINISHING' => 'Finishing', 'QC' => 'Quality Check',
    'SIAP_JEMPUT' => (($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY' ? 'Siap Diantar' : 'Siap Jemput'),
    'DALAM_PENGANTARAN' => 'Dalam Perjalanan', 'SELESAI' => (($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY' ? 'Sudah Sampai' : 'Selesai')
];
$statusLabel = $statusLabels[$job['status']] ?? $job['status'];

// Build info pembayaran
$total  = (float)($job['total_price'] ?? 0);
$diskon = (float)($job['diskon'] ?? 0);
$dp     = (float)($job['dp_amount'] ?? 0);
$grand  = $total - $diskon;
$sisa   = max(0, $grand - $dp);
$isPaid = (bool)($job['is_paid'] ?? false);

$fmtRp = function($v) { return 'Rp ' . number_format((float)$v, 0, ',', '.'); };

$pembayaranLines = [];
$pembayaranLines[] = "💰 *Total:* {$fmtRp($total)}";
if ($diskon > 0) $pembayaranLines[] = "🏷️ *Diskon:* -{$fmtRp($diskon)}";
$pembayaranLines[] = "💵 *DP:* {$fmtRp($dp)}";
if ($isPaid) {
    $pembayaranLines[] = "✅ *Status:* LUNAS";
} else {
    $pembayaranLines[] = "📌 *Sisa Pelunasan:* {$fmtRp($sisa > 0 ? $sisa : 0)}";
}
$pembayaranStr = implode("\n", $pembayaranLines);

// Build message using template
// Material + bahan dari
$bahanLabel = ['perusahaan' => 'Dari Perusahaan', 'pelanggan' => 'Dari Pelanggan', 'campuran' => 'Campuran'];
$materialStr = ($job['material_type'] ?: '-');
if (!empty($job['bahan_dari'])) {
    $materialStr .= ' — ' . ($bahanLabel[$job['bahan_dari']] ?? $job['bahan_dari']);
}

$message = getMsgTemplate('kirim_tracking', [
    'nama_pelanggan' => $job['customer_name'],
    'nomor_order'    => $job['order_number'],
    'material'       => $materialStr,
    'link_tracking'  => $trackUrl,
    'pembayaran'     => $pembayaranStr,
]);

// Pemilik WA mengikuti sales penanggung jawab nota, bukan history operator pertama.
$creator = trim((string)($job['sales_name'] ?? ''));
try {
    if ($creator === '') {
        $hStmt = $pdo->prepare("SELECT changed_by FROM JobOrderHistories WHERE job_order_id = ? ORDER BY id ASC LIMIT 1");
        $hStmt->execute([$job['id']]);
        $creator = trim((string)($hStmt->fetchColumn() ?: ''));
    }
} catch (PDOException $e) {}

$sessionId = null; $financePhone = null;
if ($creator) {
    $sessionId = findWaSessionForSales($pdo, $creator);
    try {
        if ($sessionId) {
            $fStmt = $pdo->prepare("SELECT session_id, phone FROM WASales WHERE session_id = ? LIMIT 1");
            $fStmt->execute([$sessionId]);
        } else {
            $fStmt = $pdo->prepare(
                "SELECT session_id, phone FROM WASales
                 WHERE user_name = ? OR LOWER(user_name) = LOWER(?)
                    OR ? LIKE CONCAT('%', user_name, '%')
                    OR user_name LIKE CONCAT('%', ?, '%')
                 LIMIT 1"
            );
            $fStmt->execute([$creator, $creator, $creator, $creator]);
        }
        $finRow = $fStmt->fetch(PDO::FETCH_ASSOC);
        if ($finRow) {
            $sessionId = $sessionId ?: $finRow['session_id'];
            $financePhone = $finRow['phone'];
        }
    } catch (PDOException $e) {}
}

// Check session status
$usedSession = 'main'; $isFallback = false;
if ($sessionId) {
    $statusResp = @file_get_contents(
        $WA_BOT_URL . '/sessions/' . urlencode($sessionId) . '/status?api_key=' . urlencode($WA_API_KEY)
    );
    $statusData = $statusResp ? json_decode($statusResp, true) : null;
    if ($statusData && ($statusData['isReady'] ?? false)) { $usedSession = $sessionId; }
    else { $isFallback = true; }
} elseif ($creator) {
    $isFallback = true;
}

// Determine target phone
$targetPhone = $custPhone;
if ($testMode) {
    // Test mode: kirim ke WA user yang sedang login, bukan ke pelanggan
    $myName = $jwtPayload['name'] ?? '';
    $myUser = $jwtPayload['username'] ?? '';
    $myPhone = null;
    try {
        // Coba exact match, lalu partial match (WASales user_name mungkin nama pendek)
        $myStmt = $pdo->prepare("SELECT phone FROM WASales WHERE user_name = ? OR user_name = ? OR ? LIKE CONCAT('%', user_name, '%') OR user_name LIKE CONCAT('%', ?, '%') LIMIT 1");
        $myStmt->execute([$myName, $myUser, $myName, $myUser]);
        $myPhone = $myStmt->fetchColumn() ?: null;
    } catch (PDOException $e) {}
    if ($myPhone) {
        $targetPhone = preg_replace('/[^0-9]/', '', $myPhone);
        if (str_starts_with($targetPhone, '0')) $targetPhone = '62' . substr($targetPhone, 1);
    } else {
        jsonErr('Mode test: WA session Anda belum terdaftar. Pastikan WA Anda terhubung di pengaturan.', 422);
    }
}

if ($isFallback && !$testMode) {
    if (!$financePhone) {
        jsonErr('WA sales sedang offline dan nomor WA sales belum terdaftar. Tracking belum dikirim ke pelanggan.', 422);
    }
    $salesPhone = preg_replace('/[^0-9]/', '', $financePhone);
    if (str_starts_with($salesPhone, '0')) $salesPhone = '62' . substr($salesPhone, 1);
    if (!$salesPhone) {
        jsonErr('Nomor WA sales tidak valid. Tracking belum dikirim ke pelanggan.', 422);
    }

    $manualMsg = "⚠️ *Notifikasi Sistem*\n\nWA kamu sedang tidak terhubung.\n"
        . "Tracking order *BELUM* dikirim otomatis ke pelanggan.\n\n"
        . "Tolong kirim manual pesan tracking ini dari WA kamu sendiri ke:\n"
        . "👤 *{$job['customer_name']}* ({$custPhone})\n"
        . "🧾 *{$job['order_number']}*\n\n"
        . "*Pesan untuk pelanggan:*\n{$message}\n\n"
        . "Silakan hubungkan kembali WA kamu di dashboard.";

    $handoff = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-message', [
        'number' => $salesPhone,
        'message' => $manualMsg,
    ], 'Handoff tracking manual ' . $job['order_number']);

    if (!($handoff['ok'] ?? false) && !($handoff['buffered'] ?? false)) {
        jsonErr('WA sales offline dan tidak ada WA aktif untuk menitipkan tracking. Tracking belum dikirim ke pelanggan.', 502);
    }

    jsonOk([
        'message' => ($handoff['buffered'] ?? false)
            ? 'WA sales offline. Tracking belum dikirim ke pelanggan; instruksi manual disimpan di antrian WA.'
            : 'WA sales offline. Tracking belum dikirim ke pelanggan; instruksi manual sudah dikirim ke sales.',
        'usedSession' => $handoff['session'] ?? '',
        'fallback' => true,
        'manualForward' => true,
        'buffered' => (bool)($handoff['buffered'] ?? false),
        'customerPhone' => $custPhone,
        'salesPhone' => $salesPhone,
        'testMode' => false,
        'trackingUrl' => $trackUrl,
    ]);
}

// Send WA message
$r = curlPost($WA_BOT_URL . '/send-message', [
    'api_key'     => $WA_API_KEY,
    'number'      => $targetPhone,
    'message'     => $message,
    'session'     => $usedSession,
    'fromSession' => $usedSession,
]);

if ($r['code'] !== 200) {
    // Fallback: return WA link for manual send
    $waUrl = 'https://wa.me/' . $targetPhone . '?text=' . rawurlencode($message);
    jsonOk([
        'message' => 'WA Bot tidak tersedia, gunakan link manual.',
        'waUrl' => $waUrl,
        'usedSession' => $usedSession,
        'fallback' => true,
        'customerPhone' => $targetPhone,
        'testMode' => $testMode
    ]);
}

jsonOk([
    'message' => 'Tracking berhasil dikirim' . ($testMode ? ' (TEST ke WA sendiri)' : '') . '.',
    'usedSession' => $usedSession,
    'fallback' => $isFallback,
    'customerPhone' => $targetPhone,
    'testMode' => $testMode,
    'trackingUrl' => $trackUrl
]);
