<?php
/**
 * GET /version.php
 * Returns latest version from LogUpdate for auto-update detection.
 * Combines: MD5 index.html + latest changelog version.
 * No auth required — public, lightweight.
 */
header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store');

require_once __DIR__ . '/db.php';

$file = __DIR__ . '/index.html';
$hash = file_exists($file) ? md5_file($file) : '';

// Ambil versi terakhir dari LogUpdate agar perubahan di file lain juga terdeteksi
$ver = '';
try {
    $pdo = getDB();
    $stmt = $pdo->query("SELECT version FROM LogUpdate ORDER BY created_at DESC LIMIT 1");
    $ver = $stmt->fetchColumn() ?: '';
} catch (Exception $e) {}

// Gabungkan hash + version — jika salah satu berubah, notif muncul
echo json_encode(['v' => $hash . ':' . $ver]);
