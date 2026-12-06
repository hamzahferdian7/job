<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function kerjoHandoffResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
}

// Hanya klik dari portal HTTPS resmi yang dapat menukar sesi Dashboard menjadi kode.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    kerjoHandoffResponse(['error' => 'Metode tidak didukung.'], 405);
}
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://job.barokahcncmadura.my.id') {
    kerjoHandoffResponse(['error' => 'Buka pintasan dari portal Job resmi.'], 403);
}

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer ([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/iD', $auth, $parts)) {
    kerjoHandoffResponse(['error' => 'Sesi Job habis. Masuk kembali ke Dashboard Job.'], 401);
}
if (strlen(JWT_SECRET) < 32 || JWT_SECRET === 'change-me-long-random-secret') {
    kerjoHandoffResponse(['error' => 'Login Kerjo belum tersedia.'], 503);
}
$signature = hash_hmac('sha256', $parts[1] . '.' . $parts[2], JWT_SECRET, true);
$claim = json_decode(base64_decode(strtr($parts[2], '-_', '+/'), true) ?: '', true);
$id = filter_var($claim['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!hash_equals($signature, base64_decode(strtr($parts[3], '-_', '+/'), true) ?: '')
    || ($claim['aud'] ?? '') !== 'bcm-dashboard' || !$id
    || !is_int($claim['exp'] ?? null) || $claim['exp'] <= time()) {
    kerjoHandoffResponse(['error' => 'Sesi Job habis. Masuk kembali ke Dashboard Job.'], 401);
}
$permissions = $claim['permissions'] ?? [];
if (!is_array($permissions) || !in_array('job_admin', $permissions, true)) {
    kerjoHandoffResponse(['error' => 'Pintasan ini khusus Super Admin Job.'], 403);
}

try {
    // Izin akun dibaca ulang agar token lama tidak berlaku setelah akses admin dicabut.
    $pdo = getDB(false);
    $stmt = $pdo->prepare('SELECT username, permissions FROM DashboardUsers WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch();
    $currentPermissions = json_decode($user['permissions'] ?? '[]', true);
    if (!is_array($currentPermissions) || !in_array('job_admin', $currentPermissions, true)) {
        kerjoHandoffResponse(['error' => 'Pintasan ini khusus Super Admin Job.'], 403);
    }
    enforceInternetAccess($pdo, $claim);

    // Hanya hash kode disimpan di folder privat bersama Kerjo. Kode berlaku maksimal satu menit.
    $directory = dirname(__DIR__, 2) . '/.bcm-kerjo-commission-handoffs';
    $now = time();
    foreach (glob($directory . '/*.grant') ?: [] as $old) {
        if (@filemtime($old) < $now - 120) @unlink($old);
    }
    $code = bin2hex(random_bytes(32));
    $file = $directory . '/' . hash('sha256', $code) . '.grant';
    $payload = json_encode(['username' => $user['username'], 'expires' => min($claim['exp'], $now + 60)], JSON_THROW_ON_ERROR);
    $mask = umask(0007);
    try {
        $written = file_put_contents($file, $payload, LOCK_EX);
    } finally {
        umask($mask);
    }
    if ($written !== strlen($payload)) {
        @unlink($file);
        throw new RuntimeException('Kode Kerjo gagal disimpan.');
    }
    kerjoHandoffResponse(['code' => $code]);
} catch (Throwable $error) {
    error_log('Kerjo commission handoff: ' . get_class($error));
    kerjoHandoffResponse(['error' => 'Login Kerjo belum berhasil. Coba lagi.'], 503);
}
