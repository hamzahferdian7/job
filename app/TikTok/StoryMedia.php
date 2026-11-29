<?php
declare(strict_types=1);

/**
 * Caption arsitektur: pemilihan tiga babak video TikTok dipisahkan dari renderer
 * agar referensi, desain approved, dan QC dapat diuji tanpa merender video.
 */
final class TikTokStoryMedia
{
    /** Caption: hanya aset gambar di folder designs yang boleh masuk montage produksi. */
    private static function normalizeImagePath($candidate): string
    {
        if (is_array($candidate)) {
            foreach (['path', 'url', 'src', 'photo', 'file'] as $key) {
                if (!empty($candidate[$key])) return self::normalizeImagePath($candidate[$key]);
            }
            return '';
        }

        $value = trim((string)$candidate);
        if ($value === '') return '';
        $path = parse_url($value, PHP_URL_PATH) ?: $value;
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) return '';
        if (!str_starts_with($path, '/designs/')) return '';
        return $value;
    }

    /** Caption: format referensi lama berupa string maupun JSON dinormalisasi tanpa menghilangkan gambar berikutnya. */
    public static function references($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) $raw = $decoded;
        }
        if (!is_array($raw)) {
            $single = self::normalizeImagePath($raw);
            return $single !== '' ? [$single] : [];
        }

        $references = [];
        $seen = [];
        foreach ($raw as $candidate) {
            $path = self::normalizeImagePath($candidate);
            if ($path === '') continue;
            $pathKey = parse_url($path, PHP_URL_PATH) ?: $path;
            if (isset($seen[$pathKey])) continue;
            $seen[$pathKey] = true;
            $references[] = $path;
        }
        return $references;
    }

    /** Caption kompatibilitas: pemanggil lama tetap dapat mengambil referensi pertama. */
    public static function firstReference($raw): string
    {
        return self::references($raw)[0] ?? '';
    }

    /** Caption: urutan cerita selalu dimulai dari inspirasi dan berakhir pada hasil QC. */
    public static function stages(array $item, string $qcImageUrl): array
    {
        $references = self::references($item['desain_referensi'] ?? '');
        $candidates = [
            ['label' => 'Drawing', 'url' => self::normalizeImagePath(
                $item['story_approved_path'] ?? $item['foto_approved'] ?? ''
            )],
            ['label' => 'Hasil Produksi', 'url' => self::normalizeImagePath($qcImageUrl)],
        ];

        $stages = [];
        $seen = [];
        if ($references) {
            $stages[] = ['label' => 'Desain Referensi', 'url' => $references[0], 'urls' => $references];
            foreach ($references as $reference) {
                $pathKey = parse_url($reference, PHP_URL_PATH) ?: $reference;
                $seen[$pathKey] = true;
            }
        }
        foreach ($candidates as $candidate) {
            $url = trim((string)$candidate['url']);
            if ($url === '') continue;
            $pathKey = parse_url($url, PHP_URL_PATH) ?: $url;
            if (isset($seen[$pathKey])) continue;
            $seen[$pathKey] = true;
            $stages[] = $candidate;
        }
        return $stages;
    }
}
