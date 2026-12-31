<?php
/**
 * API aplikasi driver.
 * GET  ?action=list|location&id=N
 * POST ?action=load|start|location|arrive (arrive memakai multipart/form-data)
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/design-image-lib.php';
require_once dirname(__DIR__) . '/app/Delivery/DeliveryLoadEstimator.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/** Caption: semua kegagalan driver dikirim sebagai JSON yang mudah ditelusuri. */
function deliveryJsonErr(string $message, int $code = 400): void {
    ob_clean();
    http_response_code($code);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Caption: respons berhasil memiliki bentuk seragam untuk aplikasi driver. */
function deliveryJsonOk(array $data = []): void {
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Caption: token diverifikasi lokal supaya endpoint driver tidak bergantung pada browser dashboard. */
function deliveryVerifyJwt(string $token): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $sig)) return null;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return null;
    return $payload;
}

/** Caption: hanya akun driver/admin yang dapat membuka daftar operasional armada. */
function deliveryRequireUser(): array {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $match)) deliveryJsonErr('Token tidak ada', 401);
    $user = deliveryVerifyJwt($match[1]);
    if (!$user) deliveryJsonErr('Token tidak valid', 401);
    return $user;
}

/** Caption: pemeriksaan izin menerima permissions berbentuk array maupun JSON. */
function deliveryHasPermission(array $user, string $permission): bool {
    $permissions = $user['permissions'] ?? [];
    if (is_string($permissions)) $permissions = json_decode($permissions, true) ?: [];
    return in_array($permission, (array)$permissions, true);
}

/** Caption: nomor pelanggan dinormalisasi ke format WhatsApp Indonesia. */
function deliveryWaNumber($raw): string {
    $number = preg_replace('/[^0-9]/', '', (string)$raw);
    if (str_starts_with($number, '0')) $number = '62' . substr($number, 1);
    elseif (str_starts_with($number, '8')) $number = '62' . $number;
    return $number;
}

/** Caption: jarak lurus dipakai untuk mencegah penyelesaian jauh dari titik tujuan tersimpan. */
function deliveryDistanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $earth = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * Caption: notifikasi pelanggan selalu memakai sesi sales pemilik order; bila
 * sesi offline helper WA menyimpannya ke antrean tanpa membocorkan lokasi driver.
 */
