<?php
declare(strict_types=1);

/**
 * Caption: satu-satunya katalog data yang wajib masuk pencadangan Dashboard BCM.
 * Perubahan lokasi data, database, atau integrasi harus diperbarui di file ini dan diuji.
 */
final class BcmBackupCatalog
{
    /** Caption: database utama, toko, dan mitra dicadangkan sebagai satu dump konsisten. */
    public static function databases(): array
    {
        $fromEnvironment = trim((string)getenv('BACKUP_DATABASES'));
        $databases = $fromEnvironment !== ''
            ? array_map('trim', explode(',', $fromEnvironment))
            : [DB_NAME, SHOP_DB_NAME, 'mitra', 'JobQueue', 'Cashflow_BCM', 'whatsapp'];

        return array_values(array_unique(array_filter($databases, static fn(string $name): bool => $name !== '')));
    }

    /** Caption: seluruh upload milik aplikasi, termasuk bukti transfer dan pesan suara. */
    public static function mediaDirectories(): array
    {
        return ['designs', 'payment', 'audio', 'voice-messages'];
    }

    /** Caption: data mesin fiber disalin incremental tanpa menghapus file lama di cloud. */
    public static function externalMediaDirectories(): array
    {
        return [
            'fiber' => '/home/barokah/fiber',
        ];
    }

    /** Caption recovery agent: path kritis di dalam backup Fiber disebut eksplisit agar token perangkat tidak terlewat saat restore. */
    public static function externalMediaCriticalPaths(): array
    {
        return [
            'SYSTEM JOB DASHBOARD/Property/BCM Print Agent/.bcm-print-agent-token',
            'SYSTEM JOB DASHBOARD/Property/BCM Print Agent/bcm-print-agent.json',
            'SYSTEM JOB DASHBOARD/Property/XC3000S Monitor/.xc3000s-webhook-token',
        ];
    }

    /**
     * Caption: source, config, dan lampiran aplikasi yang menjadi ketergantungan langsung Job.
     * Cache WhatsApp dan profil browser aktif dikecualikan karena bukan data kanonik dan tidak konsisten saat live.
     */
    public static function integrationArchivePaths(): array
    {
        return [
            'home/barokah/cashflow',
            'home/barokah/mitra',
            'home/barokah/whatsapp',
            'etc/systemd/system/cloudflared.service',
        ];
    }

    /** Caption: data besar yang hanya cache, backup lama, dependency, atau profil live tidak diduplikasi. */
    public static function integrationArchiveExcludes(): array
    {
        return [
            'home/barokah/cashflow/node_modules',
            'home/barokah/cashflow/.git',
            'home/barokah/cashflow/backups',
            'home/barokah/cashflow/referensi',
            'home/barokah/cashflow/attachments',
            'home/barokah/cashflow/.moneylover-profile',
            'home/barokah/cashflow/*.log',
            'home/barokah/mitra/node_modules',
            'home/barokah/mitra/.git',
            'home/barokah/mitra/backups',
            'home/barokah/mitra/.claude',
            'home/barokah/mitra/[0-9]*',
            'home/barokah/whatsapp/node_modules',
            'home/barokah/whatsapp/.git',
            'home/barokah/whatsapp/.claude',
            'home/barokah/whatsapp/auth_*',
            'home/barokah/whatsapp/.wwebjs_auth',
            'home/barokah/whatsapp/media',
            'home/barokah/whatsapp/session-backups',
            'home/barokah/whatsapp/.wwebjs_cache',
            'home/barokah/whatsapp/core',
            'home/barokah/whatsapp/*.log',
        ];
    }

    /** Caption: secret dan data runtime dilarang masuk arsip source/GitHub. */
    public static function sourceExcludes(): array
    {
        return [
            'node_modules', 'vendor', 'backups', 'designs', 'payment', 'audio',
            'voice-messages', '.git', '.claude', '.vscode', '.idea', '.codex-attachments', '.cache', '.tmp', 'tmp',
            'config.local.php', 'wa-config.json', 'gdrive-config.json',
            // Caption: nama config legacy tetap dilarang masuk source walau integrasinya sudah dihapus.
            'gdrive-oauth.json', 'tiktok-oauth.json', 'rclone.conf', '.env', '.env.*', '*.pem', '*.key',
            '*.sql', '*.sqlite', '*.sqlite3', '*.db', '*.log', '*.tar', '*.tar.gz', '*.zip', '*.tgz', '*.rar', '*.bak', '*.backup', 'Petunjuk Recovery.txt',
        ];
    }

    /**
     * Caption: konfigurasi lokal dan integrasi disimpan memakai nama path yang dapat dipetakan
     * kembali saat recovery. Item yang belum ada dilewati dan dicatat di inventory.
     */
    public static function configurationFiles(): array
    {
        return [
            JOB_DIR . '/config.local.php',
            JOB_DIR . '/wa-config.json',
            JOB_DIR . '/gdrive-config.json',
            JOB_DIR . '/gdrive-oauth.json',
            JOB_DIR . '/tiktok-oauth.json',
            JOB_DIR . '/msg-templates.json',
            JOB_DIR . '/mitra-image-config.php',
            JOB_DIR . '/config.example.php',
            JOB_DIR . '/package.json',
            JOB_DIR . '/README.md',
            JOB_DIR . '/AGENTS.md',
            JOB_DIR . '/CLAUDE.md',
            JOB_DIR . '/docs/BACKUP-RECOVERY.md',
            JOB_DIR . '/Petunjuk Recovery.txt',
            '/etc/nginx/sites-available/job.conf',
            '/home/barokah/.pm2/dump.pm2',
            '/home/barokah/cashflow/gdrive-token.json',
        ];
    }

    /** Caption: unit systemd ikut dicadangkan agar jadwal dapat dipasang ulang. */
    public static function systemdPatterns(): array
    {
        return [SYSTEMD_DIR . '/dashboard-backup*'];
    }

    /** Caption: retensi normal berlaku setelah salinan cloud terverifikasi. */
    public static function normalRetention(): array
    {
        return ['sql' => 7, 'media' => 3, 'integrations' => 3, 'source' => 3, 'config' => 7, 'manifest' => 30];
    }

    /** Caption: saat cloud gagal, cadangan lokal ditahan lebih lama sebagai jaring pengaman. */
    public static function failureRetention(): array
    {
        return ['sql' => 30, 'media' => 7, 'integrations' => 7, 'source' => 14, 'config' => 30, 'manifest' => 60];
    }
}
