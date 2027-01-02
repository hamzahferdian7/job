<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/Order/NotaPriceGuard.php';
/**
 * POST /send-nota.php  (multipart/form-data)
 * Auth: Bearer JWT
 * Fields: jobId (int), image (file PNG/JPG), onlyIfUnsent (0|1, opsional)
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

/**
 * Caption pelanggan dibuat sengaja ringkas: nama dokumen + nomor JO saja.
 */
function notaCustomerCaption(array $job): string {
    $orderNumber = trim((string)($job['order_number'] ?? ''));
    return "🧾 *Nota Orderan*\n🔖 No. JO: *{$orderNumber}*";
}

/**
 * Cari bukti nota yang sudah pernah diterbitkan oleh handler ini.
 * File lama ikut dibaca agar JO yang pernah dikirim sebelum fitur otomatis aktif
 * tidak menerima nota kedua saat berubah ke status Siap Jemput.
 */
function findPublishedNotaImage(string $orderNumber): ?string {
    $slug = preg_replace('/[^A-Za-z0-9\-]/', '-', $orderNumber);
    if ($slug === '') return null;

    $files = array_merge(
        glob(NOTA_IMG_DIR . '/nota-' . $slug . '-*') ?: [],
        glob(NOTA_IMG_DIR . '/nota-auto-' . $slug . '-*') ?: []
    );
    if (!$files) return null;
    usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));

    foreach ($files as $file) {
        if (is_file($file) && filesize($file) > 0) return $file;
    }
    return null;
}

/**
 * Kunci per JO mencegah dua browser menerbitkan nota otomatis secara bersamaan.
 * Kunci dilepas otomatis ketika request PHP selesai.
 */
function acquireNotaPublishLock(int $jobId) {
    $lockDir = NOTA_IMG_DIR . '/.locks';
    if (!is_dir($lockDir) && !@mkdir($lockDir, 0777, true) && !is_dir($lockDir)) return false;
    @chmod($lockDir, 0777);

    $lockPath = $lockDir . '/job-' . $jobId . '.lock';
    $handle = @fopen($lockPath, 'c');
    if ($handle) @chmod($lockPath, 0666);
    if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) {
        if (is_resource($handle)) fclose($handle);
        return false;
    }
    return $handle;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt) jsonErr('Token tidak valid', 401);

$jobId = (int)($_POST['jobId'] ?? 0);
if (!$jobId) jsonErr('jobId tidak valid');
$onlyIfUnsent = !empty($_POST['onlyIfUnsent']);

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
// Caption: tombol Kirim Nota tetap tersedia meski nota otomatis Siap Jemput dikecualikan.
$notaKind = $onlyIfUnsent ? CUSTOMER_MESSAGE_KIND_NOTA : CUSTOMER_MESSAGE_KIND_NOTA_MANUAL;
if (!customerMessageAllowed($job, $notaKind)) {
    jsonOk([
        'message' => 'Nota otomatis Siap Jemput dilewati untuk Helmi.',
        'skipped' => true,
        'reason' => 'customer_excluded',
    ]);
}
if (!$job['customer_phone']) jsonErr('Nomor HP pelanggan belum diisi', 422);
// Caption: endpoint menolak harga kosong walau permintaan melewati tombol/validasi browser.
$missingPriceRows = \App\Order\NotaPriceGuard::missingPriceRows($job['ukuran_items'] ?? $job['size'] ?? '');
if ($missingPriceRows) {
    jsonErr('Harga baris ' . implode(', ', $missingPriceRows) . ' belum diisi. Lengkapi harga sebelum mengirim Nota.', 422);
}
// Caption: pengiriman nota yang sudah dimulai saat QC tidak gugur bila driver bergerak lebih cepat.
if ($onlyIfUnsent && !in_array((string)($job['status'] ?? ''), ['SIAP_JEMPUT', 'DALAM_PENGANTARAN', 'SELESAI'], true)) {
    jsonErr('Penerbitan nota otomatis hanya boleh setelah pesanan siap.', 409);
}

// Kiriman manual memakai kunci yang sama dengan worker. Kirim ulang manual tetap tersedia.
if (!is_dir(NOTA_IMG_DIR)) @mkdir(NOTA_IMG_DIR, 0777, true);
$publishLock = acquireNotaPublishLock($jobId);
if (!$publishLock) jsonErr('Nota sedang diproses. Periksa riwayat sebelum mengirim ulang.', 409);
if ($onlyIfUnsent) {

    $publishedImage = findPublishedNotaImage((string)$job['order_number']);
    if ($publishedImage) {
        jsonOk([
            'message' => 'Nota ' . $job['order_number'] . ' sebelumnya sudah pernah diterbitkan/dikirim.',
            'skipped' => true,
            'alreadySent' => true,
            'imagePath' => '/designs/nota-images/' . basename($publishedImage),
        ]);
    }
}

