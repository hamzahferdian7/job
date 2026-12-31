<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/WhatsApp/DraftSizeAccess.php';
/**
 * Konfirmasi pesanan dijemput → status SELESAI + kirim WA ke grup produksi
 * POST /konfirmasi-jemput.php  (multipart/form-data)
 * Auth: Bearer JWT (job_finishing, job_admin, atau sales pemilik job)
 * Body: jobId (int), platNomor (string), kendaraanPhoto (file, opsional)
 */

define('PLAT_DIR',   __DIR__ . '/designs/plat-photos');

$waConfig      = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_API_KEY    = $waConfig['wa_api_key']    ?? '';
$WA_BOT_URL    = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
$WA_GRP_PROD   = $waConfig['grup_produksi'] ?? '';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data)              { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }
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
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$perms = (array)($payload['permissions'] ?? []);
if (!array_intersect($perms, ['job_admin', 'job_finishing', 'job_finance'])) jsonErr('Tidak ada izin', 403);

$jobId     = (int)($_POST['jobId'] ?? 0);
$platNomor = strtoupper(trim($_POST['platNomor'] ?? ''));
if (!$jobId) jsonErr('jobId tidak valid');

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $payload);
ensureDeliverySchema($pdo);
ensureReviewVoucherSchema($pdo);

$stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job order tidak ditemukan', 404);
if ($job['status'] !== 'SIAP_JEMPUT') jsonErr('Job harus dalam status Siap Dijemput');
if (($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY') jsonErr('Pesanan diantar harus diselesaikan oleh driver dengan foto tiba', 422);

$isAdmin = in_array('job_admin', $perms, true);
$isFinishing = in_array('job_finishing', $perms, true);
$isSales = in_array('job_finance', $perms, true);
$actorName = trim((string)($payload['name'] ?? $payload['username'] ?? ''));
$isOwner = $actorName !== '' && strcasecmp(trim((string)($job['sales_name'] ?? '')), $actorName) === 0;
if (!$isAdmin && !$isFinishing && !($isSales && $isOwner)) {
    jsonErr('Akses ditolak: sales hanya dapat menyelesaikan job miliknya sendiri', 403);
}

$orderSlug = preg_replace('/[^A-Za-z0-9\-]/', '-', $job['order_number']);
if (!is_dir(PLAT_DIR)) @mkdir(PLAT_DIR, 0777, true);

// Simpan foto kendaraan (field 'kendaraanPhoto')
$kendaraanPhotoPath = null;
if (!empty($_FILES['kendaraanPhoto']) && $_FILES['kendaraanPhoto']['error'] === UPLOAD_ERR_OK) {
    $tmpFile  = $_FILES['kendaraanPhoto']['tmp_name'];
    $origName = basename($_FILES['kendaraanPhoto']['name'] ?? 'kendaraan.jpg');
    $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
        $fname = $orderSlug . '-kendaraan-' . date('Ymd-His') . '.' . $ext;
        $fpath = PLAT_DIR . '/' . $fname;
        if (move_uploaded_file($tmpFile, $fpath)) {
            @chmod($fpath, 0644);
            jobStampImageTimestamp($fpath, $job['order_number'] . ' Jemput');
            $kendaraanPhotoPath = '/designs/plat-photos/' . $fname;
        }
    }
}

// Simpan catatan jemput ke JobOrderHistories (non-fatal)
$note = 'Pesanan dijemput';
if ($platNomor) $note .= ' — Plat: ' . $platNomor;
try {
    $pdo->prepare(
        "INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
         VALUES (?, 'SIAP_JEMPUT', 'SELESAI', ?, ?, NOW())"
    )->execute([$jobId, $payload['name'] ?? $payload['username'] ?? 'sistem', $note]);
} catch (PDOException $e) { /* non-fatal */ }

// Update status → SELESAI + simpan foto_kendaraan, plat_nomor
try {
    $pdo->prepare(
        "UPDATE JobDetails SET status='SELESAI', foto_kendaraan=?, plat_nomor=?, updatedAt=NOW() WHERE id=?"
    )->execute([$kendaraanPhotoPath, $platNomor ?: null, $jobId]);
    // Caption: capability download ukuran dikosongkan segera setelah serah-terima selesai.
    draftSizeAccessInvalidate($pdo, $jobId, 'SELESAI');
    notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'SELESAI']);
    enqueueJobIntegrationSync($pdo, $jobId, true, false);
    shopNotifyWaGroupForJob($pdo, $jobId, 'status', [
        'from_status' => 'SIAP_JEMPUT',
        'to_status' => 'SELESAI',
        'actor' => $payload['name'] ?? $payload['username'] ?? 'system',
        'note' => $note,
    ]);
} catch (PDOException $e) {
    jsonErr('Gagal memperbarui status: ' . $e->getMessage(), 500);
}

// Cari session WA sales penanggung jawab nota
$creator = trim((string)($job['sales_name'] ?? ''));
try {
    if ($creator === '') {
        $hStmt = $pdo->prepare(
            "SELECT changed_by FROM JobOrderHistories
             WHERE job_order_id = ? ORDER BY id ASC LIMIT 1"
        );
        $hStmt->execute([$jobId]);
        $creator = $hStmt->fetchColumn() ?: '';
    }
} catch (PDOException $e) { /* lanjut */ }

$preferredSession = findWaSessionForSales($pdo, $creator);
$usedSession  = 'main';
$isFallback   = false;
$salesPhone   = null;
if ($creator) {
    try {
        $fStmt = $pdo->prepare("SELECT phone FROM WASales WHERE user_name = ? OR LOWER(user_name) = LOWER(?) LIMIT 1");
        $fStmt->execute([$creator, $creator]);
        $fRow = $fStmt->fetch(PDO::FETCH_ASSOC);
        if ($fRow) $salesPhone = $fRow['phone'];
    } catch (PDOException $e) { /* lanjut */ }
}

