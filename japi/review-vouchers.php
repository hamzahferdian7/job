<?php
declare(strict_types=1);

/**
 * API voucher ulasan Google Maps.
 *
 * Caption rute: admin/sales dapat melihat voucher, menerbitkan voucher setelah
 * verifikasi ulasan, dan memakainya pada garapan berikutnya sebelum pelunasan.
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/** Caption: error API diseragamkan supaya pesan bisnis tampil utuh di dashboard. */
function reviewVoucherJsonError(string $message, int $status = 400): never
{
    ob_clean();
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Caption: respons sukses selalu memakai UTF-8 dan tidak mengubah tautan Google Maps. */
function reviewVoucherJsonOk(array $data = []): never
{
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Caption: JWT diverifikasi lokal sebelum identitas akun Google atau voucher dibaca. */
function reviewVoucherJwt(): array
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $match)) reviewVoucherJsonError('Token tidak ada.', 401);
    $parts = explode('.', $match[1]);
    if (count($parts) !== 3) reviewVoucherJsonError('Token tidak valid.', 401);
    $signature = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!is_string($signature) || !hash_equals($expected, $signature)) reviewVoucherJsonError('Token tidak valid.', 401);
    $payload = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!is_array($payload) || (isset($payload['exp']) && (int)$payload['exp'] < time())) {
        reviewVoucherJsonError('Token kedaluwarsa.', 401);
    }
    return $payload;
}

/** Caption: permissions berbentuk array maupun JSON diterima tanpa memperluas akses. */
function reviewVoucherPermissions(array $jwt): array
{
    $permissions = $jwt['permissions'] ?? [];
    if (is_string($permissions)) $permissions = json_decode($permissions, true) ?: [$permissions];
    return is_array($permissions) ? $permissions : [];
}

/** Caption: sales hanya boleh mengelola voucher dari garapan miliknya sendiri. */
function reviewVoucherAuthorizeJob(PDO $pdo, array $jwt, int $jobId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, order_number, customer_name, customer_phone, sales_name, status, createdAt,
                total_price, diskon, dp_amount, is_paid
         FROM JobDetails WHERE id=? LIMIT 1'
    );
    $stmt->execute([$jobId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) reviewVoucherJsonError('Garapan tidak ditemukan.', 404);

    $permissions = reviewVoucherPermissions($jwt);
    if (in_array('job_admin', $permissions, true)) return $job;
    if (!in_array('job_finance', $permissions, true)) reviewVoucherJsonError('Hanya admin atau sales.', 403);
    $actor = trim((string)($jwt['name'] ?? $jwt['username'] ?? ''));
    if ($actor === '' || strcasecmp($actor, trim((string)($job['sales_name'] ?? ''))) !== 0) {
        reviewVoucherJsonError('Sales hanya dapat mengelola voucher garapan miliknya.', 403);
    }
    return $job;
}

