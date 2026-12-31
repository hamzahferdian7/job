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
require_once JOB_DIR . '/app/Backup/BackupCatalog.php';
require_once JOB_DIR . '/app/Backup/BackupSchedule.php';

$failures = [];
$expectContains = static function (array $actual, array $required, string $caption) use (&$failures): void {
    foreach ($required as $item) {
        if (!in_array($item, $actual, true)) $failures[] = $caption . ': item wajib hilang: ' . $item;
    }
};

$expectContains(BcmBackupCatalog::databases(), [DB_NAME, SHOP_DB_NAME, 'mitra', 'JobQueue', 'Cashflow_BCM', 'whatsapp'], 'Database');
$expectContains(BcmBackupCatalog::mediaDirectories(), ['designs', 'payment', 'audio', 'voice-messages'], 'Media');
$expectContains(BcmBackupCatalog::externalMediaCriticalPaths(), [
    'SYSTEM JOB DASHBOARD/Property/BCM Print Agent/.bcm-print-agent-token',
    'SYSTEM JOB DASHBOARD/Property/BCM Print Agent/bcm-print-agent.json',
    'SYSTEM JOB DASHBOARD/Property/XC3000S Monitor/.xc3000s-webhook-token',
], 'Path kritis Fiber');
$expectContains(BcmBackupCatalog::integrationArchivePaths(), [
    'home/barokah/cashflow', 'home/barokah/mitra', 'home/barokah/whatsapp',
], 'Integrasi');
$expectContains(BcmBackupCatalog::integrationArchiveExcludes(), [
    'home/barokah/cashflow/attachments', 'home/barokah/mitra/[0-9]*',
    'home/barokah/whatsapp/auth_*', 'home/barokah/whatsapp/media',
    'home/barokah/whatsapp/session-backups',
], 'Cache integrasi');
$expectContains(BcmBackupCatalog::sourceExcludes(), [
    'backups', 'designs', 'payment', 'config.local.php', 'wa-config.json',
    'gdrive-oauth.json', 'tiktok-oauth.json', 'rclone.conf',
], 'Larangan source');

$configNames = array_map('basename', BcmBackupCatalog::configurationFiles());
$expectContains($configNames, [
    'config.local.php', 'wa-config.json', 'gdrive-config.json', 'gdrive-oauth.json',
    'tiktok-oauth.json', 'BACKUP-RECOVERY.md',
], 'Konfigurasi recovery');
if (in_array('rclone.conf', $configNames, true)) {
    $failures[] = 'Konfigurasi recovery tidak boleh menghidupkan kembali dependency cloud lama.';
}

$backupApi = (string)file_get_contents(JOB_DIR . '/japi/backup.php');
foreach (['runFullBackup()', 'runLightBackup()', 'runScheduledBackup(', 'copyExternalMedia()', '--cron-light', '--cron-scheduled', '--sync-existing', "exit(\$backupService->runFullBackup())", "'integrations'"] as $needle) {
    if (!str_contains($backupApi, $needle)) $failures[] = 'CLI backup tidak fail-closed: ' . $needle;
}
if (substr_count($backupApi, "if (php_sapi_name() === 'cli')") !== 1) {
    $failures[] = 'Hanya boleh ada satu dispatcher CLI agar implementasi lama tidak hidup kembali.';
}
if (str_contains($backupApi, 'mysqldump -u') || str_contains($backupApi, ' -p' . "'" . ' . escapeshellarg(DB_PASS)')) {
    $failures[] = 'Password MySQL dilarang disusun ke command line backup.';
}

$service = (string)file_get_contents(JOB_DIR . '/app/Backup/BackupService.php');
foreach (['uploadDirectory', 'uploadFile', "return \$failed ? 1 : 0", 'verifyChecksumWhenPresent', 'officeGatewayEnabled'] as $needle) {
    if (!str_contains($service, $needle)) $failures[] = 'Verifikasi service hilang: ' . $needle;
}

