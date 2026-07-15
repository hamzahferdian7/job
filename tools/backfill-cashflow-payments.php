<?php
require_once dirname(__DIR__) . '/db.php';

date_default_timezone_set('Asia/Jakarta');

$mode = $argv[1] ?? '--dry-run';
$apply = $mode === '--apply';
if (!in_array($mode, ['--dry-run', '--apply'], true)) {
    fwrite(STDERR, "Usage: php tools/backfill-cashflow-payments.php [--dry-run|--apply]\n");
    exit(1);
}

$pdo = getDB();
$stmt = $pdo->query(
    "SELECT DISTINCT j.id
     FROM JobDetails j
     JOIN Payments p ON p.job_id = j.id
     WHERE p.amount > 0
       AND j.status != 'DELETE'
     ORDER BY j.id ASC"
);
$jobIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

$summary = [
    'jobs_seen' => count($jobIds),
    'jobs_eligible' => 0,
    'payments_syncable' => 0,
    'payments_delete_markers' => 0,
    'amount_syncable' => 0.0,
];

foreach ($jobIds as $jobId) {
    $payloads = cashflowJobPaymentPayloads($pdo, $jobId);
    $syncable = array_values(array_filter($payloads, fn($p) => empty($p['delete'])));
    if (!$syncable) {
        $summary['payments_delete_markers'] += count($payloads);
        if ($apply && $payloads) {
            syncCashflowJobPaymentsForJob($pdo, $jobId);
            echo "Cleaned job #{$jobId} (" . count($payloads) . " delete markers)\n";
        }
        continue;
    }

    $summary['jobs_eligible']++;
    foreach ($syncable as $payload) {
        $summary['payments_syncable']++;
        $summary['amount_syncable'] += (float)($payload['amount'] ?? 0);
        if (!$apply) {
            echo sprintf(
                "[DRY] #%d %s Rp %s\n",
                (int)$payload['payment_id'],
                $payload['description'],
                number_format((float)$payload['amount'], 0, ',', '.')
            );
        }
    }

    if ($apply) {
        syncCashflowJobPaymentsForJob($pdo, $jobId);
        echo "Synced job #{$jobId} (" . count($syncable) . " payments)\n";
    }
}

echo json_encode([
    'mode' => $apply ? 'apply' : 'dry-run',
    'summary' => [
        'jobs_seen' => $summary['jobs_seen'],
        'jobs_eligible' => $summary['jobs_eligible'],
        'payments_syncable' => $summary['payments_syncable'],
        'payments_delete_markers' => $summary['payments_delete_markers'],
        'amount_syncable' => round($summary['amount_syncable'], 2),
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
