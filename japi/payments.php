<?php
/**
 * Payments API
 * GET    /japi/payments.php?job_id=X  → list pembayaran untuk job
 * POST   /japi/payments.php           → tambah pembayaran baru
 * POST   action=attach_proof           → pulihkan gambar pada riwayat lama
 * DELETE /japi/payments.php?id=X      → hapus pembayaran (admin only)
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/payment-proof-lib.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, Idempotency-Key');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data = []) { echo json_encode(array_merge(['success' => true], $data)); exit; }

/**
 * Caption idempotensi: isi pembayaran dan sidik file membedakan retry request
 * yang sama dari pemakaian kunci lama untuk transaksi yang berbeda.
 */
function paymentMutationSignature(int $jobId, string $action, float $amount, string $method, string $notes): string {
    $proof = $_FILES['proof'] ?? [];
    $tmpPath = (string)($proof['tmp_name'] ?? '');
    $proofHash = $tmpPath !== '' && is_file($tmpPath) ? (string)hash_file('sha256', $tmpPath) : '';
    $signature = json_encode([
        'job_id' => $jobId,
        'action' => $action ?: 'create',
        'payment_id' => (int)($_POST['payment_id'] ?? 0),
        'amount' => $amount,
        'method' => $method,
        'notes' => $notes,
        'proof_name' => (string)($proof['name'] ?? ''),
        'proof_size' => (int)($proof['size'] ?? 0),
        'proof_hash' => $proofHash,
    ], JSON_UNESCAPED_UNICODE);
    if ($signature === false) throw new RuntimeException('Signature pembayaran tidak dapat dibuat');
    return $signature;
}

/** Caption claim: replay/sibuk dihentikan sebelum ledger pembayaran diubah. */
function beginPaymentIdempotency(PDO $pdo, string $scope, string $signature): array {
    try {
        $claim = beginMutationIdempotency($pdo, $scope, $signature);
    } catch (InvalidArgumentException $error) {
        jsonErr($error->getMessage(), 422);
    }
    if (replayMutationIdempotency($claim)) exit;
    if (rejectProcessingMutationIdempotency($claim)) exit;
    return $claim;
}

// Auth
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
$parts = explode('.', $m[1]);
if (count($parts) !== 3) jsonErr('Token tidak valid', 401);
$sig = base64_decode(strtr($parts[2], '-_', '+/'));
$expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], JWT_SECRET, true);
if (!hash_equals($expected, $sig)) jsonErr('Token tidak valid', 401);
$jwt = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
if (!$jwt || (isset($jwt['exp']) && $jwt['exp'] < time())) jsonErr('Token expired', 401);

$perms = $jwt['permissions'] ?? [];
if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
$isAdmin = in_array('job_admin', $perms);
$isFinishing = in_array('job_finishing', $perms);
$isSales = in_array('job_finance', $perms);
$myName = $jwt['name'] ?? $jwt['username'] ?? '';

$pdo = getDB();
enforceInternetAccess($pdo, $jwt);
$method = $_SERVER['REQUEST_METHOD'];

// === GET: list payments for job ===
if ($method === 'GET') {
    $jobId = (int)($_GET['job_id'] ?? 0);
    if (!$jobId) jsonErr('job_id wajib');
    $stmt = $pdo->prepare("SELECT * FROM Payments WHERE job_id = ? ORDER BY created_at ASC, id ASC");
    $stmt->execute([$jobId]);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // Caption: URL rusak tetap ditampilkan sebagai peringatan, bukan hilang diam-diam di browser.
    foreach ($payments as &$payment) {
        $proofUrl = trim((string)($payment['proof_url'] ?? ''));
        $payment['proof_missing'] = $proofUrl !== '' && !jobPaymentProofUrlExists($proofUrl);
        $payment['proof_expected_missing'] = $proofUrl === ''
            && strcasecmp(trim((string)($payment['recorded_by'] ?? '')), 'Tim Finishing') === 0
            && str_starts_with((string)($payment['notes'] ?? ''), 'Pelunasan')
            && (float)($payment['amount'] ?? 0) > 50000;
    }
    unset($payment);
    echo json_encode(['data' => $payments]);
    exit;
}

