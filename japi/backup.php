<?php
/**
 * Backup API (fully PHP — no dependency on invoice backend)
 *
 * GET    /japi/backup/                     → list backup files
 * POST   /japi/backup/                     → create new SQL backup (mysqldump)
 * POST   /japi/backup/?type=media          → create new media archive
 * POST   /japi/backup/?type=integrations   → create integration source/media archive
 * POST   /japi/backup/?type=source         → create new source archive
 * POST   /japi/backup/?type=config         → create new config archive
 * DELETE /japi/backup/?file=X              → delete backup file
 * GET    /japi/backup/?download=X          → download backup file
 * GET    /japi/backup/?schedule=1          → get backup schedule
 * POST   /japi/backup/?schedule=1          → set backup schedule
 * GET    /japi/backup/?backup-schedules=1  → get schedules per backup type
 * POST   /japi/backup/?backup-schedules=1  → save schedules per backup type
 * GET    /japi/backup/?dxf-schedule=1      → get DXF backup schedule
 * POST   /japi/backup/?dxf-schedule=1      → set DXF backup schedule
 * GET    /japi/backup/?gdrive=settings     → get Google Drive settings
 * POST   /japi/backup/?gdrive=settings     → save Google Drive settings
 * POST   /japi/backup/?gdrive=test         → test Google Drive connection
 * POST   /japi/backup/?gdrive=sync-all     → sync all backups to Google Drive
 * GET    /japi/backup/?usb=detect          → detect USB drives
 * POST   /japi/backup/?usb=copy            → copy backups to USB
 * POST   /japi/backup/?restore=1           → restore database from backup (requires admin password)
 * POST   /japi/backup/?restore-archive=1   → restore archive (media/source/config) from backup
 */
require_once dirname(__DIR__) . '/db.php';

define('JOB_DIR',     dirname(__DIR__));
define('BACKUP_ROOT', JOB_DIR . '/backups');
define('GDRIVE_CONF', JOB_DIR . '/gdrive-config.json');
define('OAUTH_CONF',  JOB_DIR . '/gdrive-oauth.json');
define('FIBER_DIR',   '/home/barokah/fiber');
define('SYSTEMD_DIR', '/home/barokah/.config/systemd/user');
require_once JOB_DIR . '/app/Backup/GoogleDriveOAuth.php';
require_once JOB_DIR . '/app/Backup/BackupSchedule.php';
require_once JOB_DIR . '/app/Backup/BackupService.php';
require_once JOB_DIR . '/app/Backup/OfficeBackupProducer.php';

/** Caption: jadwal per jenis dibaca dari Settings dengan nilai baku aman untuk instalasi lama. */
function loadBackupTypeSchedules(PDO $pdo): array {
    $stmt = $pdo->prepare('SELECT `value` FROM Settings WHERE `key` = ? LIMIT 1');
    $stmt->execute([BcmBackupSchedule::SETTING_KEY]);
    $decoded = json_decode((string)($stmt->fetchColumn() ?: ''), true);
    return BcmBackupSchedule::normalize(is_array($decoded) ? $decoded : []);
}

