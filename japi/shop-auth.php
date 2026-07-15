<?php
ob_start();
require_once __DIR__ . '/shop-lib.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

$method = $_SERVER['REQUEST_METHOD'];
$shop = getShopDB();
if (!$shop) shopJsonErr('Database shop belum tersedia', 500);

function shopUniqueDashboardUsername(PDO $shop, string $username, int $ignoreId = 0): string {
    $base = shopSlugify($username);
    if ($base === '') $base = 'dashboard-admin';
    $candidate = $base;
    $i = 2;
    while (true) {
        $sql = "SELECT id FROM accounts WHERE username=?";
        $vals = [$candidate];
        if ($ignoreId > 0) {
            $sql .= " AND id != ?";
            $vals[] = $ignoreId;
        }
        $stmt = $shop->prepare($sql . " LIMIT 1");
        $stmt->execute($vals);
        if (!$stmt->fetchColumn()) return $candidate;
        $candidate = $base . '-admin' . ($i > 2 ? '-' . $i : '');
        $i++;
    }
}

function shopMakeDashboardJwt(array $user): string {
    $perms = json_decode((string)($user['permissions'] ?? '[]'), true) ?: [];
    $payload = [
        'id' => (int)$user['id'],
        'name' => (string)($user['name'] ?? ''),
        'username' => (string)($user['username'] ?? ''),
        'permissions' => $perms,
        'role' => 'ADMIN',
        'exp' => time() + (8 * 3600),
    ];
    $header = shopBase64Url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $body = shopBase64Url(json_encode($payload, JSON_UNESCAPED_UNICODE));
    $sig = shopBase64Url(hash_hmac('sha256', $header . '.' . $body, JWT_SECRET, true));
    return $header . '.' . $body . '.' . $sig;
}

function shopDashboardAdminUserForAccount(array $account): ?array {
    $dashboardUserId = (int)($account['dashboard_user_id'] ?? 0);
    if (!$dashboardUserId) return null;
    $dashboard = getDB();
    $stmt = $dashboard->prepare("SELECT * FROM DashboardUsers WHERE id=? LIMIT 1");
    $stmt->execute([$dashboardUserId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) return null;
    $perms = json_decode((string)($user['permissions'] ?? '[]'), true) ?: [];
    return in_array('job_admin', $perms, true) ? $user : null;
}

function shopDashboardAdminAccount(PDO $shop, string $username, string $password): ?array {
    $dashboard = getDB();
    $stmt = $dashboard->prepare("SELECT * FROM DashboardUsers WHERE username=? LIMIT 1");
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || !password_verify($password, (string)$user['password_hash'])) return null;

    $perms = json_decode((string)($user['permissions'] ?? '[]'), true) ?: [];
    if (!in_array('job_admin', $perms, true)) return null;

    $dashboardUserId = (int)$user['id'];
    $stmt = $shop->prepare("SELECT * FROM accounts WHERE dashboard_user_id=? LIMIT 1");
    $stmt->execute([$dashboardUserId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($account) {
        $shopUsername = shopUniqueDashboardUsername($shop, (string)$user['username'], (int)$account['id']);
        $shop->prepare("UPDATE accounts
            SET name=?, username=?, password_hash=?, status='active', last_login_at=NOW(), updated_at=NOW()
            WHERE id=?")
            ->execute([
                (string)($user['name'] ?: $user['username']),
                $shopUsername,
                (string)$user['password_hash'],
                (int)$account['id'],
            ]);
        $stmt = $shop->prepare("SELECT * FROM accounts WHERE id=? LIMIT 1");
        $stmt->execute([(int)$account['id']]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $shopUsername = shopUniqueDashboardUsername($shop, (string)$user['username']);
    $shop->prepare("INSERT INTO accounts (dashboard_user_id, name, username, password_hash, status, last_login_at)
        VALUES (?,?,?,?, 'active', NOW())")
        ->execute([
            $dashboardUserId,
            (string)($user['name'] ?: $user['username']),
            $shopUsername,
            (string)$user['password_hash'],
        ]);

    $stmt = $shop->prepare("SELECT * FROM accounts WHERE id=? LIMIT 1");
    $stmt->execute([(int)$shop->lastInsertId()]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $username = trim((string)($body['username'] ?? ''));
    $password = (string)($body['password'] ?? '');
    if ($username === '' || $password === '') shopJsonErr('Username dan password wajib diisi');

    $stmt = $shop->prepare("SELECT * FROM accounts WHERE username=? AND status='active' LIMIT 1");
    $stmt->execute([$username]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);
    $adminUserForMatchedAccount = $account ? shopDashboardAdminUserForAccount($account) : null;
    $needsFallback = false;
    if ($adminUserForMatchedAccount && !password_verify($password, (string)$adminUserForMatchedAccount['password_hash'])) {
        $needsFallback = true;
    } elseif ($adminUserForMatchedAccount && password_verify($password, (string)$adminUserForMatchedAccount['password_hash'])) {
        $shop->prepare("UPDATE accounts SET password_hash=?, updated_at=NOW() WHERE id=?")
            ->execute([(string)$adminUserForMatchedAccount['password_hash'], (int)$account['id']]);
    } elseif (!$account || !password_verify($password, (string)$account['password_hash'])) {
        $needsFallback = true;
    }
    if ($needsFallback) {
        $account = shopDashboardAdminAccount($shop, $username, $password);
        if (!$account) shopJsonErr('Username atau password salah', 401);
    }

    $shop->prepare("UPDATE accounts SET last_login_at=NOW() WHERE id=?")->execute([(int)$account['id']]);
    $token = shopMakeJwt([
        'scope' => 'shop_customer',
        'account_id' => (int)$account['id'],
        'username' => $account['username'],
        'name' => $account['name'],
        'exp' => time() + (14 * 24 * 3600),
    ]);

    $adminUser = shopDashboardAdminUserForAccount($account);
    unset($account['password_hash']);
    $account['is_admin'] = $adminUser ? 1 : 0;
    $out = ['token' => $token, 'account' => $account];
    if ($adminUser) $out['admin_token'] = shopMakeDashboardJwt($adminUser);
    shopJsonOk($out);
}

if ($method === 'GET') {
    $account = shopRequireAccount();
    $adminUser = shopDashboardAdminUserForAccount($account);
    unset($account['password_hash']);
    $account['is_admin'] = $adminUser ? 1 : 0;
    $out = ['account' => $account];
    if ($adminUser) $out['admin_token'] = shopMakeDashboardJwt($adminUser);
    shopJsonOk($out);
}

shopJsonErr('Method not allowed', 405);
