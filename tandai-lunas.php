<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/payment-proof-lib.php';
/**
 * POST /tandai-lunas.php  (multipart/form-data)
 * Auth: Bearer JWT (job_admin, job_finance, job_finishing)
 *
 * Tandai job SIAP_JEMPUT sebagai lunas.
 * Field:
 *   jobId     (int, wajib)
 *   tipe      'langsung' → sisa ≤ Rp 50.000, tanpa foto
 *             kosong     → sisa > Rp 50.000, wajib foto + nominal
 *   nominal   (int, wajib jika tipe bukan 'langsung')
 *   bukti     (file, wajib jika tipe bukan 'langsung')
 *
 * Efek: is_paid = 1 (dp_amount TIDAK diubah — tetap nilai DP aktual yang tersimpan)
 */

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
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload  = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$perms = (array)($payload['permissions'] ?? []);
if (!array_intersect($perms, ['job_admin', 'job_finance', 'job_finishing'])) jsonErr('Tidak ada izin', 403);

$jobId   = (int)($_POST['jobId'] ?? 0);
$tipe    = trim($_POST['tipe']   ?? '');
$nominal = (int)($_POST['nominal'] ?? 0);

if (!$jobId) jsonErr('jobId tidak valid');

try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $payload);

$stmt = $pdo->prepare("SELECT id, order_number, sales_name, status, customer_phone, date_in, total_price, diskon, dp_amount, is_paid FROM JobDetails WHERE id = ? LIMIT 1");
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job order tidak ditemukan', 404);
if ($job['status'] !== 'SIAP_JEMPUT') jsonErr('Job harus dalam status Siap Dijemput');
if (MitraTempo::applies($job)) jsonErr(MitraTempo::MESSAGE, 422);
if ($job['is_paid']) jsonErr('Pembayaran sudah dikonfirmasi sebelumnya');

$isAdmin = in_array('job_admin', $perms, true);
$isFinishing = in_array('job_finishing', $perms, true);
$isSales = in_array('job_finance', $perms, true);
$actorName = trim((string)($payload['name'] ?? $payload['username'] ?? ''));
$isOwner = $actorName !== '' && strcasecmp(trim((string)($job['sales_name'] ?? '')), $actorName) === 0;
if (!$isAdmin && !$isFinishing && !($isSales && $isOwner)) {
    jsonErr('Akses ditolak: sales hanya dapat mengonfirmasi pembayaran job miliknya sendiri', 403);
}

$sisa = max(0.0, (float)$job['total_price'] - (float)($job['diskon'] ?? 0) - (float)($job['dp_amount'] ?? 0));

