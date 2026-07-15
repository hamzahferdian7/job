<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/japi/tiktok-lib.php';
/**
 * Upload foto produk selesai QC → kirim ke grup produksi via WA → status SIAP_JEMPUT
 * POST /upload-qc-photo.php  (multipart/form-data)
 * Auth: Bearer JWT (job_finishing atau job_admin)
 * Body: jobId (int), photo (file upload)
 *
 * WA dikirim menggunakan session WA milik pembuat nota (WASales).
 * Jika session sales tidak tersedia, kiriman grup boleh memakai WA aktif.
 * Notif pelanggan tidak memakai fallback ke sales lain; dititipkan ke sales untuk kirim manual.
 */

define('PHOTO_DIR',  __DIR__ . '/designs/qc-photos');

$waConfig      = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_API_KEY    = $waConfig['wa_api_key']    ?? '';
$WA_BOT_URL    = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
$WA_GRP_PROD   = $waConfig['grup_produksi'] ?? '';
$BASE_URL      = rtrim($waConfig['base_url'] ?? 'https://job.barokahcncmadura.my.id', '/');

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
function enqueuePendingWa(PDO $pdo, string $endpoint, array $payload, string $context, string $lastError = ''): bool {
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO WaPendingMessages (endpoint, payload, context, last_error) VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$endpoint, json_encode($payload), $context, $lastError ?: 'Menunggu sesi WA terhubung']);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$perms = (array)($payload['permissions'] ?? []);
if (!array_intersect($perms, ['job_admin', 'job_finishing'])) jsonErr('Tidak ada izin', 403);

$jobId = (int)($_POST['jobId'] ?? 0);
if (!$jobId) jsonErr('jobId tidak valid');

$skipPhoto = !empty($_POST['skipPhoto']);
$isAdmin   = in_array('job_admin', $perms);

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $payload);

// Ambil data job
$stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job order tidak ditemukan', 404);
if ($job['status'] !== 'QC') jsonErr('Job harus dalam status QC untuk upload foto');

$photoRelPath = null;

if ($skipPhoto) {
    // Admin skip mode: gunakan foto yang sudah ada
    if (!$isAdmin) jsonErr('Hanya admin yang bisa melewati upload foto', 403);
    if (empty($job['foto_qc'])) jsonErr('Tidak ada foto QC sebelumnya');
    $photoRelPath = $job['foto_qc'];
} else {
    // Normal mode: upload foto baru
    if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
        jsonErr('Foto tidak valid atau tidak ada');
    }
    $tmpFile  = $_FILES['photo']['tmp_name'];
    $origName = basename($_FILES['photo']['name'] ?? 'photo.jpg');
    $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) jsonErr('Format foto tidak valid');

    // Simpan foto
    if (!is_dir(PHOTO_DIR)) @mkdir(PHOTO_DIR, 0777, true);
    $orderSlug = preg_replace('/[^A-Za-z0-9\-]/', '-', $job['order_number']);
    $fname     = $orderSlug . '-qc-' . date('Ymd-His') . '.' . $ext;
    $fpath     = PHOTO_DIR . '/' . $fname;
    if (!move_uploaded_file($tmpFile, $fpath)) jsonErr('Gagal menyimpan foto');
    @chmod($fpath, 0644);
    $photoRelPath = '/designs/qc-photos/' . $fname;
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
$isFallback   = false;
$usedSession  = $preferredSession ?: 'main';
$salesPhone   = null;
if ($creator) {
    try {
        if ($preferredSession) {
            $fStmt = $pdo->prepare("SELECT phone FROM WASales WHERE session_id = ? LIMIT 1");
            $fStmt->execute([$preferredSession]);
        } else {
            $fStmt = $pdo->prepare(
                "SELECT phone FROM WASales
                 WHERE user_name = ? OR LOWER(user_name) = LOWER(?)
                    OR ? LIKE CONCAT('%', user_name, '%')
                    OR user_name LIKE CONCAT('%', ?, '%')
                 LIMIT 1"
            );
            $fStmt->execute([$creator, $creator, $creator, $creator]);
        }
        $fRow = $fStmt->fetch(PDO::FETCH_ASSOC);
        if ($fRow) $salesPhone = $fRow['phone'];
    } catch (PDOException $e) { /* lanjut */ }
}

// Buat caption
$months = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
$deadlineFmt = '';
if ($job['deadline']) {
    $t = strtotime($job['deadline']);
    $deadlineFmt = date('d', $t) . ' ' . $months[(int)date('n',$t)-1] . ' ' . date('Y',$t);
}
$qcSizeData  = json_decode($job['ukuran_items'] ?? '{}', true) ?: [];
$qcFirstItem = $qcSizeData['items'][0] ?? [];
$qcTebal     = isset($qcFirstItem['tebal']) && $qcFirstItem['tebal'] > 0
               ? rtrim(rtrim(number_format((float)$qcFirstItem['tebal'], 2, '.', ''), '0'), '.') . 'mm' : '';
