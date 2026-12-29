<?php
declare(strict_types=1);

require_once __DIR__ . '/OfficeBackupQueue.php';

/** Caption: folder cloud dipisah per aplikasi, sedangkan dump gabungan lama tetap tersedia untuk recovery penuh. */
final class BcmOfficeBackupProducer
{
    private const CLOUD_ROOT = 'Backup BCM';
    private string $stage;

    public function __construct(private BcmBackupService $backup, private BcmOfficeBackupQueue $queue, string $privateRoot)
    {
        $this->stage = $privateRoot . '/stage';
        if (!is_dir($this->stage) && !mkdir($this->stage, 0700)) throw new RuntimeException('Staging backup gagal dibuat.');
    }

    /** Caption: root bisa disesuaikan dengan lokasi layanan aktif tanpa mengikutkan checkout pengembangan. */
    public static function applications(): array
    {
        $home = dirname(JOB_DIR);
        $whatsapp = is_dir($home . '/whatsapp') ? $home . '/whatsapp' : $home . '/WhatsApp';
        return [
            'Job' => [JOB_DIR, [DB_NAME, 'JobQueue']],
            'Toko' => [JOB_DIR . '/shop', [SHOP_DB_NAME]],
            'Cashflow' => [getenv('BACKUP_CASHFLOW_ROOT') ?: $home . '/cashflow', ['Cashflow_BCM']],
            'Mitra' => [getenv('BACKUP_MITRA_ROOT') ?: $home . '/mitra', ['mitra']],
            'WhatsApp' => [getenv('BACKUP_WHATSAPP_ROOT') ?: $whatsapp, ['whatsapp']],
        ];
    }

    /** Caption: pekerjaan antar aplikasi dicoba terpisah agar satu folder gagal tidak menahan klaim backup lain. */
    public function prepare(array $schedules): void
    {
        $lock = fopen(dirname($this->stage) . '/producer.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Backup PC kantor sedang berjalan.');
        $errors = [];
        try {
            $timestamp = date('Y-m-d_His');
            $round = $this->queue->state('sql-round');
            $sqlDue = !isset($round['timestamp']) || time() - (int)($round['completedAt'] ?? 0) >= 43200;
            if ($sqlDue && empty($round['completedAt']) && isset($round['timestamp'])) $timestamp = $round['timestamp'];
            if ($sqlDue) $this->queue->saveState('sql-round', ['timestamp' => $timestamp]);
            $sqlFailed = false;
            foreach (self::applications() as $app => [$root, $databases]) {
                if ($sqlDue) {
                    try {
                        $this->prepareSql($app, $databases, $timestamp);
                    } catch (Throwable $error) {
                        $errors[] = $app . ' SQL: ' . $error->getMessage();
                        $sqlFailed = true;
                    }
                }
                try {
                    $this->prepareSource($app, $root);
                    $this->prepareConfig($app, $root, $schedules['config']);
                    if (in_array($app, ['Cashflow', 'Mitra', 'WhatsApp'], true)) {
                        $this->prepareIntegration($app, $root, $schedules['integrations']);
                    }
                } catch (Throwable $error) {
                    $errors[] = $app . ' source/config: ' . $error->getMessage();
                }
            }
            if ($sqlDue && !$sqlFailed) $this->queue->saveState('sql-round', ['timestamp' => $timestamp, 'completedAt' => time()]);
            try {
                $this->prepareMedia();
                $this->prepareManual();
            } catch (Throwable $error) {
                $errors[] = 'Media/manual: ' . $error->getMessage();
            }
            if ($errors) throw new RuntimeException(implode(' | ', $errors));
        } finally {
            $this->queue->publishHealth(false, (bool)$errors);
            fclose($lock);
        }
    }