// ── Validasi berdasarkan tipe ──────────────────────────────────────────────
if ($tipe !== 'langsung') {
    // Perlu foto + nominal
    $hasFile = !empty($_FILES['bukti']) && (int)($_FILES['bukti']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($sisa > 50000 && !$hasFile) jsonErr('Foto bukti pembayaran harus diupload');
    if ($sisa > 50000 && $nominal <= 0) jsonErr('Nominal pembayaran harus diisi');
    if ($sisa > 50000 && $nominal < $sisa) {
        // Kurang bayar — cek toleransi (lebih bayar selalu OK)
        $tolPctRow = $pdo->query("SELECT value FROM Settings WHERE `key`='payment_tolerance_pct' LIMIT 1")->fetchColumn();
        $tolMaxRow = $pdo->query("SELECT value FROM Settings WHERE `key`='payment_tolerance_max' LIMIT 1")->fetchColumn();
        // Fallback: cek key lama 'payment_tolerance_min' jika 'max' belum ada
        if ($tolMaxRow === false) $tolMaxRow = $pdo->query("SELECT value FROM Settings WHERE `key`='payment_tolerance_min' LIMIT 1")->fetchColumn();
        $tolPct = $tolPctRow !== false ? (float)$tolPctRow / 100 : 0.10;
        $tolMax = $tolMaxRow !== false ? (float)$tolMaxRow : 50000;
        // Toleransi = persentase, tapi tidak boleh melebihi batas maks Rp
        $toleransi = min($sisa * $tolPct, $tolMax);
        $kurang = $sisa - $nominal;
        if ($kurang > $toleransi) {
            jsonErr('Nominal Rp ' . number_format($nominal, 0, ',', '.') .
                    ' kurang dari sisa tagihan Rp ' . number_format(round($sisa), 0, ',', '.') .
                    ' (toleransi ' . round($tolPct * 100) . '% maks Rp ' . number_format(round($toleransi), 0, ',', '.') . ')');
        }
    }
}

// ── Simpan foto bukti (jika ada) ──────────────────────────────────────────
$buktiPath = null;
if (!empty($_FILES['bukti']) && (int)($_FILES['bukti']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    try {
        $buktiPath = storeJobPaymentProof($_FILES['bukti'], $jobId, (string)$job['order_number'], 'finishing');
    } catch (PaymentProofUploadException $e) {
        jsonErr($e->getMessage(), $e->httpStatus);
    }
}

// Caption: pembayaran tidak boleh dicatat bila foto wajib gagal disimpan permanen.
if ($sisa > 50000 && !$buktiPath) jsonErr('Bukti pembayaran wajib tersimpan sebelum pelunasan dicatat', 500);

// ── Insert Payments record untuk pelunasan ─────────────────────────────────
$payAmount = $nominal ?: round($sisa);
$payMethod = ($tipe === 'langsung') ? 'tunai' : (!empty($buktiPath) ? 'transfer' : 'tunai');
$actor = $payload['name'] ?? $payload['username'] ?? 'system';
$allocation = ['affected_job_ids' => [$jobId], 'allocations' => []];
try {
    $allocation = recordPaymentWithAllocation(
        $pdo,
        $jobId,
        $payAmount,
        $payMethod,
        $buktiPath,
        $actor,
        'Pelunasan',
        true,
        true
    );
} catch (Throwable $e) {
    error_log('Gagal mencatat pelunasan job #' . $jobId . ': ' . $e->getMessage());
    jsonErr('Bukti tersimpan, tetapi riwayat pembayaran gagal dicatat. Hubungi admin dan jangan upload ulang.', 500);
}

// Caption: simpan indeks cadangan hanya setelah relasi Payments berhasil dibuat.
rememberJobPaymentProof($jobId, $buktiPath);

// ── Hitung komisi jika SQ asal ada CommissionConfig ─────────────────────
try { calculateCommission($pdo, $jobId); } catch (Exception $e) { /* silent */ }

$affectedIds = $allocation['affected_job_ids'] ?: [$jobId];
foreach ($affectedIds as $affectedJobId) {
    notifySSE('job_changed', ['action' => 'paid', 'id' => (int)$affectedJobId]);
    enqueueJobIntegrationSync($pdo, (int)$affectedJobId, true, false);
    syncClientOmset($pdo, (int)$affectedJobId);
    $affectedAmount = (int)$affectedJobId === $jobId ? (float)($allocation['source_amount'] ?? $payAmount) : 0.0;
    foreach (($allocation['allocations'] ?? []) as $allocationRow) {
        if ((int)($allocationRow['job_id'] ?? 0) === (int)$affectedJobId) {
            $affectedAmount = (float)($allocationRow['amount'] ?? 0);
            break;
        }
    }
    shopNotifyWaGroupForJob($pdo, (int)$affectedJobId, 'payment', [
        'event_key' => 'payment:lunas:' . ((int)($allocation['source_payment_id'] ?? 0) ?: $jobId) . ':' . (int)$affectedJobId,
        'payment_id' => (int)($allocation['source_payment_id'] ?? 0),
        'amount' => $affectedAmount > 0 ? $affectedAmount : $payAmount,
        'method' => $payMethod,
        'actor' => $actor,
        'note' => 'Pelunasan',
    ]);
}
foreach ($affectedIds as $affectedJobId) {
    enqueueJobIntegrationSync($pdo, (int)$affectedJobId, false, true);
}

jsonOk([
    'message'   => 'Pembayaran berhasil dikonfirmasi.',
    'buktiPath' => $buktiPath,
    'nominal'   => $nominal ?: round($sisa),
    'allocation' => $allocation,
]);
