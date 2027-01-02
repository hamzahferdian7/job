<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/WhatsApp/SqDeliveryResult.php';
/**
 * POST /send-sq.php  (multipart/form-data)
 * Auth: Bearer JWT
 * Fields: sqId (int), image (file PNG/JPG)
 * Flow: simpan gambar → kirim via WA bot ke nomor pelanggan
 */

define('SQ_IMG_DIR', __DIR__ . '/designs/sq-images');

$waConfig   = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_API_KEY = $waConfig['wa_api_key']  ?? '';
$WA_BOT_URL = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
$BASE_URL   = rtrim($waConfig['base_url'] ?? 'https://job.barokahcncmadura.my.id', '/');
$BOT_LOCAL  = 'http://127.0.0.1:3003';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data = [])         { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }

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

function uploadedImageExt($tmpPath) {
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: '';
    return match ($mime) {
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        default      => jsonErr('Format gambar tidak didukung: ' . $mime, 422),
    };
}

function curlPost($url, $data) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['body' => $resp, 'code' => $code];
}

function dashboardUserHasPermission(PDO $pdo, string $name, string $permission): bool {
    $name = trim($name);
    if ($name === '') return false;

    $uStmt = $pdo->prepare("SELECT permissions FROM DashboardUsers WHERE name = ? OR username = ? LIMIT 1");
    $uStmt->execute([$name, $name]);
    $permsRaw = (string)($uStmt->fetchColumn() ?: '');
    if ($permsRaw === '') return false;

    $perms = json_decode($permsRaw, true);
    if (is_array($perms)) return in_array($permission, $perms, true);
    return str_contains($permsRaw, $permission);
}

function findWaSalesSession(PDO $pdo, string $salesName): ?array {
    $salesName = trim($salesName);
    if ($salesName === '') return null;

    if (dashboardUserHasPermission($pdo, $salesName, 'job_admin')) {
        return ['session_id' => 'main', 'phone' => null];
    }

    $stmt = $pdo->prepare(
        "SELECT session_id, phone
         FROM WASales
         WHERE user_name = ?
            OR LOWER(user_name) = LOWER(?)
            OR session_id = ?
            OR LOWER(session_id) = LOWER(?)
            OR label = ?
            OR LOWER(label) = LOWER(?)
         LIMIT 1"
    );
    $stmt->execute([$salesName, $salesName, $salesName, $salesName, $salesName, $salesName]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) return $row;

    $target = normalizeWaSalesName($salesName);
    if ($target === '') return null;

    $rows = $pdo->query(
        "SELECT session_id, user_name, label, phone
         FROM WASales
         WHERE session_id IS NOT NULL AND session_id != ''
         ORDER BY id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $names = [
            normalizeWaSalesName($row['user_name'] ?? ''),
            normalizeWaSalesName($row['label'] ?? ''),
            normalizeWaSalesName($row['session_id'] ?? ''),
        ];
        if (in_array($target, array_filter($names), true)) return $row;
    }

    return null;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt) jsonErr('Token tidak valid', 401);

$sqId = (int)($_POST['sqId'] ?? 0);
if (!$sqId) jsonErr('sqId tidak valid');
if (empty($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) jsonErr('File gambar tidak ada atau error');

// Ambil data SQ
try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $jwt);

$stmt = $pdo->prepare("SELECT * FROM SalesQuotations WHERE id = ? LIMIT 1");
$stmt->execute([$sqId]);
$sq = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$sq) jsonErr('SQ tidak ditemukan', 404);
if (!$sq['customer_phone']) jsonErr('Nomor HP pelanggan belum diisi di surat penawaran', 422);

// Normalkan nomor HP
$phone = preg_replace('/[^0-9]/', '', $sq['customer_phone']);
if (str_starts_with($phone, '0')) $phone = '62' . substr($phone, 1);

// Simpan gambar
if (!is_dir(SQ_IMG_DIR)) @mkdir(SQ_IMG_DIR, 0777, true);
$ext = uploadedImageExt($_FILES['image']['tmp_name']);
$fname = 'sq-' . date('Ymd-His') . '-' . substr(uniqid(), -5) . '.' . $ext;
$fpath = SQ_IMG_DIR . '/' . $fname;
if (!move_uploaded_file($_FILES['image']['tmp_name'], $fpath)) jsonErr('Gagal menyimpan gambar', 500);
@chmod($fpath, 0644);

