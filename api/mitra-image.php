<?php
ob_start();
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../design-image-lib.php';

/**
 * Read-only image endpoint for Mitra.
 * GET /api/mitra-image.php?order_number=JO-20260504-002&type=qc&w=1200&q=78
 */

const MITRA_LEGACY_JOB_ROOT = '/home/barokah/job/';
const MITRA_ALLOWED_IMAGE_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

$mitraImageConfig = [];
$mitraConfigFile = __DIR__ . '/../mitra-image-config.php';
if (is_file($mitraConfigFile)) {
    $loadedConfig = require $mitraConfigFile;
    if (is_array($loadedConfig)) {
        $mitraImageConfig = $loadedConfig;
    }
}

function mitraJsonError(string $message, int $code = 400): void {
    if (ob_get_length()) ob_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(['error' => $message]);
    exit;
}

function mitraHeader(string $name): string {
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$serverKey])) {
        return trim((string)$_SERVER[$serverKey]);
    }

    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return trim((string)$value);
            }
        }
    }

    return '';
}

function mitraConfiguredApiKey(array $config): string {
    $env = getenv('MITRA_IMAGE_API_KEY');
    if (is_string($env) && trim($env) !== '') {
        return trim($env);
    }
    if (!empty($_ENV['MITRA_IMAGE_API_KEY'])) {
        return trim((string)$_ENV['MITRA_IMAGE_API_KEY']);
    }
    if (!empty($_SERVER['MITRA_IMAGE_API_KEY'])) {
        return trim((string)$_SERVER['MITRA_IMAGE_API_KEY']);
    }
    return trim((string)($config['api_key'] ?? ''));
}

function mitraRequireApiKey(array $config): void {
    $expected = mitraConfiguredApiKey($config);
    $provided = mitraHeader('X-Mitra-Api-Key');

    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        mitraJsonError('Unauthorized', 401);
    }
}

function mitraIntParam(string $name, int $default, int $min, int $max): int {
    if (!isset($_GET[$name]) || $_GET[$name] === '') {
        return $default;
    }

    $raw = (string)$_GET[$name];
    if (!ctype_digit($raw)) {
        mitraJsonError("Parameter {$name} tidak valid", 400);
    }

    $value = (int)$raw;
    return max($min, min($max, $value));
}

function mitraFirstPath($value): string {
    if ($value === null) {
        return '';
    }

    $path = trim((string)$value);
    if ($path === '') {
        return '';
    }

    $decoded = json_decode($path, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        if (is_string($decoded)) {
            return trim($decoded);
        }
        if (is_array($decoded)) {
            if (is_string($decoded['path'] ?? null)) return trim($decoded['path']);
            foreach ($decoded as $item) {
                $candidate = is_array($item) ? ($item['path'] ?? null) : $item;
                if (is_string($candidate) && trim($candidate) !== '') {
                    return trim($candidate);
                }
            }
        }
    }

    return $path;
}

/** Resolusi media lama dan baru tetap terbatas pada direktori desain Job aktif. */
function mitraFindDesignImage(string $path): ?string {
    $path = trim(str_replace('\\', '/', $path));
    if ($path === '' || str_contains($path, "\0") ||
        preg_match('~^[a-z][a-z0-9+.-]*:~i', $path) || str_starts_with($path, '//')) {
        return null;
    }

    $root = dirname(__DIR__);
    $base = realpath($root . '/designs');
    foreach ([$root . '/', MITRA_LEGACY_JOB_ROOT] as $prefix) {
        if (str_starts_with($path, $prefix)) {
            $path = substr($path, strlen($prefix));
            break;
        }
    }

    $relative = ltrim($path, '/');
    if (!$base || !str_starts_with($relative, 'designs/') ||
        in_array('..', explode('/', $relative), true)) {
        return null;
    }

    $real = realpath($root . '/' . $relative);
    if (!$real || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) ||
        !is_file($real) || !is_readable($real)) {
        return null;
    }

    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    return in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) ? $real : null;
}

