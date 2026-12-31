<?php
declare(strict_types=1);

/** Caption: password dan passkey memakai izin, akses jaringan, dan bentuk sesi Dashboard yang sama. */
function dashboardLoginResponse(PDO $pdo, array $user, bool $renewal = false): array
{
    $permissions = json_decode($user['permissions'] ?? '[]', true) ?: [];
    $isAdmin = in_array('job_admin', $permissions, true);
    $identity = [
        'id' => $user['id'],
        'name' => $user['name'],
        'username' => $user['username'],
        'permissions' => $permissions,
        'role' => $isAdmin ? 'ADMIN' : ($permissions[0] ?? 'user'),
    ];
    $internetAccess = checkInternetAccess($pdo, $identity);

    // Token portal lain berbagi kunci lama, jadi kelola passkey hanya menerima sesi Dashboard.
    $payload = $identity + ['aud' => 'bcm-dashboard'];
    $permanentLanSession = false;
    if (!$isAdmin) {
        $setting = $pdo->prepare('SELECT value FROM Settings WHERE `key` = ?');
        $setting->execute(["internet_user_{$user['id']}"]);
        $permanentLanSession = $setting->fetchColumn() === '0';
    }
    // TV tetap memakai token akses terbatas walaupun tersambung ke WiFi bengkel.
    $tv = dashboardTvDevice() && $internetAccess;
    if (!$permanentLanSession || $tv) {
        $payload['exp'] = time() + 8 * 3600;
    }

    $encode = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $message = $encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])) . '.' . $encode(json_encode($payload));
    $token = $message . '.' . $encode(hash_hmac('sha256', $message, JWT_SECRET, true));

    $bank = null;
    try {
        $bank = findSalesBankInfo($pdo, $identity['name'] ?? '') ?: findSalesBankInfo($pdo, $identity['username'] ?? '');
    } catch (Exception $exception) {
        // Akun lama mungkin belum punya kolom rekening. Login tetap dapat berjalan.
    }

    // Hanya login yang baru diverifikasi dapat membuat kunci TV.
    $extra = [];
    if ($tv && !$renewal) {
        $extra['tv_key'] = dashboardCreateTvKey($user);
    }
    return $extra + [
        'token' => $token,
        'user' => $identity + ['bank' => $bank, 'internet_access' => $internetAccess],
        'name' => $identity['name'],
        'username' => $identity['username'],
        'permissions' => $permissions,
    ];
}

/** Caption: mode tampilan ?tv=1 saja tidak mengaktifkan sesi persisten. */
function dashboardTvDevice(): bool
{
    return (bool)preg_match('/(mitv\b|smart[ -]?tv|android[ -]?tv|google[ -]?tv|tizen(?!.*mobile)|web[o0]s|netcast|hbbtv|roku|bravia|viera|\baft[a-z0-9]+|crkey|chromecast|appletv|tvos|philips ?tv)/i', $_SERVER['HTTP_USER_AGENT'] ?? '');
}

/** Caption: perubahan akun membatalkan pembaruan tanpa menyimpan sandi atau token asli. */
function dashboardTvFingerprint(array $user): string
{
    return hash_hmac('sha256', json_encode([(string)$user['id'], $user['username'], $user['password_hash'], $user['permissions']], JSON_THROW_ON_ERROR), JWT_SECRET);
}

/** Caption: setiap TV punya satu berkas privat di luar root web. */
function dashboardTvPath(string $key): string
{
    return '/var/lib/bcm-job-tv/' . hash('sha256', $key);
}

function dashboardCreateTvKey(array $user): string
{
    $key = bin2hex(random_bytes(32));
    $path = dashboardTvPath($key);
    $record = json_encode(['id' => $user['id'], 'stamp' => dashboardTvFingerprint($user)], JSON_THROW_ON_ERROR);
    if (file_put_contents($path, $record, LOCK_EX) !== strlen($record) || !chmod($path, 0600)) {
        @unlink($path);
        throw new RuntimeException('Penyimpanan sesi TV tidak tersedia');
    }
    return $key;
}

/** Caption: bedakan akses dicabut dari gangguan penyimpanan agar TV dapat mencoba lagi. */
function dashboardTvSession(string $key, bool $logout): array
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $key)) return [401, []];
    $path = dashboardTvPath($key);
    if (!is_readable(dirname($path))) return [503, []];
    if (!is_file($path)) return [401, []];
    if ($logout) return unlink($path) ? [200, ['ok' => true]] : [503, []];
    if (!dashboardTvDevice()) return [403, []];
    $record = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $pdo = getDB(false);
    $query = $pdo->prepare('SELECT id, name, username, password_hash, permissions FROM DashboardUsers WHERE id = ?');
    $query->execute([$record['id']]);
    $user = $query->fetch();
    if (!$user || !hash_equals($record['stamp'], dashboardTvFingerprint($user))) {
        @unlink($path);
        return [401, []];
    }
    $response = dashboardLoginResponse($pdo, $user, true);
    if (!$response['user']['internet_access']) return [403, ['error' => 'internet_blocked']];
    return [200, $response];
}
