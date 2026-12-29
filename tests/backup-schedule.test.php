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

// Caption: instalasi lama tanpa setting harus tetap memenuhi RPO baku SQL dua belas jam dan config enam jam.
$defaults = BcmBackupSchedule::normalize([]);
scheduleAssert($defaults === [
    'sql' => 'every_12h',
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
    'sql' => $now - (12 * 3600),
    'config' => $now - (2 * 3600),
    'source' => $now - (25 * 3600),
    'integrations' => $now - (23 * 3600),
    'media' => null,
], $now);
scheduleAssert($due === ['sql', 'source', 'media'], 'keputusan jatuh tempo tidak sesuai umur arsip');
scheduleAssert(!in_array('sql', BcmBackupSchedule::dueTypes($defaults, ['sql' => $now - 43199], $now), true), 'SQL dibuat sebelum 12 jam');

// Caption: pemeriksaan terlewat dapat dicoba ulang lewat tengah malam tanpa mengulang backup yang sudah selesai.
$nightly = BcmBackupSchedule::validateSubmitted(array_merge($defaults, ['media' => 'nightly']));
$wibTime = static fn(string $local): int => (new DateTimeImmutable($local, new DateTimeZone('Asia/Jakarta')))->getTimestamp();
$mediaDue = static fn(string $local, ?int $last): bool => in_array(
    'media',
    BcmBackupSchedule::dueTypes($nightly, ['media' => $last], $wibTime($local)),
    true
);
$day = '2026-12-05 ';
$tomorrow = '2026-12-06 ';
scheduleAssert(!$mediaDue($day . '15:10:00', null), 'media malam jatuh tempo pada siang hari');
scheduleAssert(!$mediaDue($day . '22:09:59', null), 'media mulai sebelum slot timer');
scheduleAssert($mediaDue($day . '22:10:00', $wibTime($day . '15:00:00')), 'slot pertama media malam terlewat');
scheduleAssert($mediaDue($tomorrow . '01:10:00', null), 'percobaan ulang setelah tengah malam terlewat');
scheduleAssert(!$mediaDue($tomorrow . '01:10:00', $wibTime($day . '22:45:00')), 'media terulang dalam malam yang sama');
scheduleAssert(!$mediaDue($tomorrow . '06:00:00', null), 'media dimulai setelah slot malam tutup');

// Caption: pemetaan nama file memastikan scheduler membaca jenis arsip yang benar.
$temporary = sys_get_temp_dir() . '/bcm-schedule-test-' . bin2hex(random_bytes(4));
mkdir($temporary, 0700, true);
try {
    $sql = $temporary . '/backup_Dashboard_BCM_2026-10-11_000000.sql';
    $config = $temporary . '/config_2026-10-11_000000.tar.gz';
    $media = $temporary . '/media_2026-10-11_000000.zip';
    file_put_contents($sql, 'sql');
    file_put_contents($config, 'config');
    file_put_contents($media, 'media');
    file_put_contents($sql . '.sha256', 'checksum fixture');
    file_put_contents($config . '.sha256', 'checksum fixture');
    touch($sql, $now - 60);
    touch($config, $now - 120);
    touch($media, $now - 180);
    $latest = BcmBackupSchedule::latestArtifactTimes($temporary);
    scheduleAssert($latest['sql'] === $now - 60, 'mtime SQL tidak terbaca');
    scheduleAssert($latest['config'] === $now - 120, 'mtime config tidak terbaca');
    scheduleAssert($latest['media'] === null, 'media yang belum mempunyai checksum ikut dihitung');
    file_put_contents($media . '.sha256', 'checksum fixture');
    scheduleAssert(BcmBackupSchedule::latestArtifactTimes($temporary)['media'] === $now - 180, 'media dengan checksum tidak terbaca');
} finally {
    foreach (glob($temporary . '/*') ?: [] as $file) unlink($file);
    rmdir($temporary);
}

echo "backup-schedule: jadwal per jenis dan keputusan jatuh tempo lulus\n";
