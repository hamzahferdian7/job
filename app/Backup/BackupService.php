<?php
declare(strict_types=1);

require_once __DIR__ . '/BackupCatalog.php';
require_once __DIR__ . '/BackupZip.php';
require_once __DIR__ . '/OfficeBackupQueue.php';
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
    public function create(string $type, ?string $timestamp = null, bool $upload = true, string $sourcePrefix = ''): array
    {
        $timestamp = $timestamp ?: date('Y-m-d_His');
        $result = match ($type) {
            'sql' => $this->createDatabaseBackup($timestamp),
            'media' => $this->createMediaBackup($timestamp),
            'integrations' => $this->createIntegrationsBackup($timestamp),
            'source' => $this->createSourceBackup($timestamp, $sourcePrefix),
            'config' => $this->createConfigBackup($timestamp),
            default => throw new InvalidArgumentException('Tipe backup tidak valid'),
        };

        $remote = ['attempted' => false, 'ok' => false, 'error' => ''];
        if ($upload && !self::officeGatewayEnabled() && self::gdriveBase() !== null) {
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

        $cloudEnabled = !$this->officeGatewayEnabled() && self::gdriveBase() !== null;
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
        $health = $health ?: ['status' => 'unknown', 'message' => 'Backup baru belum pernah mencatat health status.'];
        $path = BACKUP_ROOT . '/.office-delivery.json';
        if (!is_file($path)) return $health;

        // Caption: status server dan penerimaan cloud dinilai terpisah agar arsip lokal tidak dianggap sudah terkirim.
        try {
            $delivery = BcmOfficeBackupQueue::read($path);
        } catch (Throwable) {
            $delivery = [];
        }
        $pending = (int)($delivery['pending'] ?? 0);
        $lastContact = max((int)($delivery['officeAt'] ?? 0), (int)($delivery['oldestAt'] ?? 0));
        $officeStale = $pending > 0 && $lastContact > 0 && time() - $lastContact >= 1800;
        $deliveryError = !$delivery || !empty($delivery['failed']) || !empty($delivery['prepareFailed']) || $officeStale;
        $verified = (int)($delivery['verifiedAt'] ?? 0);
        $cloudStatus = $deliveryError ? 'error' : ($pending > 0 || !$verified ? 'pending' : 'ok');
        $health['localStatus'] = $health['status'];
        $health['delivery'] = [
            'mode' => 'office-gateway', 'status' => $cloudStatus, 'pending' => $pending,
            'verifiedAt' => $verified ? date('c', $verified) : null,
        ];
        if ($deliveryError) {
            $health['status'] = 'error';
            $health['message'] = $officeStale ? 'PC kantor tidak melapor selama 30 menit saat ada antrian.'
                : (!empty($delivery['prepareFailed']) ? 'Penyiapan backup gagal. Periksa log scheduler.'
                    : 'Pengiriman atau verifikasi Google Drive gagal.');
        } elseif (($health['status'] ?? '') === 'ok') {
            $health['message'] = $cloudStatus === 'ok' ? 'Ukuran dan checksum file telah diverifikasi di Google Drive.'
                : 'Arsip lokal tersedia dan menunggu verifikasi Google Drive.';
        }
        return $health;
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

    /** Caption: dump lokal penuh dan dump per aplikasi memakai opsi dan pemeriksaan database yang sama. */
    public function createDatabaseBackup(string $timestamp, ?array $databases = null, ?string $target = null): array
    {
        $path = $target ?? BACKUP_ROOT . "/backup_Dashboard_BCM_{$timestamp}.sql";
        $databases ??= BcmBackupCatalog::databases();
        $temporary = $path . '.part-' . bin2hex(random_bytes(6));
        $credentials = tempnam(BACKUP_ROOT, '.mysql-client-');
        if ($credentials === false) throw new RuntimeException('Gagal membuat file kredensial sementara MySQL.');
        try {
            if (!chmod($credentials, 0600) || file_put_contents($credentials, "[client]\n" .
                'host=' . $this->mysqlOption(DB_HOST) . "\n" .
                'user=' . $this->mysqlOption(DB_USER) . "\n" .
                'password=' . $this->mysqlOption(DB_PASS) . "\n") === false
            ) throw new RuntimeException('Kredensial sementara MySQL tidak tersedia.');
            $command = array_merge([
                'mysqldump', '--defaults-extra-file=' . $credentials,
                '--single-transaction', '--quick', '--routines', '--triggers', '--events',
                '--hex-blob', '--default-character-set=utf8mb4', '--databases',
            ], $databases);
            if (!touch($temporary) || !chmod($temporary, 0600)) throw new RuntimeException('Staging dump tidak tersedia.');
            $run = $this->runCommand($command, $temporary);
            if (($run['code'] ?? 1) !== 0) {
                throw new RuntimeException('Dump database gagal: ' . $this->sanitizeError($run['error'] ?? 'unknown error'));
            }
            if (filesize($temporary) < 128 || !preg_match('/(?:MySQL|MariaDB) dump/i', (string)file_get_contents($temporary, false, null, 0, 512))) {
                throw new RuntimeException('Dump database gagal verifikasi isi.');
            }
            $found = [];
            $dump = fopen($temporary, 'rb');
            if (!$dump) throw new RuntimeException('Dump tidak dapat dibaca.');
            try {
                while (($line = fgets($dump)) !== false && count($found) < count($databases)) {
                    if (preg_match('/^-- Current Database: `([^`]+)`/', $line, $matches)) $found[$matches[1]] = true;
                }
            } finally {
                fclose($dump);
            }
            if (array_diff($databases, array_keys($found)) || !rename($temporary, $path)) {
                throw new RuntimeException('Dump database tidak lengkap atau gagal dipublikasikan.');
            }
        } finally {
            if (is_file($temporary)) unlink($temporary);
            unlink($credentials);
        }
        return $this->artifact($path, BACKUP_ROOT . '/backup_Dashboard_BCM_*.sql');
    }

    /** Caption: arsip manual mempertahankan nama dan struktur folder media untuk restore lama maupun baru. */
    private function createMediaBackup(string $timestamp): array
    {
        $entries = (static function (): Generator {
            foreach (BcmBackupCatalog::mediaDirectories() as $directory) {
                $root = JOB_DIR . '/' . $directory;
                if (!is_dir($root)) continue;
                yield $directory => new SplFileInfo($root);
                foreach (BcmBackupZip::files($root) as $relative => $entry) {
                    yield $directory . '/' . $relative => $entry;
                }
            }
        })();
        $path = BACKUP_ROOT . "/media_{$timestamp}.zip";
        BcmBackupZip::create($path, $entries);
        return $this->artifact($path, BACKUP_ROOT . '/media_*.zip');
    }

    private function createIntegrationsBackup(string $timestamp): array
    {
        $entries = (static function (): Generator {
            foreach (BcmBackupCatalog::integrationArchivePaths() as $relativeRoot) {
                $root = match ($relativeRoot) {
                    'home/barokah/cashflow' => getenv('BACKUP_CASHFLOW_ROOT') ?: '/' . $relativeRoot,
                    'home/barokah/mitra' => getenv('BACKUP_MITRA_ROOT') ?: '/' . $relativeRoot,
                    'home/barokah/whatsapp' => getenv('BACKUP_WHATSAPP_ROOT')
                        ?: (is_dir('/' . $relativeRoot) ? '/' . $relativeRoot : '/home/barokah/WhatsApp'),
                    default => '/' . $relativeRoot,
                };
                if (!file_exists($root)) continue;
                yield $relativeRoot => new SplFileInfo($root);
                if (!is_dir($root)) continue;
                $excludes = [];
                foreach (BcmBackupCatalog::integrationArchiveExcludes() as $pattern) {
                    if (str_starts_with($pattern, $relativeRoot . '/')) {
                        $excludes[] = substr($pattern, strlen($relativeRoot) + 1);
                    }
                }
                foreach (BcmBackupZip::files($root, $excludes) as $relative => $entry) {
                    yield $relativeRoot . '/' . $relative => $entry;
                }
            }
        })();
        $path = BACKUP_ROOT . "/integrations_{$timestamp}.zip";
        BcmBackupZip::create($path, $entries);
        return $this->artifact($path, BACKUP_ROOT . '/integrations_*.zip');
    }

    private function createSourceBackup(string $timestamp, string $prefix): array
    {
        $path = BACKUP_ROOT . "/{$prefix}source_{$timestamp}.zip";
        BcmBackupZip::create($path, $this->sourceEntries(JOB_DIR, basename(JOB_DIR), BcmBackupCatalog::sourceExcludes()));
        return $this->artifact($path, BACKUP_ROOT . '/' . $prefix . 'source_*.zip');
    }

    /** Caption: daftar file source mempertahankan struktur root yang dibutuhkan saat restore. */
    public function sourceEntries(string $root, string $prefix, array $excludes): Generator
    {
        foreach (BcmBackupZip::files($root, $excludes) as $relative => $entry) {
            yield $prefix . '/' . $relative => $entry;
        }
    }

    private function createConfigBackup(string $timestamp): array
    {
        $stage = sys_get_temp_dir() . '/bcm-config-' . $timestamp . '-' . bin2hex(random_bytes(3));
        if (!mkdir($stage, 0700)) throw new RuntimeException('Staging konfigurasi privat gagal dibuat.');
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
            if (file_put_contents($stage . '/inventory.json', json_encode($inventory, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false) {
                throw new RuntimeException('Inventaris konfigurasi gagal disimpan.');
            }

            $path = BACKUP_ROOT . "/config_{$timestamp}.zip";
            BcmBackupZip::create($path, $this->sourceEntries($stage, 'config', []));
        } finally {
            $this->removeDirectory($stage);
        }
        return $this->artifact($path, BACKUP_ROOT . '/config_*.zip');
    }

    private function artifact(string $path, string $pattern): array
    {
        $sha256 = hash_file('sha256', $path);
        if ($sha256 === false) throw new RuntimeException('Gagal menghitung checksum ' . basename($path));
        $checksumPath = $path . '.sha256';
        if (!chmod($path, 0640)
            || file_put_contents($checksumPath . '.part', $sha256 . '  ' . basename($path) . PHP_EOL) === false
            || !chmod($checksumPath . '.part', 0640)
            || !rename($checksumPath . '.part', $checksumPath)
        ) throw new RuntimeException('Checksum backup gagal disimpan.');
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

    public function verifyChecksumWhenPresent(string $path): void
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
            BACKUP_ROOT . '/{media,integrations,source,config}_*.zip',
            BACKUP_ROOT . '/*.sha256', BACKUP_ROOT . '/manifest_*.json',
        ];
        $files = [];
        foreach ($patterns as $pattern) $files = array_merge($files, glob($pattern, GLOB_BRACE) ?: []);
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