function deliveryNotifyCustomer(PDO $pdo, array $job, string $message, ?string $photoPath = null, ?string $messageKind = null): array {
    $number = deliveryWaNumber($job['customer_phone'] ?? '');
    if ($number === '') return ['ok' => false, 'buffered' => false, 'error' => 'Nomor pelanggan kosong'];
    $config = is_file(SETTINGS_FILE) ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: []) : [];
    $apiKey = trim((string)($config['wa_api_key'] ?? ''));
    $botUrl = rtrim((string)($config['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
    if ($apiKey === '') return ['ok' => false, 'buffered' => false, 'error' => 'WA belum dikonfigurasi'];
    $session = findWaSessionForSales($pdo, trim((string)($job['sales_name'] ?? '')));
    $payload = ['number' => $number, '_strict_session' => true];
    if ($messageKind) $payload['_customer_message_kind'] = $messageKind;
    // Caption: hanya pesan perjalanan perlu dirender ulang; pesan akhir membawa promo ulasan yang harus tetap utuh.
    if (($job['status'] ?? '') !== 'SELESAI') $payload['_ready_pickup_job_id'] = (int)($job['id'] ?? 0);
    if ($photoPath) {
        $payload['mediaUrl'] = 'http://127.0.0.1:3003' . $photoPath;
        $payload['caption'] = $message;
        return sendWaToGrup($botUrl, $apiKey, '/send-media', $payload, 'Bukti pengantaran ' . $job['order_number'], $session);
    }
    $payload['message'] = $message;
    return sendWaToGrup($botUrl, $apiKey, '/send-message', $payload, 'Status pengantaran ' . $job['order_number'], $session);
}

/** Caption: pesan status lama ditandai gagal agar tidak terkirim setelah perjalanan berubah tahap. */
function deliveryExpireStaleMessages(PDO $pdo, int $jobId, string $reason): void {
    try {
        $needle = '%"_ready_pickup_job_id":' . $jobId . '%';
        $pdo->prepare(
            "UPDATE WaPendingMessages SET status='failed', last_error=?
             WHERE status='pending' AND CAST(payload AS CHAR) LIKE ?"
        )->execute([mb_substr($reason, 0, 250), $needle]);
    } catch (Throwable $e) {
        // Antrean lama bukan alasan menggagalkan perubahan status utama.
    }
}

/** Caption: hanya gambar yang benar-benar ditandai approved yang dikirim ke aplikasi driver. */
function deliveryApprovedDesignUrl(PDO $pdo, array $job): ?string {
    $submissionId = (int)($job['approved_submission_id'] ?? 0);
    if ($submissionId > 0) {
        $stmt = $pdo->prepare(
            'SELECT id, jpg_path, jpg_clean_path, jpg_render_meta FROM DesignSubmissions WHERE id=? AND job_order_id=? LIMIT 1'
        );
        $stmt->execute([$submissionId, (int)$job['id']]);
        $submission = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($submission) {
            $url = designImageUrl($submission, '', 1000);
            if ($url) return $url;
        }
    }
    return designImageSafePath($job['foto_approved'] ?? null);
}

$user = deliveryRequireUser();
$pdo = getDB();
enforceInternetAccess($pdo, $user);
$isAdmin = deliveryHasPermission($user, 'job_admin');
$isDriver = deliveryHasPermission($user, 'job_driver');
$isSales = deliveryHasPermission($user, 'job_finance');
$actorId = (int)($user['id'] ?? 0);
$actorName = trim((string)($user['name'] ?? $user['username'] ?? 'Driver'));
$method = $_SERVER['REQUEST_METHOD'];
$action = trim((string)($_GET['action'] ?? ($method === 'GET' ? 'list' : '')));
$jobId = (int)($_GET['id'] ?? $_POST['jobId'] ?? 0);

if ($method === 'GET' && $action === 'list') {
    if (!$isDriver && !$isAdmin) deliveryJsonErr('Hanya driver atau admin', 403);
    designImageEnsureColumns($pdo);
    $stmt = $pdo->query(
        "SELECT id, order_number, customer_name, customer_phone, customer_address, sales_name, status, deadline,
                material_type, bahan_dari, ukuran_items, qty_total,
                delivery_address, delivery_lat, delivery_lng, delivery_maps_url, delivery_scheduled_date,
                delivery_load_checklist, qc_checklist,
                delivery_driver_id, delivery_driver_name, delivery_started_at, delivery_last_seen_at,
                foto_approved, approved_submission_id,
                CASE
                  WHEN COALESCE(is_paid,0)=1 THEN 1
                  WHEN GREATEST(COALESCE(total_price,0)-COALESCE(diskon,0),0)>0
                    AND COALESCE(dp_amount,0)>=GREATEST(COALESCE(total_price,0)-COALESCE(diskon,0),0) THEN 1
                  ELSE 0
                END AS payment_paid
         FROM JobDetails
         WHERE delivery_method='DELIVERY' AND status NOT IN ('SELESAI','DELETE')
         ORDER BY
           CASE status WHEN 'DALAM_PENGANTARAN' THEN 0 WHEN 'SIAP_JEMPUT' THEN 1 ELSE 2 END,
           FIELD(status,'QC','FINISHING','PROSES_CUTTING','ANTRI_CUTTING','SVG_TO_DXF','REVIEW_DESAIN','PROSES_DESAIN','DP_MASUK'),
           COALESCE(delivery_scheduled_date, deadline, CURDATE()) ASC, id ASC"
    );
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $load = deliveryLoadSummary($row['ukuran_items'] ?? null);
        $loadProgress = deliveryLoadChecklistProgress($load['items'], $row['delivery_load_checklist'] ?? null);
        $loadLimits = deliveryQcApprovedQuantities($load['items'], $row['qc_checklist'] ?? null, (string)$row['status']);
        $officialSchedule = trim((string)($row['delivery_scheduled_date'] ?? ''));
        $estimatedDate = in_array((string)$row['status'], ['SIAP_JEMPUT', 'DALAM_PENGANTARAN'], true)
            ? $officialSchedule
            : (deliveryEstimatedDate($pdo, $row['deadline'] ?? null)?->format('Y-m-d') ?? '');
        $row['size_items'] = $load['items'];
        $row['estimated_weight'] = $load['weight'];
        $row['delivery_load_checklist'] = $loadProgress['checklist'];
        $row['delivery_load_limits'] = $loadLimits;
        $row['delivery_load_progress'] = [
            'loaded' => $loadProgress['loaded'],
            'target' => $loadProgress['target'],
            'complete' => $loadProgress['complete'],
        ];
        $row['delivery_estimated_date'] = $estimatedDate ?: null;
        $row['qty_total'] = (int)($row['qty_total'] ?: $load['total_qty']);
        $row['payment_paid'] = (int)$row['payment_paid'] === 1;
        $row['approved_design_url'] = deliveryApprovedDesignUrl($pdo, $row);
        unset($row['ukuran_items'], $row['qc_checklist'], $row['foto_approved'], $row['approved_submission_id']);
    }
    unset($row);
    deliveryJsonOk(['data' => $rows]);
}

if ($method === 'GET' && $action === 'location') {
    if (!$jobId) deliveryJsonErr('jobId tidak valid');
    $stmt = $pdo->prepare(
        "SELECT id, order_number, sales_name, status, delivery_method, delivery_driver_id,
                delivery_driver_name, delivery_started_at, delivery_arrived_at,
                delivery_last_lat, delivery_last_lng, delivery_last_accuracy_m,
                delivery_last_seen_at, delivery_tracking_active
         FROM JobDetails WHERE id=? LIMIT 1"
    );
    $stmt->execute([$jobId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) deliveryJsonErr('Job tidak ditemukan', 404);
    $responsibleSales = $isSales && $actorName !== '' && strcasecmp((string)$job['sales_name'], $actorName) === 0;
    if (!$isAdmin && !$responsibleSales) deliveryJsonErr('Posisi hanya untuk admin dan sales penanggung jawab', 403);
    deliveryJsonOk(['job' => $job]);
}

if ($method !== 'POST') deliveryJsonErr('Method not allowed', 405);
if (!$isDriver && !$isAdmin) deliveryJsonErr('Hanya driver atau admin', 403);

$body = str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')
    ? (json_decode((string)file_get_contents('php://input'), true) ?: [])
    : $_POST;
$jobId = (int)($body['jobId'] ?? $jobId);
if (!$jobId) deliveryJsonErr('jobId tidak valid');

$stmt = $pdo->prepare('SELECT * FROM JobDetails WHERE id=? LIMIT 1');
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) deliveryJsonErr('Job tidak ditemukan', 404);
if (($job['delivery_method'] ?? 'PICKUP') !== 'DELIVERY') deliveryJsonErr('Nota ini bukan pengantaran', 422);

if ($action === 'load') {
    // Caption: kunci baris job membuat persetujuan QC dan penambahan muatan berurutan tanpa celah balapan data.
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare(
            'SELECT status, delivery_method, ukuran_items, qc_checklist, delivery_load_checklist
             FROM JobDetails WHERE id=? FOR UPDATE'
        );
        $lock->execute([$jobId]);
        $lockedJob = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$lockedJob || ($lockedJob['delivery_method'] ?? 'PICKUP') !== 'DELIVERY') {
            throw new RuntimeException('Nota pengantaran tidak ditemukan');
        }
        if (in_array((string)$lockedJob['status'], ['DALAM_PENGANTARAN', 'SELESAI', 'DELETE'], true)) {
            throw new RuntimeException('Hitungan muatan sudah dikunci karena pengantaran telah dimulai');
        }

        $items = deliveryLoadItems($lockedJob['ukuran_items'] ?? null);
        $approved = deliveryQcApprovedQuantities($items, $lockedJob['qc_checklist'] ?? null, (string)$lockedJob['status']);
        $guard = deliveryGuardLoadChecklist(
            $items,
            $lockedJob['delivery_load_checklist'] ?? null,
            $body['checklist'] ?? [],
            $approved
        );
        if ($guard['violations']) {
            $blocked = $guard['violations'][0];
            $number = (int)$blocked['index'] + 1;
            $message = $blocked['approved'] > 0
                ? "Plat nomor {$number} baru diluluskan QC {$blocked['approved']}/{$blocked['maximum']} lembar"
                : "Plat nomor {$number} belum diluluskan QC";
            throw new RuntimeException($message);
        }

        $progress = deliveryLoadChecklistProgress($items, $guard['checklist']);
        $encoded = json_encode($progress['checklist'], JSON_UNESCAPED_UNICODE);
        $pdo->prepare('UPDATE JobDetails SET delivery_load_checklist=?, updatedAt=NOW() WHERE id=?')
            ->execute([$encoded, $jobId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        deliveryJsonErr($e instanceof RuntimeException ? $e->getMessage() : 'Gagal menyimpan muatan', $e instanceof RuntimeException ? 422 : 500);
    }
    notifySSE('delivery_load', [
        'id' => $jobId,
        'loaded' => $progress['loaded'],
        'target' => $progress['target'],
        'complete' => $progress['complete'],
    ]);
    deliveryJsonOk([
        'delivery_load_checklist' => $progress['checklist'],
        'delivery_load_progress' => [
            'loaded' => $progress['loaded'],
            'target' => $progress['target'],
            'complete' => $progress['complete'],
        ],
    ]);
}

if ($action === 'start') {
    if (($job['status'] ?? '') !== 'SIAP_JEMPUT') deliveryJsonErr('Pesanan belum berstatus Siap Diantar', 422);
    if (!$isAdmin && !empty($job['delivery_driver_id']) && (int)$job['delivery_driver_id'] !== $actorId) {
        deliveryJsonErr('Pengantaran sudah diambil driver lain', 409);
    }
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
    $scheduled = trim((string)($job['delivery_scheduled_date'] ?? ''));
    if (!$isAdmin && !deliveryIsValidDate($pdo, $today)) {
        deliveryJsonErr('Hari ini bukan jadwal armada atau merupakan hari libur', 422);
    }
    if (!$isAdmin && $scheduled !== '' && $scheduled !== $today->format('Y-m-d')) {
        deliveryJsonErr('Jadwal pengantaran pesanan ini tanggal ' . $scheduled, 422);
    }

    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT status, ukuran_items, delivery_load_checklist FROM JobDetails WHERE id=? FOR UPDATE');
        $lock->execute([$jobId]);
        $lockedJob = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$lockedJob || ($lockedJob['status'] ?? '') !== 'SIAP_JEMPUT') {
            throw new RuntimeException('Status baru saja diubah pengguna lain');
        }
        $loadProgress = deliveryLoadChecklistProgress(
            deliveryLoadItems($lockedJob['ukuran_items'] ?? null),
            $lockedJob['delivery_load_checklist'] ?? null
        );
        if (!$loadProgress['complete']) {
            throw new RuntimeException('Muatan belum lengkap: ' . $loadProgress['loaded'] . '/' . $loadProgress['target']);
        }
        $update = $pdo->prepare(
            "UPDATE JobDetails
             SET status='DALAM_PENGANTARAN', delivery_driver_id=?, delivery_driver_name=?,
                 delivery_started_at=NOW(), delivery_tracking_active=1, updatedAt=NOW()
             WHERE id=? AND status='SIAP_JEMPUT'"
        );
        $update->execute([$actorId ?: null, $actorName, $jobId]);
        if ($update->rowCount() !== 1) throw new RuntimeException('Status baru saja diubah pengguna lain');
        $pdo->prepare(
            "INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
             VALUES (?, 'SIAP_JEMPUT', 'DALAM_PENGANTARAN', ?, 'Barang sudah dinaikkan; pengantaran dimulai', NOW())"
        )->execute([$jobId, $actorName]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        deliveryJsonErr('Gagal memulai pengantaran: ' . $e->getMessage(), 409);
    }
    $job['status'] = 'DALAM_PENGANTARAN';
    notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'DALAM_PENGANTARAN']);
    enqueueJobIntegrationSync($pdo, $jobId, true, false);
    shopNotifyWaGroupForJob($pdo, $jobId, 'status', [
        'from_status' => 'SIAP_JEMPUT', 'to_status' => 'DALAM_PENGANTARAN', 'actor' => $actorName,
        'note' => 'Barang sudah dinaikkan; pengantaran dimulai',
    ]);
    deliveryExpireStaleMessages($pdo, $jobId, 'Status berubah menjadi Dalam Pengantaran');
    $wa = deliveryNotifyCustomer($pdo, $job, deliveryTransitCustomerMessage($job));
    deliveryJsonOk(['status' => 'DALAM_PENGANTARAN', 'wa' => $wa]);
}

