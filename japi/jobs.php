<?php
/**
 * Job Orders API
 *
 * GET  /japi/joborders/              → list semua job (non-DELETE)
 * GET  /japi/joborders/?id=X         → detail job + history
 * POST /japi/joborders/              → buat job baru
 * PUT  /japi/joborders/?id=X         → update job fields
 * PUT  /japi/joborders/?id=X&action=advance → advance status
 * PUT  /japi/joborders/?id=X&action=demote  → demote status
 * DELETE /japi/joborders/?id=X       → soft delete (status=DELETE)
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/design-image-lib.php';
require_once dirname(__DIR__) . '/app/WhatsApp/DraftSizeAccess.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

const STATUSES = ['DP_MASUK','PROSES_DESAIN','REVIEW_DESAIN','SVG_TO_DXF',
                  'ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'];

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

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

function requireAuth() {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
    $jwt = verifyJwt($m[1], JWT_SECRET);
    if (!$jwt) jsonErr('Token tidak valid', 401);
    return $jwt;
}

function hasPermission($jwt, array $roles) {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    foreach ($roles as $r) {
        if (in_array($r, $perms)) return true;
    }
    return false;
}

/**
 * Caption: koordinat realtime hanya boleh keluar kepada admin atau sales yang
 * namanya tercatat sebagai penanggung jawab nota tersebut.
 */
function redactDeliveryLocation(array $job, array $jwt): array {
    $name = trim((string)($jwt['name'] ?? $jwt['username'] ?? ''));
    $isAdmin = hasPermission($jwt, ['job_admin']);
    $isResponsibleSales = hasPermission($jwt, ['job_finance'])
        && $name !== ''
        && strcasecmp(trim((string)($job['sales_name'] ?? '')), $name) === 0;
    if (!$isAdmin && !$isResponsibleSales) {
        foreach (['delivery_last_lat','delivery_last_lng','delivery_last_accuracy_m','delivery_last_seen_at'] as $field) {
            unset($job[$field]);
        }
    }
    return $job;
}

/** Caption: metode, alamat pelanggan, dan koordinat lama dinormalisasi sebelum SQL. */
function normalizeDeliveryInput(array &$body, bool $applyDefault = true): void {
    if ($applyDefault || array_key_exists('delivery_method', $body)) {
        $method = strtoupper(trim((string)($body['delivery_method'] ?? 'PICKUP')));
        $body['delivery_method'] = $method === 'DELIVERY' ? 'DELIVERY' : 'PICKUP';
    }
    // Caption: saat Diantar, alamat pelanggan otomatis menjadi alamat tujuan tunggal.
    if (($body['delivery_method'] ?? '') === 'DELIVERY' && array_key_exists('customer_address', $body)) {
        $body['delivery_address'] = trim((string)($body['customer_address'] ?? ''));
    }
    foreach (['delivery_lat', 'delivery_lng'] as $field) {
        if (array_key_exists($field, $body)) {
            $value = trim((string)($body[$field] ?? ''));
            $body[$field] = $value === '' ? null : (is_numeric($value) ? (float)$value : $value);
        }
    }
    // Caption: tanggal kosong disimpan sebagai NULL agar pembuatan nota dari SQ tidak ditolak kolom DATE.
    if (array_key_exists('delivery_scheduled_date', $body)) {
        $value = trim((string)($body['delivery_scheduled_date'] ?? ''));
        $body['delivery_scheduled_date'] = $value === '' ? null : $value;
    }
}

/** Caption: pengantaran memakai alamat pelanggan dan titik peta tanpa alamat tujuan kedua. */
function validateDeliveryInput(PDO $pdo, array $body): void {
    if (($body['delivery_method'] ?? 'PICKUP') !== 'DELIVERY') return;
    $address = trim((string)($body['customer_address'] ?? $body['delivery_address'] ?? ''));
    if ($address === '') jsonErr('Alamat pelanggan wajib diisi untuk pengantaran');
    $mapsUrl = trim((string)($body['delivery_maps_url'] ?? ''));
    if ($mapsUrl === '' || !preg_match('~^https?://~i', $mapsUrl)) jsonErr('Pilih titik tujuan pada peta');
    $mapsHost = strtolower((string)(parse_url($mapsUrl, PHP_URL_HOST) ?: ''));
    if (!preg_match('/(^|\.)(google\.com|google\.co\.id|maps\.app\.goo\.gl|goo\.gl)$/', $mapsHost)) {
        jsonErr('Titik tujuan pengantaran tidak valid');
    }
    $lat = $body['delivery_lat'] ?? null;
    $lng = $body['delivery_lng'] ?? null;
    if ($lat === null || $lng === null || !is_numeric($lat) || !is_numeric($lng)) jsonErr('Pilih titik tujuan pada peta');
    if ($lat < -90 || $lat > 90) jsonErr('Latitude tujuan tidak valid');
    if ($lng < -180 || $lng > 180) jsonErr('Longitude tujuan tidak valid');
    $scheduled = trim((string)($body['delivery_scheduled_date'] ?? ''));
    if ($scheduled !== '') {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $scheduled, new DateTimeZone('Asia/Jakarta'));
        $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
        if (!$date || $date->format('Y-m-d') !== $scheduled || $date < $today || !deliveryIsValidDate($pdo, $date)) {
            jsonErr('Tanggal pengantaran tidak sesuai jadwal armada atau merupakan hari libur');
        }
    }
}

