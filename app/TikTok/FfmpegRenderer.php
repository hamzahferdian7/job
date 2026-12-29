<?php
declare(strict_types=1);

/**
 * Caption arsitektur: FFmpeg merender kontrak visual TikTok secara langsung,
 * tanpa Node atau browser, lalu memindahkan MP4 secara atomik setelah valid.
 */
final class TikTokFfmpegRenderer
{
    private const WIDTH = 1080;
    private const HEIGHT = 1920;
    private const FPS = 30;
    private const TRANSITION_SECONDS = 0.6;
    private const PROCESS_TIMEOUT_SECONDS = 600;
    private const PROCESS_OUTPUT_LIMIT_BYTES = 1048576;
    private const RENDERER_VERSION = 'bcm-ffmpeg-v3';
    private const MEDIA_TOP = 280;
    private const MEDIA_WIDTH = 1080;
    private const MEDIA_HEIGHT = 1550;
    private const ALLOWED_STAGE_LABELS = ['Desain Referensi', 'Drawing', 'Hasil Produksi'];
    private const ENTRY_DIRECTIONS = [
        'left', 'right', 'top', 'bottom',
        'top-left', 'top-right', 'bottom-left', 'bottom-right',
    ];

    /** Caption runtime: binary dibatasi ke lokasi sistem yang dapat dieksekusi PHP-FPM. */
    private static function binary(string $name): string
    {
        foreach (["/usr/bin/{$name}", "/usr/local/bin/{$name}", "/bin/{$name}"] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) return $candidate;
        }
        throw new RuntimeException(strtoupper($name) . ' belum tersedia untuk renderer video TikTok');
    }

    /** Caption kesiapan: panel hanya mengaktifkan video bila FFmpeg dan ffprobe tersedia bersama. */
    public static function isAvailable(): bool
    {
        try {
            self::binary('ffmpeg');
            self::binary('ffprobe');
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Caption validasi: setiap aset wajib nyata dan dapat dibaca sebelum proses berat dimulai. */
    private static function sourceImage(string $path, string $label): array
    {
        $resolved = realpath($path);
        if (!$resolved || !is_file($resolved) || filesize($resolved) <= 0) {
            throw new RuntimeException($label . ' tidak ditemukan untuk render FFmpeg');
        }
        $size = @getimagesize($resolved);
        if (!$size || (int)($size[0] ?? 0) < 1 || (int)($size[1] ?? 0) < 1) {
            throw new RuntimeException($label . ' tidak dapat dibaca sebagai gambar');
        }
        return [
            'path' => $resolved,
            'width' => (int)$size[0],
            'height' => (int)$size[1],
            'size' => (int)filesize($resolved),
            'mtime' => (int)filemtime($resolved),
        ];
    }

    /** Caption file umum: audio, logo, dan video wajib lolos realpath serta pemeriksaan ukuran. */
    private static function sourceFile(string $path, string $label): string
    {
        $resolved = realpath($path);
        if (!$resolved || !is_file($resolved) || filesize($resolved) <= 0) {
            throw new RuntimeException($label . ' tidak ditemukan untuk render FFmpeg');
        }
        return $resolved;
    }

    /** Caption proses: stdout dan stderr dikuras bersama agar pipe penuh tidak membekukan PHP-FPM. */
    private static function runProcess(array $command, string $workingDirectory): array
    {
        $timeout = '/usr/bin/timeout';
        if (!is_file($timeout) || !is_executable($timeout)) {
            throw new RuntimeException('Binary timeout belum tersedia untuk renderer FFmpeg');
        }

        $pipes = [];
        $process = proc_open(
            [$timeout, '--signal=TERM', '--kill-after=10s', self::PROCESS_TIMEOUT_SECONDS . 's', ...$command],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $workingDirectory
        );
        if (!is_resource($process)) throw new RuntimeException('Proses renderer FFmpeg tidak dapat dijalankan');

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $status = proc_get_status($process);
        while (!empty($status['running'])) {
            $read = [];
            if (!feof($pipes[1])) $read[] = $pipes[1];
            if (!feof($pipes[2])) $read[] = $pipes[2];
            if ($read) {
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, 0, 200000) !== false) {
                    foreach ($read as $stream) {
                        $chunk = (string)stream_get_contents($stream);
                        if ($stream === $pipes[1]) $stdout .= $chunk;
                        else $stderr .= $chunk;
                    }
                }
            } else {
                usleep(200000);
            }
            if (strlen($stdout) > self::PROCESS_OUTPUT_LIMIT_BYTES) {
                $stdout = substr($stdout, -self::PROCESS_OUTPUT_LIMIT_BYTES);
            }
            if (strlen($stderr) > self::PROCESS_OUTPUT_LIMIT_BYTES) {
                $stderr = substr($stderr, -self::PROCESS_OUTPUT_LIMIT_BYTES);
            }
            $status = proc_get_status($process);
        }

        $stdout .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closeCode = proc_close($process);
        $exitCode = (int)($status['exitcode'] ?? -1);
        if ($exitCode < 0) $exitCode = $closeCode;

        return [
            'exit_code' => $exitCode,
            'timed_out' => in_array($exitCode, [124, 137], true),
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }

    /** Caption audio: offset tetap pada menit utuh agar potongan lagu mudah ditelusuri. */
    private static function audioTiming(string $audioPath, int $videoDuration): array
    {
        $result = self::runProcess([
            self::binary('ffprobe'),
            '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $audioPath,
        ], dirname($audioPath));
        if ((int)$result['exit_code'] !== 0) throw new RuntimeException('Durasi audio tidak dapat dibaca');

        $audioDuration = (float)trim((string)$result['stdout']);
        if (!is_finite($audioDuration) || $audioDuration <= 0) {
            throw new RuntimeException('Durasi audio tidak valid');
        }
        $candidates = [0];
        if ($audioDuration > 120) {
            $latestMinute = (int)floor(($audioDuration - $videoDuration) / 60);
            $candidates = $latestMinute >= 1
                ? array_map(static fn(int $minute): int => $minute * 60, range(1, $latestMinute))
                : [0];
        }
        return [
            'duration' => $audioDuration,
            'start' => $candidates[random_int(0, count($candidates) - 1)],
            'loop' => $audioDuration < $videoDuration,
        ];
    }

    /** Caption variasi: dua referensi berurutan tidak pernah datang dari arah yang sama. */
    private static function referenceDirections(int $count): array
    {
        $directions = [];
        for ($index = 0; $index < $count; $index++) {
            $available = array_values(array_filter(
                self::ENTRY_DIRECTIONS,
                static fn(string $direction): bool => $direction !== ($directions[$index - 1] ?? '')
            ));
            $directions[] = $available[random_int(0, count($available) - 1)];
        }
        return $directions;
    }

    /** Caption font: identitas mengutamakan font display legal lalu turun ke font sistem bebas. */
    private static function fontPath(bool $display = false): string
    {
        $candidates = $display
            ? [
                '/usr/share/fonts/truetype/msttcorefonts/Algerian.ttf',
                '/usr/share/fonts/opentype/urw-base35/URWBookman-Demi.otf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSerif-Bold.ttf',
            ]
            : ['/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'];
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) return $candidate;
        }
        throw new RuntimeException('Font video TikTok tidak tersedia');
    }

    /** Caption identitas: nomor order diraster dengan gradien RGB agar tampil sama tanpa Chromium. */
    private static function orderNumberAsset(string $orderNumber, string $outputDir): string
    {
        $hash = substr(sha1('order-rgb-v1|' . $orderNumber), 0, 20);
        $target = $outputDir . '/order-rgb-' . $hash . '.png';
        if (is_file($target) && filesize($target) > 1024) return $target;

        $font = self::fontPath(true);
        $fontSize = 50;
        $bounds = imagettfbbox($fontSize, 0, $font, $orderNumber);
        if (!is_array($bounds)) throw new RuntimeException('Ukuran nomor order tidak dapat dihitung');
        $width = max(40, abs((int)$bounds[2] - (int)$bounds[0]) + 24);
        $height = 76;
        $mask = imagecreatetruecolor($width, $height);
        $output = imagecreatetruecolor($width, $height);
        if (!$mask || !$output) throw new RuntimeException('Canvas nomor order tidak dapat dibuat');

        foreach ([$mask, $output] as $image) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        }
        imagealphablending($mask, true);
        $white = imagecolorallocatealpha($mask, 255, 255, 255, 0);
        imagettftext($mask, $fontSize, 0, 12, 60, $white, $font, $orderNumber);

        $stops = [[255,54,95], [255,216,74], [87,255,146], [69,221,255], [124,116,255], [255,92,222]];
        $colors = [];
        for ($x = 0; $x < $width; $x++) {
            $position = ($x / max(1, $width - 1)) * (count($stops) - 1);
            $left = min(count($stops) - 1, (int)floor($position));
            $right = min(count($stops) - 1, $left + 1);
            $mix = $position - $left;
            $rgb = [];
            foreach ([0, 1, 2] as $channel) {
                $rgb[] = (int)round($stops[$left][$channel] + (($stops[$right][$channel] - $stops[$left][$channel]) * $mix));
            }
            $colors[$x] = $rgb;
        }
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $maskColor = imagecolorat($mask, $x, $y);
                $alpha = ($maskColor >> 24) & 0x7f;
                if ($alpha >= 127) continue;
                [$red, $green, $blue] = $colors[$x];
                imagesetpixel($output, $x, $y, imagecolorallocatealpha($output, $red, $green, $blue, $alpha));
            }
        }
        $saved = imagepng($output, $target, 6);
        imagedestroy($mask);
        imagedestroy($output);
        if (!$saved || !is_file($target) || filesize($target) <= 1024) {
            @unlink($target);
            throw new RuntimeException('Nomor order RGB tidak dapat disimpan');
        }
        @chmod($target, 0664);
        return $target;
    }

    /** Caption promo: pelat industrial dan petir dibuat lokal agar font serta posisi stabil. */
    private static function speedBadgeAsset(string $label, string $outputDir): string
    {
        $hash = substr(sha1('speed-badge-v2|' . $label), 0, 20);
        $target = $outputDir . '/speed-badge-' . $hash . '.png';
        if (is_file($target) && filesize($target) > 1024) return $target;

        $image = imagecreatetruecolor(395, 145);
        if (!$image) throw new RuntimeException('Canvas badge promo tidak dapat dibuat');
        imagealphablending($image, true);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));

        $yellow = imagecolorallocate($image, 250, 204, 21);
        $orange = imagecolorallocate($image, 249, 115, 22);
        $navy = imagecolorallocate($image, 8, 16, 30);
        $white = imagecolorallocate($image, 248, 250, 252);
        $font = self::fontPath();

        imagefilledpolygon($image, [13,40,350,40,382,69,382,142,43,142,13,112], 6, $yellow);
        imagefilledpolygon($image, [17,44,348,44,378,71,378,138,45,138,17,110], 6, $navy);
        imagefilledpolygon($image, [23,47,175,47,140,138,45,138,17,110], 5, imagecolorallocatealpha($image, 255, 255, 255, 112));
        imagefilledpolygon($image, [28,64,54,64,65,76,65,104,54,116,28,116,17,104,17,76], 8, $yellow);
        imagefilledpolygon($image, [43,70,56,70,47,86,54,86,34,108,39,91,30,91], 6, $navy);
        imagefilledrectangle($image, 86, 130, 345, 133, $orange);
        imagettftext($image, 18, 0, 85, 82, $white, $font, 'Pengerjaan cepat');
        imagettftext($image, 25, 0, 85, 119, $yellow, $font, 'Hanya ' . $label);

        $saved = imagepng($image, $target, 6);
        imagedestroy($image);
        if (!$saved || !is_file($target) || filesize($target) <= 1024) {
            @unlink($target);
            throw new RuntimeException('Badge promo tidak dapat disimpan');
        }
        @chmod($target, 0664);
        return $target;
    }

    /** Caption api promo: lidah api dipisahkan agar tiga bagiannya dapat bergerak mandiri di FFmpeg. */
    private static function speedFireAsset(string $outputDir): string
    {
        $hash = substr(sha1('speed-fire-v1'), 0, 20);
        $target = $outputDir . '/speed-fire-' . $hash . '.png';
        if (is_file($target) && filesize($target) > 1024) return $target;

        $image = imagecreatetruecolor(395, 55);
        if (!$image) throw new RuntimeException('Canvas api promo tidak dapat dibuat');
        imagealphablending($image, true);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));

        $yellow = imagecolorallocate($image, 250, 204, 21);
        $orange = imagecolorallocate($image, 249, 115, 22);
        $red = imagecolorallocate($image, 220, 38, 38);
        for ($index = 0; $index < 26; $index++) {
            $left = 8 + ($index * 14);
            $height = 22 + (($index * 11) % 25);
            $outer = [$orange, $red][$index % 2];
            imagefilledpolygon(
                $image,
                [$left, 53, $left + 7, 53 - $height, $left + 14, 53, $left + 10, 55, $left + 3, 55],
                5,
                $outer
            );
            imagefilledpolygon(
                $image,
                [$left + 4, 53, $left + 8, 41 - (($index * 5) % 10), $left + 11, 53],
                3,
                $yellow
            );
        }

        $saved = imagepng($image, $target, 6);
        imagedestroy($image);
        if (!$saved || !is_file($target) || filesize($target) <= 1024) {
            @unlink($target);
            throw new RuntimeException('Api promo tidak dapat disimpan');
        }
        @chmod($target, 0664);
        return $target;
    }

    /** Caption keamanan filter: karakter khusus dinetralkan sebelum label masuk ke drawtext. */
    private static function filterText(string $text): string
    {
        return str_replace(['\\', ':', "'", '%'], ['\\\\', '\\:', "\\'", '\\%'], $text);
    }

    /** Caption gerak: nama arah diterjemahkan ke jarak masuk pada bidang referensi penuh. */
    private static function directionOffset(string $direction): array
    {
        return match ($direction) {
            'right' => [360, 0],
            'top' => [0, -300],
            'bottom' => [0, 300],
            'top-left' => [-300, -230],
            'top-right' => [300, -230],
            'bottom-left' => [-300, 230],
            'bottom-right' => [300, 230],
            default => [-360, 0],
        };
    }

    /** Caption adegan: media penuh menjadi fokus, sedangkan identitas dan promo tetap di ruang aman. */
    private static function sceneFilter(
        int $sceneIndex,
        array $stage,
        float $duration,
        array $inputIndexes,
        array $directions
    ): array {
        $filters = [];
        $firstInput = $inputIndexes[0];
        $durationText = number_format($duration, 3, '.', '');
        $filters[] = "[{$firstInput}:v]scale=1080:1920:force_original_aspect_ratio=increase,crop=1080:1920,gblur=sigma=34,eq=saturation=0.8:brightness=-0.28,trim=duration={$durationText},setpts=PTS-STARTPTS[scene{$sceneIndex}bg]";
        $filters[] = "[scene{$sceneIndex}bg]drawbox=x=0:y=0:w=1080:h=1920:color=0x07101e@0.30:t=fill[scene{$sceneIndex}base]";

        if ($stage['label'] === 'Desain Referensi') {
            $filters[] = "color=c=0x0b1220:s=" . self::MEDIA_WIDTH . 'x' . self::MEDIA_HEIGHT . ":r=30:d={$durationText},format=rgba[gallery{$sceneIndex}0]";
            $previous = "gallery{$sceneIndex}0";
            $entryGap = $duration / max(1, count($stage['sources']));
            foreach ($stage['sources'] as $itemIndex => $source) {
                $input = $inputIndexes[$itemIndex];
                $itemLabel = "gallery{$sceneIndex}item{$itemIndex}";
                $filters[] = "[{$input}:v]scale=" . self::MEDIA_WIDTH . ':' . self::MEDIA_HEIGHT
                    . ':force_original_aspect_ratio=decrease,pad=' . self::MEDIA_WIDTH . ':' . self::MEDIA_HEIGHT
                    . ":(ow-iw)/2:(oh-ih)/2:color=0x0b1220,drawbox=x=0:y=0:w=iw:h=ih:color=0xfacc15@0.82:t=2,format=rgba[{$itemLabel}]";
                $arrivalStart = $itemIndex === 0 ? 0.0 : $itemIndex * $entryGap;
                [$offsetX, $offsetY] = self::directionOffset($directions[$itemIndex]);
                $progress = "max(0,1-(t-" . number_format($arrivalStart, 3, '.', '') . ")/0.8)";
                $x = "({$offsetX})*{$progress}";
                $y = "({$offsetY})*{$progress}";
                $next = "gallery{$sceneIndex}" . ($itemIndex + 1);
                $filters[] = "[{$previous}][{$itemLabel}]overlay=x='{$x}':y='{$y}':eval=frame:enable='gte(t," . number_format($arrivalStart, 3, '.', '') . ")'[{$next}]";
                $previous = $next;
            }
            $filters[] = "[scene{$sceneIndex}base][{$previous}]overlay=0:" . self::MEDIA_TOP . ":format=auto[scene{$sceneIndex}media]";
        } else {
            $foreground = "scene{$sceneIndex}fg";
            $sizingFilter = $stage['label'] === 'Hasil Produksi'
                ? 'scale=1120:1590:force_original_aspect_ratio=increase,crop=1120:1590'
                : 'scale=1120:1590:force_original_aspect_ratio=decrease,pad=1120:1590:(ow-iw)/2:(oh-ih)/2:color=0x111c30';
            $filters[] = "[{$firstInput}:v]{$sizingFilter},crop="
                . self::MEDIA_WIDTH . ':' . self::MEDIA_HEIGHT
                . ":x='20+12*sin(t*0.8+{$sceneIndex})':y='20+8*sin(t*0.55+{$sceneIndex})',drawbox=x=0:y=0:w=iw:h=ih:color=white@0.28:t=1,format=rgba[{$foreground}base]";
            $current = "{$foreground}base";
            if ($stage['label'] === 'Drawing') {
                $filters[] = "[{$current}]noise=alls=22:allf=t+u:enable='between(t,0.15,7.84)'[{$foreground}noise]";
                $current = "{$foreground}noise";
                $palette = ['fff7b2', 'facc15', 'fb7185', 'f472b6', 'c084fc', '60a5fa', '22d3ee', '34d399', 'fb923c'];
                foreach ([124, 295, 466, 637, 808, 979, 1150, 1321, 1457] as $bandIndex => $top) {
                    $next = "{$foreground}band{$bandIndex}";
                    $color = $palette[($bandIndex * 2) % count($palette)];
                    $height = $bandIndex % 3 === 0 ? 5 : 2;
                    $filters[] = "[{$current}]drawbox=x='-100+82*sin(t*12+{$bandIndex})':y={$top}:w=1280:h={$height}:color=0x{$color}@0.82:t=fill:enable='between(t,0.15,7.84)'[{$next}]";
                    $current = $next;
                }
            }
            $filters[] = "[scene{$sceneIndex}base][{$current}]overlay=x='max(0,1-t/0.8)*" . self::MEDIA_WIDTH . "':y=" . self::MEDIA_TOP . ":eval=frame:format=auto[scene{$sceneIndex}media]";
        }

        $label = self::filterText($stage['label']);
        $font = str_replace(':', '\\:', self::fontPath());
        $filters[] = "[scene{$sceneIndex}media]drawtext=fontfile='{$font}':text='{$label}':fontcolor=0xfacc15:fontsize=48:x='w-text_w-72+180*max(0,1-t/2.4)':y=78:alpha='min(1,t/2.4)',drawbox=x=337.5:y=248:w=405:h=2:color=0xfacc15@0.9:t=fill,format=yuv420p,settb=AVTB,setpts=PTS-STARTPTS[scene{$sceneIndex}]";
        return $filters;
    }

    /** Caption Status WA: video penuh tetap disimpan, sedangkan salinan 720p dibatasi di bawah 16 MB. */
    public static function prepareWhatsAppStatusVideo(string $videoPath, int $maxBytes = 15728640): string
    {
        $source = self::sourceFile($videoPath, 'Video Status WhatsApp');
        if (filesize($source) <= $maxBytes) return $source;

        $outputDir = dirname($source);
        $output = $outputDir . '/' . pathinfo($source, PATHINFO_FILENAME) . '-status.mp4';
        if (is_file($output) && filesize($output) > 1024 && filesize($output) <= $maxBytes) {
            return (string)realpath($output);
        }

        $partial = $outputDir . '/.' . basename($output, '.mp4') . '.' . getmypid() . '.partial.mp4';
        try {
            $result = self::runProcess([
                self::binary('ffmpeg'),
                '-hide_banner', '-loglevel', 'error', '-y',
                '-i', $source,
                '-vf', 'scale=-2:1280',
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '26',
                '-maxrate', '3500k', '-bufsize', '7000k', '-pix_fmt', 'yuv420p',
                '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart',
                $partial,
            ], $outputDir);
            if (!empty($result['timed_out'])) {
                throw new RuntimeException('Kompresi video Status WhatsApp melewati batas 10 menit');
            }
            if ((int)$result['exit_code'] !== 0) {
                $message = trim(preg_replace('/\s+/', ' ', (string)$result['stderr']) ?? '');
                throw new RuntimeException('Kompresi video Status WhatsApp gagal'
                    . ($message !== '' ? ': ' . mb_substr($message, 0, 320) : ''));
            }
            if (!is_file($partial) || filesize($partial) <= 1024 || filesize($partial) > $maxBytes) {
                throw new RuntimeException('Ukuran video Status WhatsApp masih melewati batas 15 MB');
            }
            if (!rename($partial, $output)) {
                throw new RuntimeException('Video Status WhatsApp tidak dapat dipindahkan secara atomik');
            }
            @chmod($output, 0664);
            return (string)realpath($output);
        } finally {
            if (is_file($partial)) @unlink($partial);
        }
    }

    /** Caption antrean: satu render aktif mencegah dua QC berebut CPU dan melewati batas waktu. */
    public static function render(
        string $orderNumber,
        array $stages,
        string $audioPath,
        string $logoPath,
        array $speedMetadata,
        int $durationSeconds,
        string $outputDir
    ): array {
        if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
            throw new RuntimeException('Folder output video TikTok tidak dapat dibuat');
        }
        if (!is_writable($outputDir)) throw new RuntimeException('Folder output video TikTok tidak dapat ditulis');

        $lockPath = $outputDir . '/.ffmpeg-render.lock';
        $lock = @fopen($lockPath, 'c');
        if (!is_resource($lock)) throw new RuntimeException('Kunci antrean FFmpeg tidak dapat dibuat');
        @chmod($lockPath, 0664);
        try {
            if (!flock($lock, LOCK_EX)) throw new RuntimeException('Kunci antrean FFmpeg tidak dapat diambil');
            return self::renderUnlocked(
                $orderNumber,
                $stages,
                $audioPath,
                $logoPath,
                $speedMetadata,
                $durationSeconds,
                $outputDir
            );
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Caption render: konfigurasi visual lama diterjemahkan ke satu filtergraph FFmpeg yang dapat diaudit. */
    private static function renderUnlocked(
        string $orderNumber,
        array $stages,
        string $audioPath,
        string $logoPath,
        array $speedMetadata,
        int $durationSeconds,
        string $outputDir
    ): array {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') throw new RuntimeException('Nomor order wajib ada untuk render FFmpeg');
        if (!$stages || count($stages) > 3) {
            throw new RuntimeException('Render FFmpeg membutuhkan satu sampai tiga babak');
        }
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) {
            throw new RuntimeException('Ekstensi GD dengan dukungan FreeType wajib tersedia untuk renderer FFmpeg');
        }
        if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
            throw new RuntimeException('Folder output video TikTok tidak dapat dibuat');
        }
        if (!is_writable($outputDir)) throw new RuntimeException('Folder output video TikTok tidak dapat ditulis');

        $validatedStages = [];
        foreach ($stages as $stage) {
            $label = trim((string)($stage['label'] ?? ''));
            if (!in_array($label, self::ALLOWED_STAGE_LABELS, true)) {
                throw new RuntimeException('Label babak FFmpeg tidak valid: ' . $label);
            }
            $paths = $label === 'Desain Referensi' && is_array($stage['locals'] ?? null)
                ? $stage['locals']
                : [(string)($stage['local'] ?? '')];
            if (!$paths || count($paths) > 20 || ($label !== 'Desain Referensi' && count($paths) !== 1)) {
                throw new RuntimeException('Jumlah aset ' . $label . ' tidak valid');
            }
            $sources = [];
            foreach ($paths as $index => $path) {
                $sources[] = self::sourceImage((string)$path, 'Aset ' . $label . ' #' . ($index + 1));
            }
            $validatedStages[] = ['label' => $label, 'sources' => $sources];
        }

        $durationSeconds = max(4, min(30, $durationSeconds));
        $audio = $audioPath === '' ? '' : self::sourceFile($audioPath, 'Audio TikTok');
        $logo = $logoPath !== '' ? self::sourceFile($logoPath, 'Logo BCM') : '';
        $timing = $audio === '' ? ['start' => 0, 'duration' => 0, 'loop' => false] : self::audioTiming($audio, $durationSeconds);
        $directions = [];
        foreach ($validatedStages as $stage) {
            $directions[] = $stage['label'] === 'Desain Referensi'
                ? self::referenceDirections(count($stage['sources']))
                : [];
        }
        $speedLabel = trim((string)($speedMetadata['duration_label'] ?? ''));
        $showSpeed = !empty($speedMetadata['show_days']) && $speedLabel !== '';
        $identity = [
            'renderer' => self::RENDERER_VERSION,
            'duration' => $durationSeconds,
            'job' => $orderNumber,
            'stages' => array_map(static fn(array $stage, int $index): array => [
                'label' => $stage['label'],
                'files' => array_map(static fn(array $source): array => [
                    'size' => $source['size'],
                    'mtime' => $source['mtime'],
                    'width' => $source['width'],
                    'height' => $source['height'],
                ], $stage['sources']),
                'directions' => $directions[$index],
            ], $validatedStages, array_keys($validatedStages)),
            'audio' => $audio === '' ? null : [
                'size' => (int)filesize($audio),
                'mtime' => (int)filemtime($audio),
                'duration' => round((float)$timing['duration'], 6),
                'start' => (int)$timing['start'],
            ],
            'logo' => $logo !== '' ? ['size' => (int)filesize($logo), 'mtime' => (int)filemtime($logo)] : null,
            'speed' => ['visible' => $showSpeed, 'label' => $speedLabel],
        ];
        $hash = substr(hash('sha256', json_encode($identity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 24);
        $output = $outputDir . '/qc-music-' . $hash . '.mp4';
        if (is_file($output) && filesize($output) > 1024) {
            return [
                'output_path' => (string)realpath($output),
                'output_hash' => $hash,
                'audio_start_seconds' => (int)$timing['start'],
                'audio_duration_seconds' => round((float)$timing['duration'], 3),
                'duration_seconds' => $durationSeconds,
                'looped_audio' => (bool)$timing['loop'],
                'reference_entry_directions' => array_merge(...$directions),
                'renderer' => self::RENDERER_VERSION,
                'cached' => true,
            ];
        }

        $orderAsset = self::orderNumberAsset($orderNumber, $outputDir);
        $orderSize = @getimagesize($orderAsset);
        if (!$orderSize || (int)$orderSize[0] < 1 || (int)$orderSize[1] < 1) {
            throw new RuntimeException('Ukuran aset nomor order tidak valid');
        }
        $badgeAsset = $showSpeed ? self::speedBadgeAsset($speedLabel, $outputDir) : '';
        $fireAsset = $showSpeed ? self::speedFireAsset($outputDir) : '';
        $partial = $outputDir . '/.' . basename($output, '.mp4') . '.' . getmypid() . '.partial.mp4';
        $filterFile = tempnam(sys_get_temp_dir(), 'bcm-ffmpeg-filter-');
        if ($filterFile === false) throw new RuntimeException('Filtergraph sementara FFmpeg tidak dapat dibuat');

        try {
            $command = [self::binary('ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y'];
            $inputIndex = 0;
            $stageInputIndexes = [];
            $stageCount = count($validatedStages);
            $baseDuration = $durationSeconds / $stageCount;
            foreach ($validatedStages as $stageIndex => $stage) {
                $sceneDuration = $baseDuration + ($stageIndex < $stageCount - 1 ? self::TRANSITION_SECONDS : 0.0);
                $indexes = [];
                foreach ($stage['sources'] as $source) {
                    array_push($command, '-loop', '1', '-framerate', (string)self::FPS, '-t', number_format($sceneDuration, 3, '.', ''), '-i', $source['path']);
                    $indexes[] = $inputIndex++;
                }
                $stageInputIndexes[] = $indexes;
            }

            $logoInput = null;
            if ($logo !== '') {
                array_push($command, '-loop', '1', '-framerate', (string)self::FPS, '-t', (string)$durationSeconds, '-i', $logo);
                $logoInput = $inputIndex++;
            }
            array_push($command, '-loop', '1', '-framerate', (string)self::FPS, '-t', (string)$durationSeconds, '-i', $orderAsset);
            $orderInput = $inputIndex++;
            $fireInput = null;
            if ($fireAsset !== '') {
                array_push($command, '-loop', '1', '-framerate', (string)self::FPS, '-t', (string)$durationSeconds, '-i', $fireAsset);
                $fireInput = $inputIndex++;
            }
            $badgeInput = null;
            if ($badgeAsset !== '') {
                array_push($command, '-loop', '1', '-framerate', (string)self::FPS, '-t', (string)$durationSeconds, '-i', $badgeAsset);
                $badgeInput = $inputIndex++;
            }
            if ($audio !== '') array_push(
                $command,
                '-stream_loop', '-1',
                '-ss', (string)$timing['start'],
                '-t', (string)$durationSeconds,
                '-i', $audio
            );
            $audioInput = $inputIndex;

            $filters = [];
            foreach ($validatedStages as $stageIndex => $stage) {
                $sceneDuration = $baseDuration + ($stageIndex < $stageCount - 1 ? self::TRANSITION_SECONDS : 0.0);
                $filters = array_merge($filters, self::sceneFilter(
                    $stageIndex,
                    $stage,
                    $sceneDuration,
                    $stageInputIndexes[$stageIndex],
                    $directions[$stageIndex]
                ));
            }

            $storyLayer = 'scene0';
            for ($stageIndex = 1; $stageIndex < $stageCount; $stageIndex++) {
                $mixed = 'story' . $stageIndex;
                $offset = $stageIndex * $baseDuration;
                $filters[] = "[{$storyLayer}][scene{$stageIndex}]xfade=transition=fade:duration=" . self::TRANSITION_SECONDS
                    . ':offset=' . number_format($offset, 3, '.', '') . "[{$mixed}]";
                $storyLayer = $mixed;
            }

            $currentLayer = $storyLayer;
            if ($logoInput !== null) {
                $filters[] = "[{$logoInput}:v]scale=180:-1,format=rgba[brandlogo]";
                $filters[] = "[{$currentLayer}][brandlogo]overlay=55:40:format=auto[withlogo]";
                $currentLayer = 'withlogo';
            }
            $orderWidth = (int)$orderSize[0];
            $orderHeight = (int)$orderSize[1];
            $filters[] = "[{$orderInput}:v]format=rgba,alphaextract[orderalpha]";
            $filters[] = "nullsrc=s={$orderWidth}x{$orderHeight}:r=" . self::FPS . ":d={$durationSeconds},geq="
                . "r='128+127*sin(2*PI*(X/W-T/2))':"
                . "g='128+127*sin(2*PI*(X/W-T/2-0.333333))':"
                . "b='128+127*sin(2*PI*(X/W-T/2-0.666667))',format=rgb24[ordergradient]";
            $filters[] = '[ordergradient][orderalpha]alphamerge[orderrgb]';
            $filters[] = "[{$currentLayer}][orderrgb]overlay=x='(W-w)/2':y=164:format=auto[withorder]";
            $currentLayer = 'withorder';
            if ($fireInput !== null) {
                $filters[] = "[{$fireInput}:v]format=rgba,fade=t=in:st=0.25:d=0.6:alpha=1,split=3[fireleft][firemiddle][fireright]";
                $filters[] = "[fireleft]crop=132:55:0:0,scale=w=132:h='48+8*sin(2*PI*t*2.7)':eval=frame[fireleftmoving]";
                $filters[] = "[firemiddle]crop=131:55:132:0,scale=w=131:h='50+7*sin(2*PI*t*3.1+1.2)':eval=frame[firemiddlemoving]";
                $filters[] = "[fireright]crop=132:55:263:0,scale=w=132:h='46+9*sin(2*PI*t*2.4+2.1)':eval=frame[firerightmoving]";
                $filters[] = "[{$currentLayer}][fireleftmoving]overlay=x=342.5:y='1737-8*sin(2*PI*t*2.7)':eval=frame:format=auto[withfireleft]";
                $filters[] = "[withfireleft][firemiddlemoving]overlay=x=474.5:y='1735-7*sin(2*PI*t*3.1+1.2)':eval=frame:format=auto[withfiremiddle]";
                $filters[] = "[withfiremiddle][firerightmoving]overlay=x=605.5:y='1739-9*sin(2*PI*t*2.4+2.1)':eval=frame:format=auto[withfire]";
                $currentLayer = 'withfire';
            }
            if ($badgeInput !== null) {
                $filters[] = "[{$badgeInput}:v]format=rgba,fade=t=in:st=0.25:d=0.6:alpha=1[speedbadge]";
                $filters[] = "[{$currentLayer}][speedbadge]overlay=342.5:1745:format=auto[withbadge]";
                $currentLayer = 'withbadge';
            }
            $filters[] = "[{$currentLayer}]format=yuv420p[video]";
            if ($audio !== '') $filters[] = "[{$audioInput}:a]atrim=duration={$durationSeconds},asetpts=PTS-STARTPTS,afade=t=in:st=0:d=0.65,afade=t=out:st="
                . number_format(max(0, $durationSeconds - 0.65), 2, '.', '') . ':d=0.65,volume=0.72[audio]';
            $filterGraph = implode(";\n", $filters) . "\n";
            if (file_put_contents($filterFile, $filterGraph, LOCK_EX) === false) {
                throw new RuntimeException('Filtergraph sementara FFmpeg tidak dapat ditulis');
            }
            @chmod($filterFile, 0600);

            array_push(
                $command,
                '-filter_complex_script', $filterFile,
                '-map', '[video]',
                ...($audio !== '' ? ['-map', '[audio]'] : ['-an'])
            );
            array_push(
                $command,
                '-r', (string)self::FPS,
                '-c:v', 'libx264',
                '-preset', 'veryfast',
                '-profile:v', 'main',
                '-crf', '21',
                '-pix_fmt', 'yuv420p',
                '-c:a', 'aac',
                '-b:a', '192k',
                '-ar', '44100',
                '-t', (string)$durationSeconds,
                '-movflags', '+faststart',
                $partial
            );
            $result = self::runProcess($command, $outputDir);
            if (!empty($result['timed_out'])) {
                throw new RuntimeException('Renderer FFmpeg melewati batas 10 menit');
            }
            if ((int)$result['exit_code'] !== 0) {
                $message = trim(preg_replace('/\s+/', ' ', (string)$result['stderr']) ?? '');
                throw new RuntimeException('Gagal membuat video TikTok dengan FFmpeg'
                    . ($message !== '' ? ': ' . mb_substr($message, 0, 500) : ''));
            }
            if (!is_file($partial) || filesize($partial) <= 1024) {
                throw new RuntimeException('FFmpeg tidak menghasilkan MP4 yang valid');
            }
            if (!rename($partial, $output)) {
                throw new RuntimeException('Video FFmpeg tidak dapat dipindahkan secara atomik');
            }
            @chmod($output, 0664);

            return [
                'output_path' => (string)realpath($output),
                'output_hash' => $hash,
                'audio_start_seconds' => (int)$timing['start'],
                'audio_duration_seconds' => round((float)$timing['duration'], 3),
                'duration_seconds' => $durationSeconds,
                'looped_audio' => (bool)$timing['loop'],
                'reference_entry_directions' => array_merge(...$directions),
                'renderer' => self::RENDERER_VERSION,
                'cached' => false,
            ];
        } finally {
            @unlink($filterFile);
            if (is_file($partial)) @unlink($partial);
        }
    }
}