    private function prepareSql(string $app, array $databases, string $timestamp): void
    {
        $key = "sql:{$app}";
        if (($this->queue->state($key)['timestamp'] ?? null) === $timestamp) return;
        $filename = "backup_{$app}_{$timestamp}.sql";
        $sql = $this->backup->createDatabaseBackup($timestamp, $databases, $this->stage . '/' . $filename);
        $this->send($sql['path'], $app, 'SQL', $sql['sha256']);
        $this->queue->saveState($key, ['timestamp' => $timestamp]);
        unlink($sql['path']);
        unlink($sql['checksumPath']);
    }

    /** Caption: pengecualian runtime dan rahasia berlaku pada sidik source dan isi ZIP yang sama. */
    private function sourceFiles(string $app, string $root): array
    {
        if (!is_dir($root)) throw new RuntimeException('Root aplikasi belum tersedia: ' . $root);
        if ($app === 'Job') return iterator_to_array(BcmBackupZip::files($root, BcmBackupCatalog::sourceExcludes()));
        $excludes = array_merge(BcmBackupCatalog::sourceExcludes(), [
            '.codex-attachments', '.cache', '.npm', '.ssh', 'auth_*', '.wwebjs_*', 'session-backups',
            'media', 'attachments', 'referensi', '.moneylover-profile', 'core',
            '.cashflow-secrets.json', 'gdrive-token.json', 'moneylover-backup.json',
            'cash saat ini', 'report_*.xls', 'previews', 'Gemini_Generated_Image_*.png',
            'config/local.php', 'config/backup-local.json', '*session.json', '*.pem', '*.key', 'ecosystem.config.*',
        ]);
        if ($app === 'Mitra') $excludes[] = '[0-9]*';
        $entries = iterator_to_array(BcmBackupZip::files($root, $excludes));
        if ($app === 'WhatsApp') {
            // Caption: skema bawaan gateway dibutuhkan untuk recovery; dump SQL runtime tetap dikecualikan.
            foreach (['dashboard/chat-schema.mysql.sql', 'dashboard/chat-schema.sql'] as $schema) {
                if (is_file($root . '/' . $schema)) $entries[$schema] = new SplFileInfo($root . '/' . $schema);
            }
            if (!isset($entries['dashboard/server.cjs'], $entries['package.json'])) {
                throw new RuntimeException('Root WhatsApp tidak memuat source gateway dan dashboard.');
            }
        }
        return $entries;
    }

    private function prepareSource(string $app, string $root): void
    {
        $entries = $this->sourceFiles($app, $root);
        ksort($entries);
        $hash = hash_init('sha256');
        foreach ($entries as $relative => $entry) {
            $content = $entry->isDir() ? 'directory' : hash_file('sha256', $entry->getPathname());
            if ($content === false) throw new RuntimeException('Source tidak bisa dibaca: ' . $relative);
            hash_update($hash, $relative . "\0" . $content . "\0");
        }
        $fingerprint = hash_final($hash);
        $key = 'source:' . $app;
        $backend = $app === 'Toko' ? $this->queue->state('source:Job')['archive'] ?? null : null;
        if ($app === 'Toko' && !$backend) throw new RuntimeException('Arsip backend Job untuk Toko belum tersedia.');
        $previous = $this->queue->state($key);
        if (($previous['fingerprint'] ?? null) === $fingerprint) return;
        if ($app === 'Job') {
            // Caption: source Job tetap tersedia di tabel arsip lokal dan pada folder Job di Drive.
            $backup = $this->backup->create('source', null, false);
            $archive = $backup['filename'];
            $this->send($backup['path'], $app, 'Source', $backup['sha256']);
        } else {
            $archive = 'source_' . $app . '_' . date('Y-m-d_His') . '_' . substr($fingerprint, 0, 12) . '.zip';
            $metadata = $this->metadata($app, $root, ['sourceSha256' => $fingerprint, 'jobBackendArchive' => $backend]);
            $this->zipAndSend($this->stage . '/' . $archive, $app, 'Source', $entries, $metadata);
        }
        $this->queue->saveState($key, ['fingerprint' => $fingerprint, 'archive' => $archive]);
    }

