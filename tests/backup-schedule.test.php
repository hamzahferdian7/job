<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Backup/BackupSchedule.php';

/** Caption: helper gagal keras agar regresi jadwal langsung menghentikan rangkaian tes. */
function scheduleAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "backup-schedule: {$message}\n");
        exit(1);
    }
}

// Caption: instalasi lama tanpa setting harus tetap memenuhi RPO baku enam jam dan harian.
$defaults = BcmBackupSchedule::normalize([]);
scheduleAssert($defaults === [
    'sql' => 'every_6h',
    'config' => 'every_6h',
    'source' => 'daily',
    'integrations' => 'daily',
    'media' => 'daily',
], 'nilai baku berubah');

// Caption: interval SQL mingguan sengaja ditolak agar data keuangan tidak kehilangan jaring pengaman.
$unsafeRejected = false;
try {
    BcmBackupSchedule::validateSubmitted(array_merge($defaults, ['sql' => 'weekly']));
} catch (InvalidArgumentException) {
    $unsafeRejected = true;
}
scheduleAssert($unsafeRejected, 'interval SQL yang tidak aman tidak ditolak');

// Caption: scheduler menilai umur arsip aktual dan menggabungkan semua jenis yang jatuh tempo.
$now = 2_000_000_000;
$due = BcmBackupSchedule::dueTypes($defaults, [
    'sql' => $now - (7 * 3600),
    'config' => $now - (2 * 3600),
    'source' => $now - (25 * 3600),
    'integrations' => $now - (23 * 3600),
    'media' => null,
], $now);
scheduleAssert($due === ['sql', 'source', 'media'], 'keputusan jatuh tempo tidak sesuai umur arsip');

// Caption: pemetaan nama file memastikan scheduler membaca jenis arsip yang benar.
$temporary = sys_get_temp_dir() . '/bcm-schedule-test-' . bin2hex(random_bytes(4));
mkdir($temporary, 0700, true);
try {
    $sql = $temporary . '/backup_Dashboard_BCM_2026-10-11_000000.sql';
    $config = $temporary . '/config_2026-10-11_000000.tar.gz';
    file_put_contents($sql, 'sql');
    file_put_contents($config, 'config');
    touch($sql, $now - 60);
    touch($config, $now - 120);
    $latest = BcmBackupSchedule::latestArtifactTimes($temporary);
    scheduleAssert($latest['sql'] === $now - 60, 'mtime SQL tidak terbaca');
    scheduleAssert($latest['config'] === $now - 120, 'mtime config tidak terbaca');
    scheduleAssert($latest['media'] === null, 'media kosong tidak dikenali');
} finally {
    foreach (glob($temporary . '/*') ?: [] as $file) unlink($file);
    rmdir($temporary);
}

echo "backup-schedule: jadwal per jenis dan keputusan jatuh tempo lulus\n";
