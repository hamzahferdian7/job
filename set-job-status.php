<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/design-image-lib.php';
/**
 * Set status job order langsung via DB (untuk status custom: EDIT_DXF → ANTRI_CUTTING)
 * POST /set-job-status.php
 * Auth: Bearer JWT (admin atau produksi)
 * Body: { jobId, status }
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

// Validasi role
$perms = $payload['permissions'] ?? [];
if (is_string($perms)) $perms = json_decode($perms, true) ?: [$perms];
if (!is_array($perms)) $perms = [];
$allowed = ['job_admin', 'job_produksi'];
if (!array_intersect($perms, $allowed)) jsonErr('Tidak ada izin', 403);
$isAdmin = in_array('job_admin', $perms, true);

$body   = json_decode(file_get_contents('php://input'), true) ?: [];
$jobId  = (int)($body['jobId'] ?? 0);
$status = trim($body['status'] ?? '');

// Status yang boleh di-set via endpoint ini (hanya transisi custom)
$allowedStatuses = ['SVG_TO_DXF', 'ANTRI_CUTTING', 'PROSES_CUTTING', 'FINISHING', 'QC'];
if (!$jobId)                           jsonErr('jobId tidak valid');
if (!in_array($status, $allowedStatuses)) jsonErr('Status tidak diizinkan');

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    enforceInternetAccess($pdo, $payload);
    $jobStmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
    $jobStmt->execute([$jobId]);
    $jobRow = $jobStmt->fetch(PDO::FETCH_ASSOC);
    if (!$jobRow) jsonErr('Job tidak ditemukan', 404);
    $fromStatus = (string)($jobRow['status'] ?? '');
    $historyNote = 'Update status produksi';
    if ($fromStatus === 'SVG_TO_DXF' && $status === 'ANTRI_CUTTING') {
        $detailState = clientDxfDetailState($jobRow);
        if (!empty($detailState['is_client_dxf']) && empty($detailState['complete'])) {
            if (!$isAdmin || empty($body['admin_override_details'])) {
                jsonErr($isAdmin ? clientDxfIncompleteMessage($detailState) : 'Minta admin untuk melengkapi data', 422);
            }
            $historyNote = 'Admin skip kelengkapan data custom file client: ' . implode(', ', $detailState['missing'] ?? []);
        }
    }
    if (!$isAdmin && jobStatusRequiresDxf($status) && !jobHasActiveDxf($pdo, $jobId)) {
        jsonErr('Tidak bisa masuk status cutting: file DXF belum terhubung ke nota ini.', 422);
    }
    $pdo->prepare("UPDATE JobDetails SET status = ?, updatedAt = NOW() WHERE id = ?")
        ->execute([$status, $jobId]);
    if ($fromStatus !== $status) {
        $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
                       VALUES (?,?,?,?,?,NOW())")
            ->execute([$jobId, $fromStatus, $status, $payload['name'] ?? $payload['username'] ?? 'system', $historyNote]);
    }

    // Saat status jadi SVG_TO_DXF (atau setelahnya), jangan menimpa revisi yang
    // sudah dipilih saat kirim produksi. Fallback latest hanya untuk data lama.
    // Caption: status pengantaran tetap memakai desain yang sudah disetujui.
    $approvedStatuses = ['SVG_TO_DXF','ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'];
    if (in_array($status, $approvedStatuses, true)) {
        designImageBackfillApprovedFromLatest($pdo, $jobId, $jobRow);
    }

    notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => $status]);
    enqueueJobIntegrationSync($pdo, $jobId, true, false);
    if ($fromStatus !== $status) {
        shopNotifyWaGroupForJob($pdo, $jobId, 'status', [
            'from_status' => $fromStatus,
            'to_status' => $status,
            'actor' => $payload['name'] ?? $payload['username'] ?? 'system',
            'note' => $historyNote,
        ]);
    }
} catch (PDOException $e) { jsonErr('DB error: ' . $e->getMessage(), 500); }

jsonOk(['jobId' => $jobId, 'status' => $status]);
