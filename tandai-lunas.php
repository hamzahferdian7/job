<?php
ob_start();
require_once __DIR__ . '/db.php';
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

define('BUKTI_DIR', __DIR__ . '/designs/bukti-pelunasan');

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

$stmt = $pdo->prepare("SELECT id, order_number, status, total_price, diskon, dp_amount, is_paid FROM JobDetails WHERE id = ? LIMIT 1");
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job order tidak ditemukan', 404);
if ($job['status'] !== 'SIAP_JEMPUT') jsonErr('Job harus dalam status Siap Dijemput');
if ($job['is_paid']) jsonErr('Pembayaran sudah dikonfirmasi sebelumnya');

$sisa = max(0.0, (float)$job['total_price'] - (float)($job['diskon'] ?? 0) - (float)($job['dp_amount'] ?? 0));

// ── Validasi berdasarkan tipe ──────────────────────────────────────────────
if ($tipe !== 'langsung') {
    // Perlu foto + nominal
    $hasFile = !empty($_FILES['bukti']) && $_FILES['bukti']['error'] === UPLOAD_ERR_OK;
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
if (!empty($_FILES['bukti']) && $_FILES['bukti']['error'] === UPLOAD_ERR_OK) {
    if (!is_dir(BUKTI_DIR)) @mkdir(BUKTI_DIR, 0777, true);
    $origName  = basename($_FILES['bukti']['name'] ?? 'bukti.jpg');
    $ext       = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
        $orderSlug = preg_replace('/[^A-Za-z0-9\-]/', '-', $job['order_number']);
        $fname     = $orderSlug . '-bukti-' . date('Ymd-His') . '.' . $ext;
        $fpath     = BUKTI_DIR . '/' . $fname;
        if (move_uploaded_file($_FILES['bukti']['tmp_name'], $fpath)) {
            @chmod($fpath, 0644);
            $buktiPath = '/designs/bukti-pelunasan/' . $fname;
        }
    }
}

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
    try {
        $pdo->prepare("INSERT INTO Payments (job_id, amount, method, proof_url, recorded_by, notes) VALUES (?,?,?,?,?,?)")
            ->execute([$jobId, $payAmount, $payMethod, $buktiPath, $actor, 'Pelunasan']);
        recalcJobPayment($pdo, $jobId, true);
    } catch (Throwable $e2) {
        $pdo->prepare("UPDATE JobDetails SET is_paid = 1, updatedAt = NOW() WHERE id = ?")->execute([$jobId]);
    }
}

// ── Hitung komisi jika SQ asal ada CommissionConfig ─────────────────────
try { calculateCommission($pdo, $jobId); } catch (Exception $e) { /* silent */ }

$affectedIds = $allocation['affected_job_ids'] ?: [$jobId];
foreach ($affectedIds as $affectedJobId) {
    notifySSE('job_changed', ['action' => 'paid', 'id' => (int)$affectedJobId]);
    syncToMitra($pdo, (int)$affectedJobId);
    syncClientOmset($pdo, (int)$affectedJobId);
}
syncCashflowJobPaymentsForJobs($pdo, $affectedIds);

jsonOk([
    'message'   => 'Pembayaran berhasil dikonfirmasi.',
    'buktiPath' => $buktiPath,
    'nominal'   => $nominal ?: round($sisa),
    'allocation' => $allocation,
]);
