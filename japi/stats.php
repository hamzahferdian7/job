<?php
/**
 * GET /japi/joborders/stats?from=YYYY-MM-DD
 * GET /japi/joborders/stats?from=YYYY-MM-DD&breakdown=1
 * GET /japi/joborders/stats?calendar_only=1&calendar_from=YYYY-MM-DD&calendar_to=YYYY-MM-DD
 * Returns job statistics from Dashboard_BCM; breakdown menambah rincian omzet dan komisi.
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Order/JobDeadlinePolicy.php';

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

// Caption kalender: rentang bulan berdiri sendiri dari filter kartu dashboard,
// sehingga deadline lama tetap terlihat saat operator membuka bulan sebelumnya.
$calendarFrom = trim((string)($_GET['calendar_from'] ?? ''));
$calendarTo = trim((string)($_GET['calendar_to'] ?? ''));
$hasCalendarWindow = $calendarFrom !== '' || $calendarTo !== '';
if ($hasCalendarWindow) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $calendarFrom)
        || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $calendarTo)
        || $calendarFrom > $calendarTo) {
        jsonErr('Rentang bulan kalender tidak valid', 422);
    }
}

// Caption performa ringkasan: endpoint GET tidak mengulang pemeriksaan migrasi
// sehingga angka awal dashboard dapat tampil tanpa menunggu DDL tiap request.
$pdo  = getDB(false);
enforceInternetAccess($pdo, $jwtPayload);

/**
 * Caption payload kalender: hanya tanggal, status, dan jumlah yang dikirim.
 * Detail Nota tetap lazy-load ketika tanggal benar-benar dibuka.
 */