// === POST: tambah pembayaran ===
if ($method === 'POST') {
    $jobId = (int)($_POST['job_id'] ?? 0);
    $action = trim($_POST['action'] ?? '');
    $amount = (float)($_POST['amount'] ?? 0);
    $payMethod = in_array($_POST['method'] ?? '', ['transfer','tunai','qris','tempo'], true) ? $_POST['method'] : 'transfer';
    $notes = trim($_POST['notes'] ?? '');

    if (!$jobId) jsonErr('job_id wajib');

    // Cek job exists
    $jStmt = $pdo->prepare("SELECT id, order_number, sales_name, status, customer_phone, date_in, total_price, diskon FROM JobDetails WHERE id = ? AND status != 'DELETE'");
    $jStmt->execute([$jobId]);
    $job = $jStmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) jsonErr('Job tidak ditemukan', 404);
    if (MitraTempo::applies($job)) jsonErr(MitraTempo::MESSAGE, 422);

    // Caption: recovery hanya menempelkan gambar ke record lama; nominal pembayaran tidak disentuh.
    if ($action === 'attach_proof') {
        if (!$isAdmin && !$isFinishing) jsonErr('Hanya admin atau tim finishing yang bisa memulihkan bukti', 403);
        $paymentId = (int)($_POST['payment_id'] ?? 0);
        if (!$paymentId) jsonErr('payment_id wajib');

        $paymentStmt = $pdo->prepare("SELECT id, proof_url FROM Payments WHERE id = ? AND job_id = ? LIMIT 1");
        $paymentStmt->execute([$paymentId, $jobId]);
        $payment = $paymentStmt->fetch(PDO::FETCH_ASSOC);
        if (!$payment) jsonErr('Riwayat pembayaran tidak ditemukan', 404);
        $currentProofUrl = trim((string)($payment['proof_url'] ?? ''));
        if ($currentProofUrl !== '' && jobPaymentProofUrlExists($currentProofUrl)) {
            jsonErr('Bukti pembayaran ini masih tersedia dan tidak perlu dipulihkan', 409);
        }
        if (empty($_FILES['proof'])) jsonErr('Pilih gambar bukti pembayaran');

        $signature = paymentMutationSignature($jobId, $action, $amount, $payMethod, $notes);
        $idempotencyClaim = beginPaymentIdempotency($pdo, 'payments:attach-proof:' . $paymentId, $signature);
        register_shutdown_function(static function () use ($pdo, &$idempotencyClaim): void {
            if (!empty($idempotencyClaim['owner'])) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                releaseMutationIdempotency($pdo, $idempotencyClaim);
            }
        });

        try {
            $proofUrl = storeJobPaymentProof($_FILES['proof'], $jobId, (string)($job['order_number'] ?? ''), 'recovery');
            $pdo->beginTransaction();
            $updateStmt = $pdo->prepare("UPDATE Payments SET proof_url = ? WHERE id = ? AND job_id = ?");
            $updateStmt->execute([$proofUrl, $paymentId, $jobId]);
            enqueueJobIntegrationSync($pdo, $jobId, false, true, true);
            $responsePayload = ['success' => true, 'payment_id' => $paymentId, 'proof_url' => $proofUrl];
            completeMutationIdempotency($pdo, $idempotencyClaim, $responsePayload);
            $pdo->commit();
            $idempotencyClaim['owner'] = false;
        } catch (PaymentProofUploadException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonErr($e->getMessage(), $e->httpStatus);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Gagal memulihkan bukti payment #' . $paymentId . ': ' . $e->getMessage());
            jsonErr('Gagal menghubungkan bukti ke riwayat pembayaran', 500);
        }

        rememberJobPaymentProof($jobId, $proofUrl);
        notifySSE('job_changed', ['action' => 'payment_proof_recovered', 'id' => $jobId]);
        jsonOk(['payment_id' => $paymentId, 'proof_url' => $proofUrl]);
    }

    // Permission: admin, sales pemilik, finishing (dalam tupoksi)
    $isOwner = ($myName && $job['sales_name'] === $myName);
    $finStatuses = ['FINISHING','QC','SIAP_JEMPUT'];
    $canFinishing = $isFinishing && in_array($job['status'], $finStatuses);
    if (!$isAdmin && !$isOwner && !$canFinishing) {
        jsonErr('Akses ditolak: bukan admin, sales pemilik, atau finishing', 403);
    }

    if ($action === 'redistribute_overpay') {
        if (!$isAdmin) jsonErr('Hanya admin yang bisa mengalokasikan lebih bayar', 403);
        $signature = paymentMutationSignature($jobId, $action, $amount, $payMethod, $notes);
        $idempotencyClaim = beginPaymentIdempotency($pdo, 'payments:redistribute:' . $jobId, $signature);
        register_shutdown_function(static function () use ($pdo, &$idempotencyClaim): void {
            if (!empty($idempotencyClaim['owner'])) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                releaseMutationIdempotency($pdo, $idempotencyClaim);
            }
        });
        try {
            $pdo->beginTransaction();
            $alloc = redistributeExistingOverpayment($pdo, $jobId, $myName ?: 'system');
            foreach ($alloc['affected_job_ids'] ?: [$jobId] as $affectedJobId) {
                enqueueJobIntegrationSync($pdo, (int)$affectedJobId, true, true);
            }
            $responsePayload = ['success' => true, 'allocation' => $alloc];
            completeMutationIdempotency($pdo, $idempotencyClaim, $responsePayload);
            $pdo->commit();
            $idempotencyClaim['owner'] = false;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonErr('Gagal alokasi: ' . $e->getMessage(), 500);
        }
        foreach ($alloc['affected_job_ids'] ?: [$jobId] as $affectedJobId) {
            notifySSE('job_changed', ['action' => 'payment', 'id' => (int)$affectedJobId]);
            shopNotifyWaGroupForJob($pdo, (int)$affectedJobId, 'payment', [
                'event_key' => 'payment:redistribute:' . $jobId . ':' . (int)$affectedJobId . ':' . substr(hash('sha1', json_encode($alloc)), 0, 12),
                'amount' => $alloc['moved'] ?? 0,
                'method' => 'alokasi lebih bayar',
                'actor' => $myName ?: 'system',
                'note' => 'Alokasi lebih bayar',
            ]);
        }
        jsonOk(['allocation' => $alloc]);
    }

    if ($amount <= 0) jsonErr('Nominal harus lebih dari 0');

    $signature = paymentMutationSignature($jobId, $action, $amount, $payMethod, $notes);
    $idempotencyClaim = beginPaymentIdempotency($pdo, 'payments:create:' . $jobId, $signature);
    register_shutdown_function(static function () use ($pdo, &$idempotencyClaim): void {
        if (!empty($idempotencyClaim['owner'])) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            releaseMutationIdempotency($pdo, $idempotencyClaim);
        }
    });

    // Caption: file opsional, tetapi jika dipilih maka kegagalan upload harus menghentikan transaksi.
    $proofUrl = null;
    if (!empty($_FILES['proof']) && (int)($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        try {
            $proofUrl = storeJobPaymentProof($_FILES['proof'], $jobId, (string)($job['order_number'] ?? ''), 'payment');
        } catch (PaymentProofUploadException $e) {
            jsonErr($e->getMessage(), $e->httpStatus);
        }
    }

    try {
        $pdo->beginTransaction();
        $alloc = recordPaymentWithAllocation(
            $pdo,
            $jobId,
            $amount,
            $payMethod,
            $proofUrl,
            $myName,
            $notes ?: 'Pembayaran',
            true,
            false
        );
        foreach ($alloc['affected_job_ids'] ?: [$jobId] as $affectedJobId) {
            enqueueJobIntegrationSync($pdo, (int)$affectedJobId, true, true);
        }
        $responsePayload = [
            'success' => true,
            'id' => $alloc['source_payment_id'],
            'proof_url' => $proofUrl,
            'allocation' => $alloc,
        ];
        completeMutationIdempotency($pdo, $idempotencyClaim, $responsePayload);
        $pdo->commit();
        $idempotencyClaim['owner'] = false;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonErr('Gagal menyimpan pembayaran: ' . $e->getMessage(), 500);
    }

    // Caption: manifest cadangan memudahkan recovery tanpa menggantikan relasi utama di Payments.
    rememberJobPaymentProof($jobId, $proofUrl);

    foreach ($alloc['affected_job_ids'] ?: [$jobId] as $affectedJobId) {
        notifySSE('job_changed', ['action' => 'payment', 'id' => $affectedJobId]);
        $affectedAmount = (int)$affectedJobId === $jobId ? (float)($alloc['source_amount'] ?? $amount) : 0.0;
        foreach (($alloc['allocations'] ?? []) as $allocationRow) {
            if ((int)($allocationRow['job_id'] ?? 0) === (int)$affectedJobId) {
                $affectedAmount = (float)($allocationRow['amount'] ?? 0);
                break;
            }
        }
        shopNotifyWaGroupForJob($pdo, (int)$affectedJobId, 'payment', [
            'event_key' => 'payment:' . ((int)($alloc['source_payment_id'] ?? 0) ?: substr(hash('sha1', $jobId . '|' . $amount . '|' . microtime(true)), 0, 12)) . ':' . (int)$affectedJobId,
            'payment_id' => (int)($alloc['source_payment_id'] ?? 0),
            'amount' => $affectedAmount > 0 ? $affectedAmount : $amount,
            'method' => $payMethod,
            'actor' => $myName ?: 'system',
            'note' => $notes ?: 'Pembayaran',
        ]);
    }

    jsonOk([
        'id' => $alloc['source_payment_id'],
        'proof_url' => $proofUrl,
        'allocation' => $alloc,
    ]);
}

