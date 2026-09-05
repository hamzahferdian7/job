<?php
/**
 * Caption: pulihkan URL bukti DP lama dari proof_index hanya bila job, status,
 * file fisik, dan record DP tujuan semuanya cocok tanpa ambiguitas.
 *
 * Pemakaian:
 *   php tools/recover-payment-proofs.php          # audit / dry-run
 *   php tools/recover-payment-proofs.php --apply  # isi proof_url yang kosong
 */

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/payment-proof-lib.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$apply = in_array('--apply', $argv, true);
$pdo = getDB();
$indexPath = dirname(__DIR__) . '/payment/proof_index.json';
$proofIndex = is_file($indexPath) ? json_decode((string)file_get_contents($indexPath), true) : [];
if (!is_array($proofIndex)) $proofIndex = [];

$usedStmt = $pdo->query("SELECT proof_url FROM Payments WHERE proof_url IS NOT NULL AND proof_url != ''");
$usedUrls = array_fill_keys(array_map('strval', $usedStmt->fetchAll(PDO::FETCH_COLUMN)), true);
$candidateStmt = $pdo->prepare(
    "SELECT id, job_id, amount, proof_url, notes, created_at
     FROM Payments
     WHERE job_id = ? AND amount > 0
     ORDER BY created_at ASC, id ASC"
);

$recoverable = [];
$skipped = [];
foreach ($proofIndex as $rawJobId => $statusProofs) {
    $jobId = (int)$rawJobId;
    $proofUrl = is_array($statusProofs) ? trim((string)($statusProofs['DP_MASUK'] ?? '')) : '';
    if ($jobId <= 0 || $proofUrl === '') continue;
    if (isset($usedUrls[$proofUrl])) {
        $skipped[] = ['job_id' => $jobId, 'proof_url' => $proofUrl, 'reason' => 'sudah_terhubung'];
        continue;
    }
    if (!jobPaymentProofUrlExists($proofUrl)) {
        $skipped[] = ['job_id' => $jobId, 'proof_url' => $proofUrl, 'reason' => 'file_tidak_ada'];
        continue;
    }
    if (preg_match('/^job\d+-/i', basename(parse_url($proofUrl, PHP_URL_PATH) ?: $proofUrl))) {
        $skipped[] = ['job_id' => $jobId, 'proof_url' => $proofUrl, 'reason' => 'foto_status_bukan_bukti_bayar'];
        continue;
    }

    $candidateStmt->execute([$jobId]);
    $allPayments = $candidateStmt->fetchAll(PDO::FETCH_ASSOC);
    $blankPayments = array_values(array_filter(
        $allPayments,
        static fn(array $payment): bool => trim((string)($payment['proof_url'] ?? '')) === ''
    ));
    $dpPayments = array_values(array_filter(
        $blankPayments,
        static fn(array $payment): bool => str_starts_with((string)($payment['notes'] ?? ''), 'DP saat buat nota')
            || str_contains(strtolower((string)($payment['notes'] ?? '')), 'backfill')
    ));

    // Caption: hanya record DP eksplisit yang boleh menerima bukti; foto status tidak boleh ditebak.
    $payments = count($dpPayments) === 1 ? $dpPayments : [];
    if (count($payments) !== 1) {
        $skipped[] = [
            'job_id' => $jobId,
            'proof_url' => $proofUrl,
            'reason' => !$blankPayments ? 'record_dp_tidak_ditemukan' : 'record_dp_ambigu',
            'candidate_payment_ids' => array_map('intval', array_column($blankPayments, 'id')),
        ];
        continue;
    }

    $recoverable[] = [
        'payment_id' => (int)$payments[0]['id'],
        'job_id' => $jobId,
        'proof_url' => $proofUrl,
        'amount' => (float)$payments[0]['amount'],
        'created_at' => $payments[0]['created_at'],
    ];
    $usedUrls[$proofUrl] = true;
}

$updated = [];
if ($apply && $recoverable) {
    // Caption: laporan sebelum perubahan memungkinkan setiap URL dikosongkan kembali bila diperlukan.
    $backupDir = dirname(__DIR__) . '/backups';
    if (!is_dir($backupDir) && !@mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
        throw new RuntimeException('Folder backup recovery tidak dapat dibuat');
    }
    $backupPath = $backupDir . '/payment-proof-recovery-' . date('Ymd-His') . '.json';
    if (@file_put_contents($backupPath, json_encode($recoverable, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
        throw new RuntimeException('Laporan backup recovery tidak dapat disimpan');
    }

    $pdo->beginTransaction();
    try {
        $updateStmt = $pdo->prepare(
            "UPDATE Payments SET proof_url = ?
             WHERE id = ? AND job_id = ? AND (proof_url IS NULL OR proof_url = '')"
        );
        foreach ($recoverable as $row) {
            $updateStmt->execute([$row['proof_url'], $row['payment_id'], $row['job_id']]);
            if ($updateStmt->rowCount() === 1) $updated[] = $row;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    // Caption: sinkronisasi lampiran dijalankan sesudah commit supaya transaksi DB tetap singkat.
    syncCashflowJobPaymentsForJobs($pdo, array_column($updated, 'job_id'), true);
}

$report = [
    'mode' => $apply ? 'apply' : 'dry-run',
    'recoverable_count' => count($recoverable),
    'updated_count' => count($updated),
    'backup_path' => $backupPath ?? null,
    'recoverable' => $recoverable,
    'skipped_count' => count($skipped),
    'skipped' => $skipped,
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