    private function prepareConfig(string $app, string $root, string $frequency): void
    {
        $key = 'config:' . $app;
        if (!$this->due($key, $frequency)) return;
        $this->zipAndSend(
            $this->stage . '/config_' . $app . '_' . date('Y-m-d_His') . '.zip',
            $app, 'Config', $this->configFiles($app, $root), $this->configMetadata($app, $root)
        );
        $this->queue->saveState($key, ['createdAt' => time()]);
    }

    private function prepareIntegration(string $app, string $root, string $frequency): void
    {
        $key = 'integration:' . $app;
        if (!$this->due($key, $frequency)) return;
        $entries = [];
        foreach ($this->sourceFiles($app, $root) as $relative => $entry) $entries['source/' . $relative] = $entry;
        foreach ($this->configFiles($app, $root) as $relative => $entry) $entries['config/' . $relative] = $entry;
        $snapshot = null;
        try {
            if ($app === 'WhatsApp') {
                $source = $this->whatsAppState() . '/whatsapp.sqlite';
                if (is_file($source)) {
                    $snapshot = $this->stage . '/whatsapp-' . bin2hex(random_bytes(6)) . '.sqlite';
                    $this->snapshotWhatsApp($source, $snapshot);
                    $entries['state/whatsapp.sqlite'] = new SplFileInfo($snapshot);
                }
            }
            $this->zipAndSend(
                $this->stage . '/integrations_' . $app . '_' . date('Y-m-d_His') . '.zip',
                $app, 'Integrations', $entries, $this->configMetadata($app, $root)
            );
            $this->queue->saveState($key, ['createdAt' => time()]);
        } finally {
            if ($snapshot !== null && is_file($snapshot)) unlink($snapshot);
        }
    }

    private function due(string $key, string $frequency): bool
    {
        return time() - (int)($this->queue->state($key)['createdAt'] ?? 0) >= BcmBackupSchedule::intervalSeconds($frequency);
    }

    /** Caption: paket config menyimpan asal tiap file untuk pemulihan, termasuk file layanan tambahan yang eksplisit. */
    private function configFiles(string $app, string $root): array
    {
        if ($app === 'Job') {
            $paths = array_filter(BcmBackupCatalog::configurationFiles(), static fn (string $path): bool => !str_ends_with($path, '/cashflow/gdrive-token.json'));
            foreach (BcmBackupCatalog::systemdPatterns() as $pattern) $paths = array_merge($paths, glob($pattern) ?: []);
        } else {
            $paths = [$root . '/config/local.php', $root . '/config/backup-local.json', $root . '/.cashflow-secrets.json'];
            foreach (['.env*', '*config.local.*', 'ecosystem.config.*', '*token*.json', '*secret*.json'] as $pattern) {
                $paths = array_merge($paths, glob($root . '/' . $pattern) ?: []);
                if ($app === 'WhatsApp') $paths = array_merge($paths, glob($root . '/dashboard/' . $pattern) ?: []);
            }
        }
        if ($app === 'WhatsApp') {
            $units = dirname(JOB_DIR) . '/.config/systemd/user/';
            foreach (['whatsapp*.service', 'whatsapp*.timer', 'whatsapp*.service.d/*.conf'] as $pattern) {
                $paths = array_merge($paths, glob($units . $pattern) ?: []);
            }
            $credentials = getenv('BACKUP_WHATSAPP_CREDENTIALS_DIR') ?: dirname(JOB_DIR) . '/.config/whatsapp-barokah';
            foreach (['password', 'job-api-key', 'job-media-key', 'mysql-client.cnf'] as $secret) {
                $paths[] = $credentials . '/' . $secret;
            }
            $paths[] = $this->whatsAppState() . '/accounts.json';
        }
        $extra = explode(PATH_SEPARATOR, getenv('BACKUP_' . strtoupper($app) . '_CONFIG_FILES') ?: '');
        $entries = [];
        foreach (array_unique(array_merge($paths, $extra)) as $path) {
            if (is_file($path) && !is_link($path)) $entries[ltrim($path, '/')] = new SplFileInfo($path);
        }
        return $entries;
    }