if (empty($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
    jsonErr('File gambar tidak ada atau error');
}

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

// Caption WA pelanggan hanya memuat teks yang diminta dan nomor JO.
$caption = notaCustomerCaption($job);

// Kirim gambar ke nomor pelanggan
$imgUrl = $BOT_LOCAL . '/designs/nota-images/' . $fname;
if ($isFallback) {
    // Mode otomatis tetap diarahkan ke pelanggan dan masuk antrean sesi pemilik
    // jika WA offline; jangan bergantung pada sales meneruskan nota manual.
    if ($onlyIfUnsent) {
        $targetSession = $sessionId ?: 'main';
        $queued = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
            'number' => $phone,
            'mediaUrl' => $imgUrl,
            'caption' => $caption,
            '_strict_session' => true,
            '_customer_message_kind' => $notaKind,
        ], 'Nota otomatis pelanggan ' . $job['order_number'], $targetSession);

        if ($queued['ok'] ?? false) {
            jsonOk([
                'message' => 'Nota berhasil dikirim ke pelanggan.',
                'usedSession' => $queued['session'] ?? $targetSession,
                'fallback' => false,
                'manualForward' => false,
                'phone' => $phone,
            ]);
        }
        if ($queued['buffered'] ?? false) {
            jsonOk([
                'message' => 'WA pemilik order sedang offline. Nota sudah masuk antrean pelanggan.',
                'usedSession' => $targetSession,
                'fallback' => false,
                'manualForward' => false,
                'buffered' => true,
                'phone' => $phone,
            ]);
        }

        @unlink($fpath);
        jsonErr('Nota otomatis belum dapat dikirim ke pelanggan.', 502);
    }

    if ($isAdminSales && !$salesPhone) {
        $queued = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
            'number' => $phone,
            'mediaUrl' => $imgUrl,
            'caption' => $caption,
            '_strict_session' => true,
            '_customer_message_kind' => $notaKind,
        ], 'Nota pelanggan ' . $job['order_number'], $sessionId ?: 'main');

        if (($queued['buffered'] ?? false)) {
            jsonOk([
                'message' => 'WA utama/admin sedang offline. Nota belum dikirim; sudah masuk antrian WA.',
                'usedSession' => $sessionId ?: 'main',
                'fallback' => false,
                'manualForward' => false,
                'buffered' => true,
                'phone' => $phone,
            ]);
        }
        if ($onlyIfUnsent) @unlink($fpath);
        jsonErr('WA utama/admin sedang offline. Nota belum dikirim ke pelanggan.', 502);
    }
    if (!$salesPhone) {
        if ($onlyIfUnsent) @unlink($fpath);
        jsonErr('WA sales sedang offline dan nomor WA sales belum terdaftar. Nota belum dikirim ke pelanggan.', 422);
    }
    $salesPhoneNorm = preg_replace('/[^0-9]/', '', $salesPhone);
    if (str_starts_with($salesPhoneNorm, '0')) $salesPhoneNorm = '62' . substr($salesPhoneNorm, 1);
    if (!$salesPhoneNorm) {
        if ($onlyIfUnsent) @unlink($fpath);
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
        '_customer_message_kind' => $notaKind,
    ], 'Handoff nota manual ' . $job['order_number']);

    if (!($handoff['ok'] ?? false) && !($handoff['buffered'] ?? false)) {
        if ($onlyIfUnsent) @unlink($fpath);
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

$send = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
    'number' => $phone,
    'mediaUrl' => $imgUrl,
    'caption' => $caption,
    '_strict_session' => true,
    '_customer_message_kind' => $notaKind,
], 'Nota pelanggan ' . $job['order_number'], $usedSession);

if (($send['ok'] ?? false)) {
    jsonOk([
        'message' => 'Nota berhasil dikirim ke pelanggan.',
        'usedSession' => $send['session'] ?? $usedSession,
        'fallback' => false,
        'manualForward' => false,
        'phone' => $phone,
    ]);
}

if (($send['buffered'] ?? false)) {
    jsonOk([
        'message' => 'Nota belum terkirim; sudah masuk antrian WA.',
        'usedSession' => $usedSession,
        'fallback' => false,
        'manualForward' => false,
        'buffered' => true,
        'phone' => $phone,
    ]);
}

$errMsg = (string)($send['error'] ?? 'WA bot tidak mengembalikan pesan error');
$errCode = (stripos($errMsg, 'Nomor WhatsApp tidak ditemukan/aktif') !== false) ? 422 : 502;
if ($onlyIfUnsent || $errCode === 422) @unlink($fpath);
jsonErr('Gagal kirim WA: ' . substr($errMsg, 0, 200), $errCode);
