<?php
declare(strict_types=1);

/**
 * Caption arsitektur: aturan klaim kecepatan TikTok dipusatkan agar video,
 * caption, sampel, dan tes memakai hitungan hari serta batas luas yang sama.
 */
final class TikTokProductionSpeed
{
    public const SMALL_JOB_LIMIT_M2 = 7.0;
    public const SMALL_JOB_MAX_VISIBLE_DAYS = 3;
    private const SECONDS_PER_DAY = 86400;

    /**
     * Caption bisnis: durasi memakai jumlah hari penuh dan minimal satu hari.
     * Contoh 2 hari 8 jam tetap dipromosikan sebagai “2 harian”, bukan 3 hari.
     */
    public static function elapsedDays(?string $startedAt, ?string $finishedAt): ?int
    {
        $seconds = self::elapsedSeconds($startedAt, $finishedAt);
        if ($seconds === null) return null;
        return max(1, (int)floor($seconds / self::SECONDS_PER_DAY));
    }

    /** Caption troubleshooting: detik mentah menjaga batas “lebih dari 3 hari” tetap presisi. */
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

    /**
     * Caption aturan khusus: angka hari disembunyikan hanya bila luas benar-benar
     * di bawah 7 m2 dan pengerjaan melewati tiga hari; luas 7 m2 tetap ditampilkan.
     */
    public static function shouldShowDays(float $totalM2, ?int $elapsedDays, ?int $elapsedSeconds = null): bool
    {
        if ($elapsedDays === null) return false;
        $exceedsThreeDays = $elapsedSeconds !== null
            ? $elapsedSeconds > self::SMALL_JOB_MAX_VISIBLE_DAYS * self::SECONDS_PER_DAY
            : $elapsedDays > self::SMALL_JOB_MAX_VISIBLE_DAYS;
        return !($totalM2 < self::SMALL_JOB_LIMIT_M2 && $exceedsThreeDays);
    }

    /** Caption: frasa “2 harian” dipakai khusus untuk durasi dua sampai sebelum tiga hari penuh. */
    public static function durationLabel(?int $elapsedDays, ?int $elapsedSeconds): string
    {
        if ($elapsedDays === null || $elapsedSeconds === null) return '';
        if ($elapsedDays === 2 && $elapsedSeconds < 3 * self::SECONDS_PER_DAY) return '2 harian';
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
            return "⚡ Pengerjaan cepat — hanya {$label}!";
        }
        return '⚡ Pengerjaan cepat!';
    }
}
