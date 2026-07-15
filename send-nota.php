<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * POST /send-nota.php  (multipart/form-data)
 * Auth: Bearer JWT
 * Fields: jobId (int), image (file PNG/JPG)
 * Flow: simpan gambar nota → kirim via WA bot ke nomor pelanggan
 */

define('NOTA_IMG_DIR', __DIR__ . '/designs/nota-images');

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

function waErrorMessage($body): string {
    $text = (string)($body ?? '');
    $json = json_decode($text, true);
    if (is_array($json)) {
        $msg = $json['error'] ?? $json['message'] ?? '';
        if ($msg) return (string)$msg;
    }
    $clean = trim(preg_replace('/\s+/', ' ', strip_tags($text)));
    if (stripos($clean, 'cloudflare') !== false || stripos($clean, 'bad gateway') !== false) {
        return 'Server file gambar sedang tidak bisa diakses (502 Bad Gateway). Coba ulang beberapa detik lagi.';
    }
    return $clean ?: 'WA bot tidak mengembalikan pesan error';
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
    if (in_array(normalizeWaSalesName($salesName), ['webshop', 'shop', 'onlinestore'], true)) {
        return ['session_id' => 'main', 'phone' => null];
    }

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

$jobId = (int)($_POST['jobId'] ?? 0);
if (!$jobId) jsonErr('jobId tidak valid');
if (empty($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) jsonErr('File gambar tidak ada atau error');

// Ambil data job
try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $jwt);

$stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? AND status != 'DELETE' LIMIT 1");
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job tidak ditemukan', 404);
if (!$job['customer_phone']) jsonErr('Nomor HP pelanggan belum diisi', 422);

// Normalkan nomor HP
$phone = preg_replace('/[^0-9]/', '', $job['customer_phone']);
if (str_starts_with($phone, '0')) $phone = '62' . substr($phone, 1);

// Simpan gambar
if (!is_dir(NOTA_IMG_DIR)) @mkdir(NOTA_IMG_DIR, 0777, true);
$ext = uploadedImageExt($_FILES['image']['tmp_name']);
$fname = 'nota-' . preg_replace('/[^A-Za-z0-9\-]/', '-', $job['order_number']) . '-' . date('Ymd-His') . '.' . $ext;
$fpath = NOTA_IMG_DIR . '/' . $fname;
if (!move_uploaded_file($_FILES['image']['tmp_name'], $fpath)) jsonErr('Gagal menyimpan gambar', 500);
@chmod($fpath, 0644);

// Cari WA session sales. Jika nota berasal dari asisten, WA mengikuti sales yang dilayani.
$salesName = trim((string)($job['sales_name'] ?? ''));
$assistantName = trim((string)($job['assistant_name'] ?? ''));
$assistForSales = '';
try {
    $sqStmt = $pdo->prepare("SELECT assist_for_sales FROM SalesQuotations WHERE converted_jo_id = ? AND status != 'DELETE' ORDER BY updatedAt DESC, id DESC LIMIT 1");
    $sqStmt->execute([$jobId]);
    $assistForSales = trim((string)($sqStmt->fetchColumn() ?: ''));
} catch (Throwable $e) {
    $assistForSales = '';
}
$sessionId = null; $salesPhone = null;

$isAsistenSales = false;
$isAdminSales = false;
if ($salesName) {
    $isAsistenSales = dashboardUserHasPermission($pdo, $salesName, 'job_asisten_sales');
}

$waOwnerName = $isAsistenSales ? $assistForSales : $salesName;
if ($isAsistenSales && $waOwnerName === '' && $assistantName !== '' && !dashboardUserHasPermission($pdo, $assistantName, 'job_asisten_sales')) {
    $waOwnerName = $assistantName;
}
if ($isAsistenSales && $waOwnerName === '') {
    @unlink($fpath);
    jsonErr('Sales tujuan asisten belum ditemukan. Nota belum dikirim ke pelanggan.', 422);
}
if ($waOwnerName !== '') {
    $isAdminSales = dashboardUserHasPermission($pdo, $waOwnerName, 'job_admin');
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

// Buat caption
$total  = (float)($job['total_price'] ?? 0);
$diskon = (float)($job['diskon'] ?? 0);
$dp     = (float)($job['dp_amount'] ?? 0);
$grand  = $total - $diskon;
$sisa   = max(0, $grand - $dp);
$fmtRp  = function($v) { return 'Rp ' . number_format((float)$v, 0, ',', '.'); };

$caption = getMsgTemplate('kirim_nota', [
    'nomor_order'      => $job['order_number'],
    'nama_pelanggan'   => $job['customer_name'],
    'total_harga'      => $fmtRp($total),
    'dp'               => $fmtRp($dp),
    'sisa_tagihan'     => $job['is_paid'] ? 'LUNAS' : $fmtRp($sisa),
    'deadline'         => $job['deadline'] ?? '-',
    'material'         => $job['material_type'] ?? '-',
]);

// Kirim gambar ke nomor pelanggan
$imgUrl = $BOT_LOCAL . '/designs/nota-images/' . $fname;
if ($isFallback) {
    if ($isAdminSales && !$salesPhone) {
        jsonErr('WA utama/admin sedang offline. Nota belum dikirim ke pelanggan.', 502);
    }
    if (!$salesPhone) {
        jsonErr('WA sales sedang offline dan nomor WA sales belum terdaftar. Nota belum dikirim ke pelanggan.', 422);
    }
    $salesPhoneNorm = preg_replace('/[^0-9]/', '', $salesPhone);
    if (str_starts_with($salesPhoneNorm, '0')) $salesPhoneNorm = '62' . substr($salesPhoneNorm, 1);
    if (!$salesPhoneNorm) {
        jsonErr('Nomor WA sales tidak valid. Nota belum dikirim ke pelanggan.', 422);
    }

    $publicImgUrl = $BASE_URL . '/designs/nota-images/' . $fname;
    $manualCaption = "⚠️ *Notifikasi Sistem*\n\nWA kamu sedang tidak terhubung.\n"
        . "Nota *BELUM* dikirim otomatis ke pelanggan.\n\n"
        . "Tolong kirim manual nota ini dari WA kamu sendiri ke:\n"
        . "👤 *{$job['customer_name']}* ({$phone})\n"
        . "🧾 *{$job['order_number']}*\n\n"
        . "*Caption untuk pelanggan:*\n{$caption}\n\n"
        . "Link nota: {$publicImgUrl}\n\n"
        . "Silakan hubungkan kembali WA kamu di dashboard.";

    $handoff = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
        'number'   => $salesPhoneNorm,
        'mediaUrl' => $imgUrl,
        'caption'  => $manualCaption,
    ], 'Handoff nota manual ' . $job['order_number']);

    if (!($handoff['ok'] ?? false) && !($handoff['buffered'] ?? false)) {
        jsonErr('WA sales offline dan tidak ada WA aktif untuk menitipkan nota. Nota belum dikirim ke pelanggan.', 502);
    }

    jsonOk([
        'message' => ($handoff['buffered'] ?? false)
            ? 'WA sales offline. Nota belum dikirim ke pelanggan; instruksi manual disimpan di antrian WA.'
            : 'WA sales offline. Nota belum dikirim ke pelanggan; instruksi manual sudah dikirim ke sales.',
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

if ($r['code'] !== 200) {
    @unlink($fpath);
    $errMsg = waErrorMessage($r['body']);
    $errCode = (stripos($errMsg, 'Nomor WhatsApp tidak ditemukan/aktif') !== false) ? 422 : 502;
    jsonErr('Gagal kirim WA: ' . substr($errMsg, 0, 200), $errCode);
}

jsonOk(['message' => 'Nota berhasil dikirim ke pelanggan.', 'usedSession' => $usedSession, 'fallback' => false, 'manualForward' => false, 'phone' => $phone]);
