<?php
declare(strict_types=1);

require_once __DIR__ . '/BackupCatalog.php';
require_once __DIR__ . '/BackupSchedule.php';
require_once __DIR__ . '/GoogleDriveClient.php';

/**
 * Caption: mesin pencadangan terpusat untuk HTTP, systemd, dan pemeriksaan manual.
 * Semua perintah mencatat status, memverifikasi artefak, dan meneruskan kegagalan ke pemanggil.
 */
final class BcmBackupService
{
    private const STATUS_FILE = '.backup-health.json';
    private const LIGHT_STATUS_FILE = '.backup-light-health.json';
    private const LOCK_FILE = '.backup.lock';

    private $logger;
    private string $lastError = '';

    public function __construct(?callable $logger = null)
    {
        $this->logger = $logger ?? static function (string $message): void {
        };
        $this->ensureDirectory(BACKUP_ROOT);
    }

    /** Caption: cloud hanya aktif setelah admin mengaktifkan setting dan token OAuth tersedia. */
    public static function gdriveBase(): ?string
    {
        $settings = self::readJson(GDRIVE_CONF);
        if (empty($settings['enabled'])) return null;
        $folderId = trim((string)($settings['folderId'] ?? ''));
        if ($folderId !== '' && !preg_match('/^[A-Za-z0-9_-]+$/', $folderId)) return null;
        return BcmGoogleDriveOAuth::hasToken(OAUTH_CONF) ? 'google-drive-api' : null;
    }

    /** Caption: pesan detail terakhir disanitasi sebelum ditampilkan ke log/UI. */
    public function lastError(): string
    {
        return $this->lastError;
    }

    /** Caption: mode gateway menganggap cloud sebagai tanggung jawab PC kantor dan watchdog terpisah. */
    private static function officeGatewayEnabled(): bool
    {
        return getenv('BACKUP_REMOTE_MODE') === 'office-gateway';
    }

    /** Caption: satu pintu pembuatan backup manual maupun terjadwal. */
    public function create(string $type, ?string $timestamp = null, bool $upload = true): array
    {
        $timestamp = $timestamp ?: date('Y-m-d_His');
        $result = match ($type) {
            'sql' => $this->createDatabaseBackup($timestamp),
            'media' => $this->createMediaBackup($timestamp),
            'integrations' => $this->createIntegrationsBackup($timestamp),
            'source' => $this->createSourceBackup($timestamp),
            'config' => $this->createConfigBackup($timestamp),
            default => throw new InvalidArgumentException('Tipe backup tidak valid'),
        };

        $remote = ['attempted' => false, 'ok' => false, 'error' => ''];
        if ($upload && self::gdriveBase() !== null) {
            $remote = $this->uploadFile($result['path'], $this->remoteDirectoryForType($type));
            $checksumUpload = $this->uploadFile($result['checksumPath'], $this->remoteDirectoryForType($type));
            if (!$checksumUpload['ok']) {
                $remote['ok'] = false;
                $remote['error'] = trim($remote['error'] . '; checksum: ' . $checksumUpload['error'], '; ');
            }
        }

        $retention = (($remote['attempted'] && !$remote['ok']) || (self::officeGatewayEnabled() && !$remote['attempted']))
            ? BcmBackupCatalog::failureRetention()
            : BcmBackupCatalog::normalRetention();
        $this->cleanup($result['pattern'], $retention[$type] ?? 3);

        return [
            'type' => $type,
            'filename' => basename($result['path']),
            'path' => $result['path'],
            'size' => filesize($result['path']),
            'sizeFormatted' => self::formatSize((int)filesize($result['path'])),
            'sha256' => $result['sha256'],
            'gdrive' => $remote['ok'],
            'remoteAttempted' => $remote['attempted'],
            'remoteError' => $remote['error'],
        ];
    }

