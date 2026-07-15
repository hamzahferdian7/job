<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Pemulihan password admin tersembunyi — dua langkah:
 *
 * Step 1  POST {step:1, dob}            → {usernames:[...]}   (tampilkan username admin)
 * Step 2  POST {step:2, username, dob}  → {new_password}      (reset + kembalikan password baru)
 *
 * DOB diverifikasi di setiap langkah. Tidak ada auth JWT — endpoint ini
 * hanya berguna jika pemilik sudah tahu kode DOB-nya sendiri.
 */

define('OWNER_DOB', '071100');   // 07 November 2000

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data)              { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$body = json_decode(file_get_contents('php://input'), true) ?: [];
$step = (int)($body['step'] ?? 0);
$dob  = preg_replace('/\D/', '', trim($body['dob'] ?? ''));

if (!$dob)  jsonErr('Kode wajib diisi');
if (!hash_equals(OWNER_DOB, $dob)) jsonErr('Kode tidak sesuai', 403);

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }

// ── Step 1: tampilkan username admin ──────────────────────────────────────────
if ($step === 1) {
    $rows = $pdo->query("SELECT username FROM DashboardUsers WHERE JSON_CONTAINS(permissions, '\"job_admin\"') ORDER BY id")
                ->fetchAll(PDO::FETCH_COLUMN);
    jsonOk(['usernames' => $rows]);
}

// ── Step 2: reset password ────────────────────────────────────────────────────
if ($step === 2) {
    $username = trim($body['username'] ?? '');
    if (!$username) jsonErr('Username wajib diisi');

    $stmt = $pdo->prepare("SELECT id FROM DashboardUsers WHERE username = ? AND JSON_CONTAINS(permissions, '\"job_admin\"') LIMIT 1");
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) jsonErr('Username admin tidak ditemukan', 404);

    // Generate password acak 8 karakter (tanpa karakter ambigu)
    $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $newPw = '';
    for ($i = 0; $i < 8; $i++) $newPw .= $chars[random_int(0, strlen($chars) - 1)];

    // Hash bcrypt
    $hash = password_hash($newPw, PASSWORD_BCRYPT);
    $pdo->prepare("UPDATE DashboardUsers SET password_hash = ?, updated_at = NOW() WHERE id = ?")
        ->execute([$hash, $user['id']]);

    // Simpan plain text untuk tombol 🔑 di Kelola User
    $pdo->prepare("INSERT INTO AdminInfo (user_id, plain_pw, updated_at) VALUES (?,?,NOW())
                   ON DUPLICATE KEY UPDATE plain_pw = VALUES(plain_pw), updated_at = NOW()")
        ->execute([$user['id'], $newPw]);

    jsonOk(['new_password' => $newPw]);
}

jsonErr('Step tidak valid', 400);