function generateOrderNumber(PDO $pdo): string {
    $today  = date('Ymd');
    $prefix = 'JO-' . $today . '-';
    $stmt   = $pdo->prepare("SELECT order_number FROM JobDetails WHERE order_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $seq  = $last ? ((int)substr($last, -3) + 1) : 1;
    return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
}

function generateSqNumber(PDO $pdo): string {
    $today  = date('Ymd');
    $prefix = 'SQ-' . $today . '-';
    $stmt   = $pdo->prepare("SELECT quote_number FROM SalesQuotations WHERE quote_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $seq  = $last ? ((int)substr($last, -3) + 1) : 1;
    return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
}

function addHistory(PDO $pdo, int $jobId, ?string $from, string $to, string $by, ?string $note = null) {
    $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
                   VALUES (?,?,?,?,?,NOW())")
        ->execute([$jobId, $from, $to, $by, $note]);
    if (in_array($to, ['SELESAI', 'DELETE'], true)) {
        // Caption: reset fisik bersifat best-effort; resolver tetap fail-closed dari status/riwayat job.
        try { draftSizeAccessInvalidate($pdo, $jobId, $to); } catch (Throwable $error) {}
    }
}

function paymentMethodFrom($value): string {
    return in_array($value, ['transfer', 'tunai', 'qris', 'tempo'], true) ? $value : 'transfer';
}

function cleanPaymentProofUrl($url): ?string {
    $url = trim((string)$url);
    if ($url === '') return null;
    $path = parse_url($url, PHP_URL_PATH) ?: $url;
    if (!str_starts_with($path, '/')) $path = '/' . ltrim($path, '/');
    $allowed = ['/payment/', '/designs/bukti-pembayaran/', '/designs/bukti-pelunasan/', '/designs/bukti-tf/'];
    foreach ($allowed as $prefix) {
        if (str_starts_with($path, $prefix)) return $path;
    }
    return null;
}

function rememberPaymentProof(int $jobId, ?string $proofUrl): void {
    if (!$jobId || !$proofUrl) return;
    $paymentDir = dirname(__DIR__) . '/payment';
    if (!is_dir($paymentDir)) @mkdir($paymentDir, 0755, true);

    $manifestPath = $paymentDir . '/manifest.json';
    $manifest = file_exists($manifestPath) ? (json_decode(file_get_contents($manifestPath), true) ?: []) : [];
    if (!isset($manifest[$jobId]) || !is_array($manifest[$jobId])) $manifest[$jobId] = [];
    if (!in_array($proofUrl, $manifest[$jobId], true)) $manifest[$jobId][] = $proofUrl;
    @file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT));

    $proofIndexPath = $paymentDir . '/proof_index.json';
    $proofIndex = file_exists($proofIndexPath) ? (json_decode(file_get_contents($proofIndexPath), true) ?: []) : [];
    if (!isset($proofIndex[$jobId]) || !is_array($proofIndex[$jobId])) $proofIndex[$jobId] = [];
    $proofIndex[$jobId]['DP_MASUK'] = $proofUrl;
    @file_put_contents($proofIndexPath, json_encode($proofIndex, JSON_PRETTY_PRINT));
}

function syncInitialPayment(PDO $pdo, int $jobId, float $amount, string $method, ?string $proofUrl, string $recordedBy, string $note): void {
    if ($jobId <= 0 || $amount <= 0) return;
    $method = paymentMethodFrom($method);
    $proofUrl = cleanPaymentProofUrl($proofUrl);

    $stmt = $pdo->prepare("SELECT id, notes, proof_url FROM Payments WHERE job_id = ? ORDER BY id ASC");
    $stmt->execute([$jobId]);
    $payments = $stmt->fetchAll();

    if (!$payments) {
        $pdo->prepare("INSERT INTO Payments (job_id, amount, method, proof_url, recorded_by, notes) VALUES (?,?,?,?,?,?)")
            ->execute([$jobId, $amount, $method, $proofUrl, $recordedBy, $note]);
        rememberPaymentProof($jobId, $proofUrl);
        return;
    }

    if (count($payments) === 1) {
        $p = $payments[0];
        $isInitial = str_contains((string)($p['notes'] ?? ''), 'DP saat buat nota') || str_contains((string)($p['notes'] ?? ''), 'backfill');
        if ($isInitial) {
            $pdo->prepare("UPDATE Payments SET amount = ?, method = ?, proof_url = COALESCE(?, proof_url), recorded_by = COALESCE(NULLIF(?, ''), recorded_by) WHERE id = ?")
                ->execute([$amount, $method, $proofUrl, $recordedBy, (int)$p['id']]);
            rememberPaymentProof($jobId, $proofUrl);
            return;
        }
    }

    if ($proofUrl) {
        $pdo->prepare("UPDATE Payments SET proof_url = ? WHERE job_id = ? AND (proof_url IS NULL OR proof_url = '') ORDER BY id ASC LIMIT 1")
            ->execute([$proofUrl, $jobId]);
        rememberPaymentProof($jobId, $proofUrl);
    }
}

// ─── Route ────────────────────────────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$jwt    = requireAuth();
$pdo    = getDB();
enforceInternetAccess($pdo, $jwt);
$id     = (int)($_GET['id'] ?? 0);
$action = $_GET['action'] ?? '';