/** Caption: satu upsert atomik mencegah jadwal lima jenis tersimpan separuh. */
function saveBackupTypeSchedules(PDO $pdo, array $schedules): void {
    $encoded = json_encode($schedules, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $pdo->prepare(
        'INSERT INTO Settings (`key`, `value`, createdAt, updatedAt) VALUES (?, ?, NOW(), NOW()) '
        . 'ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updatedAt = NOW()'
    )->execute([BcmBackupSchedule::SETTING_KEY, $encoded]);
}

// ─── Caption: wrapper kompatibilitas menuju mesin backup terpusat ───────────
function gdriveBase() {
    return BcmBackupService::gdriveBase();
}

function createSqlBackup($ts = null, $upload = true) {
    return (new BcmBackupService())->create('sql', $ts, $upload);
}

function createMediaBackup($ts = null, $upload = true) {
    return (new BcmBackupService())->create('media', $ts, $upload);
}

function createSourceBackup($ts = null, $upload = true) {
    return (new BcmBackupService())->create('source', $ts, $upload);
}

function createIntegrationsBackup($ts = null, $upload = true) {
    return (new BcmBackupService())->create('integrations', $ts, $upload);
}

function createConfigBackup($ts = null, $upload = true) {
    return (new BcmBackupService())->create('config', $ts, $upload);
}

function createBackupByType($type, $ts = null, $upload = true) {
    return match ($type) {
        'sql'    => createSqlBackup($ts, $upload),
        'media'  => createMediaBackup($ts, $upload),
        'integrations' => createIntegrationsBackup($ts, $upload),
        'source' => createSourceBackup($ts, $upload),
        'config' => createConfigBackup($ts, $upload),
        default  => throw new InvalidArgumentException('Tipe backup tidak valid'),
    };
}

// ─── Caption: CLI baru berhenti dengan exit non-zero saat cloud/artefak gagal ─
if (php_sapi_name() === 'cli') {
    $cliLogger = static function (string $message): void { fwrite(STDOUT, $message . PHP_EOL); };
    $backupService = new BcmBackupService($cliLogger);
    if (in_array('--cron-backup', $argv ?? [], true)) exit($backupService->runFullBackup());
    if (in_array('--cron-light', $argv ?? [], true)) exit($backupService->runLightBackup());
    if (in_array('--cron-scheduled', $argv ?? [], true)) {
        $officeMode = getenv('BACKUP_REMOTE_MODE') === 'office-gateway';
        try {
            if ($officeMode) {
                $privateRoot = getenv('BACKUP_OFFICE_ROOT') ?: dirname(JOB_DIR) . '/.job-backup-office';
                $queue = new BcmOfficeBackupQueue($privateRoot, BACKUP_ROOT . '/.office-delivery.json');
            }
            $schedules = loadBackupTypeSchedules(getDB(false));
            if ($officeMode) $schedules['sql'] = 'every_12h';
            $latestTimes = BcmBackupSchedule::latestArtifactTimes(BACKUP_ROOT);
            $dueTypes = BcmBackupSchedule::dueTypes($schedules, $latestTimes, time());
            $localTypes = $officeMode ? array_values(array_diff($dueTypes, ['source'])) : $dueTypes;
            $result = $localTypes ? $backupService->runScheduledBackup($localTypes) : 0;
            if (!$officeMode) exit($result);

            // Caption: source per aplikasi dan media incremental ditangani PC, terpisah dari arsip lokal penuh.
            (new BcmOfficeBackupProducer($backupService, $queue, $privateRoot))->prepare($schedules);
            $health = $backupService->health();
            exit($result !== 0 || ($health['status'] ?? '') === 'error' ? 1 : 0);
        } catch (Throwable $exception) {
            if (isset($queue)) {
                try {
                    $queue->publishHealth(false, true);
                } catch (Throwable $publishError) {
                    fwrite(STDERR, $publishError->getMessage() . PHP_EOL);
                }
            }
            fwrite(STDERR, 'SCHEDULER GAGAL: ' . $exception->getMessage() . PHP_EOL);
            exit(1);
        }
    }
    if (in_array('--cron-dxf', $argv ?? [], true)) exit($backupService->copyExternalMedia());
    if (in_array('--sync-existing', $argv ?? [], true)) exit($backupService->syncExistingBackups());
    if (in_array('--publish-office-update', $argv ?? [], true)) {
        // Caption: rilis terlihat di Log Pembaruan aplikasi setelah jalur PC berhasil diverifikasi.
        try {
            $health = $backupService->health();
            if (($health['status'] ?? '') !== 'ok' || ($health['delivery']['status'] ?? '') !== 'ok') {
                throw new RuntimeException('Verifikasi PC kantor dan Google Drive diperlukan sebelum mencatat pembaruan.');
            }
            $version = trim((string)file_get_contents(JOB_DIR . '/VERSION'));
            $title = 'Backup ZIP dan folder Google Drive per aplikasi';
            $description = "- SQL dibuat setiap 12 jam dan source diperiksa setiap 5 menit.\n"
                . "- File backup muncul otomatis di folder masing-masing aplikasi.\n"
                . "- Source WhatsApp bisa dipulihkan dari ZIP. Status hijau muncul setelah file diverifikasi di Drive.";
            $stmt = getDB(false)->prepare('INSERT INTO LogUpdate (version, title, description, created_at)
                SELECT ?, ?, ?, NOW() WHERE NOT EXISTS (SELECT 1 FROM LogUpdate WHERE version = ? AND title = ?)');
            $stmt->execute([$version, $title, $description, $version, $title]);
            if ($stmt->rowCount()) notifySSE('changelog_changed', []);
            echo "Log Pembaruan backup tersedia.\n";
            exit(0);
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getMessage() . PHP_EOL);
            exit(1);
        }
    }
    if (in_array('--healthcheck', $argv ?? [], true)) {
        $health = $backupService->health();
        echo json_encode($health, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        if (($health['status'] ?? '') !== 'ok') exit(1);
        exit(($health['delivery']['status'] ?? 'ok') === 'ok' ? 0 : 2);
    }
}

// ─── HTTP handlers below ────────────────────────────────────────────────────

// Don't set JSON header for download
$isDownload = isset($_GET['download']);
if (!$isDownload) {
    header('Content-Type: application/json');
}
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg, 'message' => $msg]); exit; }
function jsonOk($data) { echo json_encode(array_merge(['success' => true], $data)); exit; }

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload  = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

function requireAuth() {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
        $token = $_GET['token'] ?? '';
        if ($token) $m = [0, $token];
        else jsonErr('Token tidak ada', 401);
    }
    $jwt = verifyJwt($m[1], JWT_SECRET);
    if (!$jwt) jsonErr('Token tidak valid', 401);
    return $jwt;
}

function hasPermission($jwt, array $roles) {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    foreach ($roles as $r) { if (in_array($r, $perms)) return true; }
    return false;
}

