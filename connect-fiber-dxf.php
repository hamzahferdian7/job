<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Hubungkan file DXF nyasar ke job order (nota)
 * POST /connect-fiber-dxf.php
 * Auth: Bearer JWT (admin atau produksi)
 * Body: { dxfPath, jobId }
 *
 * - Daftarkan folder DXF ke FiberFolders (job_id → folder)
 * - Tandai dxf_path di FiberDxfAlerts supaya tidak di-spam WA lagi
 */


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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$perms   = (array)($payload['permissions'] ?? []);
$allowed = ['job_admin', 'job_produksi'];
if (!array_intersect($perms, $allowed)) jsonErr('Tidak ada izin', 403);

$body    = json_decode(file_get_contents('php://input'), true) ?: [];
$dxfPath = trim($body['dxfPath'] ?? '');
$jobId   = (int)($body['jobId'] ?? 0);

if (!$dxfPath) jsonErr('dxfPath tidak valid');
if (!$jobId)   jsonErr('jobId tidak valid');

// Keamanan: dxfPath harus ada di dalam FIBER_BASE
$realDxf = realpath($dxfPath);
if (!$realDxf || strpos($realDxf, realpath(FIBER_BASE) . '/') !== 0) {
    jsonErr('Path tidak valid atau di luar fiber base', 400);
}
if (!file_exists($realDxf)) jsonErr('File tidak ditemukan', 404);

$folderPath = dirname($realDxf);

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $payload);

// Pastikan job ada
$jobRow = $pdo->prepare("SELECT id, order_number, customer_name, status FROM JobDetails WHERE id = ? LIMIT 1");
$jobRow->execute([$jobId]);
$job = $jobRow->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job order tidak ditemukan', 404);

// ── Auto-rename + move DXF ke folder SVG yang benar ──────────────────────────
// moveDxfToJobFolder() akan:
// 1. Cari target folder dari FiberFolders (tempat SVG berada)
// 2. Jika belum ada → buat folder baru via createFiberFolder()
// 3. Rename file: tambah prefix order_number
// 4. Pindahkan file ke target folder
// 5. Update file_dxf + FiberDxfAlerts
$moveResult = moveDxfToJobFolder($pdo, $realDxf, $jobId, $job['order_number']);
$finalDxfPath = $moveResult ? $moveResult['newPath'] : $realDxf;
$finalFolder  = dirname($finalDxfPath);

// Fallback: jika move gagal, register folder DXF saat ini
if (!$moveResult) {
    // Ambil finance_name dari FiberFolders yang sudah ada, fallback 'produksi'
    $financeName = 'produksi';
    try {
        $fn = $pdo->prepare("SELECT finance_name FROM FiberFolders WHERE job_id = ? OR folder_path = ? LIMIT 1");
        $fn->execute([$jobId, $folderPath]);
        $financeName = $fn->fetchColumn() ?: 'produksi';
    } catch (PDOException $e) {}

    // Daftarkan / update FiberFolders
    try {
        $pdo->prepare(
            "INSERT INTO FiberFolders (job_id, folder_path, finance_name, customer_phone)
             VALUES (?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE job_id = VALUES(job_id), finance_name = VALUES(finance_name)"
        )->execute([$jobId, $folderPath, $financeName]);
    } catch (PDOException $e) {
        jsonErr('Gagal simpan FiberFolders: ' . $e->getMessage(), 500);
    }

    // Update file_dxf di JobDetails
    try {
        $pdo->prepare("UPDATE JobDetails SET file_dxf = ? WHERE id = ? AND (file_dxf IS NULL OR file_dxf = '')")
            ->execute([$folderPath, $jobId]);
    } catch (PDOException $e) { /* lanjut */ }
}

// Tandai file DXF (path baru) supaya tidak dinotifikasi lagi
try {
    $pdo->prepare("INSERT IGNORE INTO FiberDxfAlerts (dxf_path) VALUES (?)")->execute([$finalDxfPath]);
    // Jika file dipindahkan, tandai path lama juga
    if ($moveResult && $moveResult['moved'] && $finalDxfPath !== $realDxf) {
        $pdo->prepare("INSERT IGNORE INTO FiberDxfAlerts (dxf_path) VALUES (?)")->execute([$realDxf]);
    }
} catch (PDOException $e) { /* lanjut */ }

// Update client_name di JobQueue.Jobs agar CNC job tidak muncul di "nyasar" lagi
try {
    $jqPdo = getJobQueueDB();
    $jqPdo->prepare(
        "UPDATE Jobs SET client_name = ? WHERE client_name IS NULL
         AND (filepath LIKE ? OR filepath LIKE ?)"
    )->execute([
        $job['customer_name'],
        '%' . basename($finalFolder) . '%',
        '%' . str_replace('/home/barokah/fiber/', '', $finalFolder) . '%',
    ]);
} catch (Exception $e) { /* JobQueue tidak wajib */ }

notifySSE('fiber_changed', [
    'action'  => 'connected',
    'jobId'   => $jobId,
    'path'    => $finalDxfPath,
    'oldPath' => $realDxf,
]);

// Auto-advance: SVG_TO_DXF → ANTRI_CUTTING saat DXF terhubung
$statusChanged = false;
if ($job['status'] === 'SVG_TO_DXF') {
    $upd = $pdo->prepare("UPDATE JobDetails SET status='ANTRI_CUTTING', updatedAt=NOW() WHERE id=? AND status='SVG_TO_DXF'");
    $upd->execute([$jobId]);
    if ($upd->rowCount() > 0) {
        $statusChanged = true;
        $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt) VALUES (?,?,?,?,?,NOW())")
            ->execute([$jobId, 'SVG_TO_DXF', 'ANTRI_CUTTING', 'system', 'DXF terhubung → otomatis Antri Cutting']);
        notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'ANTRI_CUTTING']);
        shopNotifyWaGroupForJob($pdo, $jobId, 'status', [
            'from_status' => 'SVG_TO_DXF',
            'to_status' => 'ANTRI_CUTTING',
            'actor' => $payload['name'] ?? $payload['username'] ?? 'system',
            'note' => 'DXF terhubung otomatis Antri Cutting',
        ]);
    }
}

jsonOk([
    'jobId'       => $jobId,
    'orderNumber' => $job['order_number'],
    'folderPath'  => $finalFolder,
    'dxfPath'     => $finalDxfPath,
    'moved'       => $moveResult ? $moveResult['moved'] : false,
    'renamed'     => $moveResult ? $moveResult['renamed'] : false,
    'statusChanged' => $statusChanged,
]);