// Caption: scheduler produksi harus memilih gateway dan menjalankan semua interval dari Settings secara fail-closed.
$backupUnit = (string)file_get_contents(JOB_DIR . '/systemd/dashboard-backup.service');
if (!str_contains($backupUnit, 'BACKUP_REMOTE_MODE=office-gateway')) {
    $failures[] = 'Timer backup belum diarahkan ke office gateway.';
}
$schedulerUnit = (string)file_get_contents(JOB_DIR . '/systemd/dashboard-backup-scheduler.service');
$schedulerTimer = (string)file_get_contents(JOB_DIR . '/systemd/dashboard-backup-scheduler.timer');
if (!str_contains($schedulerUnit, 'BACKUP_REMOTE_MODE=office-gateway')
    || !str_contains($schedulerUnit, '--cron-scheduled')
    || !str_contains($schedulerTimer, '*-*-* *:0/5:00')
) {
    $failures[] = 'Scheduler backup per jenis belum dikonfigurasi secara fail-closed.';
}
$serviceInstaller = (string)file_get_contents(JOB_DIR . '/scripts/install-backup-services.sh');
if (!str_contains($serviceInstaller, 'disable --now dashboard-backup-dxf.timer')
    || !str_contains($serviceInstaller, 'enable --now dashboard-backup-scheduler.timer')
    || !str_contains($serviceInstaller, 'disable --now dashboard-backup.timer dashboard-backup-light.timer')
) {
    $failures[] = 'Installer service belum memigrasikan timer tetap ke scheduler per jenis.';
}

// Caption: SQL tidak boleh dijadwalkan mingguan dan semua jenis wajib memiliki nilai baku.
$scheduleDefinitions = BcmBackupSchedule::definitions();
$expectContains(array_keys($scheduleDefinitions), ['sql', 'config', 'source', 'integrations', 'media'], 'Jenis jadwal backup');
if (in_array('weekly', $scheduleDefinitions['sql']['allowed'] ?? [], true)
    || (BcmBackupSchedule::normalize([])['sql'] ?? '') !== 'every_12h'
) {
    $failures[] = 'Batas aman jadwal SQL berubah.';
}

// Caption: client native wajib mendukung file besar, checksum cloud, dan tidak boleh mengirim operasi delete.
$driveClient = (string)file_get_contents(JOB_DIR . '/app/Backup/GoogleDriveClient.php');
foreach (['uploadType=resumable', 'Content-Range:', 'md5Checksum', 'uploadDirectory', 'accessToken'] as $needle) {
    if (!str_contains($driveClient, $needle)) $failures[] = 'Kontrak Google Drive API langsung hilang: ' . $needle;
}
if (preg_match("/request\(\s*['\"]DELETE['\"]/", $driveClient)) {
    $failures[] = 'Client backup dilarang menghapus file Google Drive.';
}
$dashboard = (string)file_get_contents(JOB_DIR . '/index.html');
foreach ([$service, $backupApi, (string)file_get_contents(JOB_DIR . '/gdrive-callback.php'), $dashboard] as $operationalSource) {
    if (stripos($operationalSource, 'rclone') !== false) {
        $failures[] = 'Dependency cloud lama masih hidup di source operasional.';
        break;
    }
}

// Caption: dashboard wajib menampilkan gateway PC kantor, arsip terbaru, dan jadwal nyata per jenis.
foreach ([
    'fetchBackupJson', 'server mengirim respons kosong', 'Status Google Drive',
    "backupHealth.delivery?.mode", "deliveryMode === 'office-gateway'",
    'Arsip lokal siap diambil PC kantor', 'Jadwal backup',
    'backup-schedules=1', 'saveBackupTypeSchedules', 'Salinan USB', 'detectUSB()', 'toggleBackupArchiveRows',
    "['config', 'sql', 'source', 'integrations', 'media']",
    'backup-type--', 'backupArchiveReveal', 'prefers-reduced-motion:reduce',
] as $needle) {
    if (!str_contains($dashboard, $needle)) $failures[] = 'Diagnostik tab Backup & Cloud hilang: ' . $needle;
}