$material = trim(($job['material_type'] ?? '') . ($qcTebal ? ' ' . $qcTebal : ''));
$caption = getMsgTemplate('qc_selesai', [
    'nomor_order'    => $job['order_number'],
    'nama_pelanggan' => $job['customer_name'],
    'material'       => $material ?: '-',
    'deadline'       => $deadlineFmt ?: '-',
]);

// Update status → SIAP_JEMPUT + simpan foto_qc (DULU, baru kirim WA)
try {
    $pdo->prepare("UPDATE JobDetails SET status='SIAP_JEMPUT', foto_qc=?, updatedAt=NOW() WHERE id=?")
        ->execute([$photoRelPath, $jobId]);
    $actor = trim((string)($payload['name'] ?? $payload['username'] ?? 'system'));
    $pdo->prepare(
        "INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
         VALUES (?, 'QC', 'SIAP_JEMPUT', ?, 'Upload foto QC', NOW())"
    )->execute([$jobId, $actor ?: 'system']);
    notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'SIAP_JEMPUT']);
    syncToMitra($pdo, $jobId);
} catch (PDOException $e) {
    jsonErr('Foto tersimpan tapi status gagal diperbarui: ' . $e->getMessage(), 500);
}

// Kirim foto ke grup produksi (WA sales penanggung jawab → fallback) — SETELAH status update
$waSent = false;
$waBuffered = false;
$waSendError = '';
if ($WA_GRP_PROD && $WA_API_KEY) {
    $photoUrl = 'http://127.0.0.1:3003' . $photoRelPath;
    $r = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
        'number'      => $WA_GRP_PROD,
        'mediaUrl'    => $photoUrl,
        'caption'     => $caption,
    ], 'Foto QC ' . $job['order_number'], $preferredSession);
    $waSent = (bool)($r['ok'] ?? false);
    $waBuffered = (bool)($r['buffered'] ?? false);
    $waSendError = (string)($r['error'] ?? '');
    if (!empty($r['session'])) $usedSession = $r['session'];
    $isFallback = $preferredSession && (!$usedSession || $usedSession !== $preferredSession);
    if (!$preferredSession && $creator) $isFallback = true;
} else {
    $waSendError = 'Konfigurasi WA grup produksi/API key belum lengkap';
}

// Auto-notif ke pelanggan (delayed 60 detik) — jika toggle sales aktif
$autoNotifSent = false;
$autoNotifBuffered = false;
$manualNotifSent = false;
$manualNotifBuffered = false;
$extraNotif = ['targets' => [], 'sent' => 0, 'buffered' => 0, 'failed' => 0, 'errors' => []];
$autoNotif = true;
try {
    if ($creator) {
        $tStmt = $pdo->prepare("SELECT auto_notif_pelanggan FROM WASales WHERE user_name = ? LIMIT 1");
        $tStmt->execute([$creator]);
        $val = $tStmt->fetchColumn();
        if ($val !== false) $autoNotif = (bool)$val;
    }
} catch (Exception $e) { /* non-fatal */ }
if ($autoNotif && ($job['customer_phone'] ?? '')) {
    $custPhone = preg_replace('/[^0-9]/', '', $job['customer_phone'] ?? '');
    if (str_starts_with($custPhone, '0')) $custPhone = '62' . substr($custPhone, 1);
    $salesPhoneNorm = preg_replace('/[^0-9]/', '', $salesPhone ?? '');
    if (str_starts_with($salesPhoneNorm, '0')) $salesPhoneNorm = '62' . substr($salesPhoneNorm, 1);
    $customerCaption = getMsgTemplate('notif_selesai_pelanggan', [
        'nomor_order' => $job['order_number'],
    ]);

    if (($waBuffered || !$waSent || $isFallback) && $custPhone && $preferredSession) {
        $autoNotifBuffered = enqueuePendingWa($pdo, '/send-media', [
            'number' => $custPhone,
            'mediaUrl' => 'http://127.0.0.1:3003' . $photoRelPath,
            'caption' => $customerCaption,
            '_preferred_session' => $preferredSession,
            '_strict_session' => true,
        ], 'Notif pelanggan siap jemput ' . $job['order_number'], $waSendError ?: 'WA sales belum siap');
    }

    if ($isFallback) {
        if ($salesPhoneNorm) {
            $publicPhotoUrl = $BASE_URL . $photoRelPath;
            $manualCaption = "⚠️ *Notifikasi Sistem*\n\nWA kamu sedang tidak terhubung.\n"
                . ($autoNotifBuffered
                    ? "Notif pelanggan sudah dimasukkan ke antrean dan akan dikirim saat WA kamu terhubung.\n\n"
                    : "Notif pelanggan *BELUM* dikirim otomatis.\n\n")
                . "Tolong kirim manual foto QC ini dari WA kamu sendiri ke:\n"
                . "👤 *{$job['customer_name']}*" . ($custPhone ? " ({$custPhone})" : '') . "\n"
                . "🧾 *{$job['order_number']}*\n\n"
                . "*Caption untuk pelanggan:*\n{$customerCaption}\n\n"
                . "Link foto: {$publicPhotoUrl}\n\n"
                . "Silakan hubungkan kembali WA kamu di dashboard.";

            $handoff = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
                'number' => $salesPhoneNorm,
                'mediaUrl' => 'http://127.0.0.1:3003' . $photoRelPath,
                'caption' => $manualCaption,
            ], 'Handoff QC customer manual ' . $job['order_number']);
            $manualNotifSent = ($handoff['ok'] ?? false) || ($handoff['buffered'] ?? false);
            $manualNotifBuffered = (bool)($handoff['buffered'] ?? false);
        }
    } else {
        if ($waSent) {
            @exec('php ' . __DIR__ . '/wa-delayed-customer.php ' . (int)$jobId . ' ' . escapeshellarg($usedSession) . ' > /dev/null 2>&1 &');
            $autoNotifSent = true;
        }
    }
}