/** Caption: screenshot ulasan divalidasi sebagai gambar sebelum disimpan di folder backup designs. */
function reviewVoucherStoreProof(int $jobId, string $orderNumber): ?string
{
    if (empty($_FILES['proof']) || (int)($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ((int)$_FILES['proof']['error'] !== UPLOAD_ERR_OK) {
        reviewVoucherJsonError('Upload screenshot ulasan gagal.', 422);
    }
    if ((int)($_FILES['proof']['size'] ?? 0) > 8 * 1024 * 1024) {
        reviewVoucherJsonError('Ukuran screenshot maksimal 8 MB.', 422);
    }
    $imageType = @exif_imagetype((string)$_FILES['proof']['tmp_name']);
    $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    if (!isset($extensions[$imageType])) reviewVoucherJsonError('Screenshot harus berformat JPG, PNG, atau WebP.', 422);

    $directory = dirname(__DIR__) . '/designs/review-proofs';
    if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
        reviewVoucherJsonError('Folder bukti ulasan tidak dapat dibuat.', 500);
    }
    $slug = trim((string)preg_replace('/[^A-Za-z0-9-]+/', '-', $orderNumber), '-') ?: ('job-' . $jobId);
    $filename = $slug . '-ulasan-' . date('Ymd-His') . '-' . bin2hex(random_bytes(12)) . '.' . $extensions[$imageType];
    $absolute = $directory . '/' . $filename;
    if (!move_uploaded_file((string)$_FILES['proof']['tmp_name'], $absolute)) {
        reviewVoucherJsonError('Screenshot ulasan gagal disimpan.', 500);
    }
    chmod($absolute, 0660);
    return '/designs/review-proofs/' . $filename;
}

/** Caption: penerbitan voucher langsung diberitahukan melalui WA pemilik order. */
function reviewVoucherNotifyIssued(PDO $pdo, array $job, array $voucher): array
{
    if (!ReviewVoucherService::liveSendingEnabled($pdo)) {
        return ['ok' => false, 'buffered' => false, 'skipped' => true, 'mode' => 'test'];
    }
    $number = ReviewVoucherService::normalizePhone($job['customer_phone'] ?? '');
    if ($number === '') return ['ok' => false, 'buffered' => false, 'error' => 'Nomor pelanggan kosong'];
    $config = is_file(SETTINGS_FILE) ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: []) : [];
    $apiKey = trim((string)($config['wa_api_key'] ?? ''));
    $botUrl = rtrim((string)($config['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
    if ($apiKey === '') return ['ok' => false, 'buffered' => false, 'error' => 'WA belum dikonfigurasi'];
    $session = findWaSessionForSales($pdo, trim((string)($job['sales_name'] ?? '')));
    return sendWaToGrup($botUrl, $apiKey, '/send-message', [
        'number' => $number,
        'message' => ReviewVoucherService::issuedMessage($voucher),
        '_preferred_session' => $session,
        '_strict_session' => true,
    ], 'Voucher ulasan aktif ' . ($voucher['voucher_code'] ?? ''), $session);
}

/** Caption tes: dua chat selalu dikunci ke nomor pemilik dan tidak pernah mengambil nomor pelanggan dari nota. */
function reviewVoucherSendTest(PDO $pdo, array $job): array
{
    $config = is_file(SETTINGS_FILE) ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: []) : [];
    $apiKey = trim((string)($config['wa_api_key'] ?? ''));
    $botUrl = rtrim((string)($config['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
    if ($apiKey === '') return ['ok' => false, 'messages' => [], 'error' => 'WA belum dikonfigurasi'];
    $session = findWaSessionForSales($pdo, trim((string)($job['sales_name'] ?? '')));
    $messages = ReviewVoucherService::completionMessages(
        $job,
        getRawMsgTemplate('ulasan_selesai_pelanggan'),
        getRawMsgTemplate('voucher_ulasan_pelanggan')
    );
    $results = [];
    foreach ($messages as $index => $message) {
        $results[] = sendWaToGrup($botUrl, $apiKey, '/send-message', [
            'number' => ReviewVoucherService::TEST_PHONE,
            'message' => $message,
            '_preferred_session' => $session,
            '_strict_session' => false,
        ], 'TES pesan ulasan ' . ($index + 1) . ' ' . ($job['order_number'] ?? ''), $session);
    }
    return [
        'ok' => count($results) === 2 && !array_filter($results, static fn(array $item): bool => empty($item['ok'])),
        'buffered' => (bool)array_filter($results, static fn(array $item): bool => !empty($item['buffered'])),
        'mode' => 'test',
        'number' => ReviewVoucherService::TEST_PHONE,
        'messages' => $results,
    ];
}

try {
    $jwt = reviewVoucherJwt();
    $permissions = reviewVoucherPermissions($jwt);
    if (!array_intersect($permissions, ['job_admin', 'job_finance'])) {
        reviewVoucherJsonError('Hanya admin atau sales.', 403);
    }

    $pdo = getDB();
    enforceInternetAccess($pdo, $jwt);
    $service = new ReviewVoucherService($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    $actor = trim((string)($jwt['name'] ?? $jwt['username'] ?? 'system')) ?: 'system';
    $isAdmin = in_array('job_admin', $permissions, true);

    if ($method === 'GET' && isset($_GET['job_id'])) {
        $jobId = (int)$_GET['job_id'];
        reviewVoucherAuthorizeJob($pdo, $jwt, $jobId);
        reviewVoucherJsonOk($service->contextForJob($jobId));
    }

    if ($method === 'GET') {
        $rows = $service->listAll($isAdmin ? null : $actor);
        $summary = ['active' => 0, 'used' => 0, 'cancelled' => 0, 'company_used_amount' => 0];
        foreach ($rows as $row) {
            $key = strtolower((string)($row['status'] ?? ''));
            if (array_key_exists($key, $summary)) $summary[$key]++;
            if ($key === 'used' && ($row['funded_by'] ?? 'COMPANY') === 'COMPANY') {
                $summary['company_used_amount'] += (float)($row['amount'] ?? 0);
            }
        }
        reviewVoucherJsonOk([
            'data' => $rows,
            'summary' => $summary,
            'amount' => ReviewVoucherService::AMOUNT,
            'live_sending_enabled' => ReviewVoucherService::liveSendingEnabled($pdo),
            'test_phone' => ReviewVoucherService::TEST_PHONE,
        ]);
    }

    if ($method !== 'POST') reviewVoucherJsonError('Method not allowed.', 405);
    $isJson = str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json');
    $body = $isJson ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : $_POST;
    $action = strtolower(trim((string)($body['action'] ?? $_GET['action'] ?? '')));

    if ($action === 'send-test') {
        $sourceJobId = (int)($body['source_job_id'] ?? 0);
        if (!$sourceJobId) reviewVoucherJsonError('Garapan contoh wajib dipilih.', 422);
        $job = reviewVoucherAuthorizeJob($pdo, $jwt, $sourceJobId);
        if (($job['status'] ?? '') !== 'SELESAI') reviewVoucherJsonError('Tes promo hanya memakai garapan yang sudah Selesai.', 422);
        $result = reviewVoucherSendTest($pdo, $job);
        if (empty($result['ok']) && empty($result['buffered'])) {
            reviewVoucherJsonError((string)($result['error'] ?? 'Kedua chat tes gagal dikirim.'), 502);
        }
        reviewVoucherJsonOk(['test' => $result]);
    }

    if ($action === 'issue') {
        $sourceJobId = (int)($body['source_job_id'] ?? 0);
        if (!$sourceJobId) reviewVoucherJsonError('Garapan sumber wajib dipilih.', 422);
        $job = reviewVoucherAuthorizeJob($pdo, $jwt, $sourceJobId);
        if ((string)($body['review_verified'] ?? '') !== '1') {
            reviewVoucherJsonError('Centang konfirmasi bahwa ulasan sudah diverifikasi.', 422);
        }

        $proofPath = reviewVoucherStoreProof($sourceJobId, (string)$job['order_number']);
        if (!$proofPath) reviewVoucherJsonError('Screenshot ulasan wajib diunggah sebagai bukti verifikasi.', 422);
        $proofAbsolute = dirname(__DIR__) . '/' . ltrim($proofPath, '/');
        $proofSha256 = is_file($proofAbsolute) ? hash_file('sha256', $proofAbsolute) : null;
        if (!$proofSha256) {
            if (is_file($proofAbsolute)) @unlink($proofAbsolute);
            reviewVoucherJsonError('Sidik screenshot gagal dibuat; voucher belum diterbitkan.', 500);
        }
        try {
            $voucher = $service->issue(
                $sourceJobId,
                (string)($body['google_account'] ?? ''),
                (string)($body['review_name'] ?? ''),
                $proofPath,
                $proofSha256 ?: null,
                (string)($body['note'] ?? ''),
                $actor
            );
        } catch (Throwable $e) {
            if ($proofPath) {
                $absolute = dirname(__DIR__) . '/' . ltrim($proofPath, '/');
                if (is_file($absolute)) @unlink($absolute);
            }
            throw $e;
        }
        $wa = reviewVoucherNotifyIssued($pdo, $job, $voucher);
        notifySSE('review_voucher_changed', ['action' => 'issued', 'id' => (int)($voucher['id'] ?? 0), 'job_id' => $sourceJobId]);
        reviewVoucherJsonOk(['voucher' => $voucher, 'wa' => $wa]);
    }

    if ($action === 'redeem') {
        $voucherId = (int)($body['voucher_id'] ?? 0);
        $targetJobId = (int)($body['target_job_id'] ?? 0);
        if (!$voucherId || !$targetJobId) reviewVoucherJsonError('Voucher dan garapan tujuan wajib dipilih.', 422);
        reviewVoucherAuthorizeJob($pdo, $jwt, $targetJobId);
        $result = $service->redeem($voucherId, $targetJobId, $actor);
        notifySSE('review_voucher_changed', ['action' => 'redeemed', 'id' => $voucherId, 'job_id' => $targetJobId]);
        notifySSE('job_changed', ['action' => 'updated', 'id' => $targetJobId]);
        enqueueJobIntegrationSync($pdo, $targetJobId, true, false);
        syncClientOmset($pdo, $targetJobId);
        enqueueJobIntegrationSync($pdo, $targetJobId, false, true);
        reviewVoucherJsonOk($result);
    }

    reviewVoucherJsonError('Aksi voucher tidak dikenal.', 400);
} catch (ReviewVoucherException $e) {
    reviewVoucherJsonError($e->getMessage(), $e->httpStatus());
} catch (Throwable $e) {
    error_log('[review-voucher] ' . $e->getMessage());
    reviewVoucherJsonError('Voucher ulasan sedang bermasalah. Silakan coba lagi.', 500);
}
