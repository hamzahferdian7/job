<?php
/**
 * GET /version.php
 * Returns latest version from LogUpdate for auto-update detection.
 * Combines: metadata index.html + latest changelog version.
 * No auth required — public, lightweight.
 */
header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store');

require_once __DIR__ . '/db.php';

$file = __DIR__ . '/index.html';
// Caption performa: mtime + ukuran mendeteksi deployment tanpa membaca ulang
// seluruh index.html sebesar lebih dari 1 MB pada setiap polling perangkat.
$fingerprint = file_exists($file) ? ((string)filemtime($file) . ':' . (string)filesize($file)) : '';

// Ambil versi terakhir dari LogUpdate agar perubahan di file lain juga terdeteksi
$ver = '';
try {
    // Caption performa: endpoint versi hanya membaca LogUpdate dan tidak menjalankan migrasi skema.
    $pdo = getDB(false);
    $stmt = $pdo->query("SELECT version FROM LogUpdate ORDER BY created_at DESC LIMIT 1");
    $ver = $stmt->fetchColumn() ?: '';
} catch (Exception $e) {}

// Gabungkan hash + version — jika salah satu berubah, notif muncul
// Versi rilis di HTML dan VERSION harus sama, termasuk untuk perubahan aset saja.
$release = trim((string)file_get_contents(__DIR__ . '/VERSION'));
echo json_encode(['v' => $fingerprint . ':' . $ver, 'release' => $release]);
