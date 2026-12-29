<?php
declare(strict_types=1);

/** Caption: ekstrak backup dari Drive ke folder uji kosong setelah checksum dan isi terverifikasi. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/Backup/BackupZip.php';

try {
    if ($argc !== 3) throw new InvalidArgumentException('Pemakaian: php tools/restore-backup-zip.php ARSIP.zip FOLDER_UJI_KOSONG');
    $archive = realpath($argv[1]);
    $destination = realpath($argv[2]);
    if (!$archive || !is_file($archive) || !str_ends_with($archive, '.zip')
        || !$destination || !is_dir($destination) || count(scandir($destination)) !== 2
    ) throw new InvalidArgumentException('Arsip harus ZIP dan folder pemulihan harus kosong.');
    $contents = is_file($archive . '.sha256') ? file_get_contents($archive . '.sha256') : false;
    $expected = $contents !== false ? strtok(trim($contents), " \t") : false;
    if ($expected === false || !preg_match('/^[a-f0-9]{64}$/i', $expected)
        || !hash_equals(strtolower($expected), (string)hash_file('sha256', $archive))
    ) throw new RuntimeException('Checksum backup hilang atau tidak cocok.');
    if (!chmod($destination, 0700)) throw new RuntimeException('Folder restore tidak bisa dibuat privat.');
    BcmBackupZip::extract($archive, $destination);
    echo "ZIP terverifikasi dan dipulihkan ke folder uji.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
