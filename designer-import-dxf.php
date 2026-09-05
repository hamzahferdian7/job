<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Import DXF dari portal desainer (in-house designer)
 * POST /designer-import-dxf.php  (multipart/form-data)
 * Auth: Bearer <designer JWT> — harus punya can_import_dxf=1
 * Body: jobId (int), dxfFiles[] (file .dxf, bisa multiple)
 *
 * Flow:
 *   1. Validasi JWT & can_import_dxf
 *   2. Validasi file DXF (bisa multi-part)
 *   3. Cari/buat folder fiber
 *   4. Simpan semua DXF ke folder
 *   5. Update status → ANTRI_CUTTING
 */

define('SYS_ROOT', FIBER_BASE . '/SYSTEM JOB DASHBOARD');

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

// Auth: designer JWT
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

// Harus desainer dengan can_import_dxf
$isDesigner = ($payload['role'] ?? '') === 'desainer';
$perms      = (array)($payload['permissions'] ?? []);
$isAdmin    = in_array('job_admin', $perms);
if (!$isDesigner && !$isAdmin) jsonErr('Akses ditolak', 403);

// GET: list existing DXF files for a job
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $jobId = (int)($_GET['jobId'] ?? 0);
    if (!$jobId) jsonErr('jobId tidak valid');
    try {
        $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (PDOException $e) { jsonErr('DB error', 500); }
    enforceInternetAccess($pdo, $payload);
    $ffStmt = $pdo->prepare("SELECT folder_path FROM FiberFolders WHERE job_id = ? LIMIT 1");
    $ffStmt->execute([$jobId]);
    $folderPath = $ffStmt->fetchColumn();
    $dxfList = [];
    if ($folderPath && is_dir($folderPath)) {
        $archivedStmt = $pdo->prepare("SELECT dxf_path FROM FiberDxfAlerts WHERE archived = 1 AND dxf_path LIKE ?");
        $archivedStmt->execute([rtrim($folderPath, '/') . '/%']);
        $archivedPaths = array_flip($archivedStmt->fetchAll(PDO::FETCH_COLUMN));
        foreach (scandir($folderPath) as $f) {
            $fullPath = rtrim($folderPath, '/') . '/' . $f;
            if (strtolower(pathinfo($f, PATHINFO_EXTENSION)) === 'dxf' && !isset($archivedPaths[$fullPath])) {
                $dxfList[] = [
                    'filename' => $f,
                    'path'     => $fullPath,
                ];
            }
        }
    }
    jsonOk(['files' => $dxfList, 'folderPath' => $folderPath ?: '']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);
if ($isDesigner && empty($payload['can_import_dxf'])) jsonErr('Anda tidak memiliki izin import DXF', 403);

// ── Advance-only: DXF sudah ada, langsung pindah ke ANTRI_CUTTING ──────────
if (($_GET['action'] ?? '') === 'advance') {
    $body = json_decode(file_get_contents('php://input'), true);
    $jobId = (int)($body['jobId'] ?? 0);
    if (!$jobId) jsonErr('jobId tidak valid');
    try {
        $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (PDOException $e) { jsonErr('DB error', 500); }
    enforceInternetAccess($pdo, $payload);
    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
    $stmt->execute([$jobId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) jsonErr('Job tidak ditemukan', 404);
    if ($job['status'] !== 'SVG_TO_DXF') jsonErr('Job harus dalam status Convert SVG → DXF');
    $detailState = clientDxfDetailState($job);
    if (!empty($detailState['is_client_dxf']) && empty($detailState['complete'])) {
        jsonErr('Minta admin untuk melengkapi data', 422);
    }
    // Pastikan ada DXF terhubung
    $ff = $pdo->prepare("SELECT folder_path FROM FiberFolders WHERE job_id = ? LIMIT 1");
    $ff->execute([$jobId]);
    $folderPath = $ff->fetchColumn();
    if (!$folderPath || !is_dir($folderPath)) jsonErr('Folder DXF tidak ditemukan');
    $hasDxf = false;
    foreach (scandir($folderPath) as $f) {
        if (strtolower(pathinfo($f, PATHINFO_EXTENSION)) === 'dxf') { $hasDxf = true; break; }
    }
    if (!$hasDxf) jsonErr('Tidak ada file DXF di folder');
    $pdo->prepare("UPDATE JobDetails SET status='ANTRI_CUTTING', updatedAt=NOW() WHERE id=?")->execute([$jobId]);
    $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt) VALUES (?,?,?,?,?,NOW())")
        ->execute([$jobId, 'SVG_TO_DXF', 'ANTRI_CUTTING', $payload['name'] ?? 'desainer', 'DXF sudah ada → Lanjut Antri Cutting']);
    notifySSE('fiber_changed', ['action' => 'existing_dxf_queued', 'jobId' => $jobId]);
    notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'ANTRI_CUTTING']);
    shopNotifyWaGroupForJob($pdo, $jobId, 'status', [
        'from_status' => 'SVG_TO_DXF',
        'to_status' => 'ANTRI_CUTTING',
        'actor' => $payload['name'] ?? 'desainer',
        'note' => 'DXF sudah ada, lanjut Antri Cutting',
    ]);
    jsonOk(['message' => 'Status → Antri Cutting']);
}

