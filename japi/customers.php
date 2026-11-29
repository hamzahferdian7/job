<?php
/**
 * GET /japi/customers
 *   ?ranking=1&from=YYYY-MM-DD&to=YYYY-MM-DD  → ranking by omset dalam periode
 *   ?search=keyword                            → cari by nama/phone
 *   ?id=X                                      → detail pelanggan + list nota
 *   (default)                                  → list semua pelanggan aktif
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

// Auth — admin only
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
$parts = explode('.', $m[1]);
if (count($parts) !== 3) jsonErr('Token tidak valid', 401);
$sig = base64_decode(strtr($parts[2], '-_', '+/'));
$expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], JWT_SECRET, true);
if (!hash_equals($expected, $sig)) jsonErr('Token tidak valid', 401);
$payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) jsonErr('Token expired', 401);
$perms = $payload['permissions'] ?? [];
if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
if (!in_array('job_admin', $perms)) jsonErr('Hanya admin yang bisa mengakses data pelanggan', 403);

$pdo = getDB();
enforceInternetAccess($pdo, $payload);

// === RANKING by period ===
if (isset($_GET['ranking'])) {
    $from = $_GET['from'] ?? '';
    $to = $_GET['to'] ?? '';

    $where = "jd.status != 'DELETE'";
    $params = [];
    if ($from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
        $where .= " AND jd.createdAt >= ?";
        $params[] = $from . ' 00:00:00';
    }
    if ($to && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        $where .= " AND jd.createdAt <= ?";
        $params[] = $to . ' 23:59:59';
    }

    $sql = "SELECT jd.customer_phone as phone,
              MAX(jd.customer_name) as name,
              MAX(jd.customer_address) as address,
              COUNT(*) as total_nota,
              ROUND(SUM(GREATEST(0, jd.total_price - COALESCE(jd.diskon,0))),0) as total_omset,
              MIN(jd.createdAt) as first_order,
              MAX(jd.createdAt) as last_order
            FROM JobDetails jd
            WHERE $where AND jd.customer_phone IS NOT NULL AND jd.customer_phone != ''
            GROUP BY jd.customer_phone
            ORDER BY total_omset DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /** Caption identitas: ranking memakai nama master tanpa mengubah nama pada histori Nota. */
    foreach ($rows as &$r) {
        $cStmt = $pdo->prepare(
            "SELECT name, is_reseller
             FROM Clients
             WHERE phone = ? AND status = 'ACTIVE'
             ORDER BY updatedAt DESC, id DESC
             LIMIT 1"
        );
        $cStmt->execute([$r['phone']]);
        $client = $cStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $masterName = trim((string)($client['name'] ?? ''));
        if ($masterName !== '') $r['name'] = $masterName;
        $r['is_reseller'] = (int)($client['is_reseller'] ?? 0);
    }
    unset($r);

    echo json_encode(['data' => $rows]);
    exit;
}

// === SEARCH ===
if (isset($_GET['search'])) {
    $q = '%' . trim($_GET['search']) . '%';
    $stmt = $pdo->prepare("SELECT id, name, phone, address, is_reseller, total_omset, total_nota, last_order_at
        FROM Clients WHERE status='ACTIVE' AND (name LIKE ? OR phone LIKE ?) ORDER BY total_omset DESC LIMIT 50");
    $stmt->execute([$q, $q]);
    echo json_encode(['data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    exit;
}

// === DETAIL customer + nota list ===
if (isset($_GET['phone'])) {
    $phone = $_GET['phone'];

    // Client info
    $cStmt = $pdo->prepare("SELECT * FROM Clients WHERE phone = ? LIMIT 1");
    $cStmt->execute([$phone]);
    $client = $cStmt->fetch(PDO::FETCH_ASSOC);

    // Job orders
    $jStmt = $pdo->prepare("SELECT id, order_number, job_name, customer_name, material_type, status,
        total_price, diskon, dp_amount, is_paid, deadline, date_in, createdAt, sales_name
        FROM JobDetails WHERE customer_phone = ? AND status != 'DELETE' ORDER BY createdAt DESC");
    $jStmt->execute([$phone]);
    $jobs = $jStmt->fetchAll(PDO::FETCH_ASSOC);

    // SQ list
    $sqStmt = $pdo->prepare("SELECT id, quote_number, customer_name, material_type, total_price,
        status, sales_name, createdAt FROM SalesQuotations WHERE customer_phone = ? AND status != 'DELETE' ORDER BY createdAt DESC");
    $sqStmt->execute([$phone]);
    $sqs = $sqStmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['client' => $client, 'jobs' => $jobs, 'quotations' => $sqs]);
    exit;
}

// === DEFAULT: list all active clients ===
$stmt = $pdo->query("SELECT id, name, phone, address, is_reseller, total_omset, total_nota, last_order_at
    FROM Clients WHERE status='ACTIVE' AND total_nota > 0 ORDER BY total_omset DESC LIMIT 200");
echo json_encode(['data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