// ─── GET ──────────────────────────────────────────────────────────────────────
if ($method === 'GET') {
    if ($id) {
        // Detail + history
        $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $job = $stmt->fetch();
        if (!$job) jsonErr('Job tidak ditemukan', 404);
        $histStmt = $pdo->prepare("SELECT * FROM JobOrderHistories WHERE job_order_id = ? ORDER BY id ASC");
        $histStmt->execute([$id]);
        $job['history'] = $histStmt->fetchAll();
        echo json_encode(redactDeliveryLocation($job, $jwt));
    } else {
        $limit        = min((int)($_GET['limit'] ?? 500), 1000);
        $statusFilter = $_GET['status'] ?? null;

        if ($statusFilter === 'DELETE') {
            $stmt = $pdo->query(
                "SELECT * FROM JobDetails WHERE status = 'DELETE'
                 ORDER BY updatedAt DESC LIMIT $limit"
            );
        } else {
            $stmt = $pdo->query(
                "SELECT jd.*,
                   (SELECT MIN(h.createdAt) FROM JobOrderHistories h WHERE h.job_order_id = jd.id AND h.to_status = 'SIAP_JEMPUT') AS siap_jemput_at
                 FROM JobDetails jd WHERE jd.status != 'DELETE'
                 ORDER BY
                   CASE WHEN jd.deadline IS NOT NULL AND jd.deadline < CURDATE() THEN 0 ELSE 1 END ASC,
                   jd.deadline ASC, jd.id DESC
                 LIMIT $limit"
            );
        }
        $rows = array_map(static fn(array $row): array => redactDeliveryLocation($row, $jwt), $stmt->fetchAll());
        echo json_encode(['data' => $rows]);
    }
    exit;
}

// ─── POST: buat job baru ──────────────────────────────────────────────────────
if ($method === 'POST') {
    if (!hasPermission($jwt, ['job_admin', 'job_finance'])) jsonErr('Akses ditolak', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    $required = ['customer_name', 'job_name'];
    foreach ($required as $f) {
        if (empty($body[$f])) jsonErr("Field $f wajib diisi");
    }

    // Validasi deadline: hanya tolak jika tanggal ada di tabel Holidays (Minggu tetap masuk kerja)
    $dl = $body['deadline'] ?? null;
    if ($dl && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dl)) {
        $dlDate = new \DateTime($dl);
        $md = $dlDate->format('m-d');
        $hStmt = $pdo->prepare("SELECT name FROM Holidays WHERE date = ? OR (recurring = 1 AND DATE_FORMAT(date, '%m-%d') = ?) LIMIT 1");
        $hStmt->execute([$dl, $md]);
        $hName = $hStmt->fetchColumn();
        if ($hName) jsonErr("Deadline tidak bisa di hari libur: $hName");
    }

    $sourceSqId = (int)($body['source_sq_id'] ?? 0);
    $orderNum   = null;
    $newId      = 0;

    try {
        $pdo->beginTransaction();

        if ($sourceSqId > 0) {
            $sqStmt = $pdo->prepare("SELECT * FROM SalesQuotations WHERE id = ? LIMIT 1 FOR UPDATE");
            $sqStmt->execute([$sourceSqId]);
            $sourceSq = $sqStmt->fetch(PDO::FETCH_ASSOC);
            if (!$sourceSq) throw new RuntimeException('SQ tidak ditemukan');

            $existingJobId = (int)($sourceSq['converted_jo_id'] ?? 0);
            if ($existingJobId > 0) {
                $jobStmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
                $jobStmt->execute([$existingJobId]);
                $existingJob = $jobStmt->fetch(PDO::FETCH_ASSOC);
                if (!$existingJob) throw new RuntimeException('SQ ini sudah tercatat menjadi nota, tapi notanya tidak ditemukan');

                $existingJob['already_converted'] = true;
                $pdo->commit();
                echo json_encode(redactDeliveryLocation($existingJob, $jwt));
                exit;
            }

            if (($sourceSq['status'] ?? '') !== 'PENAWARAN') {
                throw new RuntimeException('SQ ini sudah tidak berstatus Penawaran');
            }
            foreach (['delivery_method','delivery_address','delivery_lat','delivery_lng','delivery_maps_url','delivery_scheduled_date'] as $field) {
                if (!array_key_exists($field, $body)) $body[$field] = $sourceSq[$field] ?? null;
            }
        }

        normalizeDeliveryInput($body);
        validateDeliveryInput($pdo, $body);

        $orderNum   = generateOrderNumber($pdo);
        $now        = date('Y-m-d H:i:s');
        $dateIn     = $body['date_in'] ?? date('Y-m-d');
        $status     = 'DP_MASUK';
        $salesName  = $body['sales_name'] ?? ($jwt['name'] ?? $jwt['username'] ?? '');
        $assistantName = trim((string)($body['assistant_name'] ?? '')) ?: null;

        // Generate unique 7-char public key
        $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
        do {
            $pubKey = '';
            for ($i = 0; $i < 7; $i++) $pubKey .= $chars[random_int(0, strlen($chars) - 1)];
            $chk = $pdo->prepare("SELECT COUNT(*) FROM JobDetails WHERE public_key = ?");
            $chk->execute([$pubKey]);
        } while ($chk->fetchColumn() > 0);

        $pdo->prepare(
            "INSERT INTO JobDetails
             (public_key, order_number, client_id, invoice_id, sales_name, assistant_name,
              customer_name, customer_phone, customer_email, customer_address,
              delivery_method, delivery_address, delivery_lat, delivery_lng, delivery_maps_url, delivery_scheduled_date,
              job_name, material_type, bahan_dari, ukuran_items, stair_details, qty_total, priority,
              status, date_in, deadline, total_price, extra_charges, diskon, dp_amount, is_paid,
              notes, catatan_desainer, catatan_produksi, catatan_konsumen,
              desain_referensi, createdAt, updatedAt)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $pubKey,
            $orderNum,
            $body['client_id']          ?? null,
            $body['invoice_id']         ?? null,
            $salesName,
            $assistantName,
            $body['customer_name'],
            $body['customer_phone']     ?? null,
            $body['customer_email']     ?? null,
            $body['customer_address']   ?? null,
            $body['delivery_method']    ?? 'PICKUP',
            $body['delivery_address']   ?? null,
            $body['delivery_lat']       ?? null,
            $body['delivery_lng']       ?? null,
            $body['delivery_maps_url']  ?? null,
            $body['delivery_scheduled_date'] ?? null,
            $body['job_name'],
            $body['material_type']      ?? null,
            $body['bahan_dari']         ?? null,
            $body['ukuran_items']       ?? $body['size'] ?? null,
            $body['stair_details']      ?? null,
            (int)($body['qty_total']    ?? $body['qty'] ?? 1),
            $body['priority']           ?? 'normal',
            $status,
            $dateIn,
            $body['deadline']           ?? null,
            (float)($body['total_price'] ?? 0),
            $body['extra_charges']      ?? null,
            (float)($body['diskon']      ?? 0),
            (float)($body['dp_amount']   ?? 0),
            (int)($body['is_paid']       ?? 0),
            $body['notes']              ?? null,
            $body['catatan_desainer']   ?? null,
            $body['catatan_produksi']   ?? null,
            $body['catatan_konsumen']   ?? null,
            $body['desain_referensi']   ?? $body['design_file'] ?? null,
            $now, $now,
        ]);
        $newId = (int)$pdo->lastInsertId();
        addHistory($pdo, $newId, null, $status, $jwt['name'] ?? $jwt['username'] ?? 'system');

        if ($sourceSqId > 0) {
            $updSq = $pdo->prepare("UPDATE SalesQuotations SET status = 'DEAL', converted_jo_id = ?, updatedAt = NOW() WHERE id = ? AND (converted_jo_id IS NULL OR converted_jo_id = 0)");
            $updSq->execute([$newId, $sourceSqId]);
            if ($updSq->rowCount() < 1) {
                throw new RuntimeException('SQ ini baru saja diproses oleh request lain');
            }
        }

        // Buat folder fiber langsung di backend (tidak lagi fire-and-forget dari frontend)
        // Folder fiber: pakai sales_name (pembuat nota), bukan nama login
        // Jika admin buat nota tapi sales_name diisi -> pakai sales_name, bukan "ADMIN"
        $financeName = $salesName ?: ($jwt['name'] ?? $jwt['username'] ?? 'unknown');
        createFiberFolder($pdo, $newId, $financeName,
            $body['customer_name'] ?? '',
            $body['customer_address'] ?? '',
            $body['customer_phone'] ?? ''
        );

        // Auto-insert Payment record jika DP > 0
        $dpAmt = (float)($body['dp_amount'] ?? 0);
        if ($dpAmt > 0) {
            syncInitialPayment(
                $pdo,
                $newId,
                $dpAmt,
                paymentMethodFrom($body['dp_payment_method'] ?? 'transfer'),
                cleanPaymentProofUrl($body['dp_payment_proof_url'] ?? null),
                $salesName,
                'DP saat buat nota'
            );
            recalcJobPayment($pdo, $newId);
        }

        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonErr('Gagal membuat job: ' . $e->getMessage(), 500);
    }

    notifySSE('job_changed', ['action' => 'created', 'id' => $newId]);
    if ($sourceSqId > 0) notifySSE('sq_changed', ['action' => 'updated', 'id' => $sourceSqId]);
    syncToMitra($pdo, $newId);
    syncClientOmset($pdo, $newId);
    syncCashflowJobPaymentsForJob($pdo, $newId);

    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
    $stmt->execute([$newId]);
    echo json_encode(redactDeliveryLocation($stmt->fetch(), $jwt));
    exit;
}

