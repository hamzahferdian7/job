<?php
declare(strict_types=1);

/**
 * Caption arsitektur: membersihkan header/footer form Drawing dan memberi perspektif
 * ringan tanpa mengubah isi motif, ukuran, atau jumlah pada lembar yang disetujui.
 */
final class TikTokDrawingFrame
{
    /** Caption: gambar dibuka sesuai MIME agar deteksi garis bekerja pada JPG, PNG, dan WebP. */
    private static function openImage(string $path)
    {
        $info = @getimagesize($path);
        if (!$info) return null;

        return match ((string)($info['mime'] ?? '')) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null,
            default => null,
        };
    }

    /** Caption: hitung persentase piksel merah atau gelap pada satu baris dengan sampling aman. */
    private static function rowCoverage($image, int $width, int $y, string $kind): float
    {
        $step = max(1, (int)floor($width / 600));
        $matched = 0;
        $sampled = 0;
        for ($x = 0; $x < $width; $x += $step) {
            $color = imagecolorat($image, $x, $y);
            $red = ($color >> 16) & 255;
            $green = ($color >> 8) & 255;
            $blue = $color & 255;
            if ($kind === 'red') {
                if ($red > 140 && $red > $green * 1.45 && $red > $blue * 1.45) $matched++;
            } elseif ($red < 65 && $green < 65 && $blue < 65) {
                $matched++;
            }
            $sampled++;
        }
        return $sampled > 0 ? $matched / $sampled : 0.0;
    }

    /**
     * Caption crop: batas atas mengikuti garis merah penuh terakhir, sedangkan batas
     * bawah berhenti sebelum tabel merah atau garis hitam pembuka detail pelanggan.
     */
    public static function cropBounds(string $path): array
    {
        $image = self::openImage($path);
        if (!$image) throw new RuntimeException('Gambar Drawing tidak dapat dibaca');

        $width = imagesx($image);
        $height = imagesy($image);
        if ($width < 2 || $height < 2) {
            imagedestroy($image);
            throw new RuntimeException('Ukuran gambar Drawing tidak valid');
        }

        $lastHeaderRow = -1;
        $headerLimit = min($height - 1, max(12, (int)floor($height * 0.22)));
        for ($y = 0; $y <= $headerLimit; $y++) {
            if (self::rowCoverage($image, $width, $y, 'red') >= 0.55) $lastHeaderRow = $y;
        }
        $top = $lastHeaderRow >= 0 ? min($height - 2, $lastHeaderRow + 2) : 0;

        $bottom = $height;
        $footerKind = '';
        $footerStart = max($top + 20, (int)floor($height * 0.62));
        for ($y = $footerStart; $y < $height; $y++) {
            // Caption deteksi: baris merah lebar menandai tabel detail pada form baru.
            if (self::rowCoverage($image, $width, $y, 'red') >= 0.35) {
                $bottom = $y;
                $footerKind = 'red-table';
                break;
            }
            // Caption kompatibilitas: form lama membuka detail dengan garis hitam penuh.
            if (self::rowCoverage($image, $width, $y, 'dark') >= 0.985) {
                $bottom = $y;
                $footerKind = 'black-line';
                break;
            }
        }
        imagedestroy($image);

        if ($footerKind === 'red-table') {
            // Caption privasi: ruang kecil di atas tabel ikut dibuang agar judul detail hilang.
            $bottom = max($top + 40, $bottom - max(12, (int)round($height * 0.018)));
        }

        if ($bottom - $top < max(40, (int)floor($height * 0.18))) {
            $bottom = $height;
        }
        return ['x' => 0, 'y' => $top, 'width' => $width, 'height' => $bottom - $top];
    }

    /** Caption runtime: lokasi ImageMagick dibatasi ke binary sistem yang dapat dieksekusi. */
    private static function convertPath(): string
    {
        foreach (['/usr/bin/convert', '/usr/local/bin/convert'] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) return $candidate;
        }
        throw new RuntimeException('ImageMagick belum tersedia untuk menyiapkan Drawing');
    }

    /**
     * Caption visual: hasil crop diberi perspektif sedikit lebih tegas dengan fill putih;
     * file cache mencegah proses ImageMagick berulang saat video dirender ulang.
     */
    public static function prepare(
        string $source,
        string $outputDir,
        ?callable $watermarker = null,
        string $watermarkSignature = ''
    ): string
    {
        if (!is_file($source)) throw new RuntimeException('File Drawing tidak ditemukan');
        if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
            throw new RuntimeException('Folder cache Drawing tidak dapat dibuat');
        }

        $crop = self::cropBounds($source);
        $hash = substr(sha1('drawing-frame-v3|' . $source . '|' . filemtime($source) . '|'
            . filesize($source) . '|' . json_encode($crop) . '|'
            . ($watermarker !== null ? $watermarkSignature : 'tanpa-watermark')), 0, 20);
        $output = rtrim($outputDir, DIRECTORY_SEPARATOR) . '/drawing-frame-' . $hash . '.png';
        if (is_file($output) && filesize($output) > 1024) return $output;

        $border = max(12, (int)round(min($crop['width'], $crop['height']) * 0.02));
        $canvasWidth = $crop['width'] + ($border * 2);
        $canvasHeight = $crop['height'] + ($border * 2);
        $insetX = max(12, (int)round($canvasWidth * 0.01));
        $nearY = max(10, (int)round($canvasHeight * 0.015));
        $farY = max($nearY + 12, (int)round($canvasHeight * 0.03));
        $geometry = sprintf('%dx%d+%d+%d', $crop['width'], $crop['height'], $crop['x'], $crop['y']);
        $points = sprintf(
            '0,0 %d,%d %d,0 %d,%d 0,%d %d,%d %d,%d %d,%d',
            $insetX,
            $nearY,
            $canvasWidth,
            $canvasWidth - $insetX,
            $farY,
            $canvasHeight,
            $insetX,
            $canvasHeight - $nearY,
            $canvasWidth,
            $canvasHeight,
            $canvasWidth - $insetX,
            $canvasHeight - $farY
        );

        $temporary = $output . '.tmp-' . bin2hex(random_bytes(4)) . '.png';
        $command = escapeshellarg(self::convertPath())
            . ' ' . escapeshellarg($source)
            . ' -crop ' . escapeshellarg($geometry)
            . ' +repage -bordercolor white -border ' . escapeshellarg($border . 'x' . $border)
            . ' -alpha set -virtual-pixel white +distort Perspective ' . escapeshellarg($points)
            . ' +repage ' . escapeshellarg($temporary) . ' 2>&1';
        $messages = [];
        $code = 0;
        exec($command, $messages, $code);
        if ($code !== 0 || !is_file($temporary) || filesize($temporary) <= 1024) {
            @unlink($temporary);
            throw new RuntimeException('Gagal menyiapkan perspektif Drawing');
        }

        if ($watermarker !== null) {
            // Caption watermark: callback memakai helper yang sama dengan gambar pelanggan agar posisi, skala, dan opasitas BCM konsisten.
            $prepared = self::openImage($temporary);
            if (!$prepared) {
                @unlink($temporary);
                throw new RuntimeException('Hasil perspektif Drawing tidak dapat diberi watermark');
            }
            try {
                $watermarker($prepared);
                $watermarked = $temporary . '.watermarked.png';
                $saved = imagepng($prepared, $watermarked, 6);
            } finally {
                imagedestroy($prepared);
            }
            if (!$saved || !is_file($watermarked) || filesize($watermarked) <= 1024) {
                @unlink($temporary);
                @unlink($watermarked);
                throw new RuntimeException('Watermark Drawing gagal disimpan');
            }
            @unlink($temporary);
            if (!@rename($watermarked, $temporary)) {
                @unlink($watermarked);
                throw new RuntimeException('Watermark Drawing gagal dipindahkan');
            }
        }
        if (!@rename($temporary, $output)) {
            @unlink($temporary);
            throw new RuntimeException('Gagal menyimpan cache perspektif Drawing');
        }
        @chmod($output, 0664);
        return $output;
    }
}
