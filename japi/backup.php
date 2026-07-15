<?php
/**
 * Backup API (fully PHP — no dependency on invoice backend)
 *
 * GET    /japi/backup/                     → list backup files
 * POST   /japi/backup/                     → create new SQL backup (mysqldump)
 * POST   /japi/backup/?type=media          → create new media archive
 * POST   /japi/backup/?type=source         → create new source archive
 * POST   /japi/backup/?type=config         → create new config archive
 * DELETE /japi/backup/?file=X              → delete backup file
 * GET    /japi/backup/?download=X          → download backup file
 * GET    /japi/backup/?schedule=1          → get backup schedule
 * POST   /japi/backup/?schedule=1          → set backup schedule
 * GET    /japi/backup/?dxf-schedule=1      → get DXF backup schedule
 * POST   /japi/backup/?dxf-schedule=1      → set DXF backup schedule
 * GET    /japi/backup/?gdrive=settings     → get Google Drive settings
 * POST   /japi/backup/?gdrive=settings     → save Google Drive settings
 * POST   /japi/backup/?gdrive=token        → connect Google Drive with rclone token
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
define('RCLONE_CONF', JOB_DIR . '/rclone.conf');
define('RCLONE_CMD',  'rclone --config ' . RCLONE_CONF);

// ─── Helper: gdrive destination ─────────────────────────────────────────────
function gdriveBase() {
    $gconf = file_exists(GDRIVE_CONF) ? (json_decode(file_get_contents(GDRIVE_CONF), true) ?: []) : [];
    if (empty($gconf['enabled'])) return null;
    $folderId = $gconf['folderId'] ?? '';
    return $folderId ? "gdrive:{$folderId}" : 'gdrive:Dashboard Barokah CNC Madura';
}

function rcloneCopy($localFile, $remotePath) {
    $dest = gdriveBase();
    if (!$dest) return false;
    $fullDest = $remotePath ? "$dest/$remotePath" : $dest;
    exec(RCLONE_CMD . " copy " . escapeshellarg($localFile) . " " . escapeshellarg($fullDest) . " 2>&1", $out, $code);
    return $code === 0;
}

function rcloneSync($localDir, $remotePath) {
    $dest = gdriveBase();
    if (!$dest) return false;
    $fullDest = "$dest/$remotePath";
    exec(RCLONE_CMD . " sync " . escapeshellarg($localDir) . " " . escapeshellarg($fullDest) . " 2>&1", $out, $code);
    return $code === 0;
}

function cleanupOldBackups($pattern, $keep) {
    $files = glob($pattern) ?: [];
    usort($files, fn($a, $b) => filemtime($b) - filemtime($a));
    foreach (array_slice($files, $keep) as $old) @unlink($old);
}

function backupResult($type, $filepath, $gdrivePath = '', $upload = true) {
    $gdriveOk = $upload && $gdrivePath ? rcloneCopy($filepath, $gdrivePath) : false;
    return [
        'type'          => $type,
        'filename'      => basename($filepath),
        'size'          => filesize($filepath),
        'sizeFormatted' => formatSize(filesize($filepath)),
        'gdrive'        => $gdriveOk,
    ];
}

function createSqlBackup($ts = null, $upload = true) {
    $ts = $ts ?: date('Y-m-d_His');
    $filepath = BACKUP_ROOT . "/backup_Dashboard_BCM_{$ts}.sql";
    $cmd = 'mysqldump -u ' . escapeshellarg(DB_USER) . ' -p' . escapeshellarg(DB_PASS)
        . ' ' . escapeshellarg(DB_NAME) . ' > ' . escapeshellarg($filepath) . ' 2>&1';
    exec($cmd, $output, $code);
    if ($code !== 0 || !file_exists($filepath) || filesize($filepath) === 0) {
        @unlink($filepath);
        throw new RuntimeException('Backup SQL gagal: ' . implode("\n", $output));
    }
    cleanupOldBackups(BACKUP_ROOT . '/backup_Dashboard_BCM_*.sql', 7);
    return backupResult('sql', $filepath, 'SQL', $upload);
}

function createMediaBackup($ts = null, $upload = true) {
    $ts = $ts ?: date('Y-m-d_His');
    $filepath = BACKUP_ROOT . "/media_{$ts}.tar.gz";
    $mediaDirs = [];
    foreach (['designs', 'payment'] as $d) {
        if (is_dir(JOB_DIR . "/$d")) $mediaDirs[] = $d;
    }
    if (!$mediaDirs) {
        throw new RuntimeException('Folder media tidak ditemukan');
    }
    $tarCmd = 'tar czf ' . escapeshellarg($filepath) . ' -C ' . escapeshellarg(JOB_DIR)
        . ' ' . implode(' ', array_map('escapeshellarg', $mediaDirs)) . ' 2>&1';
    exec($tarCmd, $output, $code);
    if ($code !== 0 || !file_exists($filepath) || filesize($filepath) === 0) {
        @unlink($filepath);
        throw new RuntimeException('Backup media gagal: ' . implode("\n", $output));
    }
    cleanupOldBackups(BACKUP_ROOT . '/media_*.tar.gz', 3);
    return backupResult('media', $filepath, 'Media', $upload);
}

function createSourceBackup($ts = null, $upload = true) {
    $ts = $ts ?: date('Y-m-d_His');
    $filepath = BACKUP_ROOT . "/source_{$ts}.tar.gz";
    $installScript = JOB_DIR . '/INSTALL.sh';
    $installContent = <<<'BASH'
#!/bin/bash
# Dashboard Barokah CNC Madura - Install Script
# Jalankan: bash INSTALL.sh
set -e
echo "=== Install Dashboard Barokah CNC Madura ==="

echo "[1/4] Install node dependencies..."
npm install --production 2>/dev/null || echo "SKIP npm (tidak ada package.json atau npm belum terinstall)"

echo "[2/4] Buat direktori media..."
mkdir -p designs/{submissions,reference,qc-photos,plat-photos,sq-images,sq-reference,bukti-pelunasan} payment backups

echo "[3/4] Set permissions..."
chmod -R 755 designs payment backups 2>/dev/null || true

echo "[4/4] Selesai!"
echo ""
echo "Langkah selanjutnya:"
echo "  1. Restore database:  mysql -u USER -p Dashboard_BCM < backups/backup_xxx.sql"
echo "  2. Restore media:     tar xzf backups/media_xxx.tar.gz -C /home/barokah/job/"
echo "  3. Restore config:    tar xzf backups/config_xxx.tar.gz lalu copy file ke tempatnya"
echo "  4. Edit db.php sesuai kredensial DB server baru"
echo "  5. Start PM2:         pm2 start server.js --name dashboard-bcm"
echo "  6. Setup nginx:       cp config/job.conf /etc/nginx/sites-available/ && nginx -t && systemctl reload nginx"
echo ""
BASH;
    @file_put_contents($installScript, $installContent);
    @chmod($installScript, 0755);

    $excludes = '--exclude=node_modules --exclude=backups --exclude=designs --exclude=payment --exclude=.git --exclude=.claude';
    $cmd = 'tar czf ' . escapeshellarg($filepath) . " $excludes -C "
        . escapeshellarg(dirname(JOB_DIR)) . ' ' . basename(JOB_DIR) . ' 2>&1';
    exec($cmd, $output, $code);
    @unlink($installScript);
    if ($code !== 0 || !file_exists($filepath) || filesize($filepath) === 0) {
        @unlink($filepath);
        throw new RuntimeException('Backup source gagal: ' . implode("\n", $output));
    }
    cleanupOldBackups(BACKUP_ROOT . '/source_*.tar.gz', 3);
    return backupResult('source', $filepath, 'Source', $upload);
}

function createConfigBackup($ts = null, $upload = true) {
    $ts = $ts ?: date('Y-m-d_His');
    $filepath = BACKUP_ROOT . "/config_{$ts}.tar.gz";
    $cfgCheck = [
        JOB_DIR . '/db.php',
        JOB_DIR . '/wa-config.json',
        JOB_DIR . '/msg-templates.json',
        JOB_DIR . '/mitra-image-config.php',
        JOB_DIR . '/package.json',
        JOB_DIR . '/gdrive-config.json',
        JOB_DIR . '/Petunjuk Recovery.txt',
        JOB_DIR . '/CLAUDE.md',
        '/etc/nginx/sites-available/job.conf',
    ];
    $tmpCfg = sys_get_temp_dir() . '/bcm-config-' . $ts;
    @mkdir($tmpCfg, 0755, true);
    foreach ($cfgCheck as $cf) {
        if (file_exists($cf)) {
            $dest = $tmpCfg . '/' . str_replace('/', '_', ltrim($cf, '/'));
            @copy($cf, $dest);
        }
    }
    exec('HOME=/home/barokah pm2 save 2>/dev/null');
    $pm2Dump = '/home/barokah/.pm2/dump.pm2';
    if (file_exists($pm2Dump)) @copy($pm2Dump, $tmpCfg . '/pm2-dump.json');
    foreach (glob(SYSTEMD_DIR . '/dashboard-backup*') as $sf) {
        @copy($sf, $tmpCfg . '/' . basename($sf));
    }

    $cmd = 'tar czf ' . escapeshellarg($filepath) . ' -C ' . escapeshellarg(dirname($tmpCfg))
        . ' ' . basename($tmpCfg) . ' 2>&1';
    exec($cmd, $output, $code);
    exec('rm -rf ' . escapeshellarg($tmpCfg));
    if ($code !== 0 || !file_exists($filepath) || filesize($filepath) === 0) {
        @unlink($filepath);
        throw new RuntimeException('Backup config gagal: ' . implode("\n", $output));
    }
    cleanupOldBackups(BACKUP_ROOT . '/config_*.tar.gz', 3);
    return backupResult('config', $filepath, 'Config', $upload);
}

function createBackupByType($type, $ts = null, $upload = true) {
    return match ($type) {
        'sql'    => createSqlBackup($ts, $upload),
        'media'  => createMediaBackup($ts, $upload),
        'source' => createSourceBackup($ts, $upload),
        'config' => createConfigBackup($ts, $upload),
        default  => throw new InvalidArgumentException('Tipe backup tidak valid'),
    };
}

// ─── CLI cron handlers ──────────────────────────────────────────────────────
if (php_sapi_name() === 'cli') {
    if (!is_dir(BACKUP_ROOT)) mkdir(BACKUP_ROOT, 0755, true);
    $ts = date('Y-m-d_His');

    // ── --cron-backup: Full backup (SQL + Media + Source + Config) ──────
    if (in_array('--cron-backup', $argv ?? [])) {
        echo "[" . date('c') . "] Starting full backup...\n";

        // 1. SQL dump
        $sqlFile = BACKUP_ROOT . "/backup_Dashboard_BCM_{$ts}.sql";
        $cmd = sprintf('mysqldump -u %s -p%s %s > %s 2>&1',
            escapeshellarg(DB_USER), escapeshellarg(DB_PASS), escapeshellarg(DB_NAME), escapeshellarg($sqlFile));
        exec($cmd, $out, $code);
        if ($code === 0 && file_exists($sqlFile) && filesize($sqlFile) > 0) {
            echo "  SQL: OK (" . round(filesize($sqlFile)/1024) . " KB)\n";
            rcloneCopy($sqlFile, 'SQL');
        } else {
            echo "  SQL: FAILED\n";
        }

        // 2. Media archive (designs/ + payment/)
        $mediaFile = BACKUP_ROOT . "/media_{$ts}.tar.gz";
        $mediaDirs = [];
        foreach (['designs', 'payment'] as $d) {
            if (is_dir(JOB_DIR . "/$d")) $mediaDirs[] = $d;
        }
        if ($mediaDirs) {
            $tarCmd = 'tar czf ' . escapeshellarg($mediaFile) . ' -C ' . escapeshellarg(JOB_DIR) . ' ' . implode(' ', $mediaDirs) . ' 2>&1';
            exec($tarCmd, $out, $code);
            if ($code === 0 && file_exists($mediaFile)) {
                echo "  Media: OK (" . round(filesize($mediaFile)/1024/1024, 1) . " MB)\n";
                rcloneCopy($mediaFile, 'Media');
                // Hapus archive lokal media lama (simpan 3 terakhir)
                $oldMedia = glob(BACKUP_ROOT . '/media_*.tar.gz');
                usort($oldMedia, fn($a,$b) => filemtime($b) - filemtime($a));
                foreach (array_slice($oldMedia, 3) as $old) @unlink($old);
            } else {
                echo "  Media: FAILED\n";
            }
        }

        // 3. Source archive (code files — exclude heavy dirs) + install script
        $sourceFile = BACKUP_ROOT . "/source_{$ts}.tar.gz";
        // Buat install script sementara
        $installScript = JOB_DIR . '/INSTALL.sh';
        $installContent = <<<'BASH'
#!/bin/bash
# Dashboard Barokah CNC Madura - Install Script
# Jalankan: bash INSTALL.sh
set -e
echo "=== Install Dashboard Barokah CNC Madura ==="

# 1. Install dependencies
echo "[1/4] Install node dependencies..."
npm install --production 2>/dev/null || echo "SKIP npm (tidak ada package.json atau npm belum terinstall)"

# 2. Pastikan direktori media ada
echo "[2/4] Buat direktori media..."
mkdir -p designs/{submissions,reference,qc-photos,plat-photos,sq-images,sq-reference,bukti-pelunasan} payment backups

# 3. Set permissions
echo "[3/4] Set permissions..."
chmod -R 755 designs payment backups 2>/dev/null || true

# 4. Info selanjutnya
echo "[4/4] Selesai!"
echo ""
echo "Langkah selanjutnya:"
echo "  1. Restore database:  mysql -u USER -p Dashboard_BCM < backups/backup_xxx.sql"
echo "  2. Restore media:     tar xzf backups/media_xxx.tar.gz -C /home/barokah/job/"
echo "  3. Restore config:    tar xzf backups/config_xxx.tar.gz lalu copy file ke tempatnya"
echo "  4. Edit db.php sesuai kredensial DB server baru"
echo "  5. Start PM2:         pm2 start server.js --name dashboard-bcm"
echo "  6. Setup nginx:       cp config/job.conf /etc/nginx/sites-available/ && nginx -t && systemctl reload nginx"
echo ""
BASH;
        @file_put_contents($installScript, $installContent);
        @chmod($installScript, 0755);

        $excludes = '--exclude=node_modules --exclude=backups --exclude=designs --exclude=payment --exclude=.git --exclude=.claude';
        $srcCmd = "tar czf " . escapeshellarg($sourceFile) . " $excludes -C " . escapeshellarg(dirname(JOB_DIR)) . " " . basename(JOB_DIR) . " 2>&1";
        exec($srcCmd, $out, $code);
        @unlink($installScript); // Hapus setelah di-tar
        if ($code === 0 && file_exists($sourceFile)) {
            echo "  Source: OK (" . round(filesize($sourceFile)/1024) . " KB)\n";
            rcloneCopy($sourceFile, 'Source');
            $oldSrc = glob(BACKUP_ROOT . '/source_*.tar.gz');
            usort($oldSrc, fn($a,$b) => filemtime($b) - filemtime($a));
            foreach (array_slice($oldSrc, 3) as $old) @unlink($old);
        } else {
            echo "  Source: FAILED\n";
        }

        // 4. Config archive
        $configFile = BACKUP_ROOT . "/config_{$ts}.tar.gz";
        $configFiles = [];
        $cfgCheck = [
            JOB_DIR . '/db.php',
            JOB_DIR . '/wa-config.json',
            JOB_DIR . '/msg-templates.json',
            JOB_DIR . '/mitra-image-config.php',
            JOB_DIR . '/package.json',
            JOB_DIR . '/gdrive-config.json',
            JOB_DIR . '/Petunjuk Recovery.txt',
            JOB_DIR . '/CLAUDE.md',
            '/etc/nginx/sites-available/job.conf',
        ];
        // Buat temp dir berisi config
        $tmpCfg = sys_get_temp_dir() . '/bcm-config-' . $ts;
        @mkdir($tmpCfg, 0755, true);
        foreach ($cfgCheck as $cf) {
            if (file_exists($cf)) {
                $dest = $tmpCfg . '/' . str_replace('/', '_', ltrim($cf, '/'));
                copy($cf, $dest);
            }
        }
        // PM2 ecosystem
        exec('HOME=/home/barokah pm2 save 2>/dev/null');
        $pm2Dump = '/home/barokah/.pm2/dump.pm2';
        if (file_exists($pm2Dump)) copy($pm2Dump, $tmpCfg . '/pm2-dump.json');
        // Systemd timers
        foreach (glob(SYSTEMD_DIR . '/dashboard-backup*') as $sf) {
            copy($sf, $tmpCfg . '/' . basename($sf));
        }

        exec("tar czf " . escapeshellarg($configFile) . " -C " . escapeshellarg(dirname($tmpCfg)) . " " . basename($tmpCfg) . " 2>&1", $out, $code);
        exec("rm -rf " . escapeshellarg($tmpCfg));
        if ($code === 0 && file_exists($configFile)) {
            echo "  Config: OK (" . round(filesize($configFile)/1024) . " KB)\n";
            rcloneCopy($configFile, 'Config');
            $oldCfg = glob(BACKUP_ROOT . '/config_*.tar.gz');
            usort($oldCfg, fn($a,$b) => filemtime($b) - filemtime($a));
            foreach (array_slice($oldCfg, 3) as $old) @unlink($old);
        } else {
            echo "  Config: FAILED\n";
        }

        // Cleanup old SQL dumps (simpan 7 terakhir)
        $oldSql = glob(BACKUP_ROOT . '/backup_Dashboard_BCM_*.sql');
        usort($oldSql, fn($a,$b) => filemtime($b) - filemtime($a));
        foreach (array_slice($oldSql, 7) as $old) @unlink($old);

        echo "[" . date('c') . "] Full backup complete.\n";
        exit(0);
    }

    // ── --cron-dxf: DXF sync to Google Drive ──────────────────────────────
    if (in_array('--cron-dxf', $argv ?? [])) {
        echo "[" . date('c') . "] Starting DXF sync...\n";
        if (!is_dir(FIBER_DIR)) {
            echo "  SKIP: Fiber directory not found\n";
            exit(0);
        }
        $dest = gdriveBase();
        if (!$dest) {
            echo "  SKIP: Google Drive not configured\n";
            exit(0);
        }
        $ok = rcloneSync(FIBER_DIR, 'Media/DXF');
        echo "  DXF sync: " . ($ok ? 'OK' : 'FAILED') . "\n";
        echo "[" . date('c') . "] DXF sync complete.\n";
        exit($ok ? 0 : 1);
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
    if ($bytes >= 1073741824) return round($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576)    return round($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024)       return round($bytes / 1024, 2) . ' KB';
    return $bytes . ' B';
}

function gdriveErrorMessage($output) {
    $msg = trim((string)$output);
    if ($msg === '') return 'Google Drive belum merespons. Coba Test Koneksi lagi.';
    if (str_contains($msg, 'invalid_grant')) {
        return 'Token Google Drive sudah tidak valid/expired. Login Google ulang dari tab Backup & Cloud.';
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

// ─── Download backup file ────────────────────────────────────────────────────
if ($method === 'GET' && isset($_GET['download'])) {
    $filename = basename($_GET['download']);
    $filepath = $BACKUP_DIR . '/' . $filename;
    if (!file_exists($filepath)) { header('Content-Type: application/json'); jsonErr('File tidak ditemukan', 404); }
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
    $_RC = RCLONE_CMD;
    $gconf = file_exists(GDRIVE_CONF) ? (json_decode(file_get_contents(GDRIVE_CONF), true) ?: []) : [];

    if ($gdriveAction === 'settings' && $method === 'GET') {
        $cfgOutput = trim(shell_exec("$_RC config show gdrive 2>/dev/null") ?: '');
        $hasConfig = str_contains($cfgOutput, 'type = drive') && str_contains($cfgOutput, 'token');
        $testOutput = $hasConfig ? (shell_exec("$_RC about gdrive: --json 2>&1") ?: '') : '';
        $about = $testOutput ? json_decode($testOutput, true) : null;
        $connected = $hasConfig && $about && isset($about['total']);
        jsonOk([
            'connected' => $connected,
            'enabled'   => $gconf['enabled'] ?? false,
            'folderId'  => $gconf['folderId'] ?? '',
            'method'    => $gconf['method'] ?? '',
            'error'     => $connected ? '' : gdriveErrorMessage($testOutput),
        ]);
    }

    if ($gdriveAction === 'settings' && $method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        if (isset($body['enabled'])) $gconf['enabled'] = (bool)$body['enabled'];
        if (isset($body['folderId'])) $gconf['folderId'] = trim($body['folderId']);
        file_put_contents(GDRIVE_CONF, json_encode($gconf, JSON_PRETTY_PRINT));
        jsonOk(['saved' => true]);
    }

    if ($gdriveAction === 'token' && $method === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $token = trim($body['token'] ?? '');
        if (!$token) jsonErr('Token wajib diisi');

        $confFile = RCLONE_CONF;
        $confContent = file_exists($confFile) ? file_get_contents($confFile) : '';
        if (str_contains($confContent, '[gdrive]')) {
            $confContent = preg_replace('/\[gdrive\].*?(?=\[|$)/s', "[gdrive]\ntype = drive\ntoken = $token\n\n", $confContent);
        } else {
            $confContent .= "\n[gdrive]\ntype = drive\ntoken = $token\n";
        }
        file_put_contents($confFile, $confContent);

        $output = shell_exec("$_RC about gdrive: --json 2>&1") ?: '';
        $about = json_decode($output, true);
        if ($about && isset($about['total'])) {
            $gconf['enabled'] = true;
            $gconf['method'] = 'rclone';
            file_put_contents(GDRIVE_CONF, json_encode($gconf, JSON_PRETTY_PRINT));
            jsonOk([
                'connected' => true,
                'free'  => formatSize($about['free'] ?? 0),
                'total' => formatSize($about['total'] ?? 0),
            ]);
        } else {
            jsonErr('Gagal menghubungkan Google Drive: ' . gdriveErrorMessage($output));
        }
    }

    if ($gdriveAction === 'test' && $method === 'POST') {
        $output = shell_exec("$_RC about gdrive: --json 2>&1") ?: '';
        $about = json_decode($output, true);
        if ($about && isset($about['total'])) {
            jsonOk([
                'total' => formatSize($about['total'] ?? 0),
                'used'  => formatSize($about['used'] ?? 0),
                'free'  => formatSize($about['free'] ?? 0),
            ]);
        } else {
            jsonErr(gdriveErrorMessage($output));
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
        $written = file_put_contents(OAUTH_CONF, json_encode(['client_id' => $cid, 'client_secret' => $csec], JSON_PRETTY_PRINT));
        if ($written === false) jsonErr('Gagal menyimpan credentials. Cek permission file.');
        @chmod(OAUTH_CONF, 0666);
        jsonOk(['saved' => true]);
    }

    // ── OAuth URL: generate Google OAuth authorization URL ──────────────────
    if ($gdriveAction === 'oauth-url' && $method === 'GET') {
        $oconf = file_exists(OAUTH_CONF) ? (json_decode(file_get_contents(OAUTH_CONF), true) ?: []) : [];
        if (empty($oconf['client_id']) || empty($oconf['client_secret'])) {
            jsonErr('OAuth credentials belum dikonfigurasi');
        }
        $redirectUri = 'https://job.barokahcncmadura.my.id/gdrive-callback.php';
        $params = http_build_query([
            'client_id'     => $oconf['client_id'],
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'scope'         => 'https://www.googleapis.com/auth/drive',
            'access_type'   => 'offline',
            'prompt'        => 'consent',
        ]);
        jsonOk(['url' => 'https://accounts.google.com/o/oauth2/v2/auth?' . $params]);
    }

    // ── Disconnect: hapus rclone config + gdrive settings ──────────────────
    if ($gdriveAction === 'disconnect' && $method === 'POST') {
        // Hapus section [gdrive] dari rclone.conf
        $rc = file_exists(RCLONE_CONF) ? file_get_contents(RCLONE_CONF) : '';
        $rc = preg_replace('/\[gdrive\].*?(?=\[|$)/s', '', $rc);
        file_put_contents(RCLONE_CONF, trim($rc) . "\n");
        $gconf['enabled'] = false;
        unset($gconf['method']);
        file_put_contents(GDRIVE_CONF, json_encode($gconf, JSON_PRETTY_PRINT));
        jsonOk(['disconnected' => true]);
    }

    if ($gdriveAction === 'sync-all' && $method === 'POST') {
        $dest = gdriveBase() ?: 'gdrive:Dashboard Barokah CNC Madura';
        $_rc = RCLONE_CMD;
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
                    + count(glob($BACKUP_DIR . '/*.sql.gz') ?: [])
                    + count(glob($BACKUP_DIR . '/media_*.tar.gz') ?: [])
                    + count(glob($BACKUP_DIR . '/source_*.tar.gz') ?: [])
                    + count(glob($BACKUP_DIR . '/config_*.tar.gz') ?: []);

        // Tulis status awal
        file_put_contents($statusFile, json_encode([
            'status' => 'running', 'started_at' => date('c'),
            'total' => $totalFiles, 'message' => 'Memulai upload...'
        ]));

        // Jalankan sync di background via shell script
        $syncScript = $BACKUP_DIR . '/.gdrive-sync.sh';
        $logFile = $BACKUP_DIR . '/.gdrive-sync.log';
        $scriptContent = "#!/bin/bash\n";
        $scriptContent .= "status=0\n";
        $scriptContent .= "echo 'Starting sync...' > '$logFile'\n";
        $scriptContent .= "$_rc copy '$BACKUP_DIR' '$dest/SQL' --include 'backup_*.sql' --include '*.sql.gz' 2>>'$logFile' || status=1\n";
        $scriptContent .= "$_rc copy '$BACKUP_DIR' '$dest/Media' --include 'media_*.tar.gz' 2>>'$logFile' || status=1\n";
        $scriptContent .= "$_rc copy '$BACKUP_DIR' '$dest/Source' --include 'source_*.tar.gz' 2>>'$logFile' || status=1\n";
        $scriptContent .= "$_rc copy '$BACKUP_DIR' '$dest/Config' --include 'config_*.tar.gz' 2>>'$logFile' || status=1\n";
        $scriptContent .= "if [ \"\$status\" -eq 0 ]; then\n";
        $scriptContent .= "  echo '{\"status\":\"done\",\"finished_at\":\"'\"$(date -Iseconds)\"'\",\"total\":$totalFiles}' > '$statusFile'\n";
        $scriptContent .= "  echo 'Sync complete' >> '$logFile'\n";
        $scriptContent .= "else\n";
        $scriptContent .= "  echo '{\"status\":\"error\",\"finished_at\":\"'\"$(date -Iseconds)\"'\",\"total\":$totalFiles,\"message\":\"Sync gagal, cek log rclone\"}' > '$statusFile'\n";
        $scriptContent .= "  echo 'Sync failed' >> '$logFile'\n";
        $scriptContent .= "fi\n";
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
                // Proses sudah selesai tapi status belum terupdate
                $st['status'] = 'done';
                $st['finished_at'] = date('c');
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
            glob($BACKUP_DIR . '/*.tar.gz') ?: []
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
        glob($BACKUP_DIR . '/source_*.tar.gz') ?: [],
        glob($BACKUP_DIR . '/config_*.tar.gz') ?: [],
        glob($BACKUP_DIR . '/pre-restore_*.sql') ?: []
    );
    usort($files, fn($a, $b) => filemtime($b) - filemtime($a));
    $backups = [];
    foreach ($files as $f) {
        $name = basename($f);
        $type = 'sql';
        if (str_starts_with($name, 'media_'))       $type = 'media';
        elseif (str_starts_with($name, 'source_'))   $type = 'source';
        elseif (str_starts_with($name, 'config_'))   $type = 'config';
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

    // Buat backup otomatis sebelum restore (safety net)
    $safetyFile = $BACKUP_DIR . '/pre-restore_' . date('Y-m-d_His') . '.sql';
    $safetyCmd = 'mysqldump -u ' . escapeshellarg(DB_USER) . ' -p' . escapeshellarg(DB_PASS)
        . ' ' . escapeshellarg(DB_NAME) . ' > ' . escapeshellarg($safetyFile) . ' 2>&1';
    exec($safetyCmd);

    // Restore
    $restoreCmd = 'mysql -u ' . escapeshellarg(DB_USER) . ' -p' . escapeshellarg(DB_PASS)
        . ' ' . escapeshellarg(DB_NAME) . ' < ' . escapeshellarg($filepath) . ' 2>&1';
    exec($restoreCmd, $restoreOut, $restoreCode);

    if ($restoreCode !== 0) {
        jsonErr('Restore gagal: ' . implode("\n", $restoreOut));
    }

    jsonOk([
        'message'      => 'Database berhasil di-restore dari ' . $filename,
        'safetyBackup' => basename($safetyFile),
    ]);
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
    if (!str_ends_with($filename, '.tar.gz')) jsonErr('File bukan archive tar.gz');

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
    elseif (str_starts_with($filename, 'source_')) $type = 'source';
    elseif (str_starts_with($filename, 'config_')) $type = 'config';

    if ($type === 'unknown') jsonErr('Tipe archive tidak dikenali');

    $result = ['type' => $type, 'file' => $filename];

    if ($type === 'media') {
        // Extract media archive (designs/ + payment/) ke JOB_DIR
        $cmd = 'tar xzf ' . escapeshellarg($filepath) . ' -C ' . escapeshellarg(JOB_DIR) . ' 2>&1';
        exec($cmd, $out, $code);
        if ($code !== 0) jsonErr('Restore media gagal: ' . implode("\n", $out));
        $result['message'] = 'Media (foto, desain, payment) berhasil di-restore';
    }

    if ($type === 'source') {
        // Safety: backup current source dulu
        $safetySource = $BACKUP_DIR . '/pre-restore-source_' . date('Y-m-d_His') . '.tar.gz';
        $excludes = '--exclude=node_modules --exclude=backups --exclude=designs --exclude=payment --exclude=.git --exclude=.claude';
        exec("tar czf " . escapeshellarg($safetySource) . " $excludes -C " . escapeshellarg(dirname(JOB_DIR)) . " " . basename(JOB_DIR) . " 2>&1");
        $result['safetyBackup'] = basename($safetySource);

        $cmd = 'tar xzf ' . escapeshellarg($filepath) . ' -C ' . escapeshellarg(dirname(JOB_DIR)) . ' 2>&1';
        exec($cmd, $out, $code);
        if ($code !== 0) jsonErr('Restore source gagal: ' . implode("\n", $out));
        $result['message'] = 'Source code berhasil di-restore. Restart PM2 diperlukan.';
        $result['needRestart'] = true;
    }

    if ($type === 'config') {
        // Extract config ke temp dir, lalu copy ke lokasi asli
        $tmpDir = sys_get_temp_dir() . '/bcm-restore-config-' . time();
        @mkdir($tmpDir, 0755, true);
        $cmd = 'tar xzf ' . escapeshellarg($filepath) . ' -C ' . escapeshellarg($tmpDir) . ' 2>&1';
        exec($cmd, $out, $code);
        if ($code !== 0) {
            exec("rm -rf " . escapeshellarg($tmpDir));
            jsonErr('Restore config gagal: ' . implode("\n", $out));
        }

        // Find extracted files (inside subdirectory)
        $extracted = glob($tmpDir . '/*', GLOB_ONLYDIR);
        $srcDir = $extracted[0] ?? $tmpDir;
        $restored = [];

        // Map flattened filenames back to original paths
        $configMap = [
            '_home_barokah_job_db.php'              => JOB_DIR . '/db.php',
            '_home_barokah_job_wa-config.json'       => JOB_DIR . '/wa-config.json',
            '_home_barokah_job_msg-templates.json'    => JOB_DIR . '/msg-templates.json',
            '_home_barokah_job_mitra-image-config.php' => JOB_DIR . '/mitra-image-config.php',
            '_home_barokah_job_package.json'          => JOB_DIR . '/package.json',
            '_home_barokah_job_gdrive-config.json'    => JOB_DIR . '/gdrive-config.json',
            '_home_barokah_job_Petunjuk Recovery.txt' => JOB_DIR . '/Petunjuk Recovery.txt',
            '_home_barokah_job_CLAUDE.md'             => JOB_DIR . '/CLAUDE.md',
            '_etc_nginx_sites-available_job.conf'     => '/etc/nginx/sites-available/job.conf',
        ];

        foreach (glob($srcDir . '/*') as $f) {
            $base = basename($f);
            if (isset($configMap[$base])) {
                if (copy($f, $configMap[$base])) {
                    $restored[] = $configMap[$base];
                }
            } elseif ($base === 'pm2-dump.json') {
                copy($f, '/home/barokah/.pm2/dump.pm2');
                $restored[] = 'pm2-dump.json';
            } elseif (str_starts_with($base, 'dashboard-backup')) {
                $dest = SYSTEMD_DIR . '/' . $base;
                copy($f, $dest);
                $restored[] = $base;
            }
        }

        exec("rm -rf " . escapeshellarg($tmpDir));
        $result['message'] = 'Config berhasil di-restore: ' . count($restored) . ' file';
        $result['restored'] = $restored;
        $result['needRestart'] = true;
    }

    jsonOk($result);
}

// ─── POST: create backup ─────────────────────────────────────────────────────
if ($method === 'POST') {
    @set_time_limit(0);
    @ignore_user_abort(true);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $type = strtolower(trim($_GET['type'] ?? $body['type'] ?? 'sql'));
    $valid = ['sql', 'media', 'source', 'config'];
    if (!in_array($type, $valid, true)) jsonErr('Tipe backup tidak valid');

    try {
        $backup = createBackupByType($type);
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
    if (!file_exists($filepath)) jsonErr('File tidak ditemukan', 404);
    unlink($filepath);
    jsonOk(['deleted' => $filename]);
}

jsonErr('Method not allowed', 405);