    private function whatsAppState(): string
    {
        return getenv('BACKUP_WHATSAPP_STATE_DIR') ?: dirname(JOB_DIR) . '/.local/state/whatsapp-barokah-data';
    }

    /** Caption: backup SQLite memakai snapshot resmi Node agar transaksi WAL tidak hilang. */
    private function snapshotWhatsApp(string $source, string $destination): void
    {
        $script = <<<'JS'
const { DatabaseSync, backup } = require('node:sqlite');
const source = new DatabaseSync(process.argv[1], { readOnly: true });
(async () => {
    try {
        await backup(source, process.argv[2]);
        const snapshot = new DatabaseSync(process.argv[2], { readOnly: true });
        try {
            if (snapshot.prepare('PRAGMA quick_check').get().quick_check !== 'ok') throw Error('integrity check');
        } finally {
            snapshot.close();
        }
    } finally {
        source.close();
    }
})().catch(() => process.exitCode = 1);
JS;
        $process = proc_open(
            [getenv('BACKUP_WHATSAPP_NODE') ?: 'node', '--no-warnings', '-e', $script, $source, $destination],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        if (!is_resource($process) || proc_close($process) !== 0 || !is_file($destination) || !chmod($destination, 0600)) {
            throw new RuntimeException('Snapshot arsip dashboard WhatsApp gagal diverifikasi.');
        }
    }

    /** Caption: simpan konfigurasi proses WhatsApp saja, termasuk entrypoint dan environment untuk restore. */
    private function configMetadata(string $app, string $root): array
    {
        $metadata = $this->metadata($app, $root);
        if ($app !== 'WhatsApp') return $metadata;
        $dump = dirname(JOB_DIR) . '/.pm2/dump.pm2';
        if (!is_file($dump)) return $metadata;
        $processes = json_decode((string)file_get_contents($dump), true, 512, JSON_THROW_ON_ERROR);
        $belongs = static function (array $process) use ($root): bool {
            $cwd = rtrim((string)($process['pm_cwd'] ?? ''), '/');
            $entrypoint = (string)($process['pm_exec_path'] ?? '');
            return $cwd === $root || str_starts_with($cwd, $root . '/') || str_starts_with($entrypoint, $root . '/');
        };
        $selected = array_values(array_filter($processes, $belongs));
        if ($selected) {
            $metadata['pm2-whatsapp.json'] = json_encode($selected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        return $metadata;
    }

    /** Caption: media stabil dikirim dalam format asli, termasuk Fiber dan lampiran aplikasi pendukung. */
    private function prepareMedia(): void
    {
        $apps = self::applications();
        $groups = ['Job' => [], 'Cashflow' => [], 'Mitra' => []];
        foreach (BcmBackupCatalog::mediaDirectories() as $folder) $groups['Job'][$folder] = JOB_DIR . '/' . $folder;
        foreach (BcmBackupCatalog::externalMediaDirectories() as $label => $folder) $groups['Job'][strtoupper($label)] = $folder;
        $groups['Cashflow']['attachments'] = $apps['Cashflow'][0] . '/attachments';
        foreach (glob($apps['Mitra'][0] . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $directory) {
            $groups['Mitra'][basename($directory)] = $directory;
        }
        $missing = [];
        foreach (BcmBackupCatalog::externalMediaCriticalPaths() as $path) {
            $fiber = BcmBackupCatalog::externalMediaDirectories()['fiber'];
            if (!is_file($fiber . '/' . $path)) $missing[] = $fiber . '/' . $path;
        }
        foreach ($groups as $app => $folders) {
            $index = [];
            $allVerified = true;
            foreach ($folders as $name => $folder) {
                if (!is_dir($folder)) {
                    $missing[] = $folder;
                    continue;
                }
                foreach (BcmBackupZip::files($folder) as $relative => $entry) {
                    if (!$entry->isFile()) continue;
                    $parts = [self::CLOUD_ROOT, $app, 'Media', $name, ...explode('/', $relative)];
                    $this->queue->enqueue($entry->getPathname(), $parts, true);
                    $state = $this->queue->state(implode('/', $parts));
                    if (!$this->queue->state('done:' . ($state['id'] ?? ''))) $allVerified = false;
                    $key = $name . '/' . $relative;
                    $index[$key] = [
                        'path' => implode('/', array_slice($state['path'], 3)),
                        'originalPath' => $key, 'size' => $state['size'], 'sha256' => $state['sha256'],
                    ];
                }
            }
            if ($allVerified && $index && !$missing) $this->publishMediaIndex($app, $index);
        }
        if ($missing) throw new RuntimeException('Folder media belum tersedia: ' . implode(', ', $missing));
    }

    /** Caption: indeks pemulihan diterbitkan setelah semua file yang dirujuk terverifikasi di Drive. */
    private function publishMediaIndex(string $app, array $files): void
    {
        ksort($files);
        $data = json_encode(['files' => array_values($files)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sha = hash('sha256', $data);
        $key = 'index:' . $app;
        if (($this->queue->state($key)['sha256'] ?? null) === $sha) return;
        $file = $this->stage . '/latest-media-index.json';
        try {
            if (file_put_contents($file, $data) !== strlen($data)) throw new RuntimeException('Indeks media gagal disimpan.');
            $this->queue->enqueue($file, [self::CLOUD_ROOT, $app, 'Media', '_MANIFEST', 'latest-media-index.json'], false, $sha);
            $this->queue->saveState($key, ['sha256' => $sha]);
        } finally {
            if (is_file($file)) unlink($file);
        }
    }

    /** Caption: backup manual dari web masuk antrian pada siklus berikutnya setelah checksum lokal lengkap. */
    private function prepareManual(): void
    {
        foreach (glob(BACKUP_ROOT . '/.office-manual-*') ?: [] as $request) {
            $name = substr(basename($request), strlen('.office-manual-'));
            if (!preg_match('/^(?:backup_Dashboard_BCM_[0-9_-]+\.sql|(?:media|integrations|source|config)_[0-9_-]+\.zip)$/', $name)) {
                throw new RuntimeException('Nama permintaan backup manual tidak sah.');
            }
            $path = BACKUP_ROOT . '/' . $name;
            $hash = strtok(trim((string)@file_get_contents($path . '.sha256')), " \t");
            if ($hash === false || !preg_match('/^[a-f0-9]{64}$/', $hash)) throw new RuntimeException('Checksum backup manual tidak tersedia.');
            $this->send($path, '_Pemulihan-Lengkap', 'Manual', $hash);
            unlink($request);
        }
    }

    private function metadata(string $app, string $root, array $fields = []): array
    {
        return ['backup-inventory.json' => json_encode([
            'app' => $app, 'originalRoot' => $root, 'createdAt' => date('c'),
            'databases' => self::applications()[$app][1],
        ] + $fields, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    }

    private function zipAndSend(string $path, string $app, string $group, iterable $entries, array $metadata): void
    {
        BcmBackupZip::create($path, $entries, $metadata);
        try {
            $this->send($path, $app, $group);
        } finally {
            unlink($path);
        }
    }

    /** Caption: ZIP dan SQL selalu dikirim bersama checksum untuk pemeriksaan restore terpisah. */
    private function send(string $path, string $app, string $group, ?string $sha = null): void
    {
        $sha ??= hash_file('sha256', $path) ?: throw new RuntimeException('Checksum artefak tidak dapat dihitung.');
        $checksum = $this->stage . '/' . basename($path) . '.sha256';
        if (file_put_contents($checksum, $sha . '  ' . basename($path) . PHP_EOL) === false) {
            throw new RuntimeException('Checksum artefak tidak dapat disimpan.');
        }
        try {
            $this->queue->enqueue($path, [self::CLOUD_ROOT, $app, $group, basename($path)], false, $sha);
            $this->queue->enqueue($checksum, [self::CLOUD_ROOT, $app, $group, basename($checksum)]);
        } finally {
            unlink($checksum);
        }
    }
}
