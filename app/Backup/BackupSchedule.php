<?php
declare(strict_types=1);

/**
 * Caption: aturan jadwal per jenis backup disimpan di satu tempat agar UI,
 * endpoint, scheduler, dan tes memakai pilihan serta batas aman yang sama.
 */
final class BcmBackupSchedule
{
    public const SETTING_KEY = 'backup_type_schedules';

    /** Caption: definisi ini sekaligus menentukan urutan tampilan dan urutan eksekusi backup. */
    public static function definitions(): array
    {
        return [
            'sql' => [
                'label' => 'SQL',
                'description' => 'Database Dashboard, toko, mitra, antrean, Cashflow, dan WhatsApp.',
                'default' => 'every_12h',
                'allowed' => ['every_3h', 'every_6h', 'every_12h', 'daily'],
            ],
            'config' => [
                'label' => 'Config',
                'description' => 'Konfigurasi lokal, token integrasi, nginx, PM2, dan systemd.',
                'default' => 'every_6h',
                'allowed' => ['every_6h', 'every_12h', 'daily', 'weekly'],
            ],
            'source' => [
                'label' => 'Source',
                'description' => 'Source aplikasi tanpa database, upload pelanggan, dan secret runtime.',
                'default' => 'daily',
                'allowed' => ['every_12h', 'daily', 'weekly'],
            ],
            'integrations' => [
                'label' => 'Integrasi',
                'description' => 'Paket Cashflow, Mitra, dan WhatsApp untuk kebutuhan pemulihan.',
                'default' => 'daily',
                'allowed' => ['every_12h', 'daily', 'weekly'],
            ],
            'media' => [
                'label' => 'Media',
                'description' => 'Desain, bukti transfer, audio, dan voice note yang tersimpan di server.',
                'default' => 'daily',
                'allowed' => ['every_12h', 'daily', 'nightly', 'weekly'],
            ],
        ];
    }

    /** Caption: label interval dikirim oleh API supaya teks UI tidak menyimpang dari scheduler. */
    public static function frequencyLabels(): array
    {
        return [
            'every_3h' => 'Setiap 3 jam',
            'every_6h' => 'Setiap 6 jam',
            'every_12h' => 'Setiap 12 jam',
            'daily' => 'Setiap hari',
            'nightly' => 'Setiap malam (mulai 22.10 WIB)',
            'weekly' => 'Setiap minggu',
        ];
    }

    /** Caption: konfigurasi kosong atau versi lama selalu memperoleh nilai baku yang aman. */
    public static function normalize(array $stored): array
    {
        $normalized = [];
        foreach (self::definitions() as $type => $definition) {
            $candidate = (string)($stored[$type] ?? '');
            $normalized[$type] = in_array($candidate, $definition['allowed'], true)
                ? $candidate
                : $definition['default'];
        }
        return $normalized;
    }

    /** Caption: simpan ditolak bila ada jenis hilang, jenis asing, atau interval di luar batas aman. */
    public static function validateSubmitted(mixed $submitted): array
    {
        if (!is_array($submitted)) {
            throw new InvalidArgumentException('Daftar jadwal backup wajib diisi.');
        }

        $definitions = self::definitions();
        $unknown = array_diff(array_keys($submitted), array_keys($definitions));
        if ($unknown) {
            throw new InvalidArgumentException('Jenis backup tidak dikenal: ' . implode(', ', $unknown));
        }

        $validated = [];
        foreach ($definitions as $type => $definition) {
            if (!array_key_exists($type, $submitted)) {
                throw new InvalidArgumentException('Jadwal ' . $definition['label'] . ' wajib diisi.');
            }
            $frequency = (string)$submitted[$type];
            if (!in_array($frequency, $definition['allowed'], true)) {
                throw new InvalidArgumentException('Interval ' . $definition['label'] . ' tidak valid.');
            }
            $validated[$type] = $frequency;
        }
        return $validated;
    }

    /** Caption: detik interval menjadi sumber tunggal keputusan jatuh tempo scheduler. */
    public static function intervalSeconds(string $frequency): int
    {
        return match ($frequency) {
            'every_3h' => 3 * 3600,
            'every_6h' => 6 * 3600,
            'every_12h' => 12 * 3600,
            'daily' => 24 * 3600,
            'weekly' => 7 * 24 * 3600,
            default => throw new InvalidArgumentException('Interval backup tidak valid.'),
        };
    }

    /** Caption: waktu arsip nyata mencegah restart timer membuat backup ganda atau melewatkan backup. */
    public static function latestArtifactTimes(string $backupRoot): array
    {
        $patterns = [
            'sql' => '/backup_Dashboard_BCM_*.sql',
            'config' => '/config_*.tar.gz',
            'source' => '/source_*.tar.gz',
            'integrations' => '/integrations_*.tar.gz',
            'media' => '/media_*.tar.gz',
        ];
        $latest = [];
        foreach ($patterns as $type => $pattern) {
            $base = rtrim($backupRoot, '/');
            $files = glob($base . $pattern) ?: [];
            // Caption: ZIP dan tar lama berbagi jadwal; file baru tanpa checksum belum siap.
            if ($type !== 'sql') {
                $files = array_merge($files, glob($base . str_replace('.tar.gz', '.zip', $pattern)) ?: []);
            }
            $files = array_filter($files, static fn(string $file): bool => is_file($file . '.sha256'));
            $times = array_filter(array_map('filemtime', $files), static fn($time): bool => $time !== false);
            $latest[$type] = $times ? max($times) : null;
        }
        return $latest;
    }

    /** Caption: semua jenis yang sudah melewati interval dikumpulkan lalu dibuat dalam satu lock. */
    public static function dueTypes(array $schedules, array $latestTimes, int $now): array
    {
        $normalized = self::normalize($schedules);
        $due = [];
        foreach (array_keys(self::definitions()) as $type) {
            $latest = isset($latestTimes[$type]) ? (int)$latestTimes[$type] : 0;
            $frequency = $normalized[$type];
            $isDue = $frequency === 'nightly'
                ? self::nightlyMediaDue($latest, $now)
                : $latest <= 0 || ($now - $latest) >= self::intervalSeconds($frequency);
            if ($isDue) {
                $due[] = $type;
            }
        }
        return $due;
    }

    /** Caption: satu arsip per malam. Setelah tengah malam, percobaan ulang masih memakai slot tanggal sebelumnya. */
    private static function nightlyMediaDue(int $latest, int $now): bool
    {
        $local = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Asia/Jakarta'));
        $start = $local->setTime(22, 10);
        if ($local < $local->setTime(6, 0)) {
            $start = $start->modify('-1 day');
        }
        return $local >= $start && $latest < $start->getTimestamp();
    }
}
