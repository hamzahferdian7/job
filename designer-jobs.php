<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Get job orders for designer portal
 * GET /designer-jobs.php
 * Auth: Bearer <designer JWT>
 * Returns: { jobs: [...] }
 */


header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) {
    ob_clean(); http_response_code($code);
    echo json_encode(['error' => $msg]); exit;
}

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

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);
$isDesainer = ($payload['role'] ?? '') === 'desainer';
$perms      = (array)($payload['permissions'] ?? []);
$isAdmin    = in_array('job_admin', $perms);

// Cek akses internet per user
$pdo = getDB();
enforceInternetAccess($pdo, $payload);
if (!$isDesainer && !$isAdmin) jsonErr('Akses ditolak', 403);

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    jsonErr('DB error', 500);
}

// Tampilkan PROSES_DESAIN, REVIEW_DESAIN, dan SVG_TO_DXF
// - PROSES_DESAIN: desainer sedang mengerjakan desain
// - REVIEW_DESAIN: desain sedang ditinjau pelanggan (read-only, berpeluang revisi)
// - SVG_TO_DXF: revisi diminta admin via minta-revisi.php
// Mode hash: cek cepat apakah data berubah (lightweight, tanpa kirim semua data)
$hashOnly = isset($_GET['hash']);
if ($hashOnly) {
    $hStmt = $pdo->query(
        "SELECT MD5(GROUP_CONCAT(jo.id, jo.status, jo.updatedAt ORDER BY jo.id))
         FROM JobDetails jo
         WHERE jo.status IN ('PROSES_DESAIN', 'REVIEW_DESAIN', 'SVG_TO_DXF')"
    );
    $hash = $hStmt->fetchColumn() ?: '';
    ob_clean();
    echo json_encode(['hash' => $hash]);
    exit;
}

$stmt = $pdo->query(
    "SELECT jo.id, jo.order_number, jo.job_name, jo.customer_name, jo.customer_address,
            jo.material_type, jo.ukuran_items AS size, jo.bahan_dari, jo.deadline, jo.status, jo.notes, jo.catatan_desainer,
            jo.desain_referensi,
            jo.date_in,
            (SELECT REPLACE(ds.notes, 'REVISI:', '')
             FROM DesignSubmissions ds
             WHERE ds.job_order_id = jo.id AND ds.revision_num = 0
               AND ds.notes LIKE 'REVISI:%'
             ORDER BY ds.id DESC LIMIT 1
            ) AS revisi_msg
     FROM JobDetails jo
     WHERE jo.status IN ('PROSES_DESAIN', 'REVIEW_DESAIN', 'SVG_TO_DXF')
     ORDER BY jo.deadline ASC, jo.id DESC"
);
$jobs = $stmt->fetchAll(PDO::FETCH_ASSOC);

ob_clean();
echo json_encode(['success' => true, 'jobs' => $jobs]);
