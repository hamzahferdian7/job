<?php

namespace App\WhatsApp;

use RuntimeException;

/**
 * Caption media draft: satu referensi tetap menjadi gambar tunggal, sedangkan
 * dua referensi atau lebih dirangkai menjadi satu kolase untuk satu chat WA.
 */
final class DraftReferenceMedia
{
    private const CANVAS_WIDTH = 1600;
    private const MAX_ROW_HEIGHT = 820;
    private const MIN_COMPACT_ROW_HEIGHT = 480;
    private const LABEL_HEIGHT = 42;
    private const OUTER_GAP = 28;
    private const INNER_GAP = 18;
    private const MAX_SOURCE_BYTES = 20 * 1024 * 1024;
    private const MAX_SOURCE_PIXELS = 48_000_000;
    private const LAYOUT_VERSION = 'draft-reference-collage-v2-adaptive';

    /**
     * Caption hasil: URL media tunggal selalu mewakili seluruh referensi asli;
     * jumlah aslinya tetap dikembalikan untuk status UI dan troubleshooting.
     *
     * @param array<int,string> $references
     * @return array{media_url:string,reference_total:int,is_collage:bool,media_path:?string}
     */
    public static function prepare(
        array $references,
        string $orderNumber,
        string $documentRoot,
        string $publicBase = 'http://127.0.0.1:3003'
    ): array {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('Ekstensi GD belum aktif pada PHP.');
        }

        $references = array_values(array_filter(
            $references,
            static fn($reference): bool => is_string($reference) && trim($reference) !== ''
        ));
        if (!$references) {
            throw new RuntimeException('Gambar referensi tidak tersedia.');
        }

        $documentRoot = rtrim($documentRoot, DIRECTORY_SEPARATOR);
        if ($documentRoot === '' || !is_dir($documentRoot)) {
            throw new RuntimeException('Folder aplikasi tidak dapat dibaca.');
        }

        if (count($references) === 1) {
            return self::prepareSingle($references[0], $orderNumber, $documentRoot, $publicBase);
        }

        $sources = [];
        foreach ($references as $index => $reference) {
            $sources[] = self::readSource($reference, $documentRoot, $index + 1);
        }

        $outputDirectory = $documentRoot . '/designs/reference-collage';
        self::ensureOutputDirectory($outputDirectory);
        $signature = hash('sha256', self::LAYOUT_VERSION . '|' . implode('|', array_column($sources, 'hash')));
        $orderSlug = self::orderSlug($orderNumber);
        $filename = $orderSlug . '-collage-' . count($sources) . '-' . substr($signature, 0, 18) . '.jpg';
        $outputPath = $outputDirectory . '/' . $filename;

        if (!is_file($outputPath) || filesize($outputPath) < 1) {
            self::renderCollage($sources, $outputPath);
        }

