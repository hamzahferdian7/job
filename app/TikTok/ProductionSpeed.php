<?php
declare(strict_types=1);

/**
 * Caption arsitektur: aturan klaim kecepatan TikTok dipusatkan agar video,
 * caption, sampel, dan tes memakai hitungan hari serta batas luas yang sama.
 */
final class TikTokProductionSpeed
{
    private const SECONDS_PER_DAY = 86400;
    private const PROMO_LIMIT_SECONDS = 4 * self::SECONDS_PER_DAY;

    /**
     * Caption bisnis: durasi memakai jumlah hari penuh dan minimal satu hari.
     * Contoh 3 hari 23 jam tetap ditampilkan sebagai 3 hari.
     */
    public static function elapsedDays(?string $startedAt, ?string $finishedAt): ?int
    {
        $seconds = self::elapsedSeconds($startedAt, $finishedAt);
        if ($seconds === null) return null;
        return max(1, (int)floor($seconds / self::SECONDS_PER_DAY));
    }

    /** Caption troubleshooting: detik mentah menjaga batas empat hari tetap presisi. */
    public static function elapsedSeconds(?string $startedAt, ?string $finishedAt): ?int
    {
        $startedAt = trim((string)$startedAt);
        $finishedAt = trim((string)$finishedAt);
        if ($startedAt === '' || $finishedAt === '') return null;

        try {
            $timezone = new DateTimeZone('Asia/Jakarta');
            $start = new DateTimeImmutable($startedAt, $timezone);
            $finish = new DateTimeImmutable($finishedAt, $timezone);
        } catch (Throwable $e) {
            return null;
        }

        $seconds = $finish->getTimestamp() - $start->getTimestamp();
        if ($seconds < 0) return null;
        return $seconds;
    }

    /** Caption aturan: tepat empat hari atau lebih menghapus seluruh promosi untuk semua luas. */
    public static function shouldShowDays(float $totalM2, ?int $elapsedDays, ?int $elapsedSeconds = null): bool
    {
        unset($totalM2);
        if ($elapsedDays === null) return false;
        if ($elapsedSeconds !== null) return $elapsedSeconds < self::PROMO_LIMIT_SECONDS;
        return $elapsedDays < 4;
    }

    /** Caption: angka hari selalu berbentuk singkat agar badge dan caption memakai frasa yang sama. */
    public static function durationLabel(?int $elapsedDays, ?int $elapsedSeconds): string
    {
        if ($elapsedDays === null || $elapsedSeconds === null) return '';
        return $elapsedDays . ' hari';
    }

    /**
     * Caption troubleshooting: histori SVG_TO_DXF adalah bukti desain disetujui
     * sekaligus dikirim ke grup produksi; siklus terbaru dipakai bila pernah revisi.
     */
    public static function productionStartedAt(PDO $pdo, int $jobId): ?string
    {
        if ($jobId <= 0) return null;
        $stmt = $pdo->prepare(
            "SELECT createdAt
             FROM JobOrderHistories
             WHERE job_order_id = ? AND to_status = 'SVG_TO_DXF'
             ORDER BY createdAt DESC, id DESC
             LIMIT 1"
        );
        $stmt->execute([$jobId]);
        $value = trim((string)$stmt->fetchColumn());
        return $value !== '' ? $value : null;
    }

    /** Caption: metadata tunggal ini menjadi kontrak antara pembuat video dan caption. */
    public static function resolve(PDO $pdo, int $jobId, float $totalM2, ?string $finishedAt): array
    {
        $startedAt = self::productionStartedAt($pdo, $jobId);
        $elapsedSeconds = self::elapsedSeconds($startedAt, $finishedAt);
        $elapsedDays = $elapsedSeconds === null
            ? null
            : max(1, (int)floor($elapsedSeconds / self::SECONDS_PER_DAY));
        return [
            'started_at' => $startedAt,
            'finished_at' => $finishedAt,
            'elapsed_days' => $elapsedDays,
            'elapsed_seconds' => $elapsedSeconds,
            'duration_label' => self::durationLabel($elapsedDays, $elapsedSeconds),
            'total_m2' => round(max(0.0, $totalM2), 2),
            'show_days' => self::shouldShowDays($totalM2, $elapsedDays, $elapsedSeconds),
        ];
    }

    /** Caption: teks promosi mengikuti persis angka yang boleh tampil pada badge video. */
    public static function captionLead(array $metadata): string
    {
        $label = trim((string)($metadata['duration_label'] ?? ''));
        if (!empty($metadata['show_days']) && $label !== '') {
            return "Pengerjaan cepat: hanya {$label}";
        }
        return '';
    }
}