if ($WA_API_KEY && $WA_BOT_URL) {
    $extraNotif = shopSendWaToNotifyTargets($pdo, $jobId, $WA_BOT_URL, $WA_API_KEY, '/send-media', [
        'mediaUrl' => 'http://127.0.0.1:3003' . $photoRelPath,
        'caption' => $caption,
    ], 'Notif tambahan siap jemput ' . $job['order_number'], $preferredSession);
}

// Jika fallback → notif ke sales bahwa WA-nya offline
if ($isFallback && $salesPhone) {
    $custPhone = preg_replace('/[^0-9]/', '', $job['customer_phone'] ?? '');
    if (str_starts_with($custPhone, '0')) $custPhone = '62' . substr($custPhone, 1);
    $notifMsg = "⚠️ *Notifikasi Sistem*\n\nWA kamu sedang tidak terhubung.\n"
        . "Foto QC sudah dikirim ke grup produksi via WA aktif.\n\n"
        . "👤 *{$job['customer_name']}*" . ($custPhone ? " ({$custPhone})" : '') . "\n🧾 *{$job['order_number']}*\n\n"
        . "Silakan hubungkan kembali WA kamu di dashboard.";
    curlPost($WA_BOT_URL . '/send-message', ['api_key' => $WA_API_KEY, 'number' => $salesPhone, 'message' => $notifMsg]);
}

$tiktokQueued = false;
$tiktokQueueError = null;
try {
    $actor = trim((string)($payload['name'] ?? $payload['username'] ?? ''));
    $tiktok = tiktokQueueQcPhoto($pdo, $jobId, $photoRelPath, $actor);
    $tiktokQueued = !empty($tiktok['queued']);
} catch (Throwable $e) {
    $tiktokQueueError = $e->getMessage();
}

jsonOk([
    'message'         => ($waSent
        ? 'Foto QC berhasil dikirim ke grup produksi.'
        : ($waBuffered
            ? 'Foto QC tersimpan, status → Siap Dijemput. WA produksi masuk antrean tertunda.'
            : 'Foto QC tersimpan, status → Siap Dijemput. WA produksi gagal dikirim.'))
        . ($autoNotifSent ? ' Notif pelanggan akan dikirim dalam 1 menit.' : '')
        . ($autoNotifBuffered ? ' Notif pelanggan ikut masuk antrean WA sales.' : '')
        . ($manualNotifSent ? ' Notif pelanggan dititipkan ke sales untuk dikirim manual.' : '')
        . (($extraNotif['sent'] ?? 0) ? ' Notif tambahan terkirim.' : '')
        . (($extraNotif['buffered'] ?? 0) ? ' Notif tambahan masuk antrean.' : ''),
    'photo_path'      => $photoRelPath,
    'wa_sent'         => $waSent,
    'waBuffered'      => $waBuffered,
    'waError'         => $waSendError,
    'usedSession'     => $usedSession,
    'fallback'        => $isFallback,
    'autoNotifQueued' => $autoNotifSent,
    'autoNotifBuffered' => $autoNotifBuffered,
    'manualForward'   => $manualNotifSent,
    'manualBuffered'  => $manualNotifBuffered,
    'extraNotif'      => $extraNotif,
    'tiktokQueued'    => $tiktokQueued,
    'tiktokQueueError'=> $tiktokQueueError,
]);
