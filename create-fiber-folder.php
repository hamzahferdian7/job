<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Buat folder fiber untuk job order baru
 * POST /create-fiber-folder.php
 * Auth: Bearer JWT
 * Body: { jobId, financeName, customerName, customerAddress, customerPhone }
 *
 * Struktur folder:
 *   /home/barokah/fiber/SYSTEM JOB DASHBOARD/(financeName)/(customerName-address)/(Bulan Tahun)/
 *
 * Jika nomor telepon sama → pakai folder pelanggan yang sudah ada di sales yang sama
 *   (hanya level pelanggan yang di-reuse, level bulan tetap baru jika beda bulan)
 */

define('SYS_ROOT',  FIBER_BASE . '/SYSTEM JOB DASHBOARD');

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data)              { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }
function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}
// Sanitasi nama folder: hapus karakter tidak aman untuk filesystem Linux
function safeFolderName($str) {
    $str = preg_replace('/[\/\\\\\0\x01-\x1f]/', '', trim($str));
    $str = preg_replace('/\s+/', ' ', $str);
    return mb_substr($str, 0, 100) ?: 'unknown';
}
// Nama bulan Indonesia
function monthId($n) {
    return ['Januari','Februari','Maret','April','Mei','Juni',
            'Juli','Agustus','September','Oktober','November','Desember'][$n - 1];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$body          = json_decode(file_get_contents('php://input'), true) ?: [];
$jobId         = (int)($body['jobId'] ?? 0);
$financeName   = trim($body['financeName'] ?? '');
$customerName  = trim($body['customerName'] ?? '');
$customerAddr  = trim($body['customerAddress'] ?? '');
$customerPhone = preg_replace('/[^0-9]/', '', $body['customerPhone'] ?? '');

if (!$jobId) jsonErr('jobId tidak valid');

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $payload);

// Data job di DB adalah sumber utama. Ini mencegah browser lama mengirim "ADMIN"
// dan menimpa folder sales yang sebenarnya menangani nota.
$jobStmt = $pdo->prepare("SELECT sales_name, customer_name, customer_address, customer_phone FROM JobDetails WHERE id = ? LIMIT 1");
$jobStmt->execute([$jobId]);
if ($jobRow = $jobStmt->fetch(PDO::FETCH_ASSOC)) {
    $financeName   = trim($jobRow['sales_name'] ?: $financeName);
    $customerName  = trim($jobRow['customer_name'] ?: $customerName);
    $customerAddr  = trim($jobRow['customer_address'] ?: $customerAddr);
    $customerPhone = preg_replace('/[^0-9]/', '', $jobRow['customer_phone'] ?: $customerPhone);
}
if (!$financeName) jsonErr('financeName tidak boleh kosong');

// Komponen path
$fnameClean    = safeFolderName($financeName);
$customerSlug  = safeFolderName($customerName . ($customerAddr ? '-' . $customerAddr : ''));
$monthYear     = monthId((int)date('n')) . ' ' . date('Y'); // e.g. "Februari 2026"
$financeDir    = SYS_ROOT . '/' . $fnameClean;
$financePrefix = rtrim(str_replace('\\', '/', $financeDir), '/') . '/';

// Cek apakah job ini sudah punya folder. Kalau masih menunjuk sales lama, buat ulang sesuai sales aktif.
$existing = $pdo->prepare("SELECT folder_path, customer_phone FROM FiberFolders WHERE job_id = ?");
$existing->execute([$jobId]);
if ($row = $existing->fetch(PDO::FETCH_ASSOC)) {
    $existingPath = $row['folder_path'] ?? '';
    $existingPhone = preg_replace('/[^0-9]/', '', (string)($row['customer_phone'] ?? ''));
    $existingNorm = rtrim(str_replace('\\', '/', $existingPath), '/') . '/';
    $phoneMatches = !$customerPhone || !$existingPhone || $existingPhone === $customerPhone;
    if (strpos($existingNorm, $financePrefix) === 0 && $phoneMatches) {
        if (!is_dir($existingPath)) {
            if (!mkdir($existingPath, 0777, true)) {
                jsonErr('Gagal membuat folder: ' . $existingPath, 500);
            }
            @chmod($existingPath, 0777);
        }
        $existingPath = rtrim($existingPath, '/');
        $pdo->prepare("UPDATE JobDetails SET file_dxf = ? WHERE id = ?")
            ->execute([$existingPath, $jobId]);
        jsonOk(['folder_path' => $existingPath, 'created' => false, 'note' => 'folder sudah ada']);
    }
}

// Level pelanggan: cek phone dedup
// Jika nomor telepon sama → pakai folder pelanggan yg sudah ada di sales yang sama
$customerLevelPath = null;
if ($customerPhone) {
    $phoneCheck = $pdo->prepare("SELECT folder_path FROM FiberFolders WHERE customer_phone = ? AND folder_path LIKE ? ORDER BY id DESC LIMIT 1");
    $phoneCheck->execute([$customerPhone, $financeDir . '/%']);
    if ($existingRow = $phoneCheck->fetch(PDO::FETCH_ASSOC)) {
        // Ambil path sampai level pelanggan (3 level dari root: SYSTEM/.../finance/customer)
        // folder_path sudah lengkap dengan /bulan/, jadi naik 1 level
        $customerLevelPath = dirname($existingRow['folder_path']);
    }
}

// Bangun path lengkap
if ($customerLevelPath) {
    // Reuse folder pelanggan yang sudah ada, tapi buat subfolder bulan baru jika perlu
    $folderPath = $customerLevelPath . '/' . $monthYear;
} else {
    $folderPath = SYS_ROOT . '/' . $fnameClean . '/' . $customerSlug . '/' . $monthYear;
}

// Pastikan folder ada di filesystem
if (!is_dir($folderPath)) {
    if (!mkdir($folderPath, 0777, true)) {
        jsonErr('Gagal membuat folder: ' . $folderPath, 500);
    }
    @chmod($folderPath, 0777); // Pastikan benar-benar 0777 meskipun ada umask
}

// Simpan ke DB
try {
    $pdo->prepare(
        "INSERT INTO FiberFolders (job_id, folder_path, finance_name, customer_phone)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE folder_path = VALUES(folder_path), finance_name = VALUES(finance_name), customer_phone = VALUES(customer_phone)"
    )->execute([$jobId, $folderPath, $fnameClean, $customerPhone ?: null]);

    // Update file_dxf di JobDetails → berisi lokasi folder DXF
    $pdo->prepare("UPDATE JobDetails SET file_dxf = ? WHERE id = ?")
        ->execute([$folderPath, $jobId]);
} catch (PDOException $e) { jsonErr('Gagal simpan ke DB: ' . $e->getMessage(), 500); }

jsonOk(['folder_path' => $folderPath, 'created' => true]);
