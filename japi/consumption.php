<?php
/**
 * Caption konsumsi: proxy admin menyembunyikan API key mesin dan membatasi semua
 * operasi pengeluaran konsumsi pada kontrak Kerjo yang sudah ditentukan.
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function consumptionError(string $message, int $status = 400): void {
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

function consumptionJwt(string $token): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    $signature = base64_decode(strtr($parts[2], '-_', '+/'), true);
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if ($signature === false || !hash_equals($expected, $signature)) return null;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return null;
    return $payload;
}

/** Caption otorisasi: hanya role job_admin asli yang dapat melihat atau membayar konsumsi. */
function consumptionRequireAdmin(PDO $pdo): array {
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $match)) {
        consumptionError('Token tidak ada', 401);
    }
    $jwt = consumptionJwt($match[1]);
    if (!$jwt) consumptionError('Token tidak valid', 401);
    enforceInternetAccess($pdo, $jwt);
    $permissions = $jwt['permissions'] ?? [];
    if (is_string($permissions)) $permissions = json_decode($permissions, true) ?: [];
    if (!is_array($permissions) || !in_array('job_admin', $permissions, true)) {
        consumptionError('Hanya admin yang dapat mengelola konsumsi', 403);
    }
    return $jwt;
}

/** Kunci khusus konsumsi di luar web root. Jangan memakai kunci komisi atau menaruhnya di browser. */
function consumptionMachineKey(PDO $pdo): string {
    $key = trim((string)@file_get_contents('/etc/bcm-job-consumption.key'));
    if (!preg_match('/^[a-f0-9]{64}$/D', $key)) consumptionError('Kunci konsumsi Kerjo belum siap', 503);
    return $key;
}

function consumptionRemoteStatus(array $headers): int {
    foreach ($headers as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $header, $match)) return (int)$match[1];
    }
    return 502;
}

/** Caption proxy: path, method, dan query dipetakan eksplisit agar endpoint tidak menjadi open proxy. */
function consumptionProxy(PDO $pdo): void {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, ['GET', 'PUT', 'POST'], true)) {
        consumptionError('Method tidak didukung', 405);
    }

    $url = rtrim(KERJO_CONSUMPTION_URL, '/');
    // Kunci konsumsi hanya boleh diteruskan ke layanan lokal tanpa pengalihan.
    if ($url !== 'http://127.0.0.1:3009/api/integrations/job/consumption') consumptionError('Alamat konsumsi Kerjo tidak sesuai', 503);
    if ($method === 'POST') {
        if (($_GET['action'] ?? '') !== 'pay') consumptionError('Aksi konsumsi tidak dikenal', 404);
        $url .= '/pay';
    } elseif ($method === 'GET' && isset($_GET['historyPage'])) {
        // Caption halaman: teruskan hanya nomor halaman agar riwayat tetap berada di endpoint admin yang sama.
        $page = $_GET['historyPage'];
        if (!is_string($page) || !preg_match('/^[1-9]\d{0,8}$/D', $page)) {
            consumptionError('Halaman riwayat konsumsi tidak valid');
        }
        $url .= '?historyPage=' . $page;
    } elseif ($method === 'GET' && isset($_GET['settings'])) {
        $url .= '?settings=1';
    }

    $body = in_array($method, ['PUT', 'POST'], true) ? file_get_contents('php://input') : '';
    if (strlen((string)$body) > 12 * 1024 * 1024) consumptionError('Ukuran permintaan melebihi 12MB', 413);
    $context = stream_context_create(['http' => [
        'method' => $method,
        'timeout' => 55,
        'follow_location' => 0,
        'ignore_errors' => true,
        'header' => implode("\r\n", [
            'Accept: application/json',
            'Content-Type: application/json',
            'X-API-Key: ' . consumptionMachineKey($pdo),
        ]),
        'content' => (string)$body,
    ]]);
    $response = @file_get_contents($url, false, $context);
    $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?: []) : ($http_response_header ?? []);
    if ($response === false && !$headers) consumptionError('Layanan konsumsi Kerjo tidak dapat dihubungi', 502);

    $status = consumptionRemoteStatus($headers);
    $decoded = json_decode((string)$response, true);
    if (!is_array($decoded)) consumptionError('Respons layanan konsumsi tidak valid', 502);
    // Penolakan kunci mesin tidak membatalkan sesi login admin Job.
    if ($status === 401 || $status === 403) consumptionError('Periksa sambungan konsumsi Kerjo', 503);
    http_response_code($status);
    echo json_encode($decoded, JSON_UNESCAPED_SLASHES);
    exit;
}

$pdo = getDB(false);
consumptionRequireAdmin($pdo);
consumptionProxy($pdo);