// Kirim foto kendaraan ke grup produksi via WA
$waOk = false;
$extraNotif = ['targets' => [], 'sent' => 0, 'buffered' => 0, 'failed' => 0, 'errors' => []];
$caption = getMsgTemplate('konfirmasi_jemput', [
    'nama_pelanggan' => $job['customer_name'],
    'nomor_order'    => $job['order_number'],
]);
if ($WA_GRP_PROD && $WA_API_KEY) {
    if ($kendaraanPhotoPath) {
        $photoUrl = 'http://127.0.0.1:3003' . $kendaraanPhotoPath;
        $r = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
            'number'      => $WA_GRP_PROD,
            'mediaUrl'    => $photoUrl,
            'caption'     => $caption,
        ], 'Konfirmasi jemput ' . $job['order_number'], $preferredSession);
        $waOk = ($r['ok'] ?? false) || ($r['buffered'] ?? false);
    } else {
        // Tanpa foto → kirim pesan teks saja
        $r = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-message', [
            'number'      => $WA_GRP_PROD,
            'message'     => $caption,
        ], 'Konfirmasi jemput ' . $job['order_number'], $preferredSession);
        $waOk = ($r['ok'] ?? false) || ($r['buffered'] ?? false);
    }
    if (!empty($r['session'])) $usedSession = $r['session'];
    $isFallback = $preferredSession && (!$usedSession || $usedSession !== $preferredSession);
}

if ($WA_API_KEY && $WA_BOT_URL) {
    if ($kendaraanPhotoPath) {
        $extraNotif = shopSendWaToNotifyTargets($pdo, $jobId, $WA_BOT_URL, $WA_API_KEY, '/send-media', [
            'mediaUrl' => 'http://127.0.0.1:3003' . $kendaraanPhotoPath,
            'caption' => $caption,
        ], 'Notif tambahan dijemput ' . $job['order_number'], $preferredSession);
    } else {
        $extraNotif = shopSendWaToNotifyTargets($pdo, $jobId, $WA_BOT_URL, $WA_API_KEY, '/send-message', [
            'message' => $caption,
        ], 'Notif tambahan dijemput ' . $job['order_number'], $preferredSession);
    }
}

// Caption keamanan: promo pelanggan hanya berjalan setelah mode produksi diaktifkan; mode tes tidak pernah memakai nomor nota.
$custPhone = ReviewVoucherService::normalizePhone($job['customer_phone'] ?? '');
$reviewVoucherService = new ReviewVoucherService($pdo);
$reviewLive = ReviewVoucherService::liveSendingEnabled($pdo);
$alreadyHasVoucher = $reviewVoucherService->customerAlreadyHasVoucher($custPhone);
$reviewAllowed = customerMessageAllowed($job, CUSTOMER_MESSAGE_KIND_REVIEW, $pdo);
$reviewWa = [
    'ok' => false,
    'buffered' => false,
    'skipped' => true,
    'mode' => $reviewLive ? 'live' : 'test',
    'reason' => !$reviewAllowed ? 'customer_excluded' : ($alreadyHasVoucher ? 'voucher_exists' : ($reviewLive ? 'wa_unavailable' : 'test_mode')),
    'messages' => [],
];
if ($reviewAllowed && $reviewLive && !$alreadyHasVoucher && $custPhone && $WA_API_KEY && $WA_BOT_URL) {
    $reviewMessages = ReviewVoucherService::completionMessages(
        $job,
        getRawMsgTemplate('ulasan_selesai_pelanggan'),
        getRawMsgTemplate('voucher_ulasan_pelanggan')
    );
    $results = [];
    foreach ($reviewMessages as $index => $reviewMessage) {
        $results[] = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-message', [
            'number' => $custPhone,
            'message' => $reviewMessage,
            '_preferred_session' => $preferredSession,
            '_strict_session' => true,
            '_customer_message_kind' => CUSTOMER_MESSAGE_KIND_REVIEW,
        ], 'Pesan ulasan ' . ($index + 1) . ' ' . $job['order_number'], $preferredSession);
    }
    $reviewWa = [
        'ok' => count($results) === 2 && !array_filter($results, static fn(array $item): bool => empty($item['ok'])),
        'buffered' => (bool)array_filter($results, static fn(array $item): bool => !empty($item['buffered'])),
        'skipped' => false,
        'mode' => 'live',
        'reason' => null,
        'messages' => $results,
    ];
}

// Jika fallback → notif ke sales bahwa WA-nya offline
if ($isFallback && $salesPhone) {
    $notifMsg = "⚠️ *Notifikasi Sistem*\n\nWA kamu sedang tidak terhubung.\n"
        . "Notifikasi pesanan selesai sudah dikirim via WA aktif.\n\n"
        . "👤 *{$job['customer_name']}* ({$custPhone})\n🧾 *{$job['order_number']}*\n\n"
        . "Silakan hubungkan kembali WA kamu di dashboard.";
    curlPost($WA_BOT_URL . '/send-message', ['api_key' => $WA_API_KEY, 'number' => $salesPhone, 'message' => $notifMsg]);
}

// Notif ke pelanggan sudah dipindahkan ke upload-qc-photo.php (saat QC → SIAP_JEMPUT)

jsonOk([
    'message'            => 'Pesanan selesai! Status → Selesai.',
    'platNomor'          => $platNomor,
    'kendaraanPhotoPath' => $kendaraanPhotoPath,
    'wa_sent'            => $waOk,
    'reviewWa'           => $reviewWa,
    'usedSession'        => $usedSession,
    'extraNotif'         => $extraNotif,
]);
