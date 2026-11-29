<?php
declare(strict_types=1);

/**
 * Caption arsitektur: semua referensi disatukan ke satu frame video vertikal agar
 * jumlah gambar tidak memperpanjang durasi babak referensi pada video Buffer.
 */
final class TikTokReferenceFrame
{
    private const CANVAS_WIDTH = 1000;
    private const CANVAS_HEIGHT = 1740;
    private const GAP = 24;
    private const PADDING = 24;

    /** Caption: referensi dibuka sesuai MIME tanpa menerima format non-gambar. */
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

    /**
     * Caption privasi: potongan lama dipertahankan untuk membuang header, kontrol,
     * dan cap waktu WhatsApp sebelum gambar diputar atau dimasukkan ke kolase.
     */
    private static function privacyCrop($source)
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $cropY = max(0, (int)floor($height * 0.094));
        // Caption crop: 64% mengakhiri frame sebelum stempel Referensi Job di kanan bawah.
        $cropHeight = max(1, (int)floor($height * 0.64));
        $cropHeight = min($cropHeight, $height - $cropY);

        $cropped = imagecreatetruecolor($width, $cropHeight);
        if (!$cropped) return null;
        $white = imagecolorallocate($cropped, 255, 255, 255);
        imagefilledrectangle($cropped, 0, 0, $width, $cropHeight, $white);
        imagecopy($cropped, $source, 0, 0, 0, $cropY, $width, $cropHeight);
        return $cropped;
    }

    /** Caption layout: ukuran contain menghitung luas terlihat tanpa memotong motif. */
    private static function contain(int $width, int $height, int $boxWidth, int $boxHeight): array
    {
        $scale = min($boxWidth / max(1, $width), $boxHeight / max(1, $height));
        return [
            'width' => max(1, (int)floor($width * $scale)),
            'height' => max(1, (int)floor($height * $scale)),
        ];
    }

    /**
     * Caption orientasi: setiap kandidat grid dinilai dari luas gambar yang terlihat;
     * rotasi 90 derajat dipilih hanya bila membuat referensi lebih besar di tile.
     */
    public static function layout(array $sizes, int $canvasWidth = self::CANVAS_WIDTH, int $canvasHeight = self::CANVAS_HEIGHT): array
    {
        $sizes = array_values(array_filter($sizes, static function ($size): bool {
            return is_array($size) && (int)($size['width'] ?? $size[0] ?? 0) > 0
                && (int)($size['height'] ?? $size[1] ?? 0) > 0;
        }));
        if (!$sizes) throw new InvalidArgumentException('Ukuran referensi belum tersedia');

        $count = count($sizes);
        $best = null;
        for ($columns = 1; $columns <= $count; $columns++) {
            $rows = (int)ceil($count / $columns);
            $tileWidth = (int)floor(($canvasWidth - (self::PADDING * 2) - (self::GAP * ($columns - 1))) / $columns);
            $tileHeight = (int)floor(($canvasHeight - (self::PADDING * 2) - (self::GAP * ($rows - 1))) / $rows);
            if ($tileWidth < 1 || $tileHeight < 1) continue;

            $innerWidth = max(1, $tileWidth - 20);
            $innerHeight = max(1, $tileHeight - 20);
            $items = [];
            $score = 0;
            foreach ($sizes as $index => $size) {
                $width = (int)($size['width'] ?? $size[0]);
                $height = (int)($size['height'] ?? $size[1]);
                $normal = self::contain($width, $height, $innerWidth, $innerHeight);
                $rotated = self::contain($height, $width, $innerWidth, $innerHeight);
                $normalArea = $normal['width'] * $normal['height'];
                $rotatedArea = $rotated['width'] * $rotated['height'];
                $rotate = $rotatedArea > $normalArea;
                $fit = $rotate ? $rotated : $normal;
                $score += $fit['width'] * $fit['height'];
                $items[] = ['index' => $index, 'rotate' => $rotate, 'fit' => $fit];
            }

            if ($best === null || $score > $best['score']) {
                $best = compact('columns', 'rows', 'tileWidth', 'tileHeight', 'items', 'score');
            }
        }

        if (!$best) throw new RuntimeException('Layout kolase referensi tidak dapat dihitung');
        foreach ($best['items'] as $position => &$item) {
            $row = intdiv($position, $best['columns']);
            $column = $position % $best['columns'];
            $itemsOnRow = min($best['columns'], $count - ($row * $best['columns']));
            $rowWidth = ($itemsOnRow * $best['tileWidth']) + (($itemsOnRow - 1) * self::GAP);
            $rowStart = (int)floor(($canvasWidth - $rowWidth) / 2);
            $item['x'] = $rowStart + ($column * ($best['tileWidth'] + self::GAP));
            $item['y'] = self::PADDING + ($row * ($best['tileHeight'] + self::GAP));
        }
        unset($item);
        return $best;
    }

    /**
     * Caption aset video: crop privasi dan rotasi adaptif disimpan per gambar
     * agar animasi dapat memasukkan referensi satu per satu tanpa panel kolase.
     */
    public static function prepareItems(array $sources, string $outputDir): array
    {
        $sources = array_values(array_unique(array_filter($sources, static fn($source): bool => is_string($source) && is_file($source))));
        if (!$sources) throw new RuntimeException('File referensi tidak ditemukan');
        if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
            throw new RuntimeException('Folder cache referensi tidak dapat dibuat');
        }

        $images = [];
        $sizes = [];
        $sourceSignatures = [];
        foreach ($sources as $source) {
            $opened = self::openImage($source);
            if (!$opened) continue;
            $cropped = self::privacyCrop($opened);
            imagedestroy($opened);
            if (!$cropped) continue;
            $images[] = $cropped;
            $sizes[] = ['width' => imagesx($cropped), 'height' => imagesy($cropped)];
            $sourceSignatures[] = $source . '|' . filemtime($source) . '|' . filesize($source);
        }
        if (!$images) throw new RuntimeException('Gambar referensi tidak dapat dibaca');

        $layout = self::layout($sizes);
        $layoutSignature = json_encode($layout, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $outputs = [];
        foreach ($layout['items'] as $item) {
            $index = (int)$item['index'];
            $image = $images[$index];
            if (!empty($item['rotate'])) {
                $white = imagecolorallocate($image, 255, 255, 255);
                $rotated = imagerotate($image, -90, $white);
                if (!$rotated) {
                    foreach ($images as $loadedImage) imagedestroy($loadedImage);
                    throw new RuntimeException('Rotasi referensi gagal diproses');
                }
                imagedestroy($image);
                $image = $rotated;
                $images[$index] = $image;
            }

            $hash = substr(sha1('reference-item-v1|' . $sourceSignatures[$index] . '|' . $layoutSignature), 0, 24);
            $output = rtrim($outputDir, DIRECTORY_SEPARATOR) . '/reference-item-' . $hash . '.jpg';
            if (!is_file($output) || filesize($output) <= 1024) {
                $temporary = $output . '.tmp-' . bin2hex(random_bytes(4)) . '.jpg';
                if (function_exists('imageinterlace')) imageinterlace($image, true);
                $saved = imagejpeg($image, $temporary, 90);
                if (!$saved || !is_file($temporary) || filesize($temporary) <= 1024) {
                    @unlink($temporary);
                    foreach ($images as $loadedImage) imagedestroy($loadedImage);
                    throw new RuntimeException('Referensi terpisah gagal disimpan');
                }
                if (!@rename($temporary, $output)) {
                    @unlink($temporary);
                    foreach ($images as $loadedImage) imagedestroy($loadedImage);
                    throw new RuntimeException('Cache referensi terpisah gagal dipindahkan');
                }
                @chmod($output, 0664);
            }
            $outputs[] = $output;
        }
        foreach ($images as $image) imagedestroy($image);
        return $outputs;
    }

    /**
     * Caption cache: referensi tunggal maupun banyak dirender sebagai satu aset;
     * dengan demikian satu sampai lima gambar tetap memakai satu slot durasi video.
     */
    public static function prepare(array $sources, string $outputDir): string
    {
        $sources = array_values(array_unique(array_filter($sources, static fn($source): bool => is_string($source) && is_file($source))));
        if (!$sources) throw new RuntimeException('File referensi tidak ditemukan');
        if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
            throw new RuntimeException('Folder cache referensi tidak dapat dibuat');
        }

        $images = [];
        $sizes = [];
        $signature = 'reference-frame-v2';
        foreach ($sources as $source) {
            $opened = self::openImage($source);
            if (!$opened) continue;
            $cropped = self::privacyCrop($opened);
            imagedestroy($opened);
            if (!$cropped) continue;
            $images[] = $cropped;
            $sizes[] = ['width' => imagesx($cropped), 'height' => imagesy($cropped)];
            $signature .= '|' . $source . '|' . filemtime($source) . '|' . filesize($source);
        }
        if (!$images) throw new RuntimeException('Gambar referensi tidak dapat dibaca');

        $layout = self::layout($sizes);
        $hash = substr(sha1($signature . '|' . json_encode($layout)), 0, 24);
        $output = rtrim($outputDir, DIRECTORY_SEPARATOR) . '/reference-frame-' . $hash . '.jpg';
        if (is_file($output) && filesize($output) > 1024) {
            foreach ($images as $image) imagedestroy($image);
            return $output;
        }

        $canvas = imagecreatetruecolor(self::CANVAS_WIDTH, self::CANVAS_HEIGHT);
        if (!$canvas) throw new RuntimeException('Canvas kolase referensi tidak dapat dibuat');
        $background = imagecolorallocate($canvas, 15, 23, 42);
        $tileColor = imagecolorallocate($canvas, 30, 41, 59);
        $borderColor = imagecolorallocate($canvas, 71, 85, 105);
        imagefill($canvas, 0, 0, $background);

        foreach ($layout['items'] as $item) {
            $image = $images[$item['index']];
            if ($item['rotate']) {
                $white = imagecolorallocate($image, 255, 255, 255);
                $rotated = imagerotate($image, -90, $white);
                if ($rotated) {
                    imagedestroy($image);
                    $image = $rotated;
                    $images[$item['index']] = $image;
                }
            }

            $x = (int)$item['x'];
            $y = (int)$item['y'];
            $tileWidth = (int)$layout['tileWidth'];
            $tileHeight = (int)$layout['tileHeight'];
            imagefilledrectangle($canvas, $x, $y, $x + $tileWidth - 1, $y + $tileHeight - 1, $tileColor);
            imagerectangle($canvas, $x, $y, $x + $tileWidth - 1, $y + $tileHeight - 1, $borderColor);

            $fit = self::contain(imagesx($image), imagesy($image), max(1, $tileWidth - 20), max(1, $tileHeight - 20));
            $targetX = $x + (int)floor(($tileWidth - $fit['width']) / 2);
            $targetY = $y + (int)floor(($tileHeight - $fit['height']) / 2);
            imagecopyresampled(
                $canvas,
                $image,
                $targetX,
                $targetY,
                0,
                0,
                $fit['width'],
                $fit['height'],
                imagesx($image),
                imagesy($image)
            );
        }
        foreach ($images as $image) imagedestroy($image);

        $temporary = $output . '.tmp-' . bin2hex(random_bytes(4)) . '.jpg';
        if (function_exists('imageinterlace')) imageinterlace($canvas, true);
        $saved = imagejpeg($canvas, $temporary, 90);
        imagedestroy($canvas);
        if (!$saved || !is_file($temporary) || filesize($temporary) <= 1024) {
            @unlink($temporary);
            throw new RuntimeException('Kolase referensi gagal disimpan');
        }
        if (!@rename($temporary, $output)) {
            @unlink($temporary);
            throw new RuntimeException('Cache kolase referensi gagal dipindahkan');
        }
        @chmod($output, 0664);
        return $output;
    }
}