        return [
            'media_url' => rtrim($publicBase, '/') . '/designs/reference-collage/' . rawurlencode($filename),
            'reference_total' => count($sources),
            'is_collage' => true,
            'media_path' => $outputPath,
        ];
    }

    /** Caption gambar tunggal: media lokal dipakai langsung agar tidak dikompresi ulang. */
    private static function prepareSingle(
        string $reference,
        string $orderNumber,
        string $documentRoot,
        string $publicBase
    ): array {
        $localPath = self::localPathFromReference($reference, $documentRoot);
        if ($localPath !== null) {
            $relative = substr($localPath, strlen($documentRoot));
            return [
                'media_url' => rtrim($publicBase, '/') . self::encodeUrlPath($relative),
                'reference_total' => 1,
                'is_collage' => false,
                'media_path' => $localPath,
            ];
        }

        $source = self::readSource($reference, $documentRoot, 1);
        $outputDirectory = $documentRoot . '/designs/reference';
        self::ensureOutputDirectory($outputDirectory);
        $extension = self::imageExtension($source['type']);
        $filename = self::orderSlug($orderNumber) . '-source-' . substr($source['hash'], 0, 18) . '.' . $extension;
        $outputPath = $outputDirectory . '/' . $filename;
        if (!is_file($outputPath) && file_put_contents($outputPath, $source['bytes'], LOCK_EX) === false) {
            throw new RuntimeException('Gambar referensi tunggal gagal disimpan.');
        }
        @chmod($outputPath, 0644);

        return [
            'media_url' => rtrim($publicBase, '/') . '/designs/reference/' . rawurlencode($filename),
            'reference_total' => 1,
            'is_collage' => false,
            'media_path' => $outputPath,
        ];
    }

    /**
     * Caption validasi: sumber dibatasi ukurannya sebelum GD mendekompresi
     * gambar agar foto rusak atau terlalu besar tidak menghabiskan memori PHP.
     *
     * @return array{bytes:string,width:int,height:int,type:int,hash:string,crop_x:int,crop_y:int,crop_width:int,crop_height:int,aspect:float}
     */
    private static function readSource(string $reference, string $documentRoot, int $index): array
    {
        $localPath = self::localPathFromReference($reference, $documentRoot);
        if ($localPath !== null) {
            $size = filesize($localPath);
            if ($size === false || $size < 1 || $size > self::MAX_SOURCE_BYTES) {
                throw new RuntimeException("Ukuran referensi nomor {$index} tidak didukung.");
            }
            $bytes = file_get_contents($localPath);
        } elseif (str_starts_with($reference, 'data:')) {
            if (!preg_match('/^data:image\/(?:jpeg|jpg|png|webp|gif);base64,(.+)$/s', $reference, $match)) {
                throw new RuntimeException("Format referensi nomor {$index} tidak didukung.");
            }
            $bytes = base64_decode($match[1], true);
        } elseif (filter_var($reference, FILTER_VALIDATE_URL)) {
            $bytes = self::downloadRemote($reference, $index);
        } else {
            throw new RuntimeException("Lokasi referensi nomor {$index} tidak valid.");
        }

        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_SOURCE_BYTES) {
            throw new RuntimeException("Data referensi nomor {$index} rusak atau terlalu besar.");
        }
        $info = @getimagesizefromstring($bytes);
        if (!$info || (int)$info[0] < 1 || (int)$info[1] < 1) {
            throw new RuntimeException("Referensi nomor {$index} bukan gambar yang valid.");
        }
        if ((int)$info[0] * (int)$info[1] > self::MAX_SOURCE_PIXELS) {
            throw new RuntimeException("Dimensi referensi nomor {$index} terlalu besar untuk kolase.");
        }

        $crop = self::detectPlainBorderCrop($bytes, (int)$info[0], (int)$info[1]);

        return [
            'bytes' => $bytes,
            'width' => (int)$info[0],
            'height' => (int)$info[1],
            'type' => (int)($info[2] ?? 0),
            'hash' => hash('sha256', $bytes),
            'crop_x' => $crop['x'],
            'crop_y' => $crop['y'],
            'crop_width' => $crop['width'],
            'crop_height' => $crop['height'],
            'aspect' => $crop['width'] / $crop['height'],
        ];
    }

    /**
     * Caption pemangkasan: empat sudut dipakai untuk mengenali warna latar.
     * Tepi baru dipotong bila hampir seluruh garis masih berwarna sama.
     *
     * @return array{x:int,y:int,width:int,height:int}
     */
    private static function detectPlainBorderCrop(string $bytes, int $width, int $height): array
    {
        $full = ['x' => 0, 'y' => 0, 'width' => $width, 'height' => $height];
        if ($width < 80 || $height < 80) return $full;

        $image = @imagecreatefromstring($bytes);
        if (!$image) return $full;

        $inset = max(1, min(8, (int)floor(min($width, $height) * 0.006)));
        $corners = [
            self::pixelRgb($image, $inset, $inset),
            self::pixelRgb($image, $width - 1 - $inset, $inset),
            self::pixelRgb($image, $inset, $height - 1 - $inset),
            self::pixelRgb($image, $width - 1 - $inset, $height - 1 - $inset),
        ];
        $background = self::dominantCornerColor($corners);
        if ($background === null) {
            imagedestroy($image);
            return $full;
        }

        $maxHorizontal = (int)floor($width * 0.42);
        $maxVertical = (int)floor($height * 0.42);
        $left = self::plainBorderDepth($image, true, false, $width, $height, $maxHorizontal, $background);
        $right = self::plainBorderDepth($image, true, true, $width, $height, $maxHorizontal, $background);
        $top = self::plainBorderDepth($image, false, false, $width, $height, $maxVertical, $background);
        $bottom = self::plainBorderDepth($image, false, true, $width, $height, $maxVertical, $background);
        imagedestroy($image);

        $contentWidth = $width - $left - $right;
        $contentHeight = $height - $top - $bottom;
        if ($contentWidth < (int)ceil($width * 0.25) || $contentHeight < (int)ceil($height * 0.25)) {
            return $full;
        }

        $removedArea = 1 - (($contentWidth * $contentHeight) / ($width * $height));
        if ($removedArea < 0.06) return $full;

        // Caption toleransi: sedikit latar dikembalikan sebagai bantalan agar
        // garis desain yang menyentuh batas hasil deteksi tidak ikut terpotong.
        $paddingX = max(3, (int)round($width * 0.012));
        $paddingY = max(3, (int)round($height * 0.012));
        $x = max(0, $left - $paddingX);
        $y = max(0, $top - $paddingY);
        $rightEdge = min($width, $width - $right + $paddingX);
        $bottomEdge = min($height, $height - $bottom + $paddingY);

        return [
            'x' => $x,
            'y' => $y,
            'width' => max(1, $rightEdge - $x),
            'height' => max(1, $bottomEdge - $y),
        ];
    }

    /** Caption warna: tiga sudut yang senada cukup untuk menolak sudut berisi watermark atau objek. */
    private static function dominantCornerColor(array $corners): ?array
    {
        foreach ($corners as $candidate) {
            $matches = array_values(array_filter(
                $corners,
                static fn(array $color): bool => self::colorsNear($candidate, $color, 20)
            ));
            if (count($matches) < 3) continue;

            return [
                'red' => (int)round(array_sum(array_column($matches, 'red')) / count($matches)),
                'green' => (int)round(array_sum(array_column($matches, 'green')) / count($matches)),
                'blue' => (int)round(array_sum(array_column($matches, 'blue')) / count($matches)),
            ];
        }
        return null;
    }

    /** Caption deteksi tepi: pemindaian berhenti pada garis pertama yang sudah memuat isi nyata. */
    private static function plainBorderDepth(
        $image,
        bool $verticalLine,
        bool $fromEnd,
        int $width,
        int $height,
        int $limit,
        array $background
    ): int {
        $depth = 0;
        for ($offset = 0; $offset < $limit; $offset++) {
            $coordinate = $fromEnd
                ? ($verticalLine ? $width : $height) - 1 - $offset
                : $offset;
            if (!self::isPlainLine($image, $verticalLine, $coordinate, $width, $height, $background)) break;
            $depth++;
        }
        return $depth;
    }

    /** Caption sampel: maksimal sekitar 260 titik per garis menjaga proses ringan pada foto besar. */
    private static function isPlainLine(
        $image,
        bool $verticalLine,
        int $coordinate,
        int $width,
        int $height,
        array $background
    ): bool {
        $length = $verticalLine ? $height : $width;
        $step = max(1, (int)floor($length / 260));
        $checked = 0;
        $matching = 0;
        for ($position = 0; $position < $length; $position += $step) {
            $x = $verticalLine ? $coordinate : $position;
            $y = $verticalLine ? $position : $coordinate;
            $checked++;
            if (self::colorsNear(self::pixelRgb($image, $x, $y), $background, 28)) $matching++;
        }
        return $checked > 0 && ($matching / $checked) >= 0.985;
    }

    /** @return array{red:int,green:int,blue:int} */
    private static function pixelRgb($image, int $x, int $y): array
    {
        $index = imagecolorat($image, $x, $y);
        $color = imagecolorsforindex($image, $index);
        return [
            'red' => (int)$color['red'],
            'green' => (int)$color['green'],
            'blue' => (int)$color['blue'],
        ];
    }

    private static function colorsNear(array $left, array $right, int $tolerance): bool
    {
        return abs($left['red'] - $right['red']) <= $tolerance
            && abs($left['green'] - $right['green']) <= $tolerance
            && abs($left['blue'] - $right['blue']) <= $tolerance;
    }

    /** Caption keamanan: path URL hanya boleh menunjuk file di dalam root aplikasi. */
    private static function localPathFromReference(string $reference, string $documentRoot): ?string
    {
        $path = parse_url($reference, PHP_URL_PATH);
        if (!is_string($path) || !str_starts_with($path, '/designs/')) return null;

        $candidate = realpath($documentRoot . rawurldecode($path));
        $root = realpath($documentRoot);
        if (!$candidate || !$root || !is_file($candidate)) return null;
        if ($candidate !== $root && !str_starts_with($candidate, $root . DIRECTORY_SEPARATOR)) return null;
        return $candidate;
    }

    /** Caption keamanan: unduhan eksternal menolak host lokal agar kolase tidak menjadi jalur SSRF. */
    private static function assertSafeRemoteUrl(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = (string)($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new RuntimeException('URL referensi eksternal tidak valid.');
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : gethostbynamel($host);
        if (!$addresses) throw new RuntimeException('Host referensi eksternal tidak dapat ditemukan.');
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new RuntimeException('URL referensi eksternal mengarah ke jaringan privat.');
            }
        }
    }

    /** Caption jaringan: respons remote dibatasi 20 MB dan redirect tidak diikuti. */
    private static function downloadRemote(string $url, int $index): string
    {
        self::assertSafeRemoteUrl($url);
        $bytes = '';
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$bytes): int {
                if (strlen($bytes) + strlen($chunk) > self::MAX_SOURCE_BYTES) return 0;
                $bytes .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if ($ok === false || $status < 200 || $status >= 300 || $bytes === '') {
            $reason = $error !== '' ? $error : "HTTP {$status}";
            throw new RuntimeException("Referensi nomor {$index} gagal diunduh: {$reason}.");
        }
        return $bytes;
    }

    /**
     * Caption tata letak: lebar panel mengikuti rasio isi sesudah border polos
     * dibuang, sehingga foto portrait tidak dikelilingi ruang putih berlebih.
     *
     * @param array<int,array{bytes:string,width:int,height:int,type:int,hash:string,crop_x:int,crop_y:int,crop_width:int,crop_height:int,aspect:float}> $sources
     */
    private static function renderCollage(array $sources, string $outputPath): void
    {
        $rows = self::rowPlan($sources);
        $layoutRows = [];
        $sourceOffset = 0;
        foreach ($rows as $columnCount) {
            $rowSources = array_slice($sources, $sourceOffset, $columnCount);
            $availableWidth = self::CANVAS_WIDTH - (self::OUTER_GAP * 2) - (($columnCount - 1) * self::INNER_GAP);
            $aspectTotal = array_sum(array_column($rowSources, 'aspect'));
            $contentHeight = max(1, (int)floor(min(self::MAX_ROW_HEIGHT, $availableWidth / max(0.01, $aspectTotal))));
            $widths = array_map(
                static fn(array $source): int => max(1, (int)round($source['aspect'] * $contentHeight)),
                $rowSources
            );
            $rowWidth = array_sum($widths) + (($columnCount - 1) * self::INNER_GAP);
            if ($rowWidth > $availableWidth) {
                $lastWidthIndex = array_key_last($widths);
                $widths[$lastWidthIndex] = max(1, $widths[$lastWidthIndex] - ($rowWidth - $availableWidth));
                $rowWidth = $availableWidth;
            }
            $layoutRows[] = [
                'count' => $columnCount,
                'content_height' => $contentHeight,
                'widths' => $widths,
                'row_width' => $rowWidth,
            ];
            $sourceOffset += $columnCount;
        }

        $canvasHeight = (self::OUTER_GAP * 2)
            + array_sum(array_map(
                static fn(array $row): int => $row['content_height'] + self::LABEL_HEIGHT,
                $layoutRows
            ))
            + ((count($layoutRows) - 1) * self::INNER_GAP);
        $canvas = imagecreatetruecolor(self::CANVAS_WIDTH, $canvasHeight);
        if (!$canvas) throw new RuntimeException('Kanvas kolase tidak dapat dibuat.');
        $background = imagecolorallocate($canvas, 27, 29, 33);
        $labelBackground = imagecolorallocate($canvas, 20, 21, 24);
        $labelText = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $background);

        $sourceIndex = 0;
        $y = self::OUTER_GAP;
        foreach ($layoutRows as $row) {
            $startX = (int)floor((self::CANVAS_WIDTH - $row['row_width']) / 2);
            $x = $startX;

            for ($column = 0; $column < $row['count']; $column++) {
                $source = $sources[$sourceIndex];
                $tileWidth = $row['widths'][$column];
                self::drawTrimmedImage($canvas, $source, $x, $y, $tileWidth, $row['content_height']);
                $labelTop = $y + $row['content_height'];
                imagefilledrectangle($canvas, $x, $labelTop, $x + $tileWidth - 1, $labelTop + self::LABEL_HEIGHT - 1, $labelBackground);
                imagestring($canvas, 5, $x + 14, $labelTop + 12, 'Referensi ' . ($sourceIndex + 1), $labelText);
                $x += $tileWidth + self::INNER_GAP;
                $sourceIndex++;
            }
            $y += $row['content_height'] + self::LABEL_HEIGHT + self::INNER_GAP;
        }

        $temporary = tempnam(dirname($outputPath), '.collage-');
        if ($temporary === false || !imagejpeg($canvas, $temporary, 90)) {
            imagedestroy($canvas);
            if (is_string($temporary) && is_file($temporary)) @unlink($temporary);
            throw new RuntimeException('File kolase gagal ditulis.');
        }
        imagedestroy($canvas);
        if (!@rename($temporary, $outputPath)) {
            @unlink($temporary);
            throw new RuntimeException('File kolase gagal dipindahkan ke folder desain.');
        }
        @chmod($outputPath, 0644);
    }

    /** Caption gambar: hanya border polos yang dibuang; area isi tetap digambar utuh. */
    private static function drawTrimmedImage($canvas, array $source, int $x, int $y, int $width, int $height): void
    {
        $image = @imagecreatefromstring($source['bytes']);
        if (!$image) throw new RuntimeException('Salah satu referensi gagal dibuka oleh GD.');
        imagecopyresampled(
            $canvas,
            $image,
            $x,
            $y,
            $source['crop_x'],
            $source['crop_y'],
            $width,
            $height,
            $source['crop_width'],
            $source['crop_height']
        );
        imagedestroy($image);
    }

    /** @return array<int,int> */
    private static function rowPlan(array $sources): array
    {
        $count = count($sources);
        if ($count === 2) return [2];
        if ($count === 3) {
            $availableWidth = self::CANVAS_WIDTH - (self::OUTER_GAP * 2) - (2 * self::INNER_GAP);
            $height = $availableWidth / max(0.01, array_sum(array_column($sources, 'aspect')));
            return $height >= self::MIN_COMPACT_ROW_HEIGHT ? [3] : [2, 1];
        }
        if ($count === 4) return [2, 2];
        if ($count === 5) {
            $plans = [[2, 3], [3, 2]];
            usort($plans, static fn(array $left, array $right): int =>
                self::planScore($left, $sources) <=> self::planScore($right, $sources)
            );
            return $plans[0];
        }

        $rows = [];
        while ($count > 0) {
            $rowSize = min(3, $count);
            $rows[] = $rowSize;
            $count -= $rowSize;
        }
        return $rows;
    }

    /** Caption pemilihan baris: skor mengutamakan gambar besar dan menghindari satu baris yang terlalu pendek. */
    private static function planScore(array $plan, array $sources): float
    {
        $score = 0.0;
        $offset = 0;
        foreach ($plan as $count) {
            $rowSources = array_slice($sources, $offset, $count);
            $availableWidth = self::CANVAS_WIDTH - (self::OUTER_GAP * 2) - (($count - 1) * self::INNER_GAP);
            $aspectTotal = array_sum(array_column($rowSources, 'aspect'));
            $rawHeight = $availableWidth / max(0.01, $aspectTotal);
            $height = min(self::MAX_ROW_HEIGHT, $rawHeight);
            $score += abs(680 - $height);
            if ($height < self::MIN_COMPACT_ROW_HEIGHT) {
                $score += (self::MIN_COMPACT_ROW_HEIGHT - $height) * 6;
            }
            $filledWidth = min($availableWidth, $aspectTotal * self::MAX_ROW_HEIGHT);
            $score += (($availableWidth - $filledWidth) / $availableWidth) * 250;
            if ($count === 1) $score += 180;
            $offset += $count;
        }
        return $score;
    }

    /** Caption folder: hasil kolase memakai izin baca server web dan tidak memuat secret. */
    private static function ensureOutputDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Folder hasil kolase tidak dapat dibuat.');
        }
        // Caption izin: setgid menjaga hasil CLI dan PHP-FPM tetap berada pada
        // grup www-data yang sama tanpa membuka akses tulis untuk pengguna lain.
        @chgrp($directory, 'www-data');
        @chmod($directory, 02775);
        if (!is_writable($directory)) {
            throw new RuntimeException('Folder hasil kolase tidak dapat ditulis oleh proses aktif.');
        }
    }

    private static function orderSlug(string $orderNumber): string
    {
        return preg_replace('/[^A-Za-z0-9-]/', '-', $orderNumber) ?: 'nota';
    }

    private static function imageExtension(int $type): string
    {
        return match ($type) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_GIF => 'gif',
            default => 'jpg',
        };
    }

    private static function encodeUrlPath(string $path): string
    {
        $segments = array_map('rawurlencode', array_filter(explode('/', str_replace('\\', '/', $path)), 'strlen'));
        return '/' . implode('/', $segments);
    }
}
