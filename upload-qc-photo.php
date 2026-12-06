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
 * Foto QC tetap dikirim ke pelanggan; gambar nota dikirim terpisah lewat send-nota.php.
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
        if (!empty($payload['_job_wa_token'])) jobWaStageUndo($pdo)?->attachPending($payload['_job_wa_token'],(int)$pdo->lastInsertId());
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
ensureDeliverySchema($pdo);

// Ambil data job
$stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job order tidak ditemukan', 404);
if ($job['status'] !== 'QC') jsonErr('Job harus dalam status QC untuk upload foto');
$isDelivery = ($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY';
$deliveryDate = $isDelivery
    ? deliveryNextDate(
        $pdo,
        new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')),
        trim((string)($job['delivery_scheduled_date'] ?? '')) ?: null
    )
    : null;
if ($deliveryDate) $job['delivery_scheduled_date'] = $deliveryDate->format('Y-m-d');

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
    $tmpFile = $_FILES['photo']['tmp_name'];
    $size = (int)($_FILES['photo']['size'] ?? 0);
    if ($size <= 0 || $size > 12 * 1024 * 1024) jsonErr('Ukuran foto harus antara 1 byte dan 12 MB');
    // Caption keamanan: ekstensi dari perangkat tidak dipercaya; jenis file dibaca dari isi foto.
    $mimeMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? (string)finfo_file($finfo, $tmpFile) : '';
    if ($finfo) finfo_close($finfo);
    if (!isset($mimeMap[$mime]) || @getimagesize($tmpFile) === false) jsonErr('Format foto harus JPG, PNG, atau WebP');
    $ext = $mimeMap[$mime];

    // Simpan foto
    if (!is_dir(PHOTO_DIR)) @mkdir(PHOTO_DIR, 0777, true);
    $orderSlug = preg_replace('/[^A-Za-z0-9\-]/', '-', $job['order_number']);
    $fname     = $orderSlug . '-qc-' . date('Ymd-His') . '.' . $ext;
    $fpath     = PHOTO_DIR . '/' . $fname;
    if (!move_uploaded_file($tmpFile, $fpath)) jsonErr('Gagal menyimpan foto');
    @chmod($fpath, 0644);
    jobStampImageTimestamp($fpath, $job['order_number'] . ' QC');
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
if ($isDelivery) {
    $caption = str_replace('Barang siap untuk dijemput.', 'Barang siap untuk dijadwalkan ke armada pengantaran.', $caption);
}

// Update status → SIAP_JEMPUT + simpan foto_qc (DULU, baru kirim WA)
$qcUndo = jobWaStageUndo($pdo);
$qcStage = null;
$trackQcWa = static fn(string $part,array $packet,bool $essential = true): array => $packet;
try {
    // Caption: muatan parsial yang sudah lolos QC dipertahankan saat seluruh pesanan dinyatakan siap.
    $actor = trim((string)($payload['name'] ?? $payload['username'] ?? 'system'));
    if ($qcUndo) {
        $qcStage = $qcUndo->open($jobId,'SIAP_JEMPUT');
        $advanced = $qcUndo->enter($qcStage,$actor ?: 'system','Upload foto QC',
            static fn() => $pdo->prepare('UPDATE JobDetails SET foto_qc=?,delivery_scheduled_date=? WHERE id=?')
                ->execute([$photoRelPath,$deliveryDate?->format('Y-m-d'),$jobId]));
        if (!$advanced) jsonErr('Status QC Nota sudah berubah.',409);
        $trackQcWa = static fn(string $part,array $packet,bool $essential = true): array => $qcUndo->track($qcStage,$part,$packet,$essential);
    } else {
        $pdo->prepare('UPDATE JobDetails SET status=\'SIAP_JEMPUT\', foto_qc=?, delivery_scheduled_date=?, updatedAt=NOW() WHERE id=?')
            ->execute([$photoRelPath, $deliveryDate?->format('Y-m-d'), $jobId]);
        $pdo->prepare(
        "INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
         VALUES (?, 'QC', 'SIAP_JEMPUT', ?, 'Upload foto QC', NOW())"
        )->execute([$jobId, $actor ?: 'system']);
    }
    notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'SIAP_JEMPUT']);
    enqueueJobIntegrationSync($pdo, $jobId, true, false);
    shopNotifyWaGroupForJob($pdo, $jobId, 'status', [
        'from_status' => 'QC',
        'to_status' => 'SIAP_JEMPUT',
        'actor' => $actor ?: 'system',
        'note' => 'Upload foto QC',
        'wa_stage_id' => $qcStage,
    ]);
} catch (Throwable $e) {
    jsonErr('Foto tersimpan tapi status gagal diperbarui: ' . $e->getMessage(), 500);
}

