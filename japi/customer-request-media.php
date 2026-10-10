<?php
declare(strict_types=1);

/**
 * Media Form Pelanggan.
 *
 * Caption bisnis: endpoint ini hanya menyimpan gambar referensi permanen di
 * folder designs. Kamera realtime memakai WebRTC dan tidak mengunggah cuplikan.
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/CustomerRequest/CustomerRequestRepository.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/** Caption: seluruh error upload gambar referensi memakai JSON konsisten. */
function customerMediaError(string $message, int $status = 400): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Caption: IP hanya dipakai sebagai input HMAC untuk rate limit dan tidak pernah ditulis mentah. */
function customerMediaFingerprint(): string
{
    $ip = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    return CustomerRequestRepository::fingerprint($ip, (string)($_SERVER['HTTP_USER_AGENT'] ?? ''), JWT_SECRET);
}

/** Caption: upload referensi dibatasi ketat per perangkat tanpa menyimpan IP mentah. */
function customerMediaRateLimit(string $fingerprint): void
{
    $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'bcm-customer-media-rate';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return;
    $key = preg_replace('/[^a-f0-9]/', '', strtolower($fingerprint));
    $path = $dir . DIRECTORY_SEPARATOR . 'reference-' . $key . '.json';
    $limit = 20;
    $now = time();
    $handle = @fopen($path, 'c+');
    if (!$handle) return;
    try {
        if (!flock($handle, LOCK_EX)) return;
        $state = json_decode((string)stream_get_contents($handle), true);
        if (!is_array($state) || $now - (int)($state['started_at'] ?? 0) >= 600) $state = ['started_at' => $now, 'count' => 0];
        if ((int)$state['count'] >= $limit) customerMediaError('Terlalu banyak upload. Tunggu beberapa menit lalu coba lagi.', 429);
        $state['count'] = (int)$state['count'] + 1;
        ftruncate($handle, 0); rewind($handle); fwrite($handle, json_encode($state)); fflush($handle);
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** Caption: ekstensi ditentukan dari MIME hasil finfo, bukan nama file kiriman browser. */
function customerMediaImage(): array
{
    if (empty($_FILES['image']) || ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        customerMediaError('Gambar tidak ditemukan.');
    }
    $file = $_FILES['image'];
    $limit = 12 * 1024 * 1024;
    if ((int)($file['size'] ?? 0) <= 0 || (int)$file['size'] > $limit) customerMediaError('Ukuran gambar tidak diizinkan.', 413);
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file((string)$file['tmp_name']);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($allowed[$mime])) customerMediaError('Format gambar tidak didukung.');
    $size = @getimagesize((string)$file['tmp_name']);
    if (!$size || (int)$size[0] < 1 || (int)$size[1] < 1 || (int)$size[0] > 12000 || (int)$size[1] > 12000) {
        customerMediaError('Dimensi gambar tidak valid.');
    }
    return [$file, $mime, $allowed[$mime]];
}

try {
    $pdo = getDB();
    $repo = new CustomerRequestRepository($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method !== 'POST') customerMediaError('Method not allowed.', 405);
    $token = strtolower(trim((string)($_GET['token'] ?? '')));
    $kind = strtolower(trim((string)($_GET['kind'] ?? 'reference')));
    if ($kind !== 'reference') customerMediaError('Endpoint media hanya menerima gambar referensi.', 422);
    $fingerprint = customerMediaFingerprint();
    CustomerRequestRepository::assertPublicTokenAttemptAllowed($fingerprint);
    $link = $repo->publicLink($token);
    if (!$link) {
        CustomerRequestRepository::recordInvalidPublicTokenAttempt($fingerprint);
        customerMediaError('Tautan formulir tidak valid atau sudah diganti.', 404);
    }
    $options = CustomerRequestRepository::normalizeFormOptions($link['form_options'] ?? null);
    if (!$options['gambar_referensi']) customerMediaError('Gambar referensi tidak diaktifkan untuk link ini.', 403);
    customerMediaRateLimit($fingerprint);
    [$file, $mime, $extension] = customerMediaImage();
    $storageRoot = dirname(__DIR__) . '/designs/customer-requests';
    if (!is_dir($storageRoot) || !is_writable($storageRoot)) {
        customerMediaError('Folder penyimpanan foto belum siap. Hubungi admin.', 500);
    }
    $directory = $storageRoot . '/' . (int)$link['id'];
    if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) customerMediaError('Folder gambar referensi belum siap.', 500);
    $filename = 'ref-' . date('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
    $destination = $directory . '/' . $filename;
    if (!move_uploaded_file((string)$file['tmp_name'], $destination)) customerMediaError('Gagal menyimpan gambar referensi.', 500);
    @chmod($destination, 0644);
    jobStampImageTimestamp($destination, 'Referensi Form Pelanggan');
    clearstatcache(true, $destination);
    if (!is_file($destination) || (int)filesize($destination) <= 0) {
        @unlink($destination);
        customerMediaError('Foto gagal diverifikasi setelah disimpan.', 500);
    }
    echo json_encode(['success' => true, 'path' => '/designs/customer-requests/' . (int)$link['id'] . '/' . $filename], JSON_UNESCAPED_SLASHES);
} catch (CustomerRequestException $e) {
    customerMediaError($e->getMessage(), $e->getCode() >= 400 ? (int)$e->getCode() : 500);
} catch (Throwable $e) {
    error_log('[customer-request-media] ' . $e->getMessage());
    customerMediaError('Media Form Pelanggan sedang bermasalah.', 500);
}
