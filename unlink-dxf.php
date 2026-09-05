<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Unlink DXF — tandai file sebagai "unlinked" di DB (FiberDxfAlerts.archived=1).
 * File FISIK TIDAK dipindah/dihapus — hanya disembunyikan dari dashboard.
 * POST /unlink-dxf.php
 * Body: { jobId, filePath }
 * Auth: Bearer JWT (admin / produksi / desainer)
 */
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error'=>'Method not allowed']); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$parts = explode('.', $m[1]);
if (count($parts) !== 3) jsonErr('Token tidak valid', 401);
$sig = base64_decode(strtr($parts[2], '-_', '+/'));
$expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], JWT_SECRET, true);
if (!hash_equals($expected, $sig)) jsonErr('Token tidak valid', 401);
$jwt = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
if (!$jwt || (isset($jwt['exp']) && $jwt['exp'] < time())) jsonErr('Token expired', 401);

$perms = $jwt['permissions'] ?? $jwt['role'] ?? '';
$allowedRoles = ['job_admin','job_produksi','job_desainer','desainer'];
$hasAccess = false;
if (is_array($perms)) {
    $hasAccess = !empty(array_intersect($perms, $allowedRoles));
} else {
    $permsStr = (string)$perms;
    foreach ($allowedRoles as $r) { if (str_contains($permsStr, $r)) { $hasAccess = true; break; } }
}
if (!$hasAccess) jsonErr('Hanya admin, produksi, atau desainer yang bisa unlink DXF', 403);
if (($jwt['role'] ?? '') === 'desainer' && empty($jwt['can_import_dxf'])) {
    jsonErr('Tidak ada izin import DXF', 403);
}

$body = json_decode(file_get_contents('php://input'), true) ?: [];
$jobId = (int)($body['jobId'] ?? 0);
$filePath = trim($body['filePath'] ?? '');
if (!$jobId) jsonErr('jobId wajib');
if (!$filePath) jsonErr('filePath wajib');
if (strpos($filePath, FIBER_BASE) !== 0) jsonErr('Path tidak valid', 400);

$pdo = getDB();
enforceInternetAccess($pdo, $jwt);
// Insert/update ke FiberDxfAlerts dengan archived=1 → scanner akan skip file ini
$pdo->prepare("INSERT INTO FiberDxfAlerts (dxf_path, archived) VALUES (?, 1)
               ON DUPLICATE KEY UPDATE archived = 1")->execute([$filePath]);
notifySSE('fiber_changed', ['action' => 'unlinked', 'jobId' => $jobId, 'path' => $filePath]);

// Cek apakah masih ada DXF lain yang terhubung ke job ini (yang belum unlinked)
$fStmt = $pdo->prepare("SELECT folder_path FROM FiberFolders WHERE job_id = ? LIMIT 1");
$fStmt->execute([$jobId]);
$folderPath = $fStmt->fetchColumn();

$dxfCount = 0;
if ($folderPath && is_dir($folderPath)) {
    $unlinkStmt = $pdo->query("SELECT dxf_path FROM FiberDxfAlerts WHERE archived = 1");
    $unlinkedPaths = array_flip($unlinkStmt->fetchAll(PDO::FETCH_COLUMN));
    foreach (glob($folderPath . '/*.dxf') as $f) {
        if (!isset($unlinkedPaths[$f])) $dxfCount++;
    }
}

// Jika tidak ada DXF tersisa dan status ANTRI_CUTTING → kembalikan ke SVG_TO_DXF
if ($dxfCount === 0) {
    $jobStmt = $pdo->prepare("SELECT status FROM JobDetails WHERE id = ? LIMIT 1");
    $jobStmt->execute([$jobId]);
    $jobStatus = $jobStmt->fetchColumn();
    if ($jobStatus === 'ANTRI_CUTTING') {
        $pdo->prepare("UPDATE JobDetails SET status = 'SVG_TO_DXF', updatedAt = NOW() WHERE id = ?")->execute([$jobId]);
        $actor = $jwt['name'] ?? $jwt['username'] ?? 'system';
        try {
            $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt) VALUES (?,?,?,?,?,NOW())")
                ->execute([$jobId, 'ANTRI_CUTTING', 'SVG_TO_DXF', $actor, 'Semua DXF dilepas — kembali ke Convert SVG → DXF']);
        } catch (PDOException $e) { /* ignore */ }
        notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'SVG_TO_DXF']);
        shopNotifyWaGroupForJob($pdo, $jobId, 'status', [
            'from_status' => 'ANTRI_CUTTING',
            'to_status' => 'SVG_TO_DXF',
            'actor' => $actor,
            'note' => 'Semua DXF dilepas, kembali ke Convert SVG ke DXF',
        ]);
    }
}

ob_clean();
echo json_encode(['success' => true, 'remainingDxf' => $dxfCount]);