function formatSize($bytes) {
    return BcmBackupService::formatSize((int)$bytes);
}

function gdriveErrorMessage($output) {
    $msg = trim((string)$output);
    if ($msg === '') return 'Google Drive belum merespons. Coba Test Koneksi lagi.';
    if (str_contains($msg, 'invalid_grant')) {
        return 'Token Google Drive tidak valid/expired. Pastikan OAuth Audience berstatus In production, lalu Login Google ulang dari tab Backup & Cloud.';
    }
    if (str_contains($msg, 'invalid_client')) {
        return 'OAuth Client ID/Secret Google Drive tidak valid. Periksa ulang credentials.';
    }
    if (str_contains($msg, 'access_denied')) {
        return 'Akses Google Drive ditolak. Login ulang dan klik Izinkan.';
    }
    if (str_contains($msg, 'couldn\'t find root directory ID') || str_contains($msg, 'could not find root directory')) {
        return 'Folder/root Google Drive tidak bisa diakses. Login Google ulang, lalu kosongkan Folder tujuan atau isi ID folder yang benar.';
    }
    return 'Koneksi Google Drive gagal: ' . substr($msg, 0, 200);
}

$BACKUP_DIR = BACKUP_ROOT;
$GDRIVE_CONF_PATH = GDRIVE_CONF;

if (!is_dir($BACKUP_DIR)) mkdir($BACKUP_DIR, 0755, true);

$method = $_SERVER['REQUEST_METHOD'];
$jwt    = requireAuth();
if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);

$pdo = getDB();
enforceInternetAccess($pdo, $jwt);

// Caption: health endpoint memperlihatkan hasil nyata job terakhir tanpa membuka secret.
if ($method === 'GET' && isset($_GET['health'])) {
    jsonOk(['health' => (new BcmBackupService())->health()]);
}

// Caption: endpoint jadwal baru hanya mengubah interval; kontrak cloud dan fallback tetap terpisah.
if (isset($_GET['backup-schedules'])) {
    $office = is_file(BACKUP_ROOT . '/.office-delivery.json');
    if ($method === 'GET') {
        $schedules = loadBackupTypeSchedules($pdo);
        if ($office) $schedules['sql'] = 'every_12h';
        jsonOk([
            'office' => $office,
            'schedules' => $schedules,
            'definitions' => BcmBackupSchedule::definitions(),
            'frequencyLabels' => BcmBackupSchedule::frequencyLabels(),
        ]);
    }
    if ($method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        try {
            $schedules = BcmBackupSchedule::validateSubmitted($body['schedules'] ?? null);
            if ($office) $schedules['sql'] = 'every_12h';
            saveBackupTypeSchedules($pdo, $schedules);
            jsonOk(['schedules' => $schedules]);
        } catch (InvalidArgumentException $exception) {
            jsonErr($exception->getMessage());
        }
    }
    jsonErr('Method tidak didukung', 405);
}

// ─── Download backup file ────────────────────────────────────────────────────
if ($method === 'GET' && isset($_GET['download'])) {
    $filename = basename($_GET['download']);
    $filepath = $BACKUP_DIR . '/' . $filename;
    if (str_starts_with($filename, '.') || !is_file($filepath) || is_link($filepath)) { header('Content-Type: application/json'); jsonErr('File tidak ditemukan', 404); }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($filepath));
    readfile($filepath);
    exit;
}

// ─── GET/POST schedule ───────────────────────────────────────────────────────
if (isset($_GET['schedule'])) {
    if ($method === 'GET') {
        $stmt = $pdo->prepare("SELECT `value` FROM Settings WHERE `key` = 'backup_schedule'");
        $stmt->execute();
        $val = $stmt->fetchColumn() ?: 'daily_midnight';
        jsonOk(['schedule' => $val]);
    }
    if ($method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $schedule = $body['schedule'] ?? 'daily_midnight';
        $valid = ['daily_midnight', 'daily_6am', 'every_12h', 'weekly'];
        if (!in_array($schedule, $valid)) jsonErr('Schedule tidak valid');

        // Upsert to Settings
        $stmt = $pdo->prepare("SELECT id FROM Settings WHERE `key` = 'backup_schedule'");
        $stmt->execute();
        if ($stmt->fetchColumn()) {
            $pdo->prepare("UPDATE Settings SET `value` = ?, updatedAt = NOW() WHERE `key` = 'backup_schedule'")->execute([$schedule]);
        } else {
            $pdo->prepare("INSERT INTO Settings (`key`, `value`, createdAt, updatedAt) VALUES ('backup_schedule', ?, NOW(), NOW())")->execute([$schedule]);
        }

        // Update systemd timer
        $onCalendar = match($schedule) {
            'daily_midnight' => '*-*-* 00:00:00',
            'daily_6am'      => '*-*-* 06:00:00',
            'every_12h'      => '*-*-* 00/12:00:00',
            'weekly'         => 'Sun *-*-* 00:00:00',
            default          => '*-*-* 00:00:00',
        };
        $timerFile = SYSTEMD_DIR . '/dashboard-backup.timer';
        $timerContent = "[Unit]\nDescription=Dashboard BCM Backup Timer\n\n[Timer]\nOnCalendar=$onCalendar\nPersistent=true\n\n[Install]\nWantedBy=timers.target\n";
        @file_put_contents($timerFile, $timerContent);
        exec('systemctl --user daemon-reload 2>&1');
        exec('systemctl --user restart dashboard-backup.timer 2>&1');

        jsonOk(['schedule' => $schedule]);
    }
}