$jobId = (int)($_POST['jobId'] ?? 0);
if (!$jobId) jsonErr('jobId tidak valid');

// Validasi file upload (bisa single atau array)
if (empty($_FILES['dxfFiles'])) jsonErr('Tidak ada file DXF dipilih');
$files = $_FILES['dxfFiles'];
// Normalize ke array of files
$fileCount = is_array($files['name']) ? count($files['name']) : 1;
$fileList = [];
for ($i = 0; $i < $fileCount; $i++) {
    $name  = is_array($files['name']) ? $files['name'][$i] : $files['name'];
    $tmp   = is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'];
    $err   = is_array($files['error']) ? $files['error'][$i] : $files['error'];
    if ($err !== UPLOAD_ERR_OK) continue; // skip empty/error
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'dxf') {
        jsonErr("File '$name' bukan file .dxf");
    }
    $safeName = preg_replace('/[\/\\\\\0\x01-\x1f]/', '', basename($name));
    $safeName = preg_replace('/\s+/', ' ', trim($safeName));
    if (!$safeName) continue;
    $fileList[] = ['tmp' => $tmp, 'name' => $safeName];
}
if (empty($fileList)) jsonErr('Tidak ada file DXF valid');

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
    jsonErr('Job harus dalam status Convert SVG → DXF (status saat ini: ' . $job['status'] . ')');
}

// Cari / buat folder fiber.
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

// Hitung existing DXF di folder untuk Part numbering
$existingDxfCount = 0;
if (is_dir($folderPath)) {
    foreach (scandir($folderPath) as $ef) {
        if (strtolower(pathinfo($ef, PATHINFO_EXTENSION)) === 'dxf') $existingDxfCount++;
    }
}

// Simpan semua DXF ke folder (sementara)
$savedFiles = [];
$joClean = preg_replace('/[^A-Za-z0-9\-]/', '', $job['order_number']);
foreach ($fileList as $idx => $f) {
    $partNum = $existingDxfCount + $idx + 1;
    $partLabel = $partNum > 1 ? ' Part' . $partNum : '';
    $origBase = pathinfo($f['name'], PATHINFO_FILENAME);

    // Rename: JO-xxx Part2 origname.dxf (prefix JO + part label, spasi)
    $newName = $joClean . $partLabel . ' ' . $origBase . '.dxf';
    $destPath = rtrim($folderPath, '/') . '/' . $newName;

    // Handle duplicate filename
    if (file_exists($destPath)) {
        $n = 1;
        do {
            $newName = $joClean . $partLabel . ' ' . $origBase . ' ' . $n++ . '.dxf';
            $destPath = rtrim($folderPath, '/') . '/' . $newName;
        } while (file_exists($destPath));
    }

    if (!move_uploaded_file($f['tmp'], $destPath)) {
        jsonErr('Gagal menyimpan file DXF: ' . $f['name']);
    }
    @chmod($destPath, 0666);

    // Pindahkan ke folder SVG (tempat SVG job berada) via moveDxfToJobFolder
    $moveResult = moveDxfToJobFolder($pdo, $destPath, $jobId, $job['order_number']);
    $finalPath = $moveResult ? $moveResult['newPath'] : $destPath;
    $savedFiles[] = basename($finalPath);

    // Tandai bukan nyasar
    try {
        $pdo->prepare("INSERT IGNORE INTO FiberDxfAlerts (dxf_path) VALUES (?)")->execute([$finalPath]);
        if ($moveResult && $moveResult['moved'] && $finalPath !== $destPath) {
            $pdo->prepare("INSERT IGNORE INTO FiberDxfAlerts (dxf_path) VALUES (?)")->execute([$destPath]);
        }
    } catch (PDOException $e) { /* non-fatal */ }
}

// Update status → ANTRI_CUTTING + history
try {
    $pdo->prepare("UPDATE JobDetails SET status='ANTRI_CUTTING', updatedAt=NOW() WHERE id=?")
        ->execute([$jobId]);
    $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt) VALUES (?,?,?,?,?,NOW())")
        ->execute([$jobId, 'SVG_TO_DXF', 'ANTRI_CUTTING', $payload['name'] ?? 'desainer', count($savedFiles) . ' DXF diimport via portal desainer']);
    notifySSE('fiber_changed', ['action' => 'designer_imported', 'jobId' => $jobId, 'files' => $savedFiles]);
    notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'ANTRI_CUTTING']);
    shopNotifyWaGroupForJob($pdo, $jobId, 'status', [
        'from_status' => 'SVG_TO_DXF',
        'to_status' => 'ANTRI_CUTTING',
        'actor' => $payload['name'] ?? 'desainer',
        'note' => count($savedFiles) . ' DXF diimport via portal desainer',
    ]);
} catch (PDOException $e) {
    jsonErr('File DXF tersimpan tapi status gagal diperbarui: ' . $e->getMessage(), 500);
}

jsonOk([
    'message'    => count($savedFiles) . ' file DXF berhasil diimport. Status → Antri Cutting.',
    'files'      => $savedFiles,
    'folderPath' => $folderPath,
]);