/** Satu kueri memilih sumber gambar yang sama untuk galeri dan pemutar gambar. */
function mitraImageOrders(PDO $pdo, array $orders): array {
    $clean = designImageDbHasColumn($pdo, 'DesignSubmissions', 'jpg_clean_path')
        ? 'ds.jpg_clean_path' : 'NULL';
    $renderMeta = designImageDbHasColumn($pdo, 'DesignSubmissions', 'jpg_render_meta')
        ? 'ds.jpg_render_meta' : 'NULL';
    $withClean = $clean !== 'NULL' ? " OR COALESCE(s.jpg_clean_path, '') != ''" : '';
    $placeholders = implode(',', array_fill(0, count($orders), '?'));
    $stmt = $pdo->prepare("
        SELECT j.id, j.order_number, j.foto_qc, j.foto_approved,
               ds.jpg_path, $clean AS jpg_clean_path, $renderMeta AS jpg_render_meta
        FROM JobDetails j
        LEFT JOIN DesignSubmissions ds ON ds.id = (
            SELECT s.id FROM DesignSubmissions s
            WHERE s.job_order_id = j.id AND (COALESCE(s.jpg_path, '') != ''$withClean)
            ORDER BY s.revision_num DESC, s.submitted_at DESC, s.id DESC
            LIMIT 1
        )
        WHERE j.order_number IN ($placeholders)
        ORDER BY j.id
    ");
    $stmt->execute($orders);
    $result = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $result[$row['order_number']] ??= $row;
    }
    return $result;
}

function mitraOrderImageSources(array $job): array {
    $qc = mitraFindDesignImage(mitraFirstPath($job['foto_qc']));
    $approved = mitraFindDesignImage(mitraFirstPath($job['foto_approved']))
        ?? mitraFindDesignImage((string)$job['jpg_clean_path'])
        ?? mitraFindDesignImage((string)$job['jpg_path']);
    return [$qc, $approved];
}

function mitraClientCacheFresh(string $etag, int $mtime): bool {
    $ifNoneMatch = mitraHeader('If-None-Match');
    if ($ifNoneMatch !== '') {
        if (trim($ifNoneMatch) === '*') {
            return true;
        }
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === $etag || $candidate === 'W/' . $etag) {
                return true;
            }
        }
        return false;
    }

    $ifModifiedSince = mitraHeader('If-Modified-Since');
    if ($ifModifiedSince === '') {
        return false;
    }

    $since = strtotime($ifModifiedSince);
    return $since !== false && $since >= $mtime;
}

function mitraSendCacheHeaders(string $etag, int $mtime): void {
    header('Cache-Control: private, max-age=86400');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('Vary: Accept');
    header('X-Content-Type-Options: nosniff');
}

function mitraLoadImage(string $path, int $type) {
    if ($type === IMAGETYPE_JPEG) {
        return @imagecreatefromjpeg($path);
    }
    if ($type === IMAGETYPE_PNG) {
        return @imagecreatefrompng($path);
    }
    if ($type === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) {
        return @imagecreatefromwebp($path);
    }
    return false;
}

function mitraApplyJpegOrientation($image, string $path, int $type) {
    if ($type !== IMAGETYPE_JPEG || !function_exists('exif_read_data')) {
        return $image;
    }

    $exif = @exif_read_data($path);
    $orientation = (int)($exif['Orientation'] ?? 1);
    $newImage = false;

    if ($orientation === 3) {
        $newImage = imagerotate($image, 180, 0);
    } elseif ($orientation === 6) {
        $newImage = imagerotate($image, -90, 0);
    } elseif ($orientation === 8) {
        $newImage = imagerotate($image, 90, 0);
    } elseif ($orientation === 2 && function_exists('imageflip')) {
        imageflip($image, IMG_FLIP_HORIZONTAL);
    } elseif ($orientation === 4 && function_exists('imageflip')) {
        imageflip($image, IMG_FLIP_VERTICAL);
    }

    if ($newImage) {
        imagedestroy($image);
        return $newImage;
    }

    return $image;
}

