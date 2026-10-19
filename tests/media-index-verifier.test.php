<?php
declare(strict_types=1);

$jobDirectory = dirname(__DIR__);
$root = sys_get_temp_dir() . '/bcm-media-index-' . bin2hex(random_bytes(6));
$mediaRoot = $root . '/Media';
$indexPath = $root . '/latest-media-index.json';

/** Caption: fixture verifikator dibatasi ke direktori acak agar data produksi tidak tersentuh. */
$removeFixture = static function (string $path) use (&$removeFixture): void {
    if (is_file($path) || is_link($path)) { unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $removeFixture($path . '/' . $entry);
    }
    rmdir($path);
};

$run = static function (array $command): array {
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) return [127, '', 'proc_open gagal'];
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
};

try {
    mkdir($mediaRoot . '/Job/Payment', 0700, true);
    mkdir($mediaRoot . '/DXF/Pelanggan', 0700, true);
    $payloads = [
        'Job/Payment/bukti.jpg' => 'bukti-fixture',
        'DXF/Pelanggan/desain.dxf' => 'dxf-fixture',
    ];
    $entries = [];
    foreach ($payloads as $relative => $content) {
        $path = $mediaRoot . '/' . $relative;
        file_put_contents($path, $content);
        $entries[] = ['path' => $relative, 'size' => filesize($path), 'modifiedAt' => filemtime($path), 'sha256' => hash_file('sha256', $path)];
    }
    file_put_contents($indexPath, json_encode(['version' => 1, 'files' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    [$status, $stdout, $stderr] = $run([PHP_BINARY, $jobDirectory . '/tools/verify-media-index.php', $indexPath, $mediaRoot]);
    if ($status !== 0 || !str_contains($stdout, 'MEDIA AMAN')) throw new RuntimeException(trim($stderr . "\n" . $stdout));

    file_put_contents($mediaRoot . '/Job/Payment/bukti.jpg', 'rusak');
    [$status, , $stderr] = $run([PHP_BINARY, $jobDirectory . '/tools/verify-media-index.php', $indexPath, $mediaRoot]);
    if ($status !== 1 || !str_contains($stderr, 'VERIFIKASI MEDIA GAGAL')) throw new RuntimeException('File media rusak wajib terdeteksi.');

    echo "media-index-verifier: path, ukuran, checksum, dan korupsi lulus\n";
} finally {
    $removeFixture($root);
}