// ─── GET/POST DXF schedule ───────────────────────────────────────────────────
if (isset($_GET['dxf-schedule'])) {
    if ($method === 'GET') {
        $stmt = $pdo->prepare("SELECT `value` FROM Settings WHERE `key` = 'dxf_backup_schedule'");
        $stmt->execute();
        $val = $stmt->fetchColumn() ?: 'disabled';
        jsonOk(['schedule' => $val]);
    }
    if ($method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $schedule = $body['schedule'] ?? 'disabled';
        $valid = ['disabled', 'daily', 'weekly', 'monthly'];
        if (!in_array($schedule, $valid)) jsonErr('Schedule tidak valid');

        // Upsert to Settings
        $stmt = $pdo->prepare("SELECT id FROM Settings WHERE `key` = 'dxf_backup_schedule'");
        $stmt->execute();
        if ($stmt->fetchColumn()) {
            $pdo->prepare("UPDATE Settings SET `value` = ?, updatedAt = NOW() WHERE `key` = 'dxf_backup_schedule'")->execute([$schedule]);
        } else {
            $pdo->prepare("INSERT INTO Settings (`key`, `value`, createdAt, updatedAt) VALUES ('dxf_backup_schedule', ?, NOW(), NOW())")->execute([$schedule]);
        }

        // Update systemd timer for DXF
        $timerFile   = SYSTEMD_DIR . '/dashboard-backup-dxf.timer';
        $serviceFile = SYSTEMD_DIR . '/dashboard-backup-dxf.service';

        if ($schedule === 'disabled') {
            exec('systemctl --user stop dashboard-backup-dxf.timer 2>&1');
            exec('systemctl --user disable dashboard-backup-dxf.timer 2>&1');
        } else {
            $onCalendar = match($schedule) {
                'daily'   => '*-*-* 02:00:00',
                'weekly'  => 'Sun *-*-* 02:00:00',
                'monthly' => '*-*-01 02:00:00',
                default   => 'Sun *-*-* 02:00:00',
            };

            // Create service if not exists
            if (!file_exists($serviceFile)) {
                file_put_contents($serviceFile, "[Unit]\nDescription=Dashboard BCM DXF Backup\n\n[Service]\nType=oneshot\nExecStart=/usr/bin/php " . __FILE__ . " --cron-dxf\nWorkingDirectory=" . JOB_DIR . "\n");
            }

            file_put_contents($timerFile, "[Unit]\nDescription=Dashboard BCM DXF Backup Timer\n\n[Timer]\nOnCalendar=$onCalendar\nPersistent=true\n\n[Install]\nWantedBy=timers.target\n");
            exec('systemctl --user daemon-reload 2>&1');
            exec('systemctl --user enable --now dashboard-backup-dxf.timer 2>&1');
        }

        jsonOk(['schedule' => $schedule]);
    }
}

