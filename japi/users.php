<?php
/**
 * Dashboard Users API (fully PHP — no dependency on invoice backend)
 *
 * GET    /japi/users/            → list all dashboard users (admin only)
 * POST   /japi/users/            → create new user (admin only)
 * PUT    /japi/users/?id=X       → update user (admin only, or self for profile)
 * DELETE /japi/users/?id=X       → delete user (admin only)
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg, 'message' => $msg]); exit; }

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload  = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

function requireAuth() {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
    $jwt = verifyJwt($m[1], JWT_SECRET);
    if (!$jwt) jsonErr('Token tidak valid', 401);
    return $jwt;
}

function hasPermission($jwt, array $roles) {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    foreach ($roles as $r) { if (in_array($r, $perms)) return true; }
    return false;
}

$method = $_SERVER['REQUEST_METHOD'];
$jwt    = requireAuth();
$pdo    = getDB();
enforceInternetAccess($pdo, $jwt);
$id     = (int)($_GET['id'] ?? 0);

// ─── GET: list all users ─────────────────────────────────────────────────────
if ($method === 'GET') {
    if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);
    $stmt = $pdo->query("SELECT id, name, username, permissions, created_at, updated_at FROM DashboardUsers ORDER BY id ASC");
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // Parse permissions + add role field
    foreach ($users as &$u) {
        $perms = is_string($u['permissions']) ? (json_decode($u['permissions'], true) ?: []) : ($u['permissions'] ?? []);
        $u['permissions'] = $perms;
        $u['role'] = in_array('job_admin', $perms) ? 'ADMIN' : 'EMPLOYEE';
    }
    echo json_encode($users);
    exit;
}

// ─── POST: create new user ───────────────────────────────────────────────────
if ($method === 'POST') {
    if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $name     = trim($body['name'] ?? '');
    $username = trim($body['username'] ?? '');
    $password = $body['password'] ?? '';
    $role     = $body['role'] ?? 'EMPLOYEE';
    $perms    = $body['permissions'] ?? [];

    if (!$name || !$username || !$password) jsonErr('Nama, username dan password wajib diisi');

    // Check unique username
    $ck = $pdo->prepare("SELECT id FROM DashboardUsers WHERE username = ?");
    $ck->execute([$username]);
    if ($ck->fetchColumn()) jsonErr('Username sudah dipakai');

    // Build permissions
    if (!is_array($perms)) $perms = [];
    if ($role === 'ADMIN' && !in_array('job_admin', $perms)) $perms[] = 'job_admin';

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO DashboardUsers (name, username, password_hash, permissions) VALUES (?,?,?,?)")
        ->execute([$name, $username, $hash, json_encode($perms)]);
    $newId = (int)$pdo->lastInsertId();

    // Save plain password to AdminInfo
    $pdo->prepare("INSERT INTO AdminInfo (user_id, plain_pw) VALUES (?,?) ON DUPLICATE KEY UPDATE plain_pw=VALUES(plain_pw), updated_at=NOW()")
        ->execute([$newId, $password]);

    notifySSE('users_changed', []);
    echo json_encode(['success' => true, 'id' => $newId, 'user' => [
        'id' => $newId, 'name' => $name, 'username' => $username,
        'permissions' => $perms, 'role' => $role
    ]]);
    exit;
}

// ─── PUT: update user ────────────────────────────────────────────────────────
if ($method === 'PUT') {
    if (!$id) jsonErr('id wajib ada');
    $isSelf  = ($id === (int)($jwt['id'] ?? 0));
    $isAdmin = hasPermission($jwt, ['job_admin']);
    if (!$isAdmin && !$isSelf) jsonErr('Akses ditolak', 403);

    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    // Check user exists
    $stmt = $pdo->prepare("SELECT * FROM DashboardUsers WHERE id = ?");
    $stmt->execute([$id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) jsonErr('User tidak ditemukan', 404);

    $sets = []; $vals = [];

    if (isset($body['name'])) {
        $sets[] = 'name = ?'; $vals[] = trim($body['name']);
    }
    if (isset($body['username'])) {
        $newUsername = trim($body['username']);
        // Check unique
        $ck = $pdo->prepare("SELECT id FROM DashboardUsers WHERE username = ? AND id != ?");
        $ck->execute([$newUsername, $id]);
        if ($ck->fetchColumn()) jsonErr('Username sudah dipakai');
        $sets[] = 'username = ?'; $vals[] = $newUsername;
    }
    if (isset($body['password']) && $body['password']) {
        // For self-edit: verify currentPassword
        if ($isSelf && !$isAdmin && isset($body['currentPassword'])) {
            if (!password_verify($body['currentPassword'], $user['password_hash'])) {
                jsonErr('Password lama salah');
            }
        }
        $sets[] = 'password_hash = ?'; $vals[] = password_hash($body['password'], PASSWORD_DEFAULT);
        // Also update AdminInfo plain_pw
        $pdo->prepare("INSERT INTO AdminInfo (user_id, plain_pw) VALUES (?,?) ON DUPLICATE KEY UPDATE plain_pw=VALUES(plain_pw), updated_at=NOW()")
            ->execute([$id, $body['password']]);
    }
    if ($isAdmin && isset($body['permissions'])) {
        $perms = is_array($body['permissions']) ? $body['permissions'] : [];
        $sets[] = 'permissions = ?'; $vals[] = json_encode($perms);
    }

    if (!$sets) jsonErr('Tidak ada field yang diupdate');

    $vals[] = $id;
    $pdo->prepare("UPDATE DashboardUsers SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);

    // Re-fetch
    $stmt->execute([$id]);
    $updated = $stmt->fetch(PDO::FETCH_ASSOC);
    $perms = is_string($updated['permissions']) ? (json_decode($updated['permissions'], true) ?: []) : ($updated['permissions'] ?? []);
    $userObj = [
        'id' => $updated['id'], 'name' => $updated['name'], 'username' => $updated['username'],
        'permissions' => $perms, 'role' => in_array('job_admin', $perms) ? 'ADMIN' : 'EMPLOYEE',
    ];

    notifySSE('users_changed', []);
    echo json_encode(['success' => true, 'user' => $userObj]);
    exit;
}

// ─── DELETE: delete user ─────────────────────────────────────────────────────
if ($method === 'DELETE') {
    if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);
    if (!$id) jsonErr('id wajib ada');
    if ($id === (int)($jwt['id'] ?? 0)) jsonErr('Tidak bisa menghapus akun sendiri');

    // Delete from AdminInfo first
    $pdo->prepare("DELETE FROM AdminInfo WHERE user_id = ?")->execute([$id]);
    // Delete user
    $pdo->prepare("DELETE FROM DashboardUsers WHERE id = ?")->execute([$id]);
    notifySSE('users_changed', []);
    echo json_encode(['success' => true]);
    exit;
}

jsonErr('Method not allowed', 405);
