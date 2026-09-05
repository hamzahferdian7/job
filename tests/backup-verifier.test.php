<?php
declare(strict_types=1);

/**
 * Caption: regresi ini memastikan verifikator recovery tetap bekerja ketika operator memberi path relatif.
 */
$jobDir = dirname(__DIR__);
$timestamp = 'test-set';
$fixtureDir = sys_get_temp_dir() . '/bcm-backup-verifier-' . bin2hex(random_bytes(6));
$payloadDir = $fixtureDir . '/payload';

// Caption: penghapusan dibatasi ke direktori fixture acak agar test tidak menyentuh data aplikasi.
$removeFixture = static function (string $path) use (&$removeFixture): void {
    if (!is_dir($path)) {
        if (is_file($path)) unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $removeFixture($path . '/' . $entry);
    }
    rmdir($path);
};

$run = static function (array $command, string $cwd): array {
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
        null,
        ['bypass_shell' => true]
    );
    if (!is_resource($process)) return [127, '', 'proc_open gagal'];
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
};

try {
    if (!mkdir($payloadDir, 0700, true)) throw new RuntimeException('Fixture tidak dapat dibuat.');
    file_put_contents($payloadDir . '/marker.txt', "fixture aman\n");

    $databases = ['Dashboard_BCM', 'shop', 'mitra', 'JobQueue', 'Cashflow_BCM', 'whatsapp'];
    $sql = implode('', array_map(
        static fn(string $database): string => "-- Current Database: `{$database}`\n",
        $databases
    ));
    $files = [
        "backup_Dashboard_BCM_{$timestamp}.sql" => $sql,
        "media_{$timestamp}.tar.gz" => null,
        "integrations_{$timestamp}.tar.gz" => null,
        "source_{$timestamp}.tar.gz" => null,
        "config_{$timestamp}.tar.gz" => null,
    ];

    foreach ($files as $filename => $content) {
        $path = $fixtureDir . '/' . $filename;
        if ($content !== null) {
            file_put_contents($path, $content);
        } else {
            [$status, , $error] = $run(['tar', '-czf', $path, '-C', $payloadDir, '.'], $fixtureDir);
            if ($status !== 0) throw new RuntimeException('Fixture tar gagal: ' . trim($error));
        }
        file_put_contents($path . '.sha256', hash_file('sha256', $path) . '  ' . $filename . "\n");
    }
    file_put_contents(
        $fixtureDir . "/manifest_{$timestamp}.json",
        json_encode(['timestamp' => $timestamp, 'caption' => 'fixture regresi'], JSON_PRETTY_PRINT)
    );

    // Caption: working directory sengaja induk fixture sehingga argumen backup tetap relatif.
    [$status, $stdout, $stderr] = $run(
        [PHP_BINARY, $jobDir . '/tools/verify-backup-set.php', $timestamp, basename($fixtureDir)],
        dirname($fixtureDir)
    );
    if ($status !== 0 || !str_contains($stdout, 'SET BACKUP AMAN')) {
        throw new RuntimeException(trim($stderr . "\n" . $stdout));
    }
    echo "backup-verifier: path relatif, checksum, tar, database, dan manifest lulus\n";
} finally {
    $removeFixture($fixtureDir);
}