// === DELETE: hapus pembayaran (admin only) ===
if ($method === 'DELETE') {
    if (!$isAdmin) jsonErr('Hanya admin yang bisa menghapus pembayaran', 403);
    $payId = (int)($_GET['id'] ?? 0);
    if (!$payId) jsonErr('id wajib');

    $signature = json_encode(['payment_id' => $payId, 'action' => 'delete']);
    $idempotencyClaim = beginPaymentIdempotency($pdo, 'payments:delete:' . $payId, (string)$signature);
    register_shutdown_function(static function () use ($pdo, &$idempotencyClaim): void {
        if (!empty($idempotencyClaim['owner'])) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            releaseMutationIdempotency($pdo, $idempotencyClaim);
        }
    });
    try {
        $pdo->beginTransaction();
        $pStmt = $pdo->prepare("SELECT job_id FROM Payments WHERE id = ? FOR UPDATE");
        $pStmt->execute([$payId]);
        $jobId = (int)$pStmt->fetchColumn();
        if (!$jobId) {
            $pdo->rollBack();
            jsonErr('Pembayaran tidak ditemukan', 404);
        }

        $pdo->prepare("DELETE FROM Payments WHERE id = ?")->execute([$payId]);
        recalcJobPayment($pdo, $jobId);
        enqueueCashflowPaymentDelete($pdo, $payId);
        enqueueJobIntegrationSync($pdo, $jobId, false, true);
        completeMutationIdempotency($pdo, $idempotencyClaim, ['success' => true]);
        $pdo->commit();
        $idempotencyClaim['owner'] = false;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonErr('Gagal menghapus pembayaran: ' . $error->getMessage(), 500);
    }

    notifySSE('job_changed', ['action' => 'payment', 'id' => $jobId]);

    jsonOk();
}

jsonErr('Method not allowed', 405);

// === Helper: recalculate dp_amount & is_paid from Payments ===
function _recalcPayments(PDO $pdo, int $jobId): void {
    recalcJobPayment($pdo, $jobId);
}
