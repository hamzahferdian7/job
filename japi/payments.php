<?php
/**
 * Payments API
 * GET    /japi/payments.php?job_id=X  → list pembayaran untuk job
 * POST   /japi/payments.php           → tambah pembayaran baru
 * DELETE /japi/payments.php?id=X      → hapus pembayaran (admin only)
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data = []) { echo json_encode(array_merge(['success' => true], $data)); exit; }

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
    $stmt = $pdo->prepare("SELECT * FROM Payments WHERE job_id = ? ORDER BY created_at ASC");
    $stmt->execute([$jobId]);
    echo json_encode(['data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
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
    $jStmt = $pdo->prepare("SELECT id, sales_name, status, total_price, diskon FROM JobDetails WHERE id = ? AND status != 'DELETE'");
    $jStmt->execute([$jobId]);
    $job = $jStmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) jsonErr('Job tidak ditemukan', 404);

    // Permission: admin, sales pemilik, finishing (dalam tupoksi)
    $isOwner = ($myName && $job['sales_name'] === $myName);
    $finStatuses = ['FINISHING','QC','SIAP_JEMPUT'];
    $canFinishing = $isFinishing && in_array($job['status'], $finStatuses);
    if (!$isAdmin && !$isOwner && !$canFinishing) {
        jsonErr('Akses ditolak: bukan admin, sales pemilik, atau finishing', 403);
    }

    if ($action === 'redistribute_overpay') {
        if (!$isAdmin) jsonErr('Hanya admin yang bisa mengalokasikan lebih bayar', 403);
        try {
            $alloc = redistributeExistingOverpayment($pdo, $jobId, $myName ?: 'system');
        } catch (Throwable $e) {
            jsonErr('Gagal alokasi: ' . $e->getMessage(), 500);
        }
        foreach ($alloc['affected_job_ids'] ?: [$jobId] as $affectedJobId) {
            notifySSE('job_changed', ['action' => 'payment', 'id' => (int)$affectedJobId]);
            syncToMitra($pdo, (int)$affectedJobId);
        }
        jsonOk(['allocation' => $alloc]);
    }

    if ($amount <= 0) jsonErr('Nominal harus lebih dari 0');

    // Simpan bukti foto (jika ada)
    $proofUrl = null;
    if (!empty($_FILES['proof']) && $_FILES['proof']['error'] === UPLOAD_ERR_OK) {
        $proofDir = dirname(__DIR__) . '/designs/bukti-pembayaran';
        if (!is_dir($proofDir)) @mkdir($proofDir, 0777, true);
        $ext = strtolower(pathinfo($_FILES['proof']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg','jpeg','png','webp'])) $ext = 'jpg';
        $fname = 'pay-' . $jobId . '-' . date('Ymd-His') . '.' . $ext;
        $fpath = $proofDir . '/' . $fname;
        if (move_uploaded_file($_FILES['proof']['tmp_name'], $fpath)) {
            @chmod($fpath, 0644);
            $proofUrl = '/designs/bukti-pembayaran/' . $fname;
        }
    }

    try {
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
    } catch (Throwable $e) {
        jsonErr('Gagal menyimpan pembayaran: ' . $e->getMessage(), 500);
    }

    foreach ($alloc['affected_job_ids'] ?: [$jobId] as $affectedJobId) {
        notifySSE('job_changed', ['action' => 'payment', 'id' => $affectedJobId]);
        syncToMitra($pdo, (int)$affectedJobId);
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

    $pStmt = $pdo->prepare("SELECT job_id FROM Payments WHERE id = ?");
    $pStmt->execute([$payId]);
    $jobId = (int)$pStmt->fetchColumn();
    if (!$jobId) jsonErr('Pembayaran tidak ditemukan', 404);

    $pdo->prepare("DELETE FROM Payments WHERE id = ?")->execute([$payId]);
    recalcJobPayment($pdo, $jobId);
    notifySSE('job_changed', ['action' => 'payment', 'id' => $jobId]);
    deleteCashflowJobPayment($payId);
    syncCashflowJobPaymentsForJob($pdo, $jobId);

    jsonOk();
}

jsonErr('Method not allowed', 405);

// === Helper: recalculate dp_amount & is_paid from Payments ===
function _recalcPayments(PDO $pdo, int $jobId): void {
    recalcJobPayment($pdo, $jobId);
}
