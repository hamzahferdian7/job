<?php
declare(strict_types=1);

/** Caption: uji ZIP dan antrian kantor menggunakan file contoh, tanpa akun Drive atau data produksi. */
require_once dirname(__DIR__) . '/app/Backup/BackupService.php';
require_once dirname(__DIR__) . '/app/Backup/OfficeBackupProducer.php';

function officeAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function officeRejects(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException($message);
}

$root = sys_get_temp_dir() . '/bcm-office-test-' . bin2hex(random_bytes(5));
mkdir($root, 0700);
define('BACKUP_ROOT', $root);
define('JOB_DIR', $root);
define('DB_NAME', 'Dashboard_BCM');
define('SHOP_DB_NAME', 'shop');
define('DB_HOST', 'localhost');
define('DB_USER', 'fixture');
define('DB_PASS', '');
define('GDRIVE_CONF', $root . '/gdrive-config.json');
define('OAUTH_CONF', $root . '/gdrive-oauth.json');
$oldPath = getenv('PATH');
$archive = $root . '/source_WhatsApp.zip';
$fixture = $root . '/gateway.js';
file_put_contents($fixture, "console.log('uji gateway');\n");
$healthFile = $root . '/.office-delivery.json';
try {
    BcmBackupZip::create($archive, ['dashboard/server.js' => new SplFileInfo($fixture)]);
    mkdir($root . '/restore', 0700);
    BcmBackupZip::extract($archive, $root . '/restore', ['dashboard']);
    officeAssert(file_get_contents($root . '/restore/dashboard/server.js') === file_get_contents($fixture), 'ZIP mengubah isi source.');
    $zip = new ZipArchive();
    $zip->open($root . '/rusak.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('../keluar', 'di luar folder tujuan');
    $zip->close();
    officeRejects(static fn () => BcmBackupZip::extract($root . '/rusak.zip', $root . '/restore'), 'ZIP keluar folder diterima.');
    file_put_contents($root . '/korup.zip', 'bukan zip');
    officeRejects(static fn () => BcmBackupZip::verify($root . '/korup.zip'), 'ZIP korup dianggap sehat.');

    file_put_contents($root . '/.backup-health.json', '{"status":"ok","finishedAt":"2026-12-21T00:00:00+07:00"}');
    $queue = new BcmOfficeBackupQueue($root . '/private', $healthFile);
    $app = new BcmBackupService();
    // Caption: jalankan kontrak mysqldump dengan keluaran contoh agar pemetaan lima aplikasi dapat diuji tanpa database.
    file_put_contents($root . '/mysqldump', <<<'DUMP'
#!/bin/sh
printf '%s\n' '-- MySQL dump fixture for validating each required schema and its contents without any real database'
while [ "$#" -gt 0 ] && [ "$1" != '--databases' ]; do shift; done
if [ "$#" -gt 0 ]; then shift; fi
for schema in "$@"; do
  printf '%s\n' "-- Current Database: \`$schema\`" 'CREATE TABLE fixture (id INT);'
  if [ "$BCM_TEST_SKIP_SCHEMAS" = '1' ]; then break; fi
done
DUMP);
    chmod($root . '/mysqldump', 0700);
    putenv('PATH=' . $root . ':' . $oldPath);
    $sqlApps = [];
    foreach (BcmOfficeBackupProducer::applications() as $group => [, $databases]) {
        $dump = $app->createDatabaseBackup('fixture', $databases, $root . '/fixture-' . $group . '.sql');
        preg_match_all('/^-- Current Database: `([^`]+)`/m', file_get_contents($dump['path']), $found);
        $sqlApps[$group] = $found[1];
    }
    officeAssert($sqlApps === ['Job' => ['Dashboard_BCM', 'JobQueue'], 'Toko' => ['shop'],
        'Cashflow' => ['Cashflow_BCM'], 'Mitra' => ['mitra'], 'WhatsApp' => ['whatsapp']], 'Dump SQL tidak terpisah per aplikasi.');
    putenv('BCM_TEST_SKIP_SCHEMAS=1');
    officeRejects(static fn () => $app->createDatabaseBackup('fixture', ['Dashboard_BCM', 'JobQueue']),
        'Dump yang kehilangan database tidak ditolak.');
    putenv('BCM_TEST_SKIP_SCHEMAS');
    putenv('PATH=' . $oldPath);
    $path = ['Backup BCM', 'WhatsApp', 'Source', basename($archive)];
    $queue->enqueue($archive, $path);
    $queue->enqueue($archive, $path);
    $queue->publishHealth();
    officeAssert(count($queue->pending()) === 1 && $app->health()['delivery']['status'] === 'pending', 'Retry menggandakan arsip atau antrean dianggap sukses.');
    $item = $queue->pending()[0];
    // Caption: uji forced command yang sama dengan PC tanpa membuka layanan SSH atau memakai akun Drive.
    mkdir($root . '/tools', 0700);
    mkdir($root . '/app', 0700);
    mkdir($root . '/app/Backup', 0700);
    mkdir($root . '/backups', 0700);
    copy(dirname(__DIR__) . '/tools/backup-office-server.php', $root . '/tools/backup-office-server.php');
    copy(dirname(__DIR__) . '/app/Backup/OfficeBackupQueue.php', $root . '/app/Backup/OfficeBackupQueue.php');
    $rpc = static function (string $command) use ($root): array {
        $process = proc_open([PHP_BINARY, $root . '/tools/backup-office-server.php'], [
            0 => ['file', '/dev/null', 'rb'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'wb'],
        ], $pipes, $root, ['BACKUP_OFFICE_ROOT' => $root . '/private', 'SSH_ORIGINAL_COMMAND' => $command]);
        if (!is_resource($process)) throw new RuntimeException('Fixture server kantor tidak dapat dijalankan.');
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($process), $output];
    };
    [$listCode, $agentList] = $rpc('bcm-backup list');
    officeAssert($listCode === 0 && json_decode($agentList, true)[0]['id'] === $item['id'], 'PC tidak dapat mengambil daftar.');
    [$fetchCode, $received] = $rpc('bcm-backup fetch ' . $item['id']);
    officeAssert($fetchCode === 0 && hash('sha256', $received) === $item['sha256'], 'PC tidak dapat mengambil isi byte yang sama.');
    officeAssert($rpc('cat /etc/passwd')[0] !== 0, 'Forced command menerima perintah selain backup.');
    officeAssert(hash_file('sha256', $queue->blob($item['id'])) === $item['sha256'], 'Salinan kantor tidak sesuai checksum.');
    $status = json_decode(file_get_contents($healthFile), true);
    $status['oldestAt'] = time() - 1801;
    $status['officeAt'] = time() - 1801;
    file_put_contents($healthFile, json_encode($status));
    officeAssert($app->health()['status'] === 'error', 'PC offline tidak menghasilkan status merah.');
    $queue->fail($item['id']);
    $queue->publishHealth(true);
    officeAssert($app->health()['status'] === 'error', 'Upload gagal dianggap berhasil.');
    officeRejects(static fn () => $queue->confirm($item['id'], 'testDrive', $item['size'], str_repeat('a', 32)), 'Bukti checksum salah diterima.');
    [$confirmCode] = $rpc('bcm-backup done ' . $item['id'] . ' testDrive ' . $item['size'] . ' ' . $item['md5']);
    officeAssert($confirmCode === 0, 'PC tidak dapat mengonfirmasi bukti Drive.');
    $queue->enqueue($archive, $path);
    $queue->publishHealth(true);
    officeAssert(!$queue->pending() && $app->health()['delivery']['status'] === 'ok', 'Bukti upload tidak mengosongkan antrean dengan aman.');

    $mediaPath = ['Backup BCM', 'Job', 'Media', 'designs', 'desain.png'];
    $queue->enqueue($fixture, $mediaPath, true);
    $queue->enqueue($fixture, $mediaPath, true);
    file_put_contents($fixture, 'Versi baru dengan ukuran berbeda.');
    $queue->enqueue($fixture, $mediaPath, true);
    $media = $queue->pending();
    officeAssert(count($media) === 2, 'Media lama diunggah ulang atau versi barunya hilang.');
    officeAssert(in_array($mediaPath, array_column($media, 'path'), true)
        && in_array('_VERSI_LAMA', array_merge(...array_column($media, 'path')), true), 'Versi awal dan versi baru memakai tujuan yang sama.');
    file_put_contents($fixture, "console.log('uji gateway');\n");
    $queue->enqueue($fixture, $mediaPath, true);
    officeAssert(count($queue->pending()) === 2, 'Versi terdahulu yang dipakai lagi dikirim ulang.');
    unlink($fixture);
    officeAssert(count($queue->pending()) === 2, 'Penghapusan lokal ikut menghapus salinan antrean.');
    echo "office-backup: ZIP, pemulihan, retry, status cloud, dan histori media lulus\n";
} finally {
    putenv('BCM_TEST_SKIP_SCHEMAS');
    putenv('PATH=' . $oldPath);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir()) rmdir($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($root);
}
