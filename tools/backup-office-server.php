<?php
declare(strict_types=1);

/** Caption: forced command SSH hanya memperbolehkan daftar, unduh, dan konfirmasi antrian backup. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/Backup/OfficeBackupQueue.php';

try {
    $request = (string)getenv('SSH_ORIGINAL_COMMAND');
    if (!preg_match('/^bcm-backup (list|fetch [a-f0-9]{64}|fail [a-f0-9]{64}|done [a-f0-9]{64} [A-Za-z0-9_-]+ [0-9]+ [a-f0-9]{32})\z/', $request)) {
        throw new RuntimeException('Perintah backup tidak diizinkan.');
    }
    [, $operation, $id, $fileId, $size, $md5] = array_pad(explode(' ', $request), 6, null);
    $job = dirname(__DIR__);
    $root = getenv('BACKUP_OFFICE_ROOT') ?: dirname($job) . '/.job-backup-office';
    $queue = new BcmOfficeBackupQueue($root, $job . '/backups/.office-delivery.json');
    if ($operation === 'fetch') {
        $path = $queue->blob($id);
        $queue->publishHealth(true, null, false);
        if (readfile($path) === false) throw new RuntimeException('File backup gagal dibaca.');
        exit;
    }
    if ($operation === 'done') $queue->confirm($id, $fileId, (int)$size, $md5);
    if ($operation === 'fail') $queue->fail($id);
    $queue->publishHealth(true, null, $operation === 'list');
    echo json_encode($operation === 'list' ? $queue->pending() : ['ok' => true], JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
