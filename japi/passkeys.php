<?php
declare(strict_types=1);

use App\Identity\DashboardPasskeys;
use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Identity/DashboardLogin.php';
require_once dirname(__DIR__) . '/app/Identity/DashboardPasskeys.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** Caption: tantangan dibuat per browser dan dihapus sebelum verifikasi agar tidak bisa dipakai ulang. */
function passkeyChallenge(string $purpose, string|array|null $start = null): string|array|null
{
    session_name('__Host-bcm-passkey');
    session_cache_limiter('');
    if (!session_start([
        'use_strict_mode' => 1, 'use_only_cookies' => 1, 'use_trans_sid' => 0,
        'cookie_secure' => 1, 'cookie_httponly' => 1, 'cookie_samesite' => 'Strict',
        'cookie_path' => '/', 'cookie_domain' => '',
    ])) {
        throw new RuntimeException('Sesi challenge tidak dapat dibuka.');
    }
    $previous = $_SESSION[$purpose] ?? [];
    unset($_SESSION[$purpose]);
    if ($start !== null) {
        $_SESSION[$purpose] = ['value' => $start, 'expires' => time() + 120];
    }
    if (!session_write_close()) {
        throw new RuntimeException('Sesi challenge tidak dapat ditulis.');
    }
    return ($previous['expires'] ?? 0) > time() ? $previous['value'] : null;
}

/** Caption: JWT sesi membatasi pengelolaan passkey ke akun yang sedang masuk. */
function passkeySessionUserId(): int
{
    $error = new DomainException('Sesi habis. Masuk kembali untuk mengelola passkey.', 401);
    if (!preg_match('/^Bearer ([A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)$/iD', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $match)) {
        throw $error;
    }
    [$header, $payload, $signature] = explode('.', $match[1]);
    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$payload", JWT_SECRET, true)), '+/', '-_'), '=');
    if (!hash_equals($expected, $signature)) {
        throw $error;
    }
    $jwt = json_decode(base64_decode(strtr($payload, '-_', '+/'), true) ?: '', true);
    $id = filter_var($jwt['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id || (isset($jwt['exp']) && $jwt['exp'] <= time())) {
        throw $error;
    }
    if (($jwt['aud'] ?? '') !== 'bcm-dashboard') {
        throw new DomainException('Keluar lalu masuk lagi melalui Dashboard untuk mengelola passkey.', 403);
    }
    return $id;
}

/** Caption: respons operasional tidak membocorkan isi assertion, password, atau detail SQL. */
function passkeyJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

/** Caption: dependensi atau kunci yang belum siap membuat password tetap menjadi jalur masuk. */
function passkeyLoadVerifier(string $autoload): void
{
    if (!is_readable($autoload) || strlen(JWT_SECRET) < 32 || JWT_SECRET === 'change-me-long-random-secret') {
        throw new RuntimeException('Dependensi atau kunci sesi passkey belum siap.');
    }
    require_once $autoload;
    if (!class_exists(WebAuthn::class)) {
        throw new RuntimeException('Verifier WebAuthn belum terpasang.');
    }
}

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$party = DashboardPasskeys::relyingParty($jobCfg('JOB_PASSKEY_ORIGIN'));
$enabled = $party && $party['authority'] === strtolower($_SERVER['HTTP_HOST'] ?? '');
// Paket upstream memuat demo PHP, jadi dependensi diletakkan di luar document root.
$autoload = dirname(__DIR__, 2) . '/.bcm-dashboard-vendor/autoload.php';

try {
    if ($method === 'GET' && $action === 'status') {
        if ($enabled) {
            passkeyLoadVerifier($autoload);
            getDB(false)->query('SELECT id FROM DashboardPasskeys LIMIT 0');
        }
        passkeyJson(['enabled' => (bool)$enabled]);
    }
    if ($method !== 'POST') {
        throw new DomainException('Metode tidak didukung.', 405);
    }
    if (!$enabled || ($_SERVER['HTTP_ORIGIN'] ?? '') !== $party['origin']) {
        throw new DomainException('Passkey tersedia di alamat HTTPS resmi Dashboard.', 403);
    }
    if (!is_string($action) || !in_array($action, ['login-begin', 'login-finish', 'register-begin', 'register-finish', 'list', 'revoke'], true)) {
        throw new DomainException('Aksi passkey tidak dikenal.', 404);
    }
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    $raw = file_get_contents('php://input', false, null, 0, 32769);
    $body = $type === 'application/json' && is_string($raw) && strlen($raw) <= 32768 ? json_decode($raw, true) : null;
    if (!is_array($body)) {
        throw new DomainException('Permintaan passkey tidak valid.', 400);
    }
    passkeyLoadVerifier($autoload);
    $pdo = getDB(false);
    $service = new DashboardPasskeys($pdo, $party['origin'], $party['rpId'], JWT_SECRET);

    if ($action === 'login-begin') {
        [$options, $challenge] = $service->beginLogin();
        passkeyChallenge('login', $challenge);
        passkeyJson(['publicKey' => $options]);
    }
    if ($action === 'login-finish') {
        $challenge = passkeyChallenge('login');
        if (!is_string($challenge)) {
            throw new DomainException('Waktu verifikasi habis. Coba masuk lagi.', 409);
        }
        $user = $service->finishLogin($challenge, $body);
        passkeyJson(dashboardLoginResponse($pdo, $user));
    }

    $user = $service->account(passkeySessionUserId());
    enforceInternetAccess($pdo, ['id' => $user['id'], 'permissions' => $user['permissions']]);
    switch ($action) {
        case 'list':
            passkeyJson(['passkeys' => $service->list($user)]);
        case 'register-begin':
            [$options, $state] = $service->beginRegistration($user, $body);
            passkeyChallenge('register', $state);
            passkeyJson(['publicKey' => $options]);
        case 'register-finish':
            $state = passkeyChallenge('register');
            if (!is_array($state)) {
                throw new DomainException('Waktu pendaftaran habis. Coba tambah passkey lagi.', 409);
            }
            $service->finishRegistration($user, $state, $body);
            passkeyJson(['passkeys' => $service->list($service->account((int)$user['id']))]);
        case 'revoke':
            $service->revoke($user, $body);
            passkeyJson(['passkeys' => $service->list($service->account((int)$user['id']))]);
    }
} catch (WebAuthnException $exception) {
    error_log('[dashboard-passkey] verifikasi ' . $action . ' ditolak, kode ' . $exception->getCode());
    passkeyJson(['error' => $action === 'login-finish'
        ? 'Passkey tidak bisa dipakai. Coba lagi atau masuk dengan password.'
        : 'Perangkat tidak dapat mendaftarkan passkey. Coba lagi.'], 422);
} catch (DomainException $exception) {
    passkeyJson(['error' => $exception->getMessage()], $exception->getCode());
} catch (Throwable $exception) {
    error_log('[dashboard-passkey] layanan gagal: ' . get_class($exception) . ' (' . $exception->getCode() . ')');
    passkeyJson(['error' => 'Layanan passkey sedang tidak tersedia. Gunakan password untuk masuk.'], 503);
}