// Kirim foto ke grup produksi (WA sales penanggung jawab → fallback) — SETELAH status update
$waSent = false;
$waBuffered = false;
$waSendError = '';
if ($WA_GRP_PROD && $WA_API_KEY) {
    $photoUrl = 'http://127.0.0.1:3003' . $photoRelPath;
    $r = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', $trackQcWa('qc_grup',[
        'number'      => $WA_GRP_PROD,
        'mediaUrl'    => $photoUrl,
        'caption'     => $caption,
    ]), 'Foto QC ' . $job['order_number'], $preferredSession);
    $waSent = (bool)($r['ok'] ?? false);
    $waBuffered = (bool)($r['buffered'] ?? false);
    $waSendError = (string)($r['error'] ?? '');
    if (!empty($r['session'])) $usedSession = $r['session'];
    $isFallback = $preferredSession && (!$usedSession || $usedSession !== $preferredSession);
    if (!$preferredSession && $creator) $isFallback = true;
} else {
    $waSendError = 'Konfigurasi WA grup produksi/API key belum lengkap';
}

// Foto QC dikirim ke setiap pelanggan. Gambar nota menyusul melalui worker server.
$autoNotifSent = false;
$autoNotifBuffered = false;
$manualNotifSent = false;
$manualNotifBuffered = false;
$extraNotif = ['targets' => [], 'sent' => 0, 'buffered' => 0, 'failed' => 0, 'errors' => []];
if ($job['customer_phone'] ?? '') {
    $custPhone = preg_replace('/[^0-9]/', '', $job['customer_phone'] ?? '');
    if (str_starts_with($custPhone, '0')) $custPhone = '62' . substr($custPhone, 1);
    $salesPhoneNorm = preg_replace('/[^0-9]/', '', $salesPhone ?? '');
    if (str_starts_with($salesPhoneNorm, '0')) $salesPhoneNorm = '62' . substr($salesPhoneNorm, 1);
    // Caption: jadwal dihitung sekarang untuk handoff manual dan akan disegarkan lagi saat antrean dikirim.
    $customerCaption = $isDelivery
        ? deliveryReadyCustomerMessage($pdo, $job)
        : readyPickupCustomerMessage(
            $pdo,
            (string)$job['order_number'],
            getRawMsgTemplate('notif_selesai_pelanggan')
        );

    if (($waBuffered || !$waSent || $isFallback) && $custPhone && $preferredSession) {
        $autoNotifBuffered = enqueuePendingWa($pdo, '/send-media', $trackQcWa('qc_pelanggan',[
            'number' => $custPhone,
            'mediaUrl' => 'http://127.0.0.1:3003' . $photoRelPath,
            'caption' => $customerCaption,
            '_preferred_session' => $preferredSession,
            '_strict_session' => true,
            '_ready_pickup_job_id' => $jobId,
        ]), 'Notif pelanggan ' . ($isDelivery ? 'siap diantar ' : 'siap jemput ') . $job['order_number'], $waSendError ?: 'WA sales belum siap');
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

            $handoff = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', $trackQcWa('qc_titipan',[
                'number' => $salesPhoneNorm,
                'mediaUrl' => 'http://127.0.0.1:3003' . $photoRelPath,
                'caption' => $manualCaption,
            ],false), 'Handoff QC customer manual ' . $job['order_number']);
            $manualNotifSent = ($handoff['ok'] ?? false) || ($handoff['buffered'] ?? false);
            $manualNotifBuffered = (bool)($handoff['buffered'] ?? false);
        }
    }

    // Jika belum masuk antrean, worker khusus memastikan foto QC tetap dikirim
    // walau kiriman grup gagal atau sales order belum memiliki pemetaan sesi WA.
    if (!$autoNotifBuffered && $custPhone) {
        // Caption: jalur tracked menunggu identitas sales yang sah, sama seperti foto antrean.
        $customerSession = $preferredSession ?: ($qcUndo ? null : ($usedSession ?: 'main'));
        if ($customerSession) {
            $customerToken = $trackQcWa('qc_pelanggan',['number'=>$custPhone])['_job_wa_token'] ?? '';
            $customerWorker = __DIR__ . '/wa-delayed-customer.php';
            // PHP_BINARY pada request web menunjuk php-fpm.
            $customerCommand = escapeshellarg('/usr/bin/php') . ' ' . escapeshellarg($customerWorker)
                . ' ' . (int)$jobId . ' ' . escapeshellarg($customerSession)
                . ' ' . escapeshellarg($customerToken)
                . ' > /dev/null 2>&1 &';
            @exec($customerCommand);
            $autoNotifSent = true;
        }
    }
}

