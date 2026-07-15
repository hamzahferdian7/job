<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/design-image-lib.php';

header('Access-Control-Allow-Origin: *');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
    http_response_code(204);
    exit;
}

function designImageHttpErr(string $msg, int $code = 400): void {
    if (ob_get_length()) ob_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['error' => $msg]);
    exit;
}

function designImageSendHeaders(int $mtime, ?int $length = null): void {
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=2592000, immutable');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header('X-Content-Type-Options: nosniff');
    if ($length !== null) header('Content-Length: ' . $length);
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD, OPTIONS');
    designImageHttpErr('Method not allowed', 405);
}

$id = (int)($_GET['id'] ?? 0);
$width = isset($_GET['w']) && $_GET['w'] !== '' ? (int)$_GET['w'] : 0;
$mtime = (int)($_GET['mtime'] ?? 0);
$size = (int)($_GET['size'] ?? 0);
$sig = trim((string)($_GET['sig'] ?? ''));

if ($id <= 0) designImageHttpErr('id tidak valid');
if ($width < 0 || $width > 2400) designImageHttpErr('w tidak valid');
if ($mtime <= 0 || $size <= 0 || $sig === '') designImageHttpErr('Signature tidak valid', 403);

try {
    $pdo = getDB();
    designImageEnsureColumns($pdo);
    $stmt = $pdo->prepare("SELECT id, jpg_path, jpg_clean_path, jpg_render_meta FROM DesignSubmissions WHERE id=? LIMIT 1");
    $stmt->execute([$id]);
    $sub = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    designImageHttpErr('DB error', 500);
}

if (!$sub) designImageHttpErr('Gambar tidak ditemukan', 404);
$info = designImageSourceInfo($sub);
if (!$info) designImageHttpErr('File gambar tidak tersedia', 404);

if ($mtime !== $info['mtime'] || $size !== $info['size']) {
    designImageHttpErr('Link gambar sudah tidak berlaku', 410);
}

$expected = designImageSignature($id, $info['path'], $width, $mtime, $size);
if (!hash_equals($expected, $sig)) {
    designImageHttpErr('Signature tidak valid', 403);
}

$cacheFile = null;
if ($width > 0) {
    $cacheDir = JOB_ROOT . '/designs/gallery-cache';
    if (!is_dir($cacheDir)) @mkdir($cacheDir, 0777, true);
    $cacheKey = hash('sha256', 'render-v2|' . $id . '|' . $info['path'] . '|' . $width . '|' . $mtime . '|' . $size);
    $cacheFile = $cacheDir . '/design-render-' . $cacheKey . '.jpg';
    if (is_file($cacheFile)) {
        if (ob_get_length()) ob_clean();
        designImageSendHeaders((int)filemtime($cacheFile), (int)filesize($cacheFile));
        if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') readfile($cacheFile);
        exit;
    }
}

$image = designImageRenderGd($sub, $width);
if (!$image) designImageHttpErr('Gagal memproses gambar', 500);

if ($cacheFile) {
    @imagejpeg($image, $cacheFile, 86);
    @chmod($cacheFile, 0644);
    imagedestroy($image);
    if (is_file($cacheFile)) {
        if (ob_get_length()) ob_clean();
        designImageSendHeaders((int)filemtime($cacheFile), (int)filesize($cacheFile));
        if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') readfile($cacheFile);
        exit;
    }
    $image = designImageRenderGd($sub, $width);
    if (!$image) designImageHttpErr('Gagal memproses gambar', 500);
}

if (ob_get_length()) ob_clean();
designImageSendHeaders($mtime);
if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
    imagejpeg($image, null, 88);
}
imagedestroy($image);
exit;