// Tentukan WA pengirim. Jika SQ dibuat asisten, WA mengikuti sales yang dilayani.
$salesName = trim((string)($sq['sales_name'] ?? ''));
$assistForSales = trim((string)($sq['assist_for_sales'] ?? ''));
$isAsistenSales = false;
$isAdminSales = false;
if ($salesName !== '') {
    $isAsistenSales = dashboardUserHasPermission($pdo, $salesName, 'job_asisten_sales');
}

$waOwnerName = $isAsistenSales ? $assistForSales : $salesName;
if ($isAsistenSales && $waOwnerName === '') {
    @unlink($fpath);
    jsonErr('Sales tujuan asisten belum diisi. Surat penawaran belum dikirim ke pelanggan.', 422);
}
if ($waOwnerName !== '') {
    $isAdminSales = dashboardUserHasPermission($pdo, $waOwnerName, 'job_admin');
}

$sessionId = null; $salesPhone = null;
if ($waOwnerName !== '') {
    $sRow = findWaSalesSession($pdo, $waOwnerName);
    if ($sRow) { $sessionId = $sRow['session_id']; $salesPhone = $sRow['phone']; }
}

$usedSession = 'main';
$isFallback  = false;
if ($sessionId) {
    $statusResp = @file_get_contents(
        $WA_BOT_URL . '/sessions/' . urlencode($sessionId) . '/status?api_key=' . urlencode($WA_API_KEY)
    );
    $statusData = $statusResp ? json_decode($statusResp, true) : null;
    if ($statusData && ($statusData['isReady'] ?? false)) {
        $usedSession = $sessionId;
    } else {
        $isFallback = true;
    }
} elseif ($waOwnerName !== '') {
    $isFallback = true;
}

// Buat caption dari template
$grand = (float)$sq['total_price'] - (float)($sq['diskon'] ?? 0);
$grandFmt = 'Rp ' . number_format($grand, 0, ',', '.');
$caption = getMsgTemplate('kirim_sq', [
    'nomor_sq'         => $sq['quote_number'],
    'nama_pelanggan'   => $sq['customer_name'],
    'total_penawaran'  => $grandFmt,
]);

// Pisahkan teks pembayaran agar pelanggan mudah membuka tautan dari chat.
require_once __DIR__.'/app/Order/SqPaymentLink.php';
try {
    $link = SqPaymentLink::url($pdo, $sqId, $sq);
} catch (Throwable $error) {
    @unlink($fpath);
    jsonErr('Tautan pembayaran belum siap. Muat ulang penawaran sebelum mengirim.', 409);
}
$paymentText = $link ? "*Pembayaran QRIS · {$sq['quote_number']}*\nPilih nominal dari DP 50% hingga lunas.\n".$link : null;
$sendPayment = static fn(array $payload) => curlPost($WA_BOT_URL.'/send-message', ['api_key'=>$WA_API_KEY] + $payload);

// Kirim gambar ke nomor pelanggan
$imgUrl = $BOT_LOCAL . '/designs/sq-images/' . $fname;
if ($isFallback) {
    if ($isAdminSales && !$salesPhone) {
        $isFallback = false;
        $usedSession = 'main';
    }
}

