<?php
/**
 * GET /japi/joborders/stats?from=YYYY-MM-DD
 * Returns job statistics from Dashboard_BCM
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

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

if ($_SERVER['REQUEST_METHOD'] !== 'GET') jsonErr('Method not allowed', 405);

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
$jwtPayload = verifyJwt($m[1], JWT_SECRET);
if (!$jwtPayload) jsonErr('Token tidak valid', 401);

// Cek apakah user adalah sales (job_finance non-admin) → filter data miliknya saja
$perms = $jwtPayload['permissions'] ?? [];
if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
$isSalesOnly = in_array('job_finance', $perms) && !in_array('job_admin', $perms);
$myName = $jwtPayload['name'] ?? $jwtPayload['username'] ?? '';

$rawFrom = $_GET['from'] ?? '';
// Normalisasi: potong ke YYYY-MM-DD jika dikirim sebagai ISO datetime (contoh: 2026-02-22T00:00:00.000Z)
if ($rawFrom) {
    $from = substr($rawFrom, 0, 10);
    // Validasi format YYYY-MM-DD
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = '';
}
if (empty($from)) $from = date('Y-m-d', strtotime('-90 days'));

$pdo  = getDB();
enforceInternetAccess($pdo, $jwtPayload);

// Status breakdown
$stmt = $pdo->prepare(
    "SELECT status, COUNT(*) as cnt FROM JobDetails
     WHERE status != 'DELETE' AND createdAt >= ?
     GROUP BY status"
);
$stmt->execute([$from . ' 00:00:00']);
$breakdown = [];
while ($row = $stmt->fetch()) {
    $breakdown[$row['status']] = (int)$row['cnt'];
}

// Overdue: job aktif yang deadline < hari ini (exclude SIAP_JEMPUT yang tepat waktu)
// SIAP_JEMPUT terlambat = siap_jemput_at > deadline (bukan deadline < hari ini)
$overdueStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM JobDetails jd
     WHERE jd.status NOT IN ('SELESAI','DELETE','SIAP_JEMPUT','DALAM_PENGANTARAN')
       AND jd.deadline IS NOT NULL AND jd.deadline < CURDATE()
       AND jd.createdAt >= ?"
);
$overdueStmt->execute([$from . ' 00:00:00']);
$overdue = (int)$overdueStmt->fetchColumn();
// Tambah SIAP_JEMPUT yang terlambat (siap_jemput_at > deadline)
$sjOverdue = $pdo->prepare(
    "SELECT COUNT(*) FROM JobDetails jd
     WHERE jd.status = 'SIAP_JEMPUT' AND jd.deadline IS NOT NULL AND jd.createdAt >= ?
       AND EXISTS (SELECT 1 FROM JobOrderHistories h WHERE h.job_order_id = jd.id AND h.to_status = 'SIAP_JEMPUT' AND h.createdAt > CONCAT(jd.deadline, ' 23:59:59'))"
);
$sjOverdue->execute([$from . ' 00:00:00']);
$overdue += (int)$sjOverdue->fetchColumn();

// Siap jemput — sales non-admin: hanya miliknya (sinkron stat card dengan total modal)
if ($isSalesOnly && $myName) {
    $rpStmt = $pdo->prepare("SELECT COUNT(*) FROM JobDetails WHERE status = 'SIAP_JEMPUT' AND sales_name = ? AND createdAt >= ?");
    $rpStmt->execute([$myName, $from . ' 00:00:00']);
    $readyPickup = (int)$rpStmt->fetchColumn();
} else {
    $readyPickup = $breakdown['SIAP_JEMPUT'] ?? 0;
}

// Total aktif (non DELETE non SELESAI)
$active = array_sum($breakdown) - ($breakdown['SELESAI'] ?? 0);
$total  = array_sum($breakdown);
$done   = $breakdown['SELESAI'] ?? 0;

// Count deleted jobs
$delStmt = $pdo->query("SELECT COUNT(*) FROM JobDetails WHERE status = 'DELETE'");
$deletedCount = (int)$delStmt->fetchColumn();

// Jobs dengan DXF hilang dari disk (FiberFolders folder_path tidak ada di filesystem)
$missingDxfCount  = 0;
$missingDxfJobIds = [];
try {
    $ffRows = $pdo->query("SELECT DISTINCT job_id, folder_path FROM FiberFolders")->fetchAll();
    $seenJobs = [];
    foreach ($ffRows as $r) {
        $jid = (int)$r['job_id'];
        if (isset($seenJobs[$jid])) continue; // hitung per job, bukan per folder
        $fp = rtrim($r['folder_path'], '/');
        if (!is_dir($fp)) {
            $seenJobs[$jid] = true;
            $missingDxfCount++;
            $missingDxfJobIds[] = $jid;
        }
    }
} catch (Exception $e) { /* lanjutkan tanpa data DXF hilang */ }

// Omzet: total penjualan setelah diskon dalam range yang dipilih (non-DELETE)
$omzetStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(GREATEST(0, total_price - COALESCE(diskon,0))), 0) FROM JobDetails
     WHERE status != 'DELETE' AND createdAt >= ?"
);
$omzetStmt->execute([$from . ' 00:00:00']);
$totalOmzet = (float)$omzetStmt->fetchColumn();

// Belum lunas: sisa tagihan job aktif (exclude SELESAI + exclude is_paid=1)
// Sales non-admin: hanya hitung tagihan yang menjadi tanggung jawabnya (sinkron dengan total modal)
$tagihanSql = "SELECT COALESCE(SUM(
        GREATEST(0, total_price - COALESCE(diskon,0) - COALESCE(dp_amount,0))
     ), 0)
     FROM JobDetails
     WHERE status NOT IN ('DELETE','SELESAI')
       AND (is_paid IS NULL OR is_paid = 0)
       AND total_price > 0
       AND (total_price - COALESCE(diskon,0) - COALESCE(dp_amount,0)) > 0
       AND createdAt >= ?";
$tagihanParams = [$from . ' 00:00:00'];
if ($isSalesOnly && $myName) {
    $tagihanSql .= " AND sales_name = ?";
    $tagihanParams[] = $myName;
}
$tagihanStmt = $pdo->prepare($tagihanSql);
$tagihanStmt->execute($tagihanParams);
$belumLunas = (float)$tagihanStmt->fetchColumn();

echo json_encode([
    'total'             => $total,
    'active'            => $active,
    'overdue'           => $overdue,
    'done'              => $done,
    'readyPickup'       => $readyPickup,
    'deletedCount'      => $deletedCount,
    'missingDxfCount'   => $missingDxfCount,
    'missingDxfJobIds'  => $missingDxfJobIds,
    'statusBreakdown'   => $breakdown,
    'totalOmzet'        => $totalOmzet,
    'belumLunas'        => $belumLunas,
]);
