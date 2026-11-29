<?php
declare(strict_types=1);

/**
 * Caption arsitektur: PHP memvalidasi manifest dan Node menangani staging serta
 * render atomik agar endpoint Buffer tetap memakai satu kontrak URL video.
 */
final class TikTokRemotionRenderer
{
    private const ALLOWED_STAGE_LABELS = ['Desain Referensi', 'Drawing', 'Hasil Produksi'];
    private const PROCESS_TIMEOUT_SECONDS = 600;
    private const PROCESS_OUTPUT_LIMIT_BYTES = 1048576;

    private static function projectRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function packageDir(): string
    {
        return self::projectRoot() . '/video/tiktok-remotion';
    }

    /** Caption runtime: binary Node dibatasi ke lokasi sistem yang dapat dieksekusi oleh PHP-FPM. */
    private static function nodePath(): string
    {
        foreach (['/usr/bin/node', '/usr/local/bin/node'] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) return $candidate;
        }
        throw new RuntimeException('Node.js belum tersedia untuk renderer Remotion');
    }

    private static function ffmpegPath(): string
    {
        foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/bin/ffmpeg'] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) return $candidate;
        }
        throw new RuntimeException('FFmpeg belum tersedia untuk video Status WhatsApp');
    }

    /** Caption validasi: file sumber wajib nyata sebelum path dimasukkan ke manifest sementara. */
    private static function sourceFile(string $path, string $label): string
    {
        $resolved = realpath($path);
        if (!$resolved || !is_file($resolved) || filesize($resolved) <= 0) {
            throw new RuntimeException($label . ' tidak ditemukan untuk render Remotion');
        }
        return $resolved;
    }

    /** Caption dimensi: ukuran gambar dibawa ke React agar outline menempel pada tepi foto, bukan kotak tile. */
    private static function sourceImage(string $path, string $label): array
    {
        $resolved = self::sourceFile($path, $label);
        $size = @getimagesize($resolved);
        if (!$size || (int)($size[0] ?? 0) < 1 || (int)($size[1] ?? 0) < 1) {
            throw new RuntimeException($label . ' tidak dapat dibaca sebagai gambar');
        }
        return ['source' => $resolved, 'width' => (int)$size[0], 'height' => (int)$size[1]];
    }

    /**
     * Caption manifest: tidak ada token atau secret yang ditulis; kunci lisensi
     * tetap dibaca Node langsung dari environment proses.
     */
    private static function manifest(
        string $orderNumber,
        array $stages,
        string $audioPath,
        string $logoPath,
        array $speedMetadata,
        int $durationSeconds,
        string $outputDir
    ): array {
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') throw new RuntimeException('Nomor order wajib ada untuk render Remotion');
        if (!$stages || count($stages) > 3) {
            throw new RuntimeException('Render Remotion membutuhkan satu sampai tiga babak');
        }

        $manifestStages = [];
        foreach ($stages as $stage) {
            $label = trim((string)($stage['label'] ?? ''));
            if (!in_array($label, self::ALLOWED_STAGE_LABELS, true)) {
                throw new RuntimeException('Label babak Remotion tidak valid: ' . $label);
            }
            $sourcePaths = $label === 'Desain Referensi' && is_array($stage['locals'] ?? null)
                ? $stage['locals']
                : [(string)($stage['local'] ?? '')];
            $sources = [];
            foreach ($sourcePaths as $index => $sourcePath) {
                $sources[] = self::sourceImage((string)$sourcePath, 'Aset ' . $label . ' #' . ($index + 1));
            }
            if (!$sources) throw new RuntimeException('Aset ' . $label . ' belum tersedia');
            $manifestStages[] = [
                'label' => $label,
                'sources' => $sources,
            ];
        }

        $durationLabel = trim((string)($speedMetadata['duration_label'] ?? ''));
        $showPromo = !empty($speedMetadata['show_days']) && $durationLabel !== '';
        $durationSeconds = max(4, min(30, $durationSeconds));
        return [
            'version' => 2,
            'duration_seconds' => $durationSeconds,
            'job' => ['order_number' => $orderNumber],
            'stages' => $manifestStages,
            'audio' => ['source' => self::sourceFile($audioPath, 'Audio TikTok')],
            'logo' => ['source' => $logoPath !== '' ? self::sourceFile($logoPath, 'Logo BCM') : ''],
            'speed_promo' => ['visible' => $showPromo, 'label' => $showPromo ? $durationLabel : ''],
            'output_dir' => $outputDir,
        ];
    }

    /** Caption troubleshooting: ringkasan stdout diverifikasi agar kegagalan Node tidak dianggap sukses. */
    private static function summary(string $stdout, string $outputDir): array
    {
        if (!preg_match_all('/^REMOTION_SUMMARY=(\{.*\})$/m', $stdout, $matches) || !$matches[1]) {
            throw new RuntimeException('Renderer Remotion tidak mengembalikan ringkasan output');
        }
        $summary = json_decode((string)end($matches[1]), true);
        if (!is_array($summary)) throw new RuntimeException('Ringkasan renderer Remotion tidak valid');

        $outputPath = realpath((string)($summary['output_path'] ?? ''));
        $resolvedOutputDir = realpath($outputDir);
        if (!$outputPath || !$resolvedOutputDir || !str_starts_with($outputPath, $resolvedOutputDir . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Renderer Remotion menghasilkan path di luar folder video');
        }
        if (!preg_match('/^qc-music-[a-f0-9]{24}\.mp4$/', basename($outputPath)) || filesize($outputPath) <= 1024) {
            throw new RuntimeException('File MP4 Remotion tidak valid');
        }
        $audioStart = (int)($summary['audio_start_seconds'] ?? -1);
        if ($audioStart < 0 || $audioStart % 60 !== 0) {
            throw new RuntimeException('Offset audio Remotion bukan kelipatan satu menit');
        }
        $summary['output_path'] = $outputPath;
        $summary['audio_start_seconds'] = $audioStart;
        return $summary;
    }

    /** Caption proses: stdout dan stderr dikuras bersama agar pipe penuh tidak membekukan PHP-FPM. */
    private static function runProcess(array $command, string $workingDirectory): array
    {
        $timeout = '/usr/bin/timeout';
        if (!is_file($timeout) || !is_executable($timeout)) {
            throw new RuntimeException('Binary timeout belum tersedia untuk renderer Remotion');
        }

        $pipes = [];
        $process = proc_open(
            [
                $timeout,
                '--signal=TERM',
                '--kill-after=10s',
                self::PROCESS_TIMEOUT_SECONDS . 's',
                ...$command,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $workingDirectory
        );
        if (!is_resource($process)) throw new RuntimeException('Proses renderer Remotion tidak dapat dijalankan');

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
                self::ffmpegPath(),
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

    /** Caption render: proses gagal secara terbuka dan tidak pernah kembali ke montage lama. */
    public static function render(
        string $orderNumber,
        array $stages,
        string $audioPath,
        string $logoPath,
        array $speedMetadata,
        int $durationSeconds,
        string $outputDir
    ): array {
        $packageDir = self::packageDir();
        $script = $packageDir . '/scripts/render.mjs';
        if (!is_file($script) || !is_dir($packageDir . '/node_modules/@remotion/renderer')) {
            throw new RuntimeException('Dependency Remotion belum terpasang; jalankan npm ci pada video/tiktok-remotion');
        }
        if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
            throw new RuntimeException('Folder output video TikTok tidak dapat dibuat');
        }
        if (!is_writable($outputDir)) throw new RuntimeException('Folder output video TikTok tidak dapat ditulis');

        $manifest = self::manifest(
            $orderNumber,
            $stages,
            $audioPath,
            $logoPath,
            $speedMetadata,
            $durationSeconds,
            $outputDir
        );
        $manifestFile = tempnam(sys_get_temp_dir(), 'bcm-remotion-manifest-');
        if ($manifestFile === false) throw new RuntimeException('Manifest sementara Remotion tidak dapat dibuat');

        try {
            $json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents($manifestFile, $json, LOCK_EX) === false) {
                throw new RuntimeException('Manifest sementara Remotion tidak dapat ditulis');
            }
            @chmod($manifestFile, 0600);

            $result = self::runProcess(
                [self::nodePath(), $script, '--manifest', $manifestFile],
                $packageDir
            );
            if (!empty($result['timed_out'])) {
                throw new RuntimeException('Renderer Remotion melewati batas 10 menit');
            }
            if ((int)$result['exit_code'] !== 0) {
                $stderr = (string)$result['stderr'];
                $message = trim(preg_replace('/\s+/', ' ', $stderr) ?? $stderr);
                throw new RuntimeException('Gagal membuat video TikTok dengan Remotion'
                    . ($message !== '' ? ': ' . mb_substr($message, 0, 320) : ''));
            }
            return self::summary((string)$result['stdout'], $outputDir);
        } finally {
            @unlink($manifestFile);
        }
    }
}
