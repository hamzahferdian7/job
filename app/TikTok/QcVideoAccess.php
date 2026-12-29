<?php
declare(strict_types=1);

final class QcVideoAccess
{
    private const TTL = 86400;
    private const FILE = 'qc-music-[a-f0-9]{24}';
    private const DIR = '/designs/qc-photos/tiktok-videos/';

    private static function signature(string $name, int $expires): string
    {
        $key = getenv('QC_VIDEO_SIGNING_KEY') ?: JWT_SECRET;
        if (strlen($key) < 32) {
            throw new RuntimeException('Kunci akses video QC belum dikonfigurasi dengan aman');
        }
        return hash_hmac('sha256', "buffer-qc-v1\n$name\n$expires", $key);
    }

    public static function buffer(string $videoUrl): string
    {
        $path = (string)parse_url($videoUrl, PHP_URL_PATH);
        $name = basename($path);
        if ($path !== self::DIR . $name || !preg_match('~^' . self::FILE . '\.mp4$~D', $name)) {
            throw new RuntimeException('Nama video Buffer tidak sesuai hasil render QC');
        }
        $expires = time() + self::TTL;
        return 'https://job.barokahcncmadura.my.id/qc-buffer/' . $name
            . '?expires=' . $expires . '&sig=' . self::signature($name, $expires);
    }

    public static function valid(string $uri): bool
    {
        if (!preg_match('~^/qc-buffer/(' . self::FILE . '\.mp4)\?expires=([0-9]{10})&sig=([a-f0-9]{64})$~D', $uri, $m)) {
            return false;
        }
        $now = time();
        $expires = (int)$m[2];
        return $expires > $now && $expires <= $now + self::TTL
            && hash_equals(self::signature($m[1], $expires), $m[3]);
    }

    public static function whatsApp(string $file): string
    {
        $name = basename($file);
        if (!preg_match('~^' . self::FILE . '(?:-status)?\.mp4$~D', $name)
            || realpath(dirname(__DIR__, 2) . self::DIR . $name) !== $file || !is_file($file)) {
            throw new RuntimeException('Video Status WA tidak ada di folder hasil render QC');
        }
        return 'http://127.0.0.1:8306' . self::DIR . $name;
    }
}