// ─── PUT: update / advance / demote ──────────────────────────────────────────
if ($method === 'PUT') {
    if (!$id) jsonErr('id wajib ada');
    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $job = $stmt->fetch();
    if (!$job) jsonErr('Job tidak ditemukan', 404);

    $actor = $jwt['name'] ?? $jwt['username'] ?? 'system';

    $myName  = trim((string)($jwt['name'] ?? $jwt['username'] ?? ''));
    $isAdmin = hasPermission($jwt, ['job_admin']);
    $isOwner = ($myName !== '' && strcasecmp(trim((string)($job['sales_name'] ?? '')), $myName) === 0);

    if ($action === 'restore') {
        if (!$isAdmin) jsonErr('Akses ditolak: hanya admin yang bisa memulihkan job', 403);
        if (($job['status'] ?? '') !== 'DELETE') {
            jsonErr('Job ini tidak sedang berada di Trash', 422);
        }

        $restoreStatus = null;
        $hStmt = $pdo->prepare("
            SELECT from_status
            FROM JobOrderHistories
            WHERE job_order_id = ? AND to_status = 'DELETE' AND from_status IS NOT NULL AND from_status <> ''
            ORDER BY id DESC
            LIMIT 1
        ");
        $hStmt->execute([$id]);
        $restoreStatus = $hStmt->fetchColumn() ?: null;

        if (!$restoreStatus || !in_array($restoreStatus, STATUSES, true)) {
            $hStmt = $pdo->prepare("
                SELECT to_status
                FROM JobOrderHistories
                WHERE job_order_id = ? AND to_status <> 'DELETE'
                ORDER BY id DESC
                LIMIT 1
            ");
            $hStmt->execute([$id]);
            $restoreStatus = $hStmt->fetchColumn() ?: null;
        }

        if (!$restoreStatus || !in_array($restoreStatus, STATUSES, true)) {
            $restoreStatus = 'DP_MASUK';
        }

        $pdo->prepare("UPDATE JobDetails SET status = ?, updatedAt = NOW() WHERE id = ?")
            ->execute([$restoreStatus, $id]);
        addHistory($pdo, $id, 'DELETE', $restoreStatus, $actor, 'Dipulihkan dari Trash');
        notifySSE('job_changed', ['action' => 'restored', 'id' => $id, 'status' => $restoreStatus]);
        syncToMitra($pdo, $id);
        syncClientOmset($pdo, $id);
        shopNotifyWaGroupForJob($pdo, $id, 'status', [
            'from_status' => 'DELETE',
            'to_status' => $restoreStatus,
            'actor' => $actor,
            'note' => 'Dipulihkan dari Trash',
        ]);
        $stmt->execute([$id]);
        echo json_encode(redactDeliveryLocation($stmt->fetch(), $jwt));
        exit;
    }

    if (in_array($action, ['return-to-sq', 'return_to_sq', 'penawaran'], true)) {
        if (!$isAdmin && !$isOwner) jsonErr('Akses ditolak: bukan admin atau pembuat nota', 403);
        if ($job['status'] !== 'DP_MASUK') {
            jsonErr('Hanya nota berstatus DP Masuk yang bisa dikembalikan ke Penawaran', 422);
        }

        $payStmt = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total FROM Payments WHERE job_id = ?");
        $payStmt->execute([$id]);
        $pay = $payStmt->fetch() ?: ['cnt' => 0, 'total' => 0];
        if ((float)$pay['total'] > 0 || (float)($job['dp_amount'] ?? 0) > 0 || (int)($job['is_paid'] ?? 0) === 1) {
            jsonErr('Nota ini sudah memiliki pembayaran/DP. Hapus atau nolkan pembayaran dulu sebelum dikembalikan ke Penawaran.', 422);
        }

        $sqId = null;
        $sqNumber = null;
        $sqAction = 'updated';

        try {
            $pdo->beginTransaction();

            $sqStmt = $pdo->prepare("
                SELECT id, quote_number
                FROM SalesQuotations
                WHERE converted_jo_id = ? AND status != 'DELETE'
                ORDER BY id DESC
                LIMIT 1
            ");
            $sqStmt->execute([$id]);
            $sq = $sqStmt->fetch();

            if ($sq) {
                $sqId = (int)$sq['id'];
                $sqNumber = $sq['quote_number'];
                $pdo->prepare("
                    UPDATE SalesQuotations
                    SET status = 'PENAWARAN',
                        converted_jo_id = NULL,
                        stair_details = ?,
                        delivery_method = ?,
                        delivery_address = ?,
                        delivery_lat = ?,
                        delivery_lng = ?,
                        delivery_maps_url = ?,
                        delivery_scheduled_date = ?,
                        createdAt = CASE WHEN createdAt < DATE_SUB(NOW(), INTERVAL 7 DAY) THEN NOW() ELSE createdAt END,
                        updatedAt = NOW()
                    WHERE id = ?
                ")->execute([
                    $job['stair_details'] ?? null,
                    $job['delivery_method'] ?? 'PICKUP',
                    $job['delivery_address'] ?? null,
                    $job['delivery_lat'] ?? null,
                    $job['delivery_lng'] ?? null,
                    $job['delivery_maps_url'] ?? null,
                    $job['delivery_scheduled_date'] ?? null,
                    $sqId,
                ]);
            } else {
                $sqAction = 'created';
                $sqNumber = generateSqNumber($pdo);
                $pdo->prepare(
                    "INSERT INTO SalesQuotations
	                     (quote_number, sales_name, assistant_name, customer_name, customer_phone, customer_address,
                          delivery_method, delivery_address, delivery_lat, delivery_lng, delivery_maps_url, delivery_scheduled_date, material_type,
	                      bahan_dari, ukuran_items, stair_details, qty_total, total_price, extra_charges, diskon, notes, referensi_motif,
	                      status, createdAt, updatedAt)
	                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())"
                )->execute([
                    $sqNumber,
                    $job['sales_name']        ?? null,
                    $job['assistant_name']    ?? null,
                    $job['customer_name']     ?? '',
                    $job['customer_phone']    ?? null,
                    $job['customer_address']  ?? null,
                    $job['delivery_method']   ?? 'PICKUP',
                    $job['delivery_address']  ?? null,
                    $job['delivery_lat']      ?? null,
                    $job['delivery_lng']      ?? null,
                    $job['delivery_maps_url'] ?? null,
                    $job['delivery_scheduled_date'] ?? null,
                    $job['material_type']     ?? null,
                    $job['bahan_dari']        ?? null,
                    $job['ukuran_items']      ?? null,
	                    $job['stair_details']      ?? null,
	                    (int)($job['qty_total']     ?? 0),
	                    (float)($job['total_price'] ?? 0),
	                    $job['extra_charges']      ?? null,
	                    (float)($job['diskon']      ?? 0),
                    $job['notes']            ?? null,
                    $job['desain_referensi'] ?? null,
                    'PENAWARAN',
                ]);
                $sqId = (int)$pdo->lastInsertId();
            }

            $pdo->prepare("UPDATE JobDetails SET status = 'DELETE', updatedAt = NOW() WHERE id = ?")
                ->execute([$id]);
            addHistory($pdo, $id, $job['status'], 'DELETE', $actor, 'Dikembalikan ke Penawaran' . ($sqNumber ? ' (' . $sqNumber . ')' : ''));

            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonErr('Gagal mengembalikan ke Penawaran: ' . $e->getMessage(), 500);
        }

        notifySSE('job_changed', ['action' => 'deleted', 'id' => $id]);
        notifySSE('sq_changed', ['action' => $sqAction, 'id' => $sqId]);
        syncToMitra($pdo, $id);
        syncClientOmset($pdo, $id);
        shopNotifyWaGroupForJob($pdo, $id, 'cancelled', [
            'event_key' => 'return-to-sq:' . $id . ':' . ($sqId ?: 0),
            'reason' => 'Dikembalikan ke Penawaran' . ($sqNumber ? ' (' . $sqNumber . ')' : ''),
        ]);
        echo json_encode(['success' => true, 'jobId' => $id, 'sqId' => $sqId, 'quote_number' => $sqNumber, 'status' => 'PENAWARAN']);
        exit;
    }

    if ($action === 'advance' || $action === 'demote') {
        $isSales = hasPermission($jwt, ['job_finance']);
        $canChangeStatus = $isAdmin || $isOwner || hasPermission($jwt, ['job_produksi', 'job_finishing']);
        if (!$canChangeStatus) jsonErr('Akses ditolak: bukan admin, pembuat nota, produksi, atau finishing', 403);
        $actionBody = json_decode(file_get_contents('php://input'), true) ?: [];
        $expectedStatus = trim((string)($actionBody['expected_status'] ?? ''));
        if ($expectedStatus !== '' && $expectedStatus !== (string)$job['status']) {
            $job['already_changed'] = true;
            echo json_encode(redactDeliveryLocation($job, $jwt));
            exit;
        }

        $fromStatus = (string)$job['status'];
        if ($fromStatus === 'DALAM_PENGANTARAN' && !$isAdmin) {
            jsonErr('Status perjalanan hanya dapat dibatalkan oleh admin', 403);
        }
        if (!$isAdmin && $isSales && $isOwner && $fromStatus === 'SIAP_JEMPUT') {
            jsonErr('Sales harus menyelesaikan job melalui konfirmasi pembayaran dan jemput', 403);
        }
        $idx = array_search($fromStatus, STATUSES, true);
        if ($idx === false) jsonErr('Status tidak dikenal');
        if ($action === 'advance') {
            if ($idx >= count(STATUSES) - 1) jsonErr('Sudah di status akhir');
            $newStatus = STATUSES[$idx + 1];
            if ($fromStatus === 'SIAP_JEMPUT' && ($job['delivery_method'] ?? 'PICKUP') === 'PICKUP') {
                $newStatus = 'SELESAI';
            } elseif ($fromStatus === 'SIAP_JEMPUT' && ($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY') {
                jsonErr('Pengantaran harus dimulai dari aplikasi driver setelah barang dinaikkan', 422);
            }
        } else {
            if ($idx <= 0) jsonErr('Sudah di status awal');
            $newStatus = STATUSES[$idx - 1];
            if ($fromStatus === 'SELESAI' && ($job['delivery_method'] ?? 'PICKUP') === 'PICKUP') {
                $newStatus = 'SIAP_JEMPUT';
            }
        }
        $statusNote = $action === 'advance' ? 'Maju status' : 'Mundur status';
        if ($action === 'advance' && $fromStatus === 'SVG_TO_DXF' && $newStatus === 'ANTRI_CUTTING') {
            $detailState = clientDxfDetailState($job);
            if (!empty($detailState['is_client_dxf']) && empty($detailState['complete'])) {
                if (!$isAdmin || empty($actionBody['admin_override_details'])) {
                    jsonErr($isAdmin ? clientDxfIncompleteMessage($detailState) : 'Minta admin untuk melengkapi data', 422);
                }
                $statusNote = 'Admin skip kelengkapan data custom file client: ' . implode(', ', $detailState['missing'] ?? []);
            }
        }
        if (!$isAdmin && $action === 'advance' && jobStatusRequiresDxf($newStatus) && !jobHasActiveDxf($pdo, $id)) {
            jsonErr('Tidak bisa masuk Antri Cutting: file DXF belum terhubung ke nota ini.', 422);
        }
        $statusSet = ($fromStatus === 'DALAM_PENGANTARAN' && $newStatus === 'SIAP_JEMPUT')
            ? 'status=?, delivery_tracking_active=0, updatedAt=NOW()'
            : 'status=?, updatedAt=NOW()';
        $upd = $pdo->prepare("UPDATE JobDetails SET {$statusSet} WHERE id=? AND status=?");
        $upd->execute([$newStatus, $id, $fromStatus]);
        if ($upd->rowCount() < 1) {
            $stmt->execute([$id]);
            $fresh = $stmt->fetch();
            if ($fresh) $fresh['already_changed'] = true;
            echo json_encode($fresh ? redactDeliveryLocation($fresh, $jwt) : ['already_changed' => true, 'id' => $id]);
            exit;
        }

        $approvedStatuses = ['SVG_TO_DXF','ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'];
        if (in_array($newStatus, $approvedStatuses, true)) {
            try {
                designImageBackfillApprovedFromLatest($pdo, $id, $job);
            } catch (Exception $e) { /* non-fatal */ }
        }

        addHistory($pdo, $id, $fromStatus, $newStatus, $actor, $statusNote);
        notifySSE('job_changed', ['action' => 'status', 'id' => $id, 'status' => $newStatus]);
        syncToMitra($pdo, $id);
        shopNotifyWaGroupForJob($pdo, $id, 'status', [
            'from_status' => $fromStatus,
            'to_status' => $newStatus,
            'actor' => $actor,
            'note' => $statusNote,
        ]);
        $stmt->execute([$id]);
        echo json_encode(redactDeliveryLocation($stmt->fetch(), $jwt));
        exit;
    }

    // Update fields biasa
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    normalizeDeliveryInput($body, false);
    $deliveryFieldsTouched = array_intersect(
        array_keys($body),
        ['delivery_method','delivery_address','delivery_lat','delivery_lng','delivery_maps_url','delivery_scheduled_date']
    );
    if ($deliveryFieldsTouched) validateDeliveryInput($pdo, array_merge($job, $body));
    if (isset($body['status']) && !in_array((string)$body['status'], STATUSES, true)) jsonErr('Status tidak dikenal');
    if (($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY'
        && isset($body['status'])
        && in_array((string)$body['status'], ['DALAM_PENGANTARAN','SELESAI'], true)
        && (string)$body['status'] !== (string)$job['status']) {
        jsonErr('Status perjalanan hanya dapat diubah melalui aplikasi driver', 422);
    }
    $isSales = hasPermission($jwt, ['job_finance']);

    // Sales wajib memakai alur pembayaran + konfirmasi jemput saat menyelesaikan job.
    // Ini mencegah perubahan status langsung yang melewati pencatatan serah-terima.
    if (!$isAdmin && $isSales && $isOwner && ($job['status'] ?? '') === 'SIAP_JEMPUT'
        && array_key_exists('status', $body) && (string)$body['status'] !== 'SIAP_JEMPUT') {
        jsonErr('Sales harus menyelesaikan job melalui konfirmasi pembayaran dan jemput', 403);
    }

    // QC checklist: produksi/finishing boleh update tanpa harus admin/owner
    $isQcCheckOnly  = (count($body) === 1 && array_key_exists('qc_checklist', $body));
    $isCutOnly      = (count($body) === 1 && array_key_exists('cutting_checklist', $body));
    // QC checklist: admin, owner, produksi, finishing
    $canQc = $isAdmin || $isOwner || hasPermission($jwt, ['job_produksi', 'job_finishing']);
    // Cutting checklist: HANYA admin + produksi (sales/finishing tidak boleh)
    $canCut = $isAdmin || hasPermission($jwt, ['job_produksi']);
    if ($isQcCheckOnly && !$canQc) jsonErr('Akses ditolak: tidak bisa update QC checklist', 403);
    if ($isCutOnly && !$canCut) jsonErr('Akses ditolak: hanya admin & produksi yang bisa update progress cutting', 403);
    if (!$isQcCheckOnly && !$isCutOnly && !$isAdmin && !$isOwner) jsonErr('Akses ditolak: bukan admin atau pembuat nota', 403);
    if (($job['status'] ?? '') === 'SELESAI' && (array_key_exists('extra_charges', $body) || array_key_exists('total_price', $body))) {
        jsonErr('Job selesai tidak bisa diubah biaya tambahan', 403);
    }

    // PROTEKSI: jangan overwrite phone dengan masked value (****XXXX)
    if (isset($body['customer_phone']) && str_starts_with($body['customer_phone'], '****')) {
        unset($body['customer_phone']);
    }

    // Validasi deadline: hanya tolak jika tanggal ada di tabel Holidays (Minggu tetap masuk kerja)
    if (!empty($body['deadline']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $body['deadline'])) {
        $dlDate = new \DateTime($body['deadline']);
        $md = $dlDate->format('m-d');
        $hStmt = $pdo->prepare("SELECT name FROM Holidays WHERE date = ? OR (recurring = 1 AND DATE_FORMAT(date, '%m-%d') = ?) LIMIT 1");
        $hStmt->execute([$body['deadline'], $md]);
        $hName = $hStmt->fetchColumn();
        if ($hName) jsonErr("Deadline tidak bisa di hari libur: $hName");
    }

    $allowed = [
        'customer_name','customer_phone','customer_email','customer_address',
        'delivery_method','delivery_address','delivery_lat','delivery_lng','delivery_maps_url','delivery_scheduled_date',
        'job_name','material_type','bahan_dari','ukuran_items','stair_details','qty_total','priority',
        'status','date_in','deadline','total_price','extra_charges','diskon','dp_amount','is_paid',
        'notes','catatan_desainer','catatan_produksi','catatan_konsumen',
        'desain_referensi','assistant_name','client_id','qc_checklist','cutting_checklist',
        // sales_name TIDAK boleh diubah saat edit — tetap milik pembuat asli
    ];
    $sets = []; $vals = [];
    $intFields = ['is_paid', 'qty_total', 'priority_order'];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $body)) {
            $sets[] = "`$f` = ?";
            $v = $body[$f];
            if (in_array($f, $intFields)) {
                $vals[] = ($v === '' || $v === null) ? 0 : (int)$v;
            } else {
                $vals[] = $v === '' ? null : $v;
            }
        }
    }
    // Backward compat: frontend masih kirim 'size' atau 'qty'
    if (!array_key_exists('ukuran_items', $body) && array_key_exists('size', $body)) {
        $sets[] = '`ukuran_items` = ?';
        $vals[] = $body['size'] === '' ? null : $body['size'];
    }
    if (!array_key_exists('qty_total', $body) && array_key_exists('qty', $body)) {
        $sets[] = '`qty_total` = ?';
        $vals[] = (int)$body['qty'];
    }
    if (!array_key_exists('desain_referensi', $body) && array_key_exists('design_file', $body)) {
        $sets[] = '`desain_referensi` = ?';
        $vals[] = $body['design_file'] === '' ? null : $body['design_file'];
    }

    if (!$sets) jsonErr('Tidak ada field yang diupdate');
    $manualStatusNote = 'Update manual';
    if (isset($body['status']) && $body['status'] !== $job['status'] && $job['status'] === 'SVG_TO_DXF' && $body['status'] === 'ANTRI_CUTTING') {
        $candidateJob = $job;
        foreach (['total_price', 'material_type', 'ukuran_items', 'size', 'qty_total', 'qty'] as $field) {
            if (array_key_exists($field, $body)) $candidateJob[$field] = $body[$field];
        }
        $detailState = clientDxfDetailState($candidateJob);
        if (!empty($detailState['is_client_dxf']) && empty($detailState['complete'])) {
            if (!$isAdmin || empty($body['admin_override_details'])) {
                jsonErr($isAdmin ? clientDxfIncompleteMessage($detailState) : 'Minta admin untuk melengkapi data', 422);
            }
            $manualStatusNote = 'Admin skip kelengkapan data custom file client: ' . implode(', ', $detailState['missing'] ?? []);
        }
    }
    if (!$isAdmin && isset($body['status']) && $body['status'] !== $job['status'] && jobStatusRequiresDxf((string)$body['status']) && !jobHasActiveDxf($pdo, $id)) {
        jsonErr('Tidak bisa masuk status cutting: file DXF belum terhubung ke nota ini.', 422);
    }
    $sets[] = 'updatedAt = NOW()';
    $vals[] = $id;

	    $extraChargeChanged = array_key_exists('extra_charges', $body)
	        && (string)($body['extra_charges'] ?? '') !== (string)($job['extra_charges'] ?? '');
	    $totalChanged = array_key_exists('total_price', $body)
	        && abs((float)$body['total_price'] - (float)($job['total_price'] ?? 0)) >= 0.5;

	    $pdo->prepare("UPDATE JobDetails SET " . implode(', ', $sets) . " WHERE id = ?")
	        ->execute($vals);

        $approvedStatuses = ['SVG_TO_DXF','ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'];
        if (isset($body['status']) && $body['status'] !== $job['status'] && in_array((string)$body['status'], $approvedStatuses, true)) {
            try {
                designImageBackfillApprovedFromLatest($pdo, $id, $job);
            } catch (Exception $e) { /* non-fatal */ }
        }

	    if ($extraChargeChanged || $totalChanged) {
	        addHistory($pdo, $id, $job['status'], $body['status'] ?? $job['status'], $actor, 'Biaya tambahan diperbarui');
	    }

	    $replaceCashflowAttachment = array_key_exists('dp_payment_proof_url', $body);
	    if (array_key_exists('dp_amount', $body) || array_key_exists('dp_payment_method', $body) || $replaceCashflowAttachment) {
	        $dpAmt = array_key_exists('dp_amount', $body) ? (float)$body['dp_amount'] : (float)($job['dp_amount'] ?? 0);
	        if ($dpAmt > 0) {
		            syncInitialPayment(
		                $pdo,
		                $id,
		                $dpAmt,
		                paymentMethodFrom($body['dp_payment_method'] ?? 'transfer'),
		                cleanPaymentProofUrl($body['dp_payment_proof_url'] ?? null),
		                $actor,
		                'DP saat buat nota'
		            );
		            recalcJobPayment($pdo, $id);
		        }
		    }

	    if (isset($body['status']) && $body['status'] !== $job['status']) {
	        addHistory($pdo, $id, $job['status'], $body['status'], $actor, $manualStatusNote);
	    }

    // Jika is_paid berubah dari 0 → 1, hitung komisi (sama seperti tandai-lunas.php)
    if (isset($body['is_paid']) && (int)$body['is_paid'] === 1 && !$job['is_paid']) {
        try { calculateCommission($pdo, $id); } catch (Exception $e) { /* silent */ }
    }

    notifySSE('job_changed', ['action' => 'updated', 'id' => $id]);
    syncToMitra($pdo, $id);
    syncClientOmset($pdo, $id);
    syncCashflowJobPaymentsForJob($pdo, $id, $replaceCashflowAttachment ?? false);
    if (isset($body['status']) && $body['status'] !== $job['status']) {
        shopNotifyWaGroupForJob($pdo, $id, 'status', [
            'from_status' => $job['status'],
            'to_status' => $body['status'],
            'actor' => $actor,
            'note' => $manualStatusNote,
        ]);
    }
    $stmt->execute([$id]);
    echo json_encode(redactDeliveryLocation($stmt->fetch(), $jwt));
    exit;
}