function mitraResizeImage($source, int $maxWidth, bool $jpegOutput) {
    $sourceWidth = imagesx($source);
    $sourceHeight = imagesy($source);
    if ($sourceWidth <= 0 || $sourceHeight <= 0) {
        return false;
    }

    $targetWidth = min($maxWidth, $sourceWidth);
    $targetHeight = max(1, (int)round($sourceHeight * ($targetWidth / $sourceWidth)));
    $target = imagecreatetruecolor($targetWidth, $targetHeight);
    if (!$target) {
        return false;
    }

    if ($jpegOutput) {
        $white = imagecolorallocate($target, 255, 255, 255);
        imagefilledrectangle($target, 0, 0, $targetWidth, $targetHeight, $white);
        imagealphablending($target, true);
    } else {
        imagealphablending($target, false);
        imagesavealpha($target, true);
        $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
        imagefilledrectangle($target, 0, 0, $targetWidth, $targetHeight, $transparent);
    }

    imagecopyresampled(
        $target,
        $source,
        0,
        0,
        0,
        0,
        $targetWidth,
        $targetHeight,
        $sourceWidth,
        $sourceHeight
    );

    return $target;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Allow: GET, HEAD, OPTIONS');
    header('Access-Control-Allow-Headers: X-Mitra-Api-Key');
    header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
    http_response_code(204);
    exit;
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD, OPTIONS');
    mitraJsonError('Method not allowed', 405);
}

mitraRequireApiKey($mitraImageConfig);

if (($_GET['action'] ?? '') === 'availability') {
    $rawOrders = $_GET['orders'] ?? '';
    if (!is_string($rawOrders) || strlen($rawOrders) > 6000) {
        mitraJsonError('Daftar nota tidak valid', 400);
    }
    $orders = array_values(array_unique(explode(',', $rawOrders)));
    if (count($orders) > 160 || preg_grep('/^[A-Za-z0-9][A-Za-z0-9._-]{2,80}$/D', $orders, PREG_GREP_INVERT)) {
        mitraJsonError('Daftar nota tidak valid', 400);
    }
    try {
        $jobs = mitraImageOrders(getDB(false), $orders);
    } catch (Throwable $e) {
        mitraJsonError('DB error', 500);
    }
    $images = [];
    foreach ($orders as $order) {
        [$qc, $approved] = isset($jobs[$order]) ? mitraOrderImageSources($jobs[$order]) : [null, null];
        $images[$order] = ['qc' => $qc !== null, 'approved' => $approved !== null];
    }
    if (ob_get_length()) ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode(['images' => $images]);
    exit;
}

$orderNumber = trim((string)($_GET['order_number'] ?? ''));
if ($orderNumber === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,80}$/', $orderNumber)) {
    mitraJsonError('order_number tidak valid', 400);
}

$type = strtolower(trim((string)($_GET['type'] ?? '')));
if (!in_array($type, ['qc', 'approved'], true)) {
    mitraJsonError('type tidak valid', 400);
}

$width = mitraIntParam('w', 1200, 80, 2400);
$quality = mitraIntParam('q', 78, 1, 100);

try {
    $job = mitraImageOrders(getDB(false), [$orderNumber])[$orderNumber] ?? null;
} catch (Throwable $e) {
    mitraJsonError('DB error', 500);
}

if (!$job) {
    mitraJsonError('Job order tidak ditemukan', 404);
}

[$qc, $approved] = mitraOrderImageSources($job);
$servingApprovedImage = $type === 'approved' || $qc === null;
$realPath = $servingApprovedImage ? $approved : $qc;
if ($realPath === null) mitraJsonError('File gambar tidak ditemukan', 404);