if ($action === 'location') {
    if (($job['status'] ?? '') !== 'DALAM_PENGANTARAN') deliveryJsonErr('Pengantaran tidak sedang berjalan', 422);
    if (!$isAdmin && (int)($job['delivery_driver_id'] ?? 0) !== $actorId) deliveryJsonErr('Bukan driver pengantaran ini', 403);
    $lat = filter_var($body['lat'] ?? null, FILTER_VALIDATE_FLOAT);
    $lng = filter_var($body['lng'] ?? null, FILTER_VALIDATE_FLOAT);
    $accuracy = max(0, min(9999999, (float)($body['accuracy'] ?? 0)));
    if ($lat === false || $lng === false || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        deliveryJsonErr('Koordinat tidak valid');
    }
    $pdo->prepare(
        "UPDATE JobDetails SET delivery_last_lat=?, delivery_last_lng=?, delivery_last_accuracy_m=?,
         delivery_last_seen_at=NOW(), delivery_tracking_active=1, updatedAt=NOW() WHERE id=?"
    )->execute([$lat, $lng, $accuracy, $jobId]);
    notifySSE('delivery_location', ['id' => $jobId, 'seen_at' => date('Y-m-d H:i:s')]);
    deliveryJsonOk(['received_at' => date('Y-m-d H:i:s')]);
}

