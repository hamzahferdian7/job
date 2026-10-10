<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Import file DXF dari tim produksi → simpan ke folder fiber → status ANTRI_CUTTING
 * POST /import-dxf.php  (multipart/form-data)
 * Auth: Bearer JWT (job_produksi atau job_admin)
 * Body: jobId (int), dxfFile (file .dxf)
 *
 * Flow:
 *   1. Validasi JWT & file
 *   2. Cari folder fiber job ini (FiberFolders) — buat jika belum ada
 *   3. Simpan DXF ke folder
 *   4. Update status JobDetails → ANTRI_CUTTING
 *   5. Tandai di FiberDxfAlerts (bukan nyasar)
 */

define('SYS_ROOT',   FIBER_BASE . '/SYSTEM JOB DASHBOARD');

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
function safeFolderName($str) {
    $str = preg_replace('/[\/\\\\\0\x01-\x1f]/', '', trim($str));
    $str = preg_replace('/\s+/', ' ', $str);
    return mb_substr($str, 0, 100) ?: 'unknown';
}
function monthId($n) {
    return ['Januari','Februari','Maret','April','Mei','Juni',
            'Juli','Agustus','September','Oktober','November','Desember'][$n - 1];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$perms = (array)($payload['permissions'] ?? []);
if (!array_intersect($perms, ['job_admin', 'job_produksi'])) jsonErr('Tidak ada izin', 403);

$jobId = (int)($_POST['jobId'] ?? 0);
if (!$jobId) jsonErr('jobId tidak valid');

// Validasi file upload
if (empty($_FILES['dxfFile']) || $_FILES['dxfFile']['error'] !== UPLOAD_ERR_OK) {
    $errMap = [
        UPLOAD_ERR_INI_SIZE  => 'File terlalu besar (php.ini)',
        UPLOAD_ERR_FORM_SIZE => 'File terlalu besar',
        UPLOAD_ERR_NO_FILE   => 'Tidak ada file dipilih',
    ];
    $err = $_FILES['dxfFile']['error'] ?? UPLOAD_ERR_NO_FILE;
    jsonErr($errMap[$err] ?? 'Upload gagal (kode: ' . $err . ')');
}
$tmpFile  = $_FILES['dxfFile']['tmp_name'];
$origName = basename($_FILES['dxfFile']['name'] ?? 'file.dxf');
if (strtolower(pathinfo($origName, PATHINFO_EXTENSION)) !== 'dxf') {
    jsonErr('Hanya file .dxf yang diizinkan');
}
// Sanitasi nama file
$safeName = preg_replace('/[^A-Za-z0-9._\-]/', '_', $origName);
if (!$safeName) jsonErr('Nama file tidak valid');

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $payload);

// Ambil data job
$stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job order tidak ditemukan', 404);
if ($job['status'] !== 'SVG_TO_DXF') {
    jsonErr('Job harus dalam status Convert SVG → DXF untuk import DXF (status saat ini: ' . $job['status'] . ')');
}

// ── Cari / buat folder fiber untuk job ini ─────────────────────────────────
// Selalu lewat helper supaya folder mengikuti sales yang menangani, bukan folder lama dari nomor HP yang sama.
$folderPath = createFiberFolder(
    $pdo,
    $jobId,
    $job['sales_name'] ?: 'Produksi',
    $job['customer_name'] ?? '',
    $job['customer_address'] ?? '',
    $job['customer_phone'] ?? ''
);
if (!$folderPath || !is_dir($folderPath)) {
    jsonErr('Gagal membuat folder fiber untuk job ini');
}

// ── Simpan DXF ke folder ───────────────────────────────────────────────────
$destPath = rtrim($folderPath, '/') . '/' . $safeName;
// Jika nama sudah ada, buat nama unik
if (file_exists($destPath)) {
    $base = pathinfo($safeName, PATHINFO_FILENAME);
    $ext  = pathinfo($safeName, PATHINFO_EXTENSION);
    $n    = 1;
    do { $destPath = rtrim($folderPath, '/') . '/' . $base . '_' . $n++ . '.' . $ext; }
    while (file_exists($destPath));
}

if (!move_uploaded_file($tmpFile, $destPath)) jsonErr('Gagal menyimpan file DXF ke folder');
@chmod($destPath, 0666);

// ── Tandai bukan nyasar (FiberDxfAlerts) ──────────────────────────────────
try {
    $pdo->prepare("INSERT IGNORE INTO FiberDxfAlerts (dxf_path) VALUES (?)")->execute([$destPath]);
} catch (PDOException $e) { /* non-fatal */ }

// ── Update status → ANTRI_CUTTING + simpan file_dxf ──────────────────────
try {
    $pdo->prepare("UPDATE JobDetails SET status='ANTRI_CUTTING', file_dxf=?, updatedAt=NOW() WHERE id=?")
        ->execute([$destPath, $jobId]);
    notifySSE('fiber_changed', ['action' => 'imported', 'jobId' => $jobId, 'path' => $destPath]);
    notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'ANTRI_CUTTING']);
    enqueueJobIntegrationSync($pdo, $jobId, true, false);
    shopNotifyWaGroupForJob($pdo, $jobId, 'status', [
        'from_status' => $job['status'],
        'to_status' => 'ANTRI_CUTTING',
        'actor' => $payload['name'] ?? $payload['username'] ?? 'system',
        'note' => 'DXF diimport produksi: ' . $safeName,
    ]);
} catch (PDOException $e) {
    jsonErr('File DXF tersimpan tapi status gagal diperbarui: ' . $e->getMessage(), 500);
}

jsonOk([
    'message'    => 'DXF berhasil diimport. Status → Antri Cutting.',
    'filename'   => basename($destPath),
    'folderPath' => $folderPath,
    'destPath'   => $destPath,
]);
