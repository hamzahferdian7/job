<?php
declare(strict_types=1);

/** Caption: PC kantor menarik salinan ke disk privat dan mengunggahnya langsung ke API Drive. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/Backup/GoogleDriveClient.php';

try {
    $configPath = $argv[1] ?? '';
    $data = $configPath !== '' ? file_get_contents($configPath) : false;
    if ($data === false) throw new RuntimeException('Sertakan lokasi JSON pengaturan agent PC kantor.');
    $settings = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
    $host = $settings['sshHost'] ?? '';
    $staging = $settings['stagingDirectory'] ?? '';
    $ssh = $settings['sshExecutable'] ?? 'ssh';
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]+$/', $host)
        || !is_dir($staging) || !is_writable($staging)
        || empty($settings['oauthConfig']) || empty($settings['driveConfig'])
    ) throw new RuntimeException('Pengaturan SSH, staging, dan OAuth PC belum lengkap.');

    $lock = fopen($staging . '/agent.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Agent backup PC masih berjalan.');
    $remote = static function (string $operation, ?string $output = null) use ($host, $ssh): array {
        $command = [$ssh, '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'ConnectTimeout=20',
            '-o', 'ServerAliveInterval=30', '-o', 'ServerAliveCountMax=3', $host, 'bcm-backup ' . $operation];
        $process = proc_open($command, [
            0 => ['pipe', 'r'], 1 => $output === null ? ['pipe', 'w'] : ['file', $output, 'wb'], 2 => STDERR,
        ], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) throw new RuntimeException('SSH server backup tidak dapat dijalankan.');
        fclose($pipes[0]);
        $json = '';
        if ($output === null) {
            $json = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
        }
        if (proc_close($process) !== 0) throw new RuntimeException('Komunikasi dengan server backup gagal.');
        return $output === null ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : [];
    };

    $drive = new BcmGoogleDriveClient($settings['oauthConfig'], $settings['driveConfig']);
    $failures = false;
    $items = $remote('list');
    foreach ($items as $item) {
        $id = $item['id'] ?? '';
        if (!preg_match('/^[a-f0-9]{64}$/', $id)) throw new RuntimeException('Metadata antrian tidak valid.');
        $local = $staging . '/' . $id . '.part';
        try {
            $remote('fetch ' . $id, $local);
            clearstatcache(true, $local);
            if (filesize($local) !== $item['size'] || !hash_equals($item['sha256'], (string)hash_file('sha256', $local))) {
                throw new RuntimeException('Salinan dari server tidak cocok.');
            }
            $parts = $item['path'];
            $name = array_pop($parts);
            $proof = $drive->uploadFile($local, $parts, $name);
            if (!preg_match('/^[A-Za-z0-9_-]+$/', (string)($proof['id'] ?? ''))
                || !preg_match('/^[a-f0-9]{32}$/', (string)($proof['md5Checksum'] ?? ''))
                || (int)($proof['size'] ?? -1) !== $item['size']
            ) throw new RuntimeException('Bukti verifikasi Drive tidak lengkap.');
            $remote('done ' . $id . ' ' . $proof['id'] . ' ' . $proof['size'] . ' ' . $proof['md5Checksum']);
        } catch (Throwable $error) {
            $failures = true;
            fwrite(STDERR, 'Pengiriman gagal: ' . $id . '. ' . $error->getMessage() . PHP_EOL);
            try {
                $remote('fail ' . $id);
            } catch (Throwable $reportError) {
                fwrite(STDERR, $reportError->getMessage() . PHP_EOL);
            }
        } finally {
            if (is_file($local)) unlink($local);
        }
    }
    if ($items) $remote('list');
    exit($failures ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
