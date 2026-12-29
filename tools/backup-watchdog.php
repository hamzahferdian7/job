<?php
declare(strict_types=1);

/** Caption: watchdog membuat systemd gagal bila backup terakhir error atau lebih tua dari 30 jam. */
$statusPath = dirname(__DIR__) . '/backups/.backup-health.json';
if (!is_file($statusPath)) {
    fwrite(STDERR, "Health backup belum tersedia. Jalankan backup penuh.\n");
    exit(1);
}

$status = json_decode((string)file_get_contents($statusPath), true);
$finishedAt = strtotime((string)($status['finishedAt'] ?? ''));
if (($status['status'] ?? '') !== 'ok') {
    fwrite(STDERR, "Backup terakhir berstatus error. Periksa tab Backup & Cloud.\n");
    exit(1);
}
if (!$finishedAt || $finishedAt < time() - (30 * 3600)) {
    fwrite(STDERR, "Backup terakhir lebih tua dari 30 jam. Periksa timer dan storage.\n");
    exit(1);
}

// Caption: status cloud dinilai dari heartbeat PC dan bukti verifikasi, dengan antrian baru masih kuning.
$process = proc_open([PHP_BINARY, dirname(__DIR__) . '/japi/backup.php', '--healthcheck'], [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
if (!is_resource($process)) exit(1);
$result = proc_close($process);
if ($result === 2) exit(0);
if ($result !== 0) exit(1);

echo "Backup sehat; verifikasi terakhir " . date('c', $finishedAt) . ".\n";