function calendarBreakdownForWindow(PDO $pdo, string $from, string $to): array {
    $stmt = $pdo->prepare(
        "SELECT deadline, status, COUNT(*) AS cnt
         FROM JobDetails
         WHERE status != 'DELETE' AND deadline BETWEEN ? AND ?
         GROUP BY deadline, status"
    );
    $stmt->execute([$from, $to]);
    return array_map(static fn(array $row): array => [
        'deadline' => (string)$row['deadline'],
        'status' => (string)$row['status'],
        'count' => (int)$row['cnt'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

if (isset($_GET['calendar_only'])) {
    if (!$hasCalendarWindow) jsonErr('Rentang bulan kalender wajib diisi', 422);
    echo json_encode(['calendarBreakdown' => calendarBreakdownForWindow($pdo, $calendarFrom, $calendarTo)]);
    exit;
}

// Status breakdown. Histori Selesai mengikuti rentang pilihan, sedangkan job
// aktif selalu dihitung agar pekerjaan lama tidak hilang dari layar produksi.
$stmt = $pdo->prepare(
    "SELECT status, COUNT(*) as cnt FROM JobDetails
     WHERE status != 'DELETE' AND (createdAt >= ? OR status != 'SELESAI')
     GROUP BY status"
);
$stmt->execute([$from . ' 00:00:00']);
$breakdown = [];
while ($row = $stmt->fetch()) {
    $breakdown[$row['status']] = (int)$row['cnt'];
}

// Caption sinkronisasi: satu kebijakan menghitung job proses yang lewat deadline
// serta job siap/diantar yang pertama kali siap setelah deadline.
$overdueStmt = $pdo->query(
    'SELECT COUNT(*) FROM JobDetails jd WHERE '
    . \App\Order\JobDeadlinePolicy::overdueSql('jd')
);
$overdue = (int)$overdueStmt->fetchColumn();

// Siap jemput — sales non-admin: hanya miliknya (sinkron stat card dengan total modal)
if ($isSalesOnly && $myName) {
    $rpStmt = $pdo->prepare("SELECT COUNT(*) FROM JobDetails WHERE status = 'SIAP_JEMPUT' AND sales_name = ?");
    $rpStmt->execute([$myName]);
    $readyPickup = (int)$rpStmt->fetchColumn();
} else {
    $readyPickup = $breakdown['SIAP_JEMPUT'] ?? 0;
}

// Total aktif (non DELETE non SELESAI)
$active = array_sum($breakdown) - ($breakdown['SELESAI'] ?? 0);
$total  = array_sum($breakdown);
$done   = $breakdown['SELESAI'] ?? 0;

// Caption ringkasan kalender: bulan yang sedang dibuka tidak mengikuti filter
// omzet/daftar; fallback lama dipertahankan untuk klien yang belum mengirim bulan.
if ($hasCalendarWindow) {
    $calendarBreakdown = calendarBreakdownForWindow($pdo, $calendarFrom, $calendarTo);
} else {
    $calendarStmt = $pdo->prepare(
        "SELECT deadline, status, COUNT(*) AS cnt
         FROM JobDetails
         WHERE status != 'DELETE' AND deadline IS NOT NULL
           AND (createdAt >= ? OR status != 'SELESAI')
         GROUP BY deadline, status"
    );
    $calendarStmt->execute([$from . ' 00:00:00']);
    $calendarBreakdown = array_map(static fn(array $row): array => [
        'deadline' => (string)$row['deadline'],
        'status' => (string)$row['status'],
        'count' => (int)$row['cnt'],
    ], $calendarStmt->fetchAll(PDO::FETCH_ASSOC));
}

$nearDeadlineStmt = $pdo->query(
    "SELECT COUNT(*) FROM JobDetails
     WHERE status NOT IN ('SELESAI','DELETE','SIAP_JEMPUT','DALAM_PENGANTARAN')
       AND deadline BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 2 DAY)"
);
$nearDeadline = (int)$nearDeadlineStmt->fetchColumn();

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

/**
 * Caption bisnis: breakdown opsional dihitung dari filter tanggal yang sama dengan
 * kartu omzet; agregasi server mencegah data terpotong oleh batas cache browser.
 */
$breakdownDetail = null;
if (isset($_GET['breakdown'])) {
    $salesStmt = $pdo->prepare(
        "SELECT COALESCE(NULLIF(TRIM(sales_name), ''), 'Tanpa Sales') AS sales_name,
                COUNT(*) AS note_count,
                COALESCE(SUM(GREATEST(0, COALESCE(total_price, 0) - COALESCE(diskon, 0))), 0) AS omzet
         FROM JobDetails
         WHERE status != 'DELETE' AND createdAt >= ?
         GROUP BY COALESCE(NULLIF(TRIM(sales_name), ''), 'Tanpa Sales')
         ORDER BY omzet DESC, sales_name ASC"
    );
    $salesStmt->execute([$from . ' 00:00:00']);

    $salesByName = [];
    foreach ($salesStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = (string)($row['sales_name'] ?? 'Tanpa Sales');
        $salesByName[$name] = [
            'name' => $name,
            'count' => (int)($row['note_count'] ?? 0),
            'total' => (float)($row['omzet'] ?? 0),
            'top_customers' => [],
        ];
    }

    // Caption: pelanggan diurutkan per sales lalu hanya tiga omzet terbesar yang dikirim ke modal.
    $customerStmt = $pdo->prepare(
        "SELECT COALESCE(NULLIF(TRIM(sales_name), ''), 'Tanpa Sales') AS sales_name,
                COALESCE(NULLIF(TRIM(customer_name), ''), '—') AS customer_name,
                COALESCE(SUM(GREATEST(0, COALESCE(total_price, 0) - COALESCE(diskon, 0))), 0) AS omzet
         FROM JobDetails
         WHERE status != 'DELETE' AND createdAt >= ?
         GROUP BY COALESCE(NULLIF(TRIM(sales_name), ''), 'Tanpa Sales'),
                  COALESCE(NULLIF(TRIM(customer_name), ''), '—')
         ORDER BY sales_name ASC, omzet DESC, customer_name ASC"
    );
    $customerStmt->execute([$from . ' 00:00:00']);
    foreach ($customerStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $salesName = (string)($row['sales_name'] ?? 'Tanpa Sales');
        if (!isset($salesByName[$salesName]) || count($salesByName[$salesName]['top_customers']) >= 3) continue;
        $salesByName[$salesName]['top_customers'][] = [
            'name' => (string)($row['customer_name'] ?? '—'),
            'total' => (float)($row['omzet'] ?? 0),
        ];
    }

    // Caption: status earned berarti belum dibayar, paid berarti sudah dibayar, dan cancelled tidak ikut laporan.
    $commissionStmt = $pdo->prepare(
        "SELECT COALESCE(NULLIF(TRIM(c.user_name), ''), 'Tanpa Nama') AS user_name,
                COUNT(DISTINCT c.job_id) AS job_count,
                COALESCE(SUM(COALESCE(c.total_price, 0)), 0) AS sales_total,
                SUM(CASE WHEN c.status = 'earned' THEN 1 ELSE 0 END) AS unpaid_count,
                COALESCE(SUM(CASE WHEN c.status = 'earned' THEN c.commission_amount ELSE 0 END), 0) AS unpaid,
                SUM(CASE WHEN c.status = 'paid' THEN 1 ELSE 0 END) AS paid_count,
                COALESCE(SUM(CASE WHEN c.status = 'paid' THEN c.commission_amount ELSE 0 END), 0) AS paid
         FROM Commissions c
         INNER JOIN JobDetails j ON j.id = c.job_id
         WHERE j.status != 'DELETE' AND j.createdAt >= ? AND c.status IN ('earned', 'paid')
         GROUP BY COALESCE(NULLIF(TRIM(c.user_name), ''), 'Tanpa Nama')
         ORDER BY COALESCE(SUM(c.commission_amount), 0) DESC, user_name ASC"
    );
    $commissionStmt->execute([$from . ' 00:00:00']);

    $commissionRows = [];
    $commissionTotals = ['unpaid_count' => 0, 'unpaid' => 0.0, 'paid_count' => 0, 'paid' => 0.0];
    foreach ($commissionStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $item = [
            'name' => (string)($row['user_name'] ?? 'Tanpa Nama'),
            'job_count' => (int)($row['job_count'] ?? 0),
            'sales_total' => (float)($row['sales_total'] ?? 0),
            'unpaid_count' => (int)($row['unpaid_count'] ?? 0),
            'unpaid' => (float)($row['unpaid'] ?? 0),
            'paid_count' => (int)($row['paid_count'] ?? 0),
            'paid' => (float)($row['paid'] ?? 0),
        ];
        $commissionRows[] = $item;
        $commissionTotals['unpaid_count'] += $item['unpaid_count'];
        $commissionTotals['unpaid'] += $item['unpaid'];
        $commissionTotals['paid_count'] += $item['paid_count'];
        $commissionTotals['paid'] += $item['paid'];
    }

    $breakdownDetail = [
        'from' => $from,
        'sales' => array_values($salesByName),
        'commissions' => $commissionRows,
        'commission_totals' => $commissionTotals,
    ];
}

// Caption: tagihan tempo tetap tampil sampai deposit dicocokkan, termasuk setelah serah terima.
// Sales non-admin: hanya hitung tagihan yang menjadi tanggung jawabnya (sinkron dengan total modal)
$tagihanSql = "SELECT COALESCE(SUM(
        GREATEST(0, total_price - COALESCE(diskon,0) - COALESCE(dp_amount,0))
     ), 0)
     FROM JobDetails
     WHERE status != 'DELETE' AND (status != 'SELESAI' OR " . MitraTempo::sql() . ")
       AND (is_paid IS NULL OR is_paid = 0)
       AND total_price > 0
       AND (total_price - COALESCE(diskon,0) - COALESCE(dp_amount,0)) > 0
       ";
   $tagihanParams = [];
if ($isSalesOnly && $myName) {
    $tagihanSql .= " AND sales_name = ?";
    $tagihanParams[] = $myName;
}
$tagihanStmt = $pdo->prepare($tagihanSql);
$tagihanStmt->execute($tagihanParams);
$belumLunas = (float)$tagihanStmt->fetchColumn();

$response = [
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
    'nearDeadline'      => $nearDeadline,
    'calendarBreakdown' => $calendarBreakdown,
];
if ($breakdownDetail !== null) $response['breakdown'] = $breakdownDetail;
echo json_encode($response);