if ($action === 'arrive') {
    if (($job['status'] ?? '') !== 'DALAM_PENGANTARAN') deliveryJsonErr('Pengantaran tidak sedang berjalan', 422);
    if (!$isAdmin && (int)($job['delivery_driver_id'] ?? 0) !== $actorId) deliveryJsonErr('Bukan driver pengantaran ini', 403);
    if (!$isAdmin && $job['delivery_lat'] !== null && $job['delivery_lng'] !== null) {
        if ($job['delivery_last_lat'] === null || $job['delivery_last_lng'] === null || empty($job['delivery_last_seen_at'])) {
            deliveryJsonErr('Aktifkan GPS dan tunggu posisi terkirim sebelum menyelesaikan pengantaran', 422);
        }
        $lastSeen = strtotime((string)$job['delivery_last_seen_at']);
        if (!$lastSeen || $lastSeen < time() - 600) deliveryJsonErr('Posisi GPS sudah lebih dari 10 menit. Aktifkan GPS kembali.', 422);
        $distance = deliveryDistanceMeters(
            (float)$job['delivery_last_lat'], (float)$job['delivery_last_lng'],
            (float)$job['delivery_lat'], (float)$job['delivery_lng']
        );
        if ($distance > 500) deliveryJsonErr('Belum berada di lokasi tujuan (jarak sekitar ' . round($distance) . ' meter)', 422);
    }
    if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) deliveryJsonErr('Foto barang saat tiba wajib diambil');
    if ((int)($_FILES['photo']['size'] ?? 0) > 12 * 1024 * 1024) deliveryJsonErr('Ukuran foto maksimal 12 MB');
    $imageType = @exif_imagetype($_FILES['photo']['tmp_name']);
    $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!isset($extensions[$imageType])) deliveryJsonErr('Format foto harus JPG, PNG, atau WebP');
    $directory = dirname(__DIR__) . '/designs/delivery-proofs';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) deliveryJsonErr('Folder bukti pengantaran tidak dapat dibuat', 500);
    $slug = preg_replace('/[^A-Za-z0-9-]/', '-', (string)$job['order_number']);
    $filename = $slug . '-tiba-' . date('Ymd-His') . '.' . $extensions[$imageType];
    $absolutePath = $directory . '/' . $filename;
    if (!move_uploaded_file($_FILES['photo']['tmp_name'], $absolutePath)) deliveryJsonErr('Foto gagal disimpan', 500);
    chmod($absolutePath, 0644);
    jobStampImageTimestamp($absolutePath, $job['order_number'] . ' Tiba');
    $photoPath = '/designs/delivery-proofs/' . $filename;

    $pdo->beginTransaction();
    try {
        $update = $pdo->prepare(
            "UPDATE JobDetails SET status='SELESAI', delivery_arrived_at=NOW(), delivery_proof_photo=?,
             delivery_tracking_active=0, updatedAt=NOW() WHERE id=? AND status='DALAM_PENGANTARAN'"
        );
        $update->execute([$photoPath, $jobId]);
        if ($update->rowCount() !== 1) throw new RuntimeException('Status baru saja diubah pengguna lain');
        $pdo->prepare(
            "INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
             VALUES (?, 'DALAM_PENGANTARAN', 'SELESAI', ?, 'Pesanan tiba; foto penerimaan tersimpan', NOW())"
        )->execute([$jobId, $actorName]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        deliveryJsonErr('Foto tersimpan tetapi status gagal diperbarui: ' . $e->getMessage(), 500);
    }
    $job['status'] = 'SELESAI';
    notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'SELESAI']);
    enqueueJobIntegrationSync($pdo, $jobId, true, false);
    syncClientOmset($pdo, $jobId);
    shopNotifyWaGroupForJob($pdo, $jobId, 'status', [
        'from_status' => 'DALAM_PENGANTARAN', 'to_status' => 'SELESAI', 'actor' => $actorName,
        'note' => 'Pesanan tiba; foto penerimaan tersimpan',
    ]);
    deliveryExpireStaleMessages($pdo, $jobId, 'Status berubah menjadi Selesai');
    // Caption: bukti tiba tetap terkirim seperti biasa dan tidak dicampur dengan dua chat promo ulasan.
    $wa = deliveryNotifyCustomer($pdo, $job, deliveryArrivedCustomerMessage($job), $photoPath);
    $reviewVoucherService = new ReviewVoucherService($pdo);
    $reviewLive = ReviewVoucherService::liveSendingEnabled($pdo);
    $alreadyHasVoucher = $reviewVoucherService->customerAlreadyHasVoucher($job['customer_phone'] ?? '');
    $reviewAllowed = customerMessageAllowed($job, CUSTOMER_MESSAGE_KIND_REVIEW, $pdo);
    $reviewWa = [
        'ok' => false,
        'buffered' => false,
        'skipped' => true,
        'mode' => $reviewLive ? 'live' : 'test',
        'reason' => !$reviewAllowed ? 'customer_excluded' : ($alreadyHasVoucher ? 'voucher_exists' : ($reviewLive ? 'wa_unavailable' : 'test_mode')),
        'messages' => [],
    ];
    if ($reviewAllowed && $reviewLive && !$alreadyHasVoucher) {
        $reviewMessages = ReviewVoucherService::completionMessages(
            $job,
            getRawMsgTemplate('ulasan_selesai_pelanggan'),
            getRawMsgTemplate('voucher_ulasan_pelanggan')
        );
        $results = [];
        foreach ($reviewMessages as $reviewMessage) {
            $results[] = deliveryNotifyCustomer($pdo, $job, $reviewMessage, null, CUSTOMER_MESSAGE_KIND_REVIEW);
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
    deliveryJsonOk(['status' => 'SELESAI', 'photo_path' => $photoPath, 'wa' => $wa, 'reviewWa' => $reviewWa]);
}

deliveryJsonErr('Action tidak dikenal', 404);