foreach ([
    JOB_DIR . '/docs/BACKUP-RECOVERY.md',
    JOB_DIR . '/app/Backup/GoogleDriveOAuth.php',
    JOB_DIR . '/app/Backup/BackupSchedule.php',
    JOB_DIR . '/app/Backup/GoogleDriveClient.php',
    JOB_DIR . '/oauth-app.html',
    JOB_DIR . '/privacy-policy.html',
    JOB_DIR . '/terms-of-service.html',
    JOB_DIR . '/systemd/dashboard-backup.service',
    JOB_DIR . '/systemd/dashboard-backup.timer',
    JOB_DIR . '/systemd/dashboard-backup-light.service',
    JOB_DIR . '/systemd/dashboard-backup-light.timer',
    JOB_DIR . '/systemd/dashboard-backup-scheduler.service',
    JOB_DIR . '/systemd/dashboard-backup-scheduler.timer',
    JOB_DIR . '/githooks/pre-commit',
    JOB_DIR . '/tools/verify-backup-set.php',
    JOB_DIR . '/tools/verify-media-index.php',
    JOB_DIR . '/app/Backup/BackupZip.php',
    JOB_DIR . '/app/Backup/OfficeBackupQueue.php',
    JOB_DIR . '/app/Backup/OfficeBackupProducer.php',
    JOB_DIR . '/tools/backup-office-agent.php',
    JOB_DIR . '/tools/backup-office-server.php',
    JOB_DIR . '/tools/restore-backup-zip.php',
] as $requiredFile) {
    if (!is_file($requiredFile)) $failures[] = 'File guardrail wajib hilang: ' . $requiredFile;
}

// Caption: refactor tidak boleh mengembalikan izin penuh seluruh Drive yang memicu restricted-scope verification.
$oauthPolicy = (string)file_get_contents(JOB_DIR . '/app/Backup/GoogleDriveOAuth.php');
$oauthCallback = (string)file_get_contents(JOB_DIR . '/gdrive-callback.php');
if (!str_contains($oauthPolicy, '/auth/drive.file') || !str_contains($backupApi, 'BcmGoogleDriveOAuth::GOOGLE_SCOPE')) {
    $failures[] = 'OAuth backup wajib memakai scope minimum drive.file.';
}
if (!str_contains($oauthCallback, 'storeAuthorizationResponse') || !str_contains($oauthCallback, 'BcmGoogleDriveClient')) {
    $failures[] = 'Callback OAuth wajib menyimpan token privat dan menguji Google Drive API langsung.';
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
foreach ([
    JOB_DIR . '/app/Backup/BackupCatalog.php',
    JOB_DIR . '/app/Backup/BackupSchedule.php',
    JOB_DIR . '/app/Backup/BackupService.php',
    JOB_DIR . '/app/Backup/BackupZip.php',
    JOB_DIR . '/app/Backup/OfficeBackupQueue.php',
    JOB_DIR . '/app/Backup/OfficeBackupProducer.php',
    JOB_DIR . '/app/Backup/GoogleDriveOAuth.php',
    JOB_DIR . '/app/Backup/GoogleDriveClient.php',
] as $webFile) {
    $mode = @fileperms($webFile);
    if ($mode === false || (($mode & 0004) !== 0004)) {
        $failures[] = 'Permission web tidak aman: class backup wajib dapat dibaca PHP-FPM: ' . $webFile;
    }
}

// Caption: cadangan lokal harus memeriksa kelengkapan dan tidak menghapus histori.
$local = (string)file_get_contents(JOB_DIR . '/tools/bcm-local-backup.py');
foreach (['Dashboard_BCM', 'shop', 'mitra', 'JobQueue', 'Cashflow_BCM', 'whatsapp.sqlite', 'login-sessions.sqlite',
          'origin.backup(copy)', 'PRAGMA integrity_check', '--single-transaction', 'sha256sum', 'CAKUPAN BELUM LENGKAP',
          'designs', 'payment', 'audio', 'voice-messages', 'fiber', 'cashflow-new', 'bcm-mitra', 'WhatsApp'] as $item) {
    if (!str_contains($local, $item)) $failures[] = 'Cadangan lokal kehilangan ' . $item;
}
if (str_contains($local, '--delete')) $failures[] = 'Riwayat lokal wajib terlindungi.';
foreach (['db' => '00,06,12,18:05:00', 'files' => '03:35:00'] as $type => $time) {
    $timer = (string)file_get_contents(JOB_DIR . "/systemd/dashboard-backup-local@{$type}.timer");
    if (!str_contains($timer, "OnCalendar=*-*-* $time") || !str_contains($timer, 'Persistent=true')) {
        $failures[] = 'Jadwal lokal tidak lengkap untuk ' . $type;
    }
}

if ($failures) {
    fwrite(STDERR, "KONTRAK BACKUP GAGAL:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Kontrak backup lulus: database, media, config, checksum, dan fail-closed tetap terlindungi.\n";
