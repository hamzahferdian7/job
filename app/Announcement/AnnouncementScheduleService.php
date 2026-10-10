<?php

namespace App\Announcement;

use InvalidArgumentException;
use PDO;

/**
 * Caption layanan: jadwal pengumuman disimpan sebagai satu dokumen tervalidasi
 * agar admin, TV produksi, kalender kerja, dan backup membaca sumber yang sama.
 */
final class AnnouncementScheduleService
{
    public const SETTING_KEY = 'tv_announcement_schedule_v1';
    public const MAX_SCHEDULES = 20;

    /** Caption bawaan bisnis: Jumat dan tanggal pada kalender Libur tidak membunyikan pengumuman. */
    public static function defaults(): array
    {
        $workdays = [1, 2, 3, 4, 6, 7];
        return self::normalizeList([
            [
                'id' => 'istirahat-mulai',
                'title' => 'Mulai Istirahat',
                'time' => '12:00',
                'message' => 'Sekarang pukul dua belas. Waktu istirahat telah tiba. Silakan beristirahat, makan, mandi, dan melaksanakan salat.',
                'weekdays' => $workdays,
                'skip_holidays' => true,
                'repeat_count' => 2,
                'repeat_gap_seconds' => 4,
                'enabled' => true,
            ],
            [
                'id' => 'istirahat-hampir-selesai',
                'title' => 'Istirahat Selesai 10 Menit Lagi',
                'time' => '12:50',
                'message' => 'Sekarang pukul dua belas lewat lima puluh menit. Waktu istirahat akan berakhir sepuluh menit lagi. Bersiaplah kembali bekerja. Jika belum mandi dan salat, segera laksanakan.',
                'weekdays' => $workdays,
                'skip_holidays' => true,
                'repeat_count' => 2,
                'repeat_gap_seconds' => 4,
                'enabled' => true,
            ],
            [
                'id' => 'pengingat-lembur',
                'title' => 'Pengingat Check-in Lembur',
                'time' => '16:15',
                'message' => 'Sekarang pukul empat lewat lima belas sore. Bagi yang melanjutkan lembur, jangan lupa melakukan check-in lembur. Setelah pekerjaan lembur selesai, jangan lupa melakukan check-out lembur.',
                'weekdays' => $workdays,
                'skip_holidays' => true,
                'repeat_count' => 2,
                'repeat_gap_seconds' => 4,
                'enabled' => true,
            ],
        ]);
    }

    /** Caption baca: konfigurasi kosong memakai contoh operasional tanpa menulis database dari request GET. */
    public function load(PDO $pdo): array
    {
        $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key`=? LIMIT 1");
        $stmt->execute([self::SETTING_KEY]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw) || trim($raw) === '') return self::defaults();
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return self::defaults();
        try {
            return self::normalizeList($decoded);
        } catch (InvalidArgumentException) {
            return self::defaults();
        }
    }

    /** Caption simpan: upsert atomik mempertahankan key konfigurasi tetap stabil untuk backup dan restore. */
    public function save(PDO $pdo, array $schedules): array
    {
        $normalized = self::normalizeList($schedules);
        $pdo->prepare(
            "INSERT INTO Settings (`key`, value, createdAt, updatedAt)
             VALUES (?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()"
        )->execute([
            self::SETTING_KEY,
            json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        return $normalized;
    }

    /** Caption normalisasi daftar: batas jumlah alarm mencegah polling TV menerima konfigurasi tak terkendali. */
    public static function normalizeList(array $rows): array
    {
        if (count($rows) > self::MAX_SCHEDULES) {
            throw new InvalidArgumentException('Maksimal ' . self::MAX_SCHEDULES . ' jadwal pengumuman.');
        }
        $out = [];
        $ids = [];
        foreach (array_values($rows) as $index => $row) {
            if (!is_array($row)) throw new InvalidArgumentException('Format jadwal tidak valid.');
            $item = self::normalizeItem($row, $index);
            if (isset($ids[$item['id']])) throw new InvalidArgumentException('ID jadwal pengumuman harus unik.');
            $ids[$item['id']] = true;
            $out[] = $item;
        }
        usort($out, static fn(array $a, array $b): int => [$a['time'], $a['title']] <=> [$b['time'], $b['title']]);
        return $out;
    }

    /** Caption normalisasi alarm: setiap field dibatasi agar aman dirender dan diputar berulang pada TV. */
    private static function normalizeItem(array $row, int $index): array
    {
        $id = strtolower(trim((string)($row['id'] ?? '')));
        $id = preg_replace('/[^a-z0-9_-]+/', '-', $id) ?: '';
        $id = trim($id, '-_');
        if ($id === '') $id = 'pengumuman-' . ($index + 1);
        if (strlen($id) > 64) $id = substr($id, 0, 64);

        $title = trim((string)($row['title'] ?? ''));
        $message = preg_replace('/\s+/u', ' ', trim((string)($row['message'] ?? ''))) ?: '';
        $time = trim((string)($row['time'] ?? ''));
        if ($title === '') throw new InvalidArgumentException('Nama pengumuman wajib diisi.');
        if (self::textLength($title) > 100) throw new InvalidArgumentException('Nama pengumuman maksimal 100 karakter.');
        if ($message === '') throw new InvalidArgumentException('Isi pengumuman wajib diisi.');
        if (self::textLength($message) > 500) throw new InvalidArgumentException('Isi pengumuman maksimal 500 karakter.');
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) throw new InvalidArgumentException('Jam pengumuman tidak valid.');

        $weekdays = array_values(array_unique(array_filter(
            array_map('intval', is_array($row['weekdays'] ?? null) ? $row['weekdays'] : []),
            static fn(int $day): bool => $day >= 1 && $day <= 7
        )));
        sort($weekdays);
        if (!$weekdays) throw new InvalidArgumentException('Pilih minimal satu hari pengumuman.');

        $repeatCount = max(1, min(3, (int)($row['repeat_count'] ?? 1)));
        $gapSeconds = max(2, min(30, (int)($row['repeat_gap_seconds'] ?? 4)));
        $revisionSource = implode('|', [$id, $title, $time, $message, implode(',', $weekdays), $repeatCount, $gapSeconds]);
        return [
            'id' => $id,
            'title' => $title,
            'time' => $time,
            'message' => $message,
            'weekdays' => $weekdays,
            'skip_holidays' => !array_key_exists('skip_holidays', $row) || (bool)$row['skip_holidays'],
            'repeat_count' => $repeatCount,
            'repeat_gap_seconds' => $gapSeconds,
            'enabled' => !array_key_exists('enabled', $row) || (bool)$row['enabled'],
            'revision' => substr(hash('sha256', $revisionSource), 0, 16),
        ];
    }

    /** Caption kompatibilitas: validasi panjang tetap benar pada server tanpa ekstensi mbstring. */
    private static function textLength(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    }
}
