<?php

/**
 * Caption operasi: worker CLI memproses sinkronisasi Mitra/Cashflow di luar
 * PHP-FPM sehingga gangguan integrasi tidak membekukan tombol Dashboard.
 */

require_once dirname(__DIR__) . '/db.php';

$options = getopt('', ['once', 'health', 'ensure', 'max::', 'sleep::']);
$runOnce = array_key_exists('once', $options);
$showHealth = array_key_exists('health', $options);
$ensureOnly = array_key_exists('ensure', $options);
$maxPerCycle = max(1, min(200, (int)($options['max'] ?? 25)));
$sleepSeconds = max(1, min(30, (int)($options['sleep'] ?? 1)));
$workerId = substr(gethostname() . ':' . getmypid(), 0, 80);

/** Caption koneksi: proses panjang membuat ulang PDO setelah kegagalan server/database. */
function integrationWorkerConnection(): array
{
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $outbox = new \App\Integration\JobIntegrationOutbox($pdo);
    $outbox->ensureSchema();
    return [$pdo, $outbox];
}

[$pdo, $outbox] = integrationWorkerConnection();
if ($ensureOnly) {
    // Caption deploy: tabel idempotensi disiapkan di luar klik pertama operator.
    (new \App\Http\MutationIdempotencyStore($pdo))->ensureSchema();
    echo "Skema outbox dan idempotensi siap.\n";
    exit(0);
}
if ($showHealth) {
    echo json_encode($outbox->health(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

// Caption mutex: pemeriksaan health tetap boleh berjalan ketika daemon aktif,
// tetapi hanya satu proses yang boleh mengambil dan mengeksekusi antrean.
$lockPath = sys_get_temp_dir() . '/dashboard-bcm-integration-outbox.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Worker integrasi lain masih aktif.\n");
    exit(2);
}

do {
    $processed = 0;
    try {
        while ($processed < $maxPerCycle && ($row = $outbox->claimNext($workerId))) {
            try {
                $jobId = (int)$row['job_id'];
                if (($row['destination'] ?? '') === 'mitra') {
                    syncToMitra($pdo, $jobId, true);
                } elseif (($row['destination'] ?? '') === 'cashflow') {
                    $ok = syncCashflowJobPaymentsForJob($pdo, $jobId, !empty($row['replace_attachment']));
                    if (!$ok) throw new RuntimeException('Sinkronisasi Cashflow ditolak atau tidak dapat dihubungi');
                } elseif (($row['destination'] ?? '') === 'cashflow_delete') {
                    if (!deleteCashflowJobPayment($jobId)) {
                        throw new RuntimeException('Penghapusan transaksi Cashflow ditolak atau tidak dapat dihubungi');
                    }
                } else {
                    throw new RuntimeException('Tujuan outbox tidak dikenal');
                }
                $outbox->complete($row);
            } catch (Throwable $error) {
                $outbox->fail($row, $error);
                error_log(sprintf(
                    'Outbox integrasi gagal job #%d tujuan %s: %s',
                    (int)($row['job_id'] ?? 0),
                    (string)($row['destination'] ?? '-'),
                    $error->getMessage()
                ));
            }
            $processed++;
        }
    } catch (Throwable $error) {
        error_log('Worker outbox kehilangan koneksi: ' . $error->getMessage());
        sleep($sleepSeconds);
        try {
            [$pdo, $outbox] = integrationWorkerConnection();
        } catch (Throwable $reconnectError) {
            error_log('Worker outbox gagal menyambung ulang: ' . $reconnectError->getMessage());
        }
    }

    if ($runOnce) break;
    if ($processed === 0) sleep($sleepSeconds);
} while (true);

exit(0);