if ($servingApprovedImage) {
    $renderSub = $job;
    $sourceInfo = designImageHasClean($renderSub) ? designImageSourceInfo($renderSub) : null;
    if ($sourceInfo) {
        $accept = mitraHeader('Accept');
        $wantsWebp = stripos($accept, 'image/webp') !== false && function_exists('imagewebp');
        $outputFormat = $wantsWebp ? 'webp' : 'jpeg';
        $outputMime = $wantsWebp ? 'image/webp' : 'image/jpeg';
        $mtime = (int)$sourceInfo['mtime'];
        $etag = '"' . sha1('render|' . $sourceInfo['path'] . '|' . $sourceInfo['size'] . '|' . $mtime . '|' . $width . '|' . $quality . '|' . $outputFormat) . '"';

        if (ob_get_length()) ob_clean();
        if (mitraClientCacheFresh($etag, $mtime)) {
            mitraSendCacheHeaders($etag, $mtime);
            http_response_code(304);
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
            mitraSendCacheHeaders($etag, $mtime);
            header('Content-Type: ' . $outputMime);
            header('Content-Disposition: inline; filename="' . basename($orderNumber) . '-' . $type . '.' . $outputFormat . '"');
            exit;
        }

        $target = designImageRenderGd($renderSub, $width);
        if (!$target) mitraJsonError('Gagal memproses gambar', 500);
        if (ob_get_length()) ob_clean();
        mitraSendCacheHeaders($etag, $mtime);
        header('Content-Type: ' . $outputMime);
        header('Content-Disposition: inline; filename="' . basename($orderNumber) . '-' . $type . '.' . $outputFormat . '"');
        if ($outputFormat === 'webp') imagewebp($target, null, $quality);
        else imagejpeg($target, null, $quality);
        imagedestroy($target);
        exit;
    }
}

$imageInfo = @getimagesize($realPath);
if (!$imageInfo || !in_array((int)$imageInfo[2], MITRA_ALLOWED_IMAGE_TYPES, true)) {
    mitraJsonError('Format gambar tidak didukung', 415);
}

$sourceType = (int)$imageInfo[2];
$accept = mitraHeader('Accept');
$wantsWebp = stripos($accept, 'image/webp') !== false && function_exists('imagewebp');
$outputFormat = $wantsWebp ? 'webp' : 'jpeg';
$outputMime = $wantsWebp ? 'image/webp' : 'image/jpeg';
$mtime = (int)filemtime($realPath);
$etag = '"' . sha1($realPath . '|' . filesize($realPath) . '|' . $mtime . '|' . $width . '|' . $quality . '|' . $outputFormat) . '"';

if (ob_get_length()) ob_clean();

if (mitraClientCacheFresh($etag, $mtime)) {
    mitraSendCacheHeaders($etag, $mtime);
    http_response_code(304);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
    mitraSendCacheHeaders($etag, $mtime);
    header('Content-Type: ' . $outputMime);
    header('Content-Disposition: inline; filename="' . basename($orderNumber) . '-' . $type . '.' . $outputFormat . '"');
    exit;
}

$source = mitraLoadImage($realPath, $sourceType);
if (!$source) {
    mitraJsonError('Gagal membaca gambar', 415);
}

$source = mitraApplyJpegOrientation($source, $realPath, $sourceType);
$target = mitraResizeImage($source, $width, $outputFormat === 'jpeg');
imagedestroy($source);

if (!$target) {
    mitraJsonError('Gagal memproses gambar', 500);
}

if (ob_get_length()) ob_clean();
mitraSendCacheHeaders($etag, $mtime);
header('Content-Type: ' . $outputMime);
header('Content-Disposition: inline; filename="' . basename($orderNumber) . '-' . $type . '.' . $outputFormat . '"');

if ($outputFormat === 'webp') {
    imagewebp($target, null, $quality);
} else {
    imagejpeg($target, null, $quality);
}
imagedestroy($target);
exit;
