<?php
declare(strict_types=1);

/**
 * Caption: tes kontrak ini sengaja sederhana agar bisa berjalan di laptop, server, dan GitHub Actions.
 * Ia mencegah folder finansial, database, atau sinyal kegagalan terhapus diam-diam oleh refactor.
 */
require_once dirname(__DIR__) . '/db.php';

if (!defined('JOB_DIR')) define('JOB_DIR', dirname(__DIR__));
if (!defined('BACKUP_ROOT')) define('BACKUP_ROOT', JOB_DIR . '/backups');
if (!defined('GDRIVE_CONF')) define('GDRIVE_CONF', JOB_DIR . '/gdrive-config.json');
if (!defined('OAUTH_CONF')) define('OAUTH_CONF', JOB_DIR . '/gdrive-oauth.json');
if (!defined('SYSTEMD_DIR')) define('SYSTEMD_DIR', '/home/barokah/.config/systemd/user');
if (!defined('RCLONE_CONF')) define('RCLONE_CONF', JOB_DIR . '/rclone.conf');
require_once JOB_DIR . '/app/Backup/BackupCatalog.php';

$failures = [];
$expectContains = static function (array $actual, array $required, string $caption) use (&$failures): void {
    foreach ($required as $item) {
        if (!in_array($item, $actual, true)) $failures[] = $caption . ': item wajib hilang: ' . $item;
    }
};

$expectContains(BcmBackupCatalog::databases(), [DB_NAME, SHOP_DB_NAME, 'mitra', 'JobQueue', 'Cashflow_BCM', 'whatsapp'], 'Database');
$expectContains(BcmBackupCatalog::mediaDirectories(), ['designs', 'payment', 'audio', 'voice-messages'], 'Media');
$expectContains(BcmBackupCatalog::integrationArchivePaths(), [
    'home/barokah/cashflow', 'home/barokah/mitra', 'home/barokah/whatsapp',
], 'Integrasi');
$expectContains(BcmBackupCatalog::integrationArchiveExcludes(), [
    'home/barokah/whatsapp/auth_*', 'home/barokah/whatsapp/media',
], 'Cache integrasi');
$expectContains(BcmBackupCatalog::sourceExcludes(), [
    'backups', 'designs', 'payment', 'config.local.php', 'wa-config.json',
    'gdrive-oauth.json', 'tiktok-oauth.json', 'rclone.conf',
], 'Larangan source');

$configNames = array_map('basename', BcmBackupCatalog::configurationFiles());
$expectContains($configNames, [
    'config.local.php', 'wa-config.json', 'gdrive-config.json', 'gdrive-oauth.json',
    'tiktok-oauth.json', 'rclone.conf', 'BACKUP-RECOVERY.md',
], 'Konfigurasi recovery');

$backupApi = (string)file_get_contents(JOB_DIR . '/japi/backup.php');
foreach (['runFullBackup()', 'copyExternalMedia()', '--sync-existing', "exit(\$backupService->runFullBackup())", "'integrations'"] as $needle) {
    if (!str_contains($backupApi, $needle)) $failures[] = 'CLI backup tidak fail-closed: ' . $needle;
}
if (substr_count($backupApi, "if (php_sapi_name() === 'cli')") !== 1) {
    $failures[] = 'Hanya boleh ada satu dispatcher CLI agar implementasi lama tidak hidup kembali.';
}
if (str_contains($backupApi, 'mysqldump -u') || str_contains($backupApi, ' -p' . "'" . ' . escapeshellarg(DB_PASS)')) {
    $failures[] = 'Password MySQL dilarang disusun ke command line backup.';
}

$service = (string)file_get_contents(JOB_DIR . '/app/Backup/BackupService.php');
foreach (['--checksum', "'copy'", "return \$failed ? 1 : 0", 'verifyChecksumWhenPresent'] as $needle) {
    if (!str_contains($service, $needle)) $failures[] = 'Verifikasi service hilang: ' . $needle;
}
if (str_contains($service, "'sync'")) $failures[] = 'Mode rclone sync dilarang karena dapat merambatkan penghapusan lokal.';