// ─── Google Drive operations ─────────────────────────────────────────────────
if (isset($_GET['gdrive'])) {
    $gdriveAction = $_GET['gdrive'];
    $gconf = file_exists(GDRIVE_CONF) ? (json_decode(file_get_contents(GDRIVE_CONF), true) ?: []) : [];

    if ($gdriveAction === 'settings' && $method === 'GET') {
        $hasConfig = BcmGoogleDriveOAuth::hasToken(OAUTH_CONF);
        $service = new BcmBackupService();
        $connection = $hasConfig ? $service->testGoogleDrive() : ['ok' => false, 'error' => 'Token OAuth Google Drive belum tersedia.'];
        $connected = $hasConfig && $connection['ok'];
        jsonOk([
            'connected' => $connected,
            'enabled'   => $gconf['enabled'] ?? false,
            'folderId'  => $gconf['folderId'] ?? '',
            'method'    => $gconf['method'] ?? 'google-drive-api',
            'error'     => $connected ? '' : gdriveErrorMessage($connection['error'] ?? ''),
            'health'    => $service->health(),
        ]);
    }

    if ($gdriveAction === 'settings' && $method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        if (isset($body['enabled'])) $gconf['enabled'] = (bool)$body['enabled'];
        if (isset($body['folderId'])) {
            $folderId = trim($body['folderId']);
            if ($folderId !== '' && !preg_match('/^[A-Za-z0-9_-]+$/', $folderId)) jsonErr('ID folder Google Drive tidak valid');
            $gconf['folderId'] = $folderId;
        }
        file_put_contents(GDRIVE_CONF, json_encode($gconf, JSON_PRETTY_PRINT));
        jsonOk(['saved' => true]);
    }

    if ($gdriveAction === 'test' && $method === 'POST') {
        $connection = (new BcmBackupService())->testGoogleDrive();
        if ($connection['ok']) {
            $about = $connection['about'];
            jsonOk([
                'total' => formatSize($about['total'] ?? 0),
                'used'  => formatSize($about['used'] ?? 0),
                'free'  => formatSize($about['free'] ?? 0),
            ]);
        } else {
            jsonErr(gdriveErrorMessage($connection['error'] ?? ''));
        }
    }

    // ── OAuth config: simpan/ambil Google OAuth client credentials ────────────
    if ($gdriveAction === 'oauth-config' && $method === 'GET') {
        $oconf = file_exists(OAUTH_CONF) ? (json_decode(file_get_contents(OAUTH_CONF), true) ?: []) : [];
        jsonOk([
            'hasCredentials' => !empty($oconf['client_id']) && !empty($oconf['client_secret']),
            'client_id'      => $oconf['client_id'] ?? '',
        ]);
    }

    if ($gdriveAction === 'oauth-config' && $method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $cid  = trim($body['client_id'] ?? '');
        $csec = trim($body['client_secret'] ?? '');
        if (!$cid || !$csec) jsonErr('Client ID dan Client Secret wajib diisi');
        $existing = file_exists(OAUTH_CONF) ? (json_decode(file_get_contents(OAUTH_CONF), true) ?: []) : [];
        $credentialsChanged = ($existing['client_id'] ?? '') !== $cid || ($existing['client_secret'] ?? '') !== $csec;
        $existing['client_id'] = $cid;
        $existing['client_secret'] = $csec;
        if ($credentialsChanged) {
            // Caption: token lama terikat pada OAuth client lama dan tidak boleh dipakai setelah credential berubah.
            foreach (['access_token', 'refresh_token', 'token_type', 'scope', 'expires_at'] as $key) unset($existing[$key]);
        }
        $written = file_put_contents(OAUTH_CONF, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        if ($written === false) jsonErr('Gagal menyimpan credentials. Cek permission file.');
        @chmod(OAUTH_CONF, 0660);
        jsonOk(['saved' => true]);
    }

    // ── OAuth URL: generate Google OAuth authorization URL ──────────────────
    if ($gdriveAction === 'oauth-url' && $method === 'GET') {
        $oconf = file_exists(OAUTH_CONF) ? (json_decode(file_get_contents(OAUTH_CONF), true) ?: []) : [];
        if (empty($oconf['client_id']) || empty($oconf['client_secret'])) {
            jsonErr('OAuth credentials belum dikonfigurasi');
        }
        $redirectUri = BcmGoogleDriveOAuth::REDIRECT_URI;
        $params = http_build_query([
            'client_id'     => $oconf['client_id'],
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            // Caption: backup hanya perlu mengelola file yang dibuat aplikasi, bukan seluruh isi Drive pengguna.
            'scope'         => BcmGoogleDriveOAuth::GOOGLE_SCOPE,
            'access_type'   => 'offline',
            'prompt'        => 'consent',
        ]);
        jsonOk(['url' => 'https://accounts.google.com/o/oauth2/v2/auth?' . $params]);
    }

    // ── Disconnect: hapus token OAuth aktif dan nonaktifkan upload cloud ────
    if ($gdriveAction === 'disconnect' && $method === 'POST') {
        BcmGoogleDriveOAuth::clearTokens(OAUTH_CONF);
        $gconf['enabled'] = false;
        unset($gconf['method']);
        file_put_contents(GDRIVE_CONF, json_encode($gconf, JSON_PRETTY_PRINT));
        jsonOk(['disconnected' => true]);
    }

    if ($gdriveAction === 'sync-all' && $method === 'POST') {
        $statusFile = $BACKUP_DIR . '/.gdrive-sync-status.json';

        // Cek apakah sedang sync
        if (file_exists($statusFile)) {
            $st = json_decode(file_get_contents($statusFile), true);
            if (($st['status'] ?? '') === 'running') {
                // Cek apakah prosesnya masih jalan
                $pid = $st['pid'] ?? 0;
                if ($pid && file_exists("/proc/$pid")) {
                    jsonOk(['started' => false, 'message' => 'Sync sedang berjalan, mohon tunggu...', 'status' => 'running']);
                }
            }
        }

        // Hitung total file
        $totalFiles = count(glob($BACKUP_DIR . '/backup_*.sql') ?: [])
                    + count(glob($BACKUP_DIR . '/media_*.tar.gz') ?: [])
                    + count(glob($BACKUP_DIR . '/integrations_*.tar.gz') ?: [])
                    + count(glob($BACKUP_DIR . '/source_*.tar.gz') ?: [])
                    + count(glob($BACKUP_DIR . '/config_*.tar.gz') ?: [])
                    + count(glob($BACKUP_DIR . '/{media,integrations,source,config}_*.zip', GLOB_BRACE) ?: [])
                    + count(glob($BACKUP_DIR . '/*.sha256') ?: [])
                    + count(glob($BACKUP_DIR . '/manifest_*.json') ?: []);

        // Tulis status awal
        file_put_contents($statusFile, json_encode([
            'status' => 'running', 'started_at' => date('c'),
            'total' => $totalFiles, 'message' => 'Memulai upload...'
        ]));

        // Caption: worker memakai service yang sama agar verifikasi dan status error konsisten.
        $syncScript = $BACKUP_DIR . '/.gdrive-sync.sh';
        $logFile = $BACKUP_DIR . '/.gdrive-sync.log';
        $scriptContent = "#!/bin/bash\nset -u\n";
        $scriptContent .= '/usr/bin/php ' . escapeshellarg(__FILE__) . ' --sync-existing >> ' . escapeshellarg($logFile) . " 2>&1\n";
        file_put_contents($syncScript, $scriptContent);
        chmod($syncScript, 0755);

        // Jalankan di background
        $pid = (int) shell_exec("nohup bash '$syncScript' > /dev/null 2>&1 & echo $!");
        // Update status dengan PID
        file_put_contents($statusFile, json_encode([
            'status' => 'running', 'started_at' => date('c'),
            'total' => $totalFiles, 'pid' => $pid,
            'message' => "Mengupload $totalFiles file ke Google Drive..."
        ]));

        jsonOk(['started' => true, 'total' => $totalFiles, 'message' => "Sync dimulai! $totalFiles file sedang diupload ke Google Drive di latar belakang."]);
    }

    // Cek status sync (polling dari frontend)
    if ($gdriveAction === 'sync-status' && $method === 'GET') {
        $statusFile = $BACKUP_DIR . '/.gdrive-sync-status.json';
        if (!file_exists($statusFile)) {
            jsonOk(['status' => 'idle']);
        }
        $st = json_decode(file_get_contents($statusFile), true) ?: [];
        // Jika running, cek apakah prosesnya masih jalan
        if (($st['status'] ?? '') === 'running') {
            $pid = $st['pid'] ?? 0;
            if ($pid && !file_exists("/proc/$pid")) {
                // Caption: proses hilang tanpa status final adalah error, bukan sukses semu.
                $st['status'] = 'error';
                $st['finished_at'] = date('c');
                $st['message'] = 'Worker sync berhenti sebelum menulis hasil verifikasi.';
                file_put_contents($statusFile, json_encode($st));
            }
        }
        jsonOk($st);
    }
}

// ─── USB operations ──────────────────────────────────────────────────────────
if (isset($_GET['usb'])) {
    $usbAction = $_GET['usb'];

    if ($usbAction === 'detect' && $method === 'GET') {
        $drives = [];
        $paths = array_merge(
            glob('/media/barokah/*', GLOB_ONLYDIR) ?: [],
            glob('/media/*', GLOB_ONLYDIR) ?: [],
            glob('/mnt/*', GLOB_ONLYDIR) ?: []
        );
        foreach ($paths as $p) {
            if (is_writable($p) && basename($p) !== 'barokah') {
                $drives[] = ['name' => basename($p), 'path' => $p];
            }
        }
        jsonOk(['drives' => $drives]);
    }

    if ($usbAction === 'copy' && $method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $usbPath = $body['usbPath'] ?? '';
        if (!$usbPath || !is_dir($usbPath) || !is_writable($usbPath)) jsonErr('USB path tidak valid atau tidak writable');

        $dest = rtrim($usbPath, '/') . '/Dashboard Barokah CNC Madura';
        if (!is_dir($dest)) mkdir($dest, 0755, true);

        $files = array_merge(
            glob($BACKUP_DIR . '/*.sql') ?: [],
            glob($BACKUP_DIR . '/*.sql.gz') ?: [],
            glob($BACKUP_DIR . '/*.tar.gz') ?: [],
            glob($BACKUP_DIR . '/*.zip') ?: []
        );
        $copied = 0;
        foreach ($files as $f) {
            $target = $dest . '/' . basename($f);
            if (!file_exists($target)) {
                if (copy($f, $target)) $copied++;
            }
        }
        jsonOk(['copied' => $copied, 'dest' => $dest]);
    }
}

// ─── GET: list backups ───────────────────────────────────────────────────────
if ($method === 'GET') {
    $files = array_merge(
        glob($BACKUP_DIR . '/*.sql') ?: [],
        glob($BACKUP_DIR . '/*.sql.gz') ?: [],
        glob($BACKUP_DIR . '/media_*.tar.gz') ?: [],
        glob($BACKUP_DIR . '/integrations_*.tar.gz') ?: [],
        glob($BACKUP_DIR . '/source_*.tar.gz') ?: [],
        glob($BACKUP_DIR . '/config_*.tar.gz') ?: [],
        glob($BACKUP_DIR . '/{media,integrations,source,config,pre-restore-source}_*.zip', GLOB_BRACE) ?: [],
        glob($BACKUP_DIR . '/pre-restore_*.sql') ?: []
    );
    usort($files, fn($a, $b) => filemtime($b) - filemtime($a));
    $backups = [];
    foreach ($files as $f) {
        $name = basename($f);
        $type = 'sql';
        if (str_starts_with($name, 'media_'))       $type = 'media';
        elseif (str_starts_with($name, 'integrations_')) $type = 'integrations';
        elseif (str_starts_with($name, 'source_'))   $type = 'source';
        elseif (str_starts_with($name, 'config_'))   $type = 'config';
        elseif (str_starts_with($name, 'pre-restore-source_')) $type = 'source';
        elseif (str_starts_with($name, 'pre-restore_')) $type = 'pre-restore';

        $backups[] = [
            'name'          => $name,
            'type'          => $type,
            'size'          => filesize($f),
            'sizeFormatted' => formatSize(filesize($f)),
            'created'       => date('c', filemtime($f)),
        ];
    }

    // DXF info
    $dxfSize = 0;
    $dxfCount = 0;
    if (is_dir(FIBER_DIR)) {
        $dxfFiles = glob(FIBER_DIR . '/{,*/,*/*/}*.dxf', GLOB_BRACE) ?: [];
        $dxfCount = count($dxfFiles);
        foreach ($dxfFiles as $df) $dxfSize += filesize($df);
    }

    echo json_encode([
        'success' => true,
        'backups' => $backups,
        'dxfInfo' => ['count' => $dxfCount, 'size' => $dxfSize, 'sizeFormatted' => formatSize($dxfSize)],
    ]);
    exit;
}

// ─── POST: restore backup ───────────────────────────────────────────────────
if ($method === 'POST' && isset($_GET['restore'])) {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $filename = basename($body['file'] ?? '');
    $password = $body['password'] ?? '';
    if (!$filename) jsonErr('Nama file backup wajib ada');
    if (!$password) jsonErr('Password admin wajib diisi');

    $filepath = $BACKUP_DIR . '/' . $filename;
    if (!file_exists($filepath)) jsonErr('File backup tidak ditemukan', 404);

    // Verifikasi password admin (dicek SEBELUM restore)
    $adminUser = $pdo->prepare("SELECT password_hash FROM DashboardUsers WHERE id = ?");
    $adminUser->execute([$jwt['id']]);
    $hash = $adminUser->fetchColumn();
    if (!$hash || !password_verify($password, $hash)) {
        jsonErr('Password salah', 401);
    }

    // Caption: service memverifikasi checksum dan membuat safety dump semua database terkait.
    try {
        $restore = (new BcmBackupService())->restoreDatabase($filepath);
        jsonOk([
            'message' => 'Database utama, toko, dan integrasi berhasil di-restore dari ' . $filename,
            'safetyBackup' => $restore['safetyBackup'],
        ]);
    } catch (Throwable $exception) {
        jsonErr($exception->getMessage());
    }
}

// ─── POST: restore archive (media/source/config) ────────────────────────────
if ($method === 'POST' && isset($_GET['restore-archive'])) {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $filename = basename($body['file'] ?? '');
    $password = $body['password'] ?? '';
    if (!$filename) jsonErr('Nama file backup wajib ada');
    if (!$password) jsonErr('Password admin wajib diisi');

    $filepath = $BACKUP_DIR . '/' . $filename;
    if (!file_exists($filepath)) jsonErr('File backup tidak ditemukan', 404);
    if (!BcmBackupZip::isArchive($filename)) jsonErr('Format arsip tidak didukung.');

    // Verifikasi password admin
    $adminUser = $pdo->prepare("SELECT password_hash FROM DashboardUsers WHERE id = ?");
    $adminUser->execute([$jwt['id']]);
    $hash = $adminUser->fetchColumn();
    if (!$hash || !password_verify($password, $hash)) {
        jsonErr('Password salah', 401);
    }

    // Detect type from filename
    $type = 'unknown';
    if (str_starts_with($filename, 'media_'))  $type = 'media';
    elseif (str_starts_with($filename, 'source_') || str_starts_with($filename, 'pre-restore-source_')) $type = 'source';
    elseif (str_starts_with($filename, 'config_')) $type = 'config';

    if ($type === 'unknown') jsonErr('Tipe archive tidak dikenali');

    $result = ['type' => $type, 'file' => $filename];

    // Caption: ZIP memakai verifikasi isi, sedangkan arsip lama memakai pemeriksa tar.
    $backupService = new BcmBackupService();
    $extract = static function (string $destination, array $roots) use ($filename, $filepath): void {
        if (str_ends_with($filename, '.zip')) {
            BcmBackupZip::extract($filepath, $destination, $roots);
            return;
        }
        exec('tar xzf ' . escapeshellarg($filepath) . ' -C ' . escapeshellarg($destination) . ' 2>&1', $output, $code);
        if ($code !== 0) throw new RuntimeException('Arsip lama gagal diekstrak.');
    };
    try {
        $backupService->verifyChecksumWhenPresent($filepath);
        if ($type === 'media') {
            $extract(JOB_DIR, BcmBackupCatalog::mediaDirectories());
            $result['message'] = 'Media berhasil dipulihkan.';
        }
        if ($type === 'source') {
            $backup = $backupService->create('source', null, false, 'pre-restore-');
            $result['safetyBackup'] = $backup['filename'];
            $extract(dirname(JOB_DIR), [basename(JOB_DIR)]);
            $result['message'] = 'Source berhasil dipulihkan.';
            $result['needRestart'] = true;
        }

        if ($type === 'config') {
            $tmpDir = sys_get_temp_dir() . '/bcm-restore-config-' . bin2hex(random_bytes(8));
            if (!mkdir($tmpDir, 0700)) throw new RuntimeException('Folder sementara restore gagal dibuat.');
            $extract($tmpDir, ['config']);

            // Find extracted files (inside subdirectory)
            $extracted = glob($tmpDir . '/*', GLOB_ONLYDIR);
            $srcDir = $extracted[0] ?? $tmpDir;
            $restored = [];

            // Caption: restore hanya menuju path yang ada di katalog resmi, tidak mempercayai path dari archive.
            $configMap = [];
            $catalogFiles = BcmBackupCatalog::configurationFiles();
            foreach (BcmBackupCatalog::systemdPatterns() as $pattern) {
                $catalogFiles = array_merge($catalogFiles, glob($pattern) ?: []);
            }
            foreach (array_unique($catalogFiles) as $catalogFile) {
                $configMap['_' . str_replace(['/', '\\'], '_', ltrim($catalogFile, '/'))] = $catalogFile;
            }

            foreach (glob($srcDir . '/*') as $f) {
                $base = basename($f);
                if (isset($configMap[$base])) {
                    if (copy($f, $configMap[$base])) {
                        if (preg_match('/(config\.local\.php|wa-config\.json|gdrive-config\.json|gdrive-oauth\.json|tiktok-oauth\.json)$/', $configMap[$base])) {
                            @chmod($configMap[$base], 0660);
                        }
                        $restored[] = $configMap[$base];
                    }
                }
            }

            $result['message'] = 'Config berhasil di-restore: ' . count($restored) . ' file';
            $result['restored'] = $restored;
            $result['needRestart'] = true;
        }

    } catch (Throwable $error) {
        $restoreError = $error->getMessage();
    } finally {
        if (isset($tmpDir) && is_dir($tmpDir)) {
            exec('rm -rf ' . escapeshellarg($tmpDir));
        }
    }
    if (isset($restoreError)) jsonErr($restoreError);

    jsonOk($result);
}

// ─── POST: create backup ─────────────────────────────────────────────────────
if ($method === 'POST') {
    @set_time_limit(0);
    @ignore_user_abort(true);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = strtolower(trim($_GET['type'] ?? $body['type'] ?? 'sql'));
    $valid = ['sql', 'media', 'integrations', 'source', 'config'];
    if (!in_array($type, $valid, true)) jsonErr('Tipe backup tidak valid');

    try {
        $backup = is_file($BACKUP_DIR . '/.office-delivery.json')
            ? (new BcmBackupService())->create($type, null, false)
            : createBackupByType($type);
        if (!empty($backup['remoteAttempted']) && empty($backup['gdrive'])) {
            jsonErr('Backup lokal tersimpan sebagai ' . $backup['filename'] . ', tetapi Google Drive gagal: ' . ($backup['remoteError'] ?? 'verifikasi cloud gagal'), 503);
        }
        // Caption: salinan manual baru diserahkan ke PC pada siklus berikutnya.
        if (!$backup['remoteAttempted'] && is_file($BACKUP_DIR . '/.office-delivery.json')) {
            $marker = $BACKUP_DIR . '/.office-manual-' . $backup['filename'];
            if (file_put_contents($marker, "pending\n") === false) jsonErr('Backup lokal selesai, tetapi antrian PC gagal dicatat.', 503);
            jsonOk(['backup' => $backup, 'delivery' => 'pending']);
        }
        if (empty($backup['remoteAttempted']) && gdriveBase() === null) {
            jsonErr('Backup lokal tersimpan sebagai ' . $backup['filename'] . ', tetapi Google Drive sedang nonaktif atau konfigurasi tujuannya tidak valid.', 503);
        }
        jsonOk(['backup' => $backup]);
    } catch (Throwable $e) {
        jsonErr($e->getMessage());
    }
}

// ─── DELETE: delete backup ───────────────────────────────────────────────────
if ($method === 'DELETE') {
    $filename = basename($_GET['file'] ?? '');
    if (!$filename) jsonErr('Nama file wajib ada');
    $filepath = $BACKUP_DIR . '/' . $filename;
    if (str_starts_with($filename, '.') || !is_file($filepath) || is_link($filepath)) jsonErr('File tidak ditemukan', 404);
    if (is_file($BACKUP_DIR . '/.office-manual-' . $filename)) jsonErr('File masih menunggu dikirim ke PC kantor.', 409);
    unlink($filepath);
    jsonOk(['deleted' => $filename]);
}

jsonErr('Method not allowed', 405);