// Worker server memastikan nota tetap terbit walau browser operator ditutup/belum refresh.
$notaAutoScheduled = false;
$notaAutoSkipped = !customerMessageAllowed($job, CUSTOMER_MESSAGE_KIND_NOTA);
if (($job['customer_phone'] ?? '') && !$notaAutoSkipped) {
    $notaWorker = __DIR__ . '/tools/send-ready-pickup-nota.php';
    $notaLog = PHOTO_DIR . '/../nota-images/nota-worker.log';
    $notaPhone = preg_replace('/\D/','',(string)$job['customer_phone']);
    if (str_starts_with($notaPhone,'0')) $notaPhone = '62' . substr($notaPhone,1);
    $notaToken = $notaPhone !== '' ? ($trackQcWa('qc_nota',['number'=>$notaPhone],false)['_job_wa_token'] ?? '') : '';
    // Worker harus memakai PHP CLI agar dapat berjalan mandiri setelah request selesai.
    $notaCommand = escapeshellarg('/usr/bin/php') . ' ' . escapeshellarg($notaWorker)
        // Argumen sesi dikosongkan agar worker mengikuti aturan pemilik WA dari handler nota.
        . ' ' . (int)$jobId . ' ' . escapeshellarg('') . ' 65'
        . ' ' . escapeshellarg($notaToken)
        . ' >> ' . escapeshellarg($notaLog) . ' 2>&1 &';
    @exec($notaCommand);
    $notaAutoScheduled = true;
}

if ($WA_API_KEY && $WA_BOT_URL) {
    $extraNotif = shopSendWaToNotifyTargets($pdo, $jobId, $WA_BOT_URL, $WA_API_KEY, '/send-media', [
        'mediaUrl' => 'http://127.0.0.1:3003' . $photoRelPath,
        'caption' => $caption,
    ], 'Notif tambahan siap jemput ' . $job['order_number'], $preferredSession,$qcStage);
}

// Jika fallback → notif ke sales bahwa WA-nya offline
if ($isFallback && $salesPhone) {
    $custPhone = preg_replace('/[^0-9]/', '', $job['customer_phone'] ?? '');
    if (str_starts_with($custPhone, '0')) $custPhone = '62' . substr($custPhone, 1);
    $notifMsg = "⚠️ *Notifikasi Sistem*\n\nWA kamu sedang tidak terhubung.\n"
        . "Foto QC sudah dikirim ke grup produksi via WA aktif.\n\n"
        . "👤 *{$job['customer_name']}*" . ($custPhone ? " ({$custPhone})" : '') . "\n🧾 *{$job['order_number']}*\n\n"
        . "Silakan hubungkan kembali WA kamu di dashboard.";
    if ($qcUndo && !empty($salesPhoneNorm)) {
        sendWaToGrup($WA_BOT_URL,$WA_API_KEY,'/send-message',$trackQcWa('qc_sales_offline',['number'=>$salesPhoneNorm,'message'=>$notifMsg],false),
            'Peringatan sesi QC ' . $job['order_number'],'main');
    } else {
        curlPost($WA_BOT_URL . '/send-message', ['api_key' => $WA_API_KEY, 'number' => $salesPhone, 'message' => $notifMsg]);
    }
}