if ($isFallback) {
    if ($isAdminSales && !$salesPhone) {
        jsonErr('WA utama/admin sedang offline. Surat penawaran belum dikirim ke pelanggan.', 502);
    }
    if (!$salesPhone) {
        jsonErr('WA sales sedang offline dan nomor WA sales belum terdaftar. Surat penawaran belum dikirim ke pelanggan.', 422);
    }
    $salesPhoneNorm = preg_replace('/[^0-9]/', '', $salesPhone);
    if (str_starts_with($salesPhoneNorm, '0')) $salesPhoneNorm = '62' . substr($salesPhoneNorm, 1);
    if (!$salesPhoneNorm) {
        jsonErr('Nomor WA sales tidak valid. Surat penawaran belum dikirim ke pelanggan.', 422);
    }

    $publicImgUrl = $BASE_URL . '/designs/sq-images/' . $fname;
    $manualCaption = "⚠️ *Notifikasi Sistem*\n\nWA kamu sedang tidak terhubung.\n"
        . "Surat penawaran *BELUM* dikirim otomatis ke pelanggan.\n\n"
        . "Tolong kirim manual surat penawaran ini dari WA kamu sendiri ke:\n"
        . "👤 *{$sq['customer_name']}* ({$phone})\n"
        . "🧾 *{$sq['quote_number']}*\n\n"
        . "*Caption untuk pelanggan:*\n{$caption}\n\n"
        . "Link surat penawaran: {$publicImgUrl}\n\n"
        . "Silakan hubungkan kembali WA kamu di dashboard.";

    $handoff = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
        'number'   => $salesPhoneNorm,
        'mediaUrl' => $imgUrl,
        'caption'  => $manualCaption,
    ], 'Handoff SQ manual ' . $sq['quote_number']);

    if (!($handoff['ok'] ?? false) && !($handoff['buffered'] ?? false)) {
        jsonErr('WA sales offline dan tidak ada WA aktif untuk menitipkan surat penawaran. Surat penawaran belum dikirim ke pelanggan.', 502);
    }

    // Titipan hanya menuju nomor sales yang menerima gambar, tanpa berpindah sesi.
    $paymentState = waSqPaymentState(['state'=>($handoff['buffered'] ?? false) ? 'queued' : 'sent'],
        $paymentText, $salesPhoneNorm, $handoff['session'] ?? '', $sendPayment);
    jsonOk([
        'paymentWarning' => $paymentState === 'failed',
        'message' => $paymentState === 'failed'
            ? 'RAB dititipkan untuk diteruskan manual. Pesan QRIS belum terkonfirmasi. Periksa chat sales.'
            : (($handoff['buffered'] ?? false)
            ? 'WA sales offline. Surat penawaran belum dikirim ke pelanggan; instruksi manual disimpan di antrian WA.'
            : 'WA sales offline. Surat penawaran belum dikirim ke pelanggan; instruksi manual sudah dikirim ke sales.'),
        'usedSession' => $handoff['session'] ?? '',
        'fallback' => true,
        'manualForward' => true,
        'buffered' => (bool)($handoff['buffered'] ?? false),
        'phone' => $phone,
        'salesPhone' => $salesPhoneNorm,
    ]);
}

$r = curlPost($WA_BOT_URL . '/send-media', [
    'api_key'     => $WA_API_KEY,
    'number'      => $phone,
    'mediaUrl'    => $imgUrl,
    'caption'     => $caption,
    'session'     => $usedSession,
    'fromSession' => $usedSession,
]);

$sendBody = json_decode((string)$r['body'], true);
$delivery = waSqDeliveryResult((int)$r['code'], is_array($sendBody) ? $sendBody : [], $usedSession);
// Tombol hanya untuk pelanggan langsung. Titipan manual tetap memakai tautan yang bisa diteruskan.
$sendCustomerPayment = static fn(array $payload) => $sendPayment($payload + [
    'sqQrisCode' => $link ? basename($link) : null,
    'sqQrisTotal' => (int)$grand,
]);
$paymentState = waSqPaymentState($delivery, $paymentText, $phone, $usedSession, $sendCustomerPayment);
if ($delivery['state'] === 'queued') {
    jsonOk([
        'paymentWarning' => $paymentState === 'failed',
        'message' => $paymentState === 'failed' ? 'RAB masuk antrean. Pesan QRIS belum terkonfirmasi. Periksa chat pengirim.'
            : 'WA sedang tertunda. Surat penawaran disimpan di antrean WA dan akan dikirim otomatis.',
        'usedSession' => $usedSession,
        'fallback' => false,
        'manualForward' => false,
        'buffered' => true,
        'queueId' => is_array($sendBody) ? ($sendBody['queueId'] ?? null) : null,
        'phone' => $phone,
    ]);
}

if ($delivery['state'] === 'failed') {
    @unlink($fpath); // bersihkan file jika gagal kirim
    jsonErr($delivery['message'], $delivery['status']);
}

$message = match ($paymentState) {
    'failed' => 'RAB terkirim. Pesan QRIS belum terkonfirmasi. Periksa chat pengirim.',
    'queued' => 'RAB terkirim. Pesan QRIS masuk antrean.',
    default => 'Surat penawaran berhasil dikirim ke pelanggan.',
};
jsonOk(['message' => $message, 'paymentWarning' => $paymentState === 'failed', 'buffered' => $paymentState === 'queued', 'usedSession' => $usedSession, 'fallback' => false, 'manualForward' => false, 'phone' => $phone]);