    /** Caption: backup penuh gagal keras bila satu artefak atau upload cloud gagal. */
    public function runFullBackup(): int
    {
        return $this->runBackupProfile(
            'daily',
            ['sql', 'media', 'integrations', 'source', 'config'],
            self::STATUS_FILE,
            'manifest_'
        );
    }

    /** Caption: SQL dan config dibuat tiap enam jam tanpa mengulang arsip media berukuran besar. */
    public function runLightBackup(): int
    {
        return $this->runBackupProfile(
            'light',
            ['sql', 'config'],
            self::LIGHT_STATUS_FILE,
            'light_manifest_'
        );
    }

    /** Caption: scheduler menggabungkan semua jenis yang jatuh tempo agar tidak berebut lock. */
    public function runScheduledBackup(array $types): int
    {
        $knownTypes = array_keys(BcmBackupSchedule::definitions());
        if (!$types || count($types) !== count(array_unique($types)) || array_diff($types, $knownTypes)) {
            $this->log('FAILED: jenis backup terjadwal tidak valid.');
            return 1;
        }
        $orderedTypes = array_values(array_intersect($knownTypes, $types));
        return $this->runBackupProfile(
            'scheduled',
            $orderedTypes,
            self::STATUS_FILE,
            'scheduled_manifest_'
        );
    }

    /** Caption: satu runner menjaga lock, status, manifest, dan kegagalan cloud konsisten untuk tiap profil. */
    private function runBackupProfile(string $profile, array $types, string $statusFile, string $manifestPrefix): int
    {
        $lockHandle = fopen(BACKUP_ROOT . '/' . self::LOCK_FILE, 'c');
        if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
            $this->log('FAILED: proses backup lain masih berjalan.');
            return 2;
        }

        $startedAt = date('c');
        $status = ['status' => 'running', 'profile' => $profile, 'startedAt' => $startedAt, 'artifacts' => []];
        $this->writeStatus($status, $statusFile);
        $failed = false;
        $timestamp = date('Y-m-d_His');
        $profileLabel = match ($profile) {
            'light' => 'ringan enam jam',
            'daily' => 'harian penuh',
            'scheduled' => 'terjadwal (' . implode(', ', $types) . ')',
            default => $profile,
        };
        $this->log('Memulai backup ' . $profileLabel . ' yang terverifikasi...');

        $cloudEnabled = self::gdriveBase() !== null;
        $gatewayEnabled = self::officeGatewayEnabled();
        if (!$cloudEnabled && !$gatewayEnabled && getenv('BACKUP_ALLOW_LOCAL_ONLY') !== 'true') {
            $failed = true;
            $status['cloud'] = ['ok' => false, 'error' => 'Google Drive nonaktif atau konfigurasinya tidak valid.'];
            $this->log('GOOGLE DRIVE: GAGAL - cloud wajib aktif untuk backup terjadwal.');
        } elseif ($gatewayEnabled && !$cloudEnabled) {
            $status['delivery'] = ['mode' => 'office-gateway', 'status' => 'pending'];
            $this->log('OFFICE GATEWAY: aktif - PC kantor akan menarik artefak lokal terverifikasi.');
        }

        foreach ($types as $type) {
            try {
                $result = $this->create($type, $timestamp, true);
                $status['artifacts'][$type] = $this->publicResult($result);
                $label = strtoupper($type);
                if ($result['remoteAttempted'] && !$result['gdrive']) {
                    $failed = true;
                    $this->log("{$label}: lokal OK, GOOGLE DRIVE GAGAL - {$result['remoteError']}");
                } elseif ($result['gdrive']) {
                    $this->log("{$label}: lokal dan Google Drive OK ({$result['sizeFormatted']})");
                } elseif ($gatewayEnabled) {
                    $this->log("{$label}: lokal OK, menunggu PC kantor ({$result['sizeFormatted']})");
                } else {
                    $this->log("{$label}: lokal OK, cloud nonaktif ({$result['sizeFormatted']})");
                }
            } catch (Throwable $exception) {
                $failed = true;
                $message = $this->sanitizeError($exception->getMessage());
                $status['artifacts'][$type] = ['ok' => false, 'error' => $message];
                $this->log(strtoupper($type) . ': GAGAL - ' . $message);
            }
        }

