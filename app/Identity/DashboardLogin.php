<?php
declare(strict_types=1);

/** Caption: password dan passkey memakai izin, akses jaringan, dan bentuk sesi Dashboard yang sama. */
function dashboardLoginResponse(PDO $pdo, array $user): array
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
    if (!$permanentLanSession) {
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

    return [
        'token' => $token,
        'user' => $identity + ['bank' => $bank, 'internet_access' => $internetAccess],
        'name' => $identity['name'],
        'username' => $identity['username'],
        'permissions' => $permissions,
    ];
}