$tiktokQueued = false;
$tiktokQueueError = null;
$tiktokBufferQueued = false;
$tiktokBufferError = null;
$tiktokBufferPostId = null;
$statusWaResult = ['status' => 'skipped', 'reason' => 'video_not_prepared'];
try {
    $actor = trim((string)($payload['name'] ?? $payload['username'] ?? ''));
    $tiktok = tiktokQueueQcPhoto($pdo, $jobId, $photoRelPath, $actor);
    $tiktokQueued = !empty($tiktok['queued']);
    $queueId = (int)($tiktok['item']['id'] ?? 0);
    if ($queueId > 0) {
        try {
            require_once __DIR__ . '/japi/buffer.php';
            $preparedMedia = bfPrepareTikTokQcMedia($pdo, $queueId);
            // Caption: upload Status ditunggu lebih dahulu; Buffer tetap dicoba jika satu sesi WA gagal.
            try {
                $statusWaResult = bfSendPreparedQcStatus($preparedMedia, $queueId);
            } catch (Throwable $e) {
                $statusWaResult = ['status' => 'error', 'reason' => $e->getMessage()];
            }
            try {
                $buffer = bfAutoQueueTikTokQcItem($pdo, $queueId, $preparedMedia);
                $tiktokBufferQueued = !empty($buffer['post']['id']);
                $tiktokBufferPostId = $tiktokBufferQueued ? (string)$buffer['post']['id'] : null;
            } catch (Throwable $e) {
                $tiktokBufferError = $e->getMessage();
                try {
                    $pdo->prepare("UPDATE TikTokQcQueue SET last_error=?, updatedAt=NOW() WHERE id=?")
                        ->execute([mb_substr('Buffer auto: ' . $tiktokBufferError, 0, 2000), $queueId]);
                } catch (Throwable $ignored) {}
            }
        } catch (Throwable $e) {
            $prepareError = $e->getMessage();
            $statusWaResult = ['status' => 'error', 'reason' => $prepareError];
            $tiktokBufferError = $prepareError;
            try {
                $pdo->prepare("UPDATE TikTokQcQueue SET last_error=?, updatedAt=NOW() WHERE id=?")
                    ->execute([mb_substr('Buffer auto: ' . $tiktokBufferError, 0, 2000), $queueId]);
            } catch (Throwable $ignored) {}
        }
    }
} catch (Throwable $e) {
    $tiktokQueueError = $e->getMessage();
}

jsonOk([
    'message'         => ($waSent
        ? 'Foto QC berhasil dikirim ke grup produksi.'
        : ($waBuffered
            ? 'Foto QC tersimpan, status → ' . ($isDelivery ? 'Siap Diantar' : 'Siap Dijemput') . '. WA produksi masuk antrean tertunda.'
            : 'Foto QC tersimpan, status → ' . ($isDelivery ? 'Siap Diantar' : 'Siap Dijemput') . '. WA produksi gagal dikirim.'))
        . ($autoNotifSent ? ' Notif pelanggan akan dikirim dalam 1 menit.' : '')
        . ($autoNotifBuffered ? ' Notif pelanggan ikut masuk antrean WA sales.' : '')
        . ($manualNotifSent ? ' Notif pelanggan dititipkan ke sales untuk dikirim manual.' : '')
        . (($extraNotif['sent'] ?? 0) ? ' Notif tambahan terkirim.' : '')
        . (($extraNotif['buffered'] ?? 0) ? ' Notif tambahan masuk antrean.' : '')
        . (($statusWaResult['status'] ?? '') === 'sent' ? ' Video langsung terkirim ke Status WA.' : '')
        . (($statusWaResult['status'] ?? '') === 'partial' ? ' Video terkirim ke sebagian akun Status WA.' : '')
        . (($statusWaResult['reason'] ?? '') === 'disabled' ? ' Status WA dilewati karena toggle nonaktif.' : '')
        . (($statusWaResult['status'] ?? '') === 'error' ? ' Video gagal dikirim ke Status WA.' : '')
        . ($tiktokBufferQueued ? ' Foto QC masuk Buffer Queue TikTok.' : ''),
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
    'notaAutoScheduled' => $notaAutoScheduled,
    'notaAutoSkipped'   => $notaAutoSkipped,
    'extraNotif'      => $extraNotif,
    'tiktokQueued'    => $tiktokQueued,
    'tiktokQueueError'=> $tiktokQueueError,
    'tiktokBufferQueued' => $tiktokBufferQueued,
    'tiktokBufferPostId' => $tiktokBufferPostId,
    'tiktokBufferError'=> $tiktokBufferError,
    'statusWa'         => $statusWaResult,
]);
