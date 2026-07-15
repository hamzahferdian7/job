<?php
/**
 * Force-download file (SVG, JPG, dll) dengan Content-Disposition: attachment.
 * GET /dl.php?f=/designs/submissions/xxx.svg
 */
$file = $_GET['f'] ?? '';
if (!$file) { http_response_code(400); echo 'Missing f param'; exit; }

// Sanitasi: hanya izinkan path relatif di bawah JOB_ROOT
$file = '/' . ltrim($file, '/');
$full = __DIR__ . $file;
$real = realpath($full);

// Pastikan file ada dan masih di bawah __DIR__
if (!$real || strpos($real, realpath(__DIR__)) !== 0 || !is_file($real)) {
    http_response_code(404);
    echo 'File not found';
    exit;
}

$ext  = strtolower(pathinfo($real, PATHINFO_EXTENSION));
$mime = [
    'svg' => 'application/octet-stream',  // force download, bukan image/svg+xml
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'png' => 'image/png', 'webp' => 'image/webp',
    'dxf' => 'application/octet-stream',
][$ext] ?? 'application/octet-stream';

header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . basename($real) . '"');
header('Content-Length: ' . filesize($real));
readfile($real);
