<?php
/**
 * Signed thumbnail endpoint for approved design gallery.
 *
 * The gallery API controls access and emits signed URLs. This endpoint only
 * serves files under /designs/ with a matching HMAC signature.
 */
require_once dirname(__DIR__) . '/db.php';

const GALLERY_THUMB_CACHE_DIR = JOB_ROOT . '/designs/gallery-cache';
const GALLERY_THUMB_MAX_DEFAULT = 640;
const GALLERY_THUMB_QUALITY = 82;

function thumbFail(int $code): void {
    http_response_code($code);
    exit;
}

function thumbSafeSource(string $src): array {
    $src = str_replace('\\/', '/', trim($src));
    $src = parse_url($src, PHP_URL_PATH) ?: $src;
    if ($src === '' || !str_starts_with($src, '/designs/')) thumbFail(404);
    if (str_starts_with($src, '/designs/gallery-cache/')) thumbFail(404);

    $designRoot = realpath(JOB_ROOT . '/designs');
    $full = realpath(JOB_ROOT . $src);
    if (!$designRoot || !$full || strpos($full, $designRoot . DIRECTORY_SEPARATOR) !== 0) thumbFail(404);
    if (!is_file($full)) thumbFail(404);

    return [$src, $full];
}

function thumbCreateImage(string $file, string $mime) {
    if ($mime === 'image/jpeg') return @imagecreatefromjpeg($file);
    if ($mime === 'image/png') return @imagecreatefrompng($file);
    if ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) return @imagecreatefromwebp($file);
    return false;
}

function thumbGenerate(string $sourceFile, string $cacheFile, int $maxSize): bool {
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagewebp')) return false;

    $info = @getimagesize($sourceFile);
    if (!$info) return false;
    $width = (int)$info[0];
    $height = (int)$info[1];
    $mime = strtolower((string)($info['mime'] ?? ''));
    if ($width < 1 || $height < 1) return false;

    $src = thumbCreateImage($sourceFile, $mime);
    if (!$src) return false;

    $scale = min($maxSize / max($width, $height), 1);
    $newW = max(1, (int)round($width * $scale));
    $newH = max(1, (int)round($height * $scale));
    $dst = imagecreatetruecolor($newW, $newH);

    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $width, $height);

    $tmp = $cacheFile . '.tmp.' . getmypid();
    $ok = imagewebp($dst, $tmp, GALLERY_THUMB_QUALITY);
    imagedestroy($src);
    imagedestroy($dst);

    if (!$ok || !is_file($tmp)) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0644);
    return @rename($tmp, $cacheFile);
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    thumbFail(405);
}

$srcParam = (string)($_GET['src'] ?? '');
[$srcPath, $sourceFile] = thumbSafeSource($srcParam);

$mtime = (int)($_GET['mtime'] ?? 0);
$size = (int)($_GET['size'] ?? 0);
$maxSize = max(160, min(1200, (int)($_GET['w'] ?? GALLERY_THUMB_MAX_DEFAULT)));
$sig = (string)($_GET['sig'] ?? '');

$realMtime = (int)filemtime($sourceFile);
$realSize = (int)filesize($sourceFile);
if ($mtime !== $realMtime || $size !== $realSize) thumbFail(410);

$expected = hash_hmac('sha256', $srcPath . '|' . $mtime . '|' . $size . '|' . $maxSize, JWT_SECRET);
if (!hash_equals($expected, $sig)) thumbFail(403);

if (!is_dir(GALLERY_THUMB_CACHE_DIR) && !@mkdir(GALLERY_THUMB_CACHE_DIR, 0775, true) && !is_dir(GALLERY_THUMB_CACHE_DIR)) {
    thumbFail(500);
}

$cacheName = hash('sha256', $srcPath . '|' . $mtime . '|' . $size . '|' . $maxSize) . '.webp';
$cacheFile = GALLERY_THUMB_CACHE_DIR . '/' . $cacheName;

if (!is_file($cacheFile)) {
    if (!thumbGenerate($sourceFile, $cacheFile, $maxSize)) thumbFail(415);
}

$etag = '"' . sha1($cacheName . '|' . (string)filesize($cacheFile)) . '"';
header('Content-Type: image/webp');
header('Cache-Control: public, max-age=2592000, immutable');
header('X-Content-Type-Options: nosniff');
header('ETag: ' . $etag);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int)filemtime($cacheFile)) . ' GMT');

if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

header('Content-Length: ' . filesize($cacheFile));
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
readfile($cacheFile);
