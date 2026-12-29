<?php
declare(strict_types=1);

/**
 * Caption: verifikator recovery memeriksa satu set bertimestamp sama sebelum operator menyentuh database.
 * Pemakaian: php tools/verify-backup-set.php 2026-09-03_101150 /lokasi/backup
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/Backup/BackupZip.php';

$timestamp = trim((string)($argv[1] ?? ''));
$directory = rtrim((string)($argv[2] ?? dirname(__DIR__) . '/backups'), '/');
if ($timestamp === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $timestamp)) {
    fwrite(STDERR, "Timestamp wajib dan hanya boleh berisi huruf, angka, garis bawah, atau strip.\n");
    exit(2);
}
if (!is_dir($directory)) {
    fwrite(STDERR, "Direktori backup tidak ditemukan.\n");
    exit(2);
}
$resolvedDirectory = realpath($directory);
if ($resolvedDirectory === false) {
    fwrite(STDERR, "Path absolut direktori backup tidak dapat ditentukan.\n");
    exit(2);
}
// Caption: semua pemeriksaan memakai path absolut agar tetap benar saat proc_open mengganti working directory.
$directory = $resolvedDirectory;

$files = [
    'sql' => "backup_Dashboard_BCM_{$timestamp}.sql",
    'media' => "media_{$timestamp}.tar.gz",
    'integrations' => "integrations_{$timestamp}.tar.gz",
    'source' => "source_{$timestamp}.tar.gz",
    'config' => "config_{$timestamp}.tar.gz",
];
$requiredDatabases = ['Dashboard_BCM', 'shop', 'mitra', 'JobQueue', 'Cashflow_BCM', 'whatsapp'];
$failures = [];

foreach ($files as $type => $filename) {
    // Caption: ZIP baru diprioritaskan; set lama tetap memakai arsip tar yang sudah ada.
    if ($type !== 'sql' && is_file($directory . "/{$type}_{$timestamp}.zip")) {
        $filename = "{$type}_{$timestamp}.zip";
    }
    $path = $directory . '/' . $filename;
    $checksumPath = $path . '.sha256';
    if (!is_file($path) || filesize($path) < 1) {
        $failures[] = "{$type}: file hilang/kosong ({$filename})";
        continue;
    }
    if (!is_file($checksumPath)) {
        $failures[] = "{$type}: checksum hilang ({$filename}.sha256)";
        continue;
    }

    $checksumLine = trim((string)file_get_contents($checksumPath));
    $expected = strtolower((string)strtok($checksumLine, " \t"));
    $actual = strtolower((string)hash_file('sha256', $path));
    if (!preg_match('/^[a-f0-9]{64}$/', $expected) || !hash_equals($expected, $actual)) {
        $failures[] = "{$type}: checksum TIDAK COCOK";
        continue;
    }

    if (str_ends_with($filename, '.zip')) {
        try {
            BcmBackupZip::verify($path);
        } catch (Throwable $error) {
            $failures[] = "{$type}: " . $error->getMessage();
            continue;
        }
    } elseif ($type !== 'sql') {
        $process = proc_open(
            ['tar', '-tzf', $path],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'wb'], 2 => ['pipe', 'w']],
            $pipes,
            $directory,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            $failures[] = "{$type}: tar tidak dapat dijalankan";
            continue;
        }
        fclose($pipes[0]);
        $tarError = trim(stream_get_contents($pipes[2]) ?: '');
        fclose($pipes[2]);
        if (proc_close($process) !== 0) $failures[] = "{$type}: archive rusak ({$tarError})";
    }

    echo strtoupper($type) . ': checksum OK (' . number_format((int)filesize($path)) . " bytes)\n";
}

$sqlPath = $directory . '/' . $files['sql'];
if (is_file($sqlPath)) {
    $sql = fopen($sqlPath, 'rb');
    $found = [];
    while (is_resource($sql) && ($line = fgets($sql)) !== false) {
        if (preg_match('/^-- Current Database: `([^`]+)`/', $line, $match)) $found[$match[1]] = true;
    }
    if (is_resource($sql)) fclose($sql);
    foreach ($requiredDatabases as $database) {
        if (empty($found[$database])) $failures[] = 'sql: database wajib hilang: ' . $database;
    }
}

$manifestPath = $directory . "/manifest_{$timestamp}.json";
if (!is_file($manifestPath)) {
    $failures[] = 'manifest: file hilang';
} else {
    $manifest = json_decode((string)file_get_contents($manifestPath), true);
    if (!is_array($manifest)) $failures[] = 'manifest: JSON rusak';
}

if ($failures) {
    fwrite(STDERR, "SET BACKUP TIDAK AMAN:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "SET BACKUP AMAN UNTUK TAHAP RECOVERY BERIKUTNYA.\n";