// ─── DELETE ───────────────────────────────────────────────────────────────────
if ($method === 'DELETE') {
    if (!$id) jsonErr('id wajib ada');
    $dStmt = $pdo->prepare("SELECT sales_name, status FROM JobDetails WHERE id = ? LIMIT 1");
    $dStmt->execute([$id]);
    $dJob = $dStmt->fetch();
    if (!$dJob) jsonErr('Job tidak ditemukan', 404);
    $dMyName  = $jwt['name'] ?? $jwt['username'] ?? '';
    $dIsAdmin = hasPermission($jwt, ['job_admin']);
    $dIsOwner = ($dMyName !== '' && (string)($dJob['sales_name'] ?? '') === $dMyName);
    if (!$dIsAdmin && !$dIsOwner) jsonErr('Akses ditolak: bukan admin atau pembuat nota', 403);
    $pdo->prepare("UPDATE JobDetails SET status='DELETE', updatedAt=NOW() WHERE id=?")->execute([$id]);
    $actor = $jwt['name'] ?? $jwt['username'] ?? 'system';
    addHistory($pdo, $id, $dJob['status'] ?? null, 'DELETE', $actor, 'Dihapus');
    notifySSE('job_changed', ['action' => 'deleted', 'id' => $id]);
    syncToMitra($pdo, $id);
    syncClientOmset($pdo, $id);
    shopNotifyWaGroupForJob($pdo, $id, 'cancelled', [
        'event_key' => 'deleted:' . $id,
        'reason' => 'Dihapus oleh ' . $actor,
    ]);
    echo json_encode(['success' => true]);
    exit;
}

jsonErr('Method not allowed', 405);