        $status['status'] = $failed ? 'error' : 'ok';
        $status['finishedAt'] = date('c');
        $status['message'] = match (true) {
            $failed => 'Backup belum aman: lihat artefak yang gagal.',
            $profile === 'scheduled' && $gatewayEnabled && !$cloudEnabled => 'Semua jenis yang jatuh tempo valid; menunggu PC kantor mengambil arsip.',
            $profile === 'scheduled' && $cloudEnabled => 'Semua jenis yang jatuh tempo selesai dan tujuan cloud terverifikasi.',
            $gatewayEnabled && !$cloudEnabled => 'Semua artefak lokal valid; menunggu PC kantor mengambil set backup.',
            $cloudEnabled => 'Semua artefak backup selesai dan tujuan cloud terverifikasi.',
            default => 'Semua artefak lokal valid; tujuan remote tidak diaktifkan.',
        };
        $manifestPath = $this->writeManifest($timestamp, $status, $manifestPrefix);
        $status['manifest'] = basename($manifestPath);
        $this->writeStatus($status, $statusFile);

        if ($cloudEnabled) {
            $manifestUpload = $this->uploadFile($manifestPath, 'Manifests');
            if (!$manifestUpload['ok']) {
                $failed = true;
                $status['status'] = 'error';
                $status['message'] = 'Artefak selesai, tetapi manifest cloud gagal diverifikasi.';
                $status['manifestError'] = $manifestUpload['error'];
                $this->writeStatus($status, $statusFile);
            }
        }

        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        $this->log($failed ? 'BACKUP GAGAL: status keluar 1 untuk systemd.' : 'BACKUP SELESAI: seluruh pemeriksaan lulus.');
        return $failed ? 1 : 0;
    }

    /** Caption: direktori DXF ditambah/diperbarui lewat API tanpa menghapus histori cloud. */
    public function copyExternalMedia(): int
    {
        if (self::gdriveBase() === null) {
            $this->lastError = 'Google Drive nonaktif atau belum dikonfigurasi.';
            $this->log('DXF: GAGAL - ' . $this->lastError);
            return 1;
        }

        $failed = false;
        foreach (BcmBackupCatalog::externalMediaDirectories() as $label => $directory) {
            if (!is_dir($directory)) {
                $failed = true;
                $this->log("{$label}: GAGAL - direktori {$directory} tidak ditemukan.");
                continue;
            }
            try {
                $result = $this->driveClient()->uploadDirectory($directory, ['Media', strtoupper($label)]);
                $this->log("{$label}: Google Drive OK ({$result['uploaded']} upload, {$result['skipped']} tidak berubah; tanpa delete).");
            } catch (Throwable $exception) {
                $failed = true;
                $this->lastError = $this->sanitizeError($exception->getMessage());
                $this->log("{$label}: GAGAL - {$this->lastError}");
            }
        }

        $health = $this->health();
        $health['externalMedia'] = [
            'status' => $failed ? 'error' : 'ok',
            'checkedAt' => date('c'),
            'error' => $failed ? $this->lastError : '',
        ];
        $this->writeStatus($health);
        return $failed ? 1 : 0;
    }

    /** Caption: unggah ulang semua artefak lokal dan tandai error secara jujur untuk polling UI. */
    public function syncExistingBackups(): int
    {
        $files = $this->localArtifacts();
        $status = ['status' => 'running', 'started_at' => date('c'), 'total' => count($files)];
        $this->writeSyncStatus($status);
        $failed = [];

        foreach ($files as $file) {
            $upload = $this->uploadFile($file, $this->remoteDirectoryForFilename(basename($file)));
            if (!$upload['ok']) $failed[] = basename($file) . ': ' . $upload['error'];
        }

        $final = [
            'status' => $failed ? 'error' : 'done',
            'finished_at' => date('c'),
            'total' => count($files),
            'failed' => count($failed),
            'message' => $failed ? implode(' | ', array_slice($failed, 0, 3)) : 'Semua file terverifikasi di Google Drive.',
        ];
        $this->writeSyncStatus($final);
        return $failed ? 1 : 0;
    }

    /** Caption: status kesehatan aman ditampilkan karena tidak memuat token atau password. */
    public function health(): array
    {
        $health = self::readJson(BACKUP_ROOT . '/' . self::STATUS_FILE);
        return $health ?: ['status' => 'unknown', 'message' => 'Backup baru belum pernah mencatat health status.'];
    }

    /** Caption: pemeriksaan koneksi memakai endpoint About Google Drive API langsung. */
    public function testGoogleDrive(): array
    {
        try {
            $about = $this->driveClient()->testConnection();
        } catch (Throwable $exception) {
            $this->lastError = $this->sanitizeError($exception->getMessage());
            return ['ok' => false, 'error' => $this->lastError];
        }
        return ['ok' => true, 'about' => $about];
    }

    /** Caption: dipakai wrapper lama agar endpoint tetap kompatibel setelah refactor. */
    public function uploadSingleFile(string $localFile, string $remotePath): bool
    {
        return $this->uploadFile($localFile, $remotePath)['ok'];
    }

    /** Caption: restore SQL selalu membuat safety dump multi-database dan memeriksa checksum dahulu. */
    public function restoreDatabase(string $backupFile): array
    {
        if (!is_file($backupFile)) throw new RuntimeException('File backup database tidak ditemukan.');
        $this->verifyChecksumWhenPresent($backupFile);

        $safety = $this->create('sql', 'pre-restore_' . date('Y-m-d_His'), false);
        $credentials = tempnam(BACKUP_ROOT, '.mysql-client-');
        if ($credentials === false) throw new RuntimeException('Gagal membuat file kredensial sementara MySQL.');

        try {
            chmod($credentials, 0600);
            file_put_contents($credentials, "[client]\n" .
                'host=' . $this->mysqlOption(DB_HOST) . "\n" .
                'user=' . $this->mysqlOption(DB_USER) . "\n" .
                'password=' . $this->mysqlOption(DB_PASS) . "\n");
            $run = $this->runCommand(
                ['mysql', '--defaults-extra-file=' . $credentials, '--default-character-set=utf8mb4'],
                null,
                $backupFile
            );
        } finally {
            @unlink($credentials);
        }

        if (($run['code'] ?? 1) !== 0) {
            throw new RuntimeException('Restore database gagal: ' . $this->sanitizeError($run['error'] ?? 'unknown error'));
        }
        return ['safetyBackup' => $safety['filename']];
    }

    private function createDatabaseBackup(string $timestamp): array
    {
        $path = BACKUP_ROOT . "/backup_Dashboard_BCM_{$timestamp}.sql";
        $credentials = tempnam(BACKUP_ROOT, '.mysql-client-');
        if ($credentials === false) throw new RuntimeException('Gagal membuat file kredensial sementara MySQL.');

        try {
            chmod($credentials, 0600);
            file_put_contents($credentials, "[client]\n" .
                'host=' . $this->mysqlOption(DB_HOST) . "\n" .
                'user=' . $this->mysqlOption(DB_USER) . "\n" .
                'password=' . $this->mysqlOption(DB_PASS) . "\n");

            $command = array_merge([
                'mysqldump', '--defaults-extra-file=' . $credentials,
                '--single-transaction', '--quick', '--routines', '--triggers', '--events',
                '--hex-blob', '--default-character-set=utf8mb4', '--databases',
            ], BcmBackupCatalog::databases());
            $run = $this->runCommand($command, $path);
        } finally {
            @unlink($credentials);
        }

        if (($run['code'] ?? 1) !== 0) {
            @unlink($path);
            throw new RuntimeException('Dump database gagal: ' . $this->sanitizeError($run['error'] ?? 'unknown error'));
        }
        if (!is_file($path) || filesize($path) < 1024 || !str_contains((string)file_get_contents($path, false, null, 0, 512), 'MySQL dump')) {
            @unlink($path);
            throw new RuntimeException('Dump database gagal verifikasi isi.');
        }
        return $this->artifact($path, BACKUP_ROOT . '/backup_Dashboard_BCM_*.sql');
    }

    private function createMediaBackup(string $timestamp): array
    {
        $directories = array_values(array_filter(
            BcmBackupCatalog::mediaDirectories(),
            static fn(string $directory): bool => is_dir(JOB_DIR . '/' . $directory)
        ));
        if (!$directories) throw new RuntimeException('Semua direktori media tidak ditemukan.');

        $path = BACKUP_ROOT . "/media_{$timestamp}.tar.gz";
        $command = array_merge(['tar', '-czf', $path, '-C', JOB_DIR, '--'], $directories);
        $run = $this->runCommand($command);
        $this->verifyTar($path, $run, 'media');
        return $this->artifact($path, BACKUP_ROOT . '/media_*.tar.gz');
    }

    private function createIntegrationsBackup(string $timestamp): array
    {
        $paths = array_values(array_filter(
            BcmBackupCatalog::integrationArchivePaths(),
            static fn(string $path): bool => file_exists('/' . ltrim($path, '/'))
        ));
        if (!$paths) throw new RuntimeException('Source dan media integrasi tidak ditemukan.');

        $path = BACKUP_ROOT . "/integrations_{$timestamp}.tar.gz";
        $command = ['tar', '-czf', $path];
        foreach (BcmBackupCatalog::integrationArchiveExcludes() as $exclude) {
            $command[] = '--exclude=' . $exclude;
        }
        array_push($command, '-C', '/', '--');
        array_push($command, ...$paths);

        $run = $this->runCommand($command);
        $this->verifyTar($path, $run, 'integrations');
        return $this->artifact($path, BACKUP_ROOT . '/integrations_*.tar.gz');
    }

    private function createSourceBackup(string $timestamp): array
    {
        $path = BACKUP_ROOT . "/source_{$timestamp}.tar.gz";
        $command = ['tar', '-czf', $path];
        foreach (BcmBackupCatalog::sourceExcludes() as $exclude) $command[] = '--exclude=' . $exclude;
        array_push($command, '-C', dirname(JOB_DIR), basename(JOB_DIR));

        $run = $this->runCommand($command);
        $this->verifyTar($path, $run, 'source');
        return $this->artifact($path, BACKUP_ROOT . '/source_*.tar.gz');
    }

    private function createConfigBackup(string $timestamp): array
    {
        $stage = sys_get_temp_dir() . '/bcm-config-' . $timestamp . '-' . bin2hex(random_bytes(3));
        $this->ensureDirectory($stage);
        $inventory = ['createdAt' => date('c'), 'included' => [], 'missing' => []];

        try {
            $files = BcmBackupCatalog::configurationFiles();
            foreach (BcmBackupCatalog::systemdPatterns() as $pattern) {
                $files = array_merge($files, glob($pattern) ?: []);
            }
            foreach (array_values(array_unique($files)) as $source) {
                if (!is_file($source)) {
                    $inventory['missing'][] = $source;
                    continue;
                }
                $archiveName = $this->flattenPath($source);
                if (!copy($source, $stage . '/' . $archiveName)) {
                    throw new RuntimeException('Gagal menyalin konfigurasi: ' . $source);
                }
                $inventory['included'][$archiveName] = $source;
            }
            file_put_contents($stage . '/inventory.json', json_encode($inventory, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $path = BACKUP_ROOT . "/config_{$timestamp}.tar.gz";
            $run = $this->runCommand(['tar', '-czf', $path, '-C', dirname($stage), basename($stage)]);
            $this->verifyTar($path, $run, 'config');
        } finally {
            $this->removeDirectory($stage);
        }
        return $this->artifact($path, BACKUP_ROOT . '/config_*.tar.gz');
    }

    private function artifact(string $path, string $pattern): array
    {
        $sha256 = hash_file('sha256', $path);
        if ($sha256 === false) throw new RuntimeException('Gagal menghitung checksum ' . basename($path));
        $checksumPath = $path . '.sha256';
        file_put_contents($checksumPath, $sha256 . '  ' . basename($path) . PHP_EOL);
        @chmod($path, 0640);
        @chmod($checksumPath, 0640);
        return compact('path', 'pattern', 'sha256', 'checksumPath');
    }

    private function uploadFile(string $localFile, string $remoteDirectory): array
    {
        $base = self::gdriveBase();
        if ($base === null) return ['attempted' => false, 'ok' => false, 'error' => 'Cloud nonaktif.'];
        if (!is_file($localFile)) return ['attempted' => true, 'ok' => false, 'error' => 'File lokal tidak ditemukan.'];
        try {
            $parts = array_values(array_filter(explode('/', trim($remoteDirectory, '/')), static fn(string $part): bool => $part !== ''));
            $this->driveClient()->uploadFile($localFile, $parts);
        } catch (Throwable $exception) {
            $this->lastError = $this->sanitizeError($exception->getMessage());
            return ['attempted' => true, 'ok' => false, 'error' => $this->lastError];
        }
        return ['attempted' => true, 'ok' => true, 'error' => ''];
    }

    /** Caption: satu factory menjaga seluruh upload memakai credential dan setting yang sama. */
    private function driveClient(): BcmGoogleDriveClient
    {
        return new BcmGoogleDriveClient(OAUTH_CONF, GDRIVE_CONF);
    }

    private function verifyTar(string $path, array $creation, string $label): void
    {
        if ($creation['code'] !== 0 || !is_file($path) || filesize($path) < 128) {
            @unlink($path);
            throw new RuntimeException("Arsip {$label} gagal dibuat: " . $this->sanitizeError($creation['error']));
        }
        $verify = $this->runCommand(['tar', '-tzf', $path]);
        if ($verify['code'] !== 0 || trim($verify['output']) === '') {
            @unlink($path);
            throw new RuntimeException("Arsip {$label} rusak atau kosong.");
        }
    }

    private function runCommand(array $command, ?string $stdoutFile = null, ?string $stdinFile = null): array
    {
        $descriptors = [
            0 => $stdinFile ? ['file', $stdinFile, 'rb'] : ['pipe', 'r'],
            1 => $stdoutFile ? ['file', $stdoutFile, 'wb'] : ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes, JOB_DIR, null, ['bypass_shell' => true]);
        if (!is_resource($process)) return ['code' => 127, 'output' => '', 'error' => 'Perintah tidak dapat dijalankan.'];
        if (!$stdinFile) fclose($pipes[0]);
        $output = $stdoutFile ? '' : (stream_get_contents($pipes[1]) ?: '');
        if (!$stdoutFile) fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[2]);
        $code = proc_close($process);
        return compact('code', 'output', 'error');
    }

    private function verifyChecksumWhenPresent(string $path): void
    {
        $checksumPath = $path . '.sha256';
        if (!is_file($checksumPath)) return;
        $line = trim((string)file_get_contents($checksumPath));
        $expected = strtolower((string)strtok($line, " \t"));
        $actual = strtolower((string)hash_file('sha256', $path));
        if ($expected === '' || !hash_equals($expected, $actual)) {
            throw new RuntimeException('Checksum backup tidak cocok; restore dihentikan untuk mencegah data rusak.');
        }
    }

    private function writeManifest(string $timestamp, array $status, string $prefix = 'manifest_'): string
    {
        if (!preg_match('/^[a-z_]+$/', $prefix)) {
            throw new InvalidArgumentException('Prefix manifest tidak valid.');
        }
        $path = BACKUP_ROOT . "/{$prefix}{$timestamp}.json";
        file_put_contents($path, json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->cleanup(BACKUP_ROOT . "/{$prefix}*.json", BcmBackupCatalog::normalRetention()['manifest']);
        return $path;
    }

    private function writeStatus(array $status, string $filename = self::STATUS_FILE): void
    {
        $this->writeJsonAtomic(BACKUP_ROOT . '/' . $filename, $status);
    }

    private function writeSyncStatus(array $status): void
    {
        $this->writeJsonAtomic(BACKUP_ROOT . '/.gdrive-sync-status.json', $status);
    }

    private function writeJsonAtomic(string $path, array $value): void
    {
        $temporary = $path . '.tmp';
        file_put_contents($temporary, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        rename($temporary, $path);
    }

    private function cleanup(string $pattern, int $keep): void
    {
        $files = glob($pattern) ?: [];
        usort($files, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
            @unlink($old . '.sha256');
        }
    }

    private function localArtifacts(): array
    {
        $patterns = [
            BACKUP_ROOT . '/backup_*.sql', BACKUP_ROOT . '/media_*.tar.gz',
            BACKUP_ROOT . '/integrations_*.tar.gz', BACKUP_ROOT . '/source_*.tar.gz', BACKUP_ROOT . '/config_*.tar.gz',
            BACKUP_ROOT . '/*.sha256', BACKUP_ROOT . '/manifest_*.json',
        ];
        $files = [];
        foreach ($patterns as $pattern) $files = array_merge($files, glob($pattern) ?: []);
        sort($files);
        return array_values(array_unique($files));
    }

    private function remoteDirectoryForType(string $type): string
    {
        return match ($type) {
            'sql' => 'SQL', 'media' => 'Media', 'integrations' => 'Integrations', 'source' => 'Source', 'config' => 'Config',
            default => 'Other',
        };
    }

    private function remoteDirectoryForFilename(string $filename): string
    {
        $plain = str_ends_with($filename, '.sha256') ? substr($filename, 0, -7) : $filename;
        if (str_starts_with($plain, 'backup_') || str_starts_with($plain, 'pre-restore_')) return 'SQL';
        if (str_starts_with($plain, 'media_')) return 'Media';
        if (str_starts_with($plain, 'integrations_')) return 'Integrations';
        if (str_starts_with($plain, 'source_')) return 'Source';
        if (str_starts_with($plain, 'config_')) return 'Config';
        if (str_starts_with($plain, 'manifest_')) return 'Manifests';
        return 'Other';
    }

    private function publicResult(array $result): array
    {
        unset($result['path']);
        return $result;
    }

    private function flattenPath(string $path): string
    {
        return '_' . str_replace(['/', '\\'], '_', ltrim($path, '/'));
    }

    private function mysqlOption(string $value): string
    {
        return '"' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '', ''], $value) . '"';
    }

    private function sanitizeError(string $message): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? '');
        if (str_contains($message, 'invalid_grant')) {
            return 'Token Google Drive tidak valid/kedaluwarsa (invalid_grant). Set OAuth Audience ke In production, lalu Login Google ulang dari tab Backup & Cloud.';
        }
        $message = preg_replace('/(?i)(password|client_secret|access_token|refresh_token)=?\s*[^\s,;]+/', '$1=[REDACTED]', $message) ?? $message;
        return substr($message !== '' ? $message : 'Tidak ada detail error.', 0, 600);
    }

    private function log(string $message): void
    {
        ($this->logger)('[' . date('c') . '] ' . $message);
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Direktori tidak dapat dibuat: ' . $directory);
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) return;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($directory);
    }

    private static function readJson(string $path): array
    {
        if (!is_file($path)) return [];
        $decoded = json_decode((string)file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function formatSize(int $bytes): string
    {
        if ($bytes >= 1073741824) return round($bytes / 1073741824, 2) . ' GB';
        if ($bytes >= 1048576) return round($bytes / 1048576, 2) . ' MB';
        if ($bytes >= 1024) return round($bytes / 1024, 2) . ' KB';
        return $bytes . ' B';
    }
}