$dashboard = (string)file_get_contents(JOB_DIR . '/index.html');
foreach (['fetchBackupJson', 'server mengirim respons kosong', 'Status Google Drive'] as $needle) {
    if (!str_contains($dashboard, $needle)) $failures[] = 'Diagnostik tab Backup & Cloud hilang: ' . $needle;
}

foreach ([
    JOB_DIR . '/docs/BACKUP-RECOVERY.md',
    JOB_DIR . '/app/Backup/GoogleDriveOAuth.php',
    JOB_DIR . '/oauth-app.html',
    JOB_DIR . '/privacy-policy.html',
    JOB_DIR . '/terms-of-service.html',
    JOB_DIR . '/systemd/dashboard-backup.service',
    JOB_DIR . '/systemd/dashboard-backup.timer',
    JOB_DIR . '/githooks/pre-commit',
    JOB_DIR . '/tools/verify-backup-set.php',
] as $requiredFile) {
    if (!is_file($requiredFile)) $failures[] = 'File guardrail wajib hilang: ' . $requiredFile;
}

// Caption: refactor tidak boleh mengembalikan izin penuh seluruh Drive yang memicu restricted-scope verification.
$oauthPolicy = (string)file_get_contents(JOB_DIR . '/app/Backup/GoogleDriveOAuth.php');
$oauthCallback = (string)file_get_contents(JOB_DIR . '/gdrive-callback.php');
if (!str_contains($oauthPolicy, '/auth/drive.file') || !str_contains($backupApi, 'BcmGoogleDriveOAuth::GOOGLE_SCOPE')) {
    $failures[] = 'OAuth backup wajib memakai scope minimum drive.file.';
}
if (!str_contains($oauthCallback, 'BcmGoogleDriveOAuth::RCLONE_SCOPE')) {
    $failures[] = 'Konfigurasi rclone callback wajib mempertahankan scope drive.file.';
}

// Caption: halaman publik OAuth harus tetap saling tertaut agar Branding Google tidak kembali berstatus incomplete.
$oauthHomepage = (string)file_get_contents(JOB_DIR . '/oauth-app.html');
$privacyPolicy = (string)file_get_contents(JOB_DIR . '/privacy-policy.html');
if (!str_contains($oauthHomepage, '/privacy-policy.html') || !str_contains($oauthHomepage, '/terms-of-service.html')) {
    $failures[] = 'Homepage OAuth wajib menautkan Privacy Policy dan Terms.';
}
foreach (['Google Drive', 'tidak menjual', 'tidak menggunakannya untuk melatih model AI'] as $needle) {
    if (!str_contains($privacyPolicy, $needle)) $failures[] = 'Pengungkapan Privacy Policy hilang: ' . $needle;
}

// Caption: folder class harus bisa dilintasi PHP-FPM; mode 0700 pernah membuat tab mengembalikan respons kosong.
foreach ([JOB_DIR . '/app', JOB_DIR . '/app/Backup'] as $webDirectory) {
    $mode = @fileperms($webDirectory);
    if ($mode === false || (($mode & 0005) !== 0005)) {
        $failures[] = 'Permission web tidak aman: direktori wajib minimal memiliki r-x untuk PHP-FPM: ' . $webDirectory;
    }
}
foreach ([JOB_DIR . '/app/Backup/BackupCatalog.php', JOB_DIR . '/app/Backup/BackupService.php'] as $webFile) {
    $mode = @fileperms($webFile);
    if ($mode === false || (($mode & 0004) !== 0004)) {
        $failures[] = 'Permission web tidak aman: class backup wajib dapat dibaca PHP-FPM: ' . $webFile;
    }
}

if ($failures) {
    fwrite(STDERR, "KONTRAK BACKUP GAGAL:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Kontrak backup lulus: database, media, config, checksum, dan fail-closed tetap terlindungi.\n";
