<?php
/**
 * Commissions API — Sistem Komisi Penjualan
 *
 * Auth: JWT admin ATAU X-API-Key (untuk n8n / integrasi external)
 *
 * GET  /japi/commissions/                           → List komisi (filter: user_id, period, status)
 * GET  /japi/commissions/?summary=1&period=2026-W09 → Ringkasan per user (untuk payroll/n8n)
 * GET  /japi/commissions/?export=1&period=2026-W09  → CSV download
 * GET  /japi/commissions/?config=1                  → List commission config per user
 * POST /japi/commissions/?config=1                  → Set/update config per user
 * PUT  /japi/commissions/?id=X                      → Update status → 'paid' (tandai dibayar)
 * PUT  /japi/commissions/?batch-pay=1               → Batch mark as paid (array of ids)
 * PUT  /japi/commissions/?setting=KEY               → Update Setting value (admin only)
 * POST /japi/commissions/?generate-key=1            → Generate API key baru untuk n8n
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-API-Key');
header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data = []) { echo json_encode(array_merge(['success' => true], $data)); exit; }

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

/**
 * authCheck — Verifikasi JWT admin ATAU X-API-Key dari Settings
 * Return: ['type' => 'jwt'|'apikey', 'jwt' => payload|null]
 */
function authCheck(PDO $pdo): array {
    // Cek X-API-Key header dulu (untuk n8n)
    $apiKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if ($apiKey) {
        $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key` = 'n8n_api_key'");
        $stmt->execute();
        $stored = $stmt->fetchColumn();
        if ($stored && hash_equals($stored, $apiKey)) {
            return ['type' => 'apikey', 'jwt' => null];
        }
        jsonErr('API key tidak valid', 401);
    }

    // Fallback ke JWT
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
    $jwt = verifyJwt($m[1], JWT_SECRET);
    if (!$jwt) jsonErr('Token tidak valid', 401);

    // Hanya admin yang boleh akses
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    if (!in_array('job_admin', $perms)) jsonErr('Hanya admin', 403);

    return ['type' => 'jwt', 'jwt' => $jwt];
}

$pdo    = getDB();
$auth   = authCheck($pdo);
if (($auth['type'] ?? '') === 'jwt' && !empty($auth['jwt'])) {
    enforceInternetAccess($pdo, $auth['jwt']);
}
$method = $_SERVER['REQUEST_METHOD'];

// ── GET ──────────────────────────────────────────────────────────────────────
if ($method === 'GET') {

    // GET ?settings=1 → Read multiple settings for komisi tab
    if (isset($_GET['settings'])) {
        $stmt = $pdo->query("SELECT `key`, value FROM Settings WHERE `key` = 'n8n_api_key' OR `key` LIKE 'internet_user_%' OR `key` LIKE 'internet_designer_%'");
        $settings = [];
        foreach ($stmt->fetchAll() as $r) $settings[$r['key']] = $r['value'];
        echo json_encode(['data' => $settings]);
        exit;
    }

    // GET ?config=1 → List commission config per user
    if (isset($_GET['config'])) {
        $rows = $pdo->query(
            "SELECT cc.*, du.name AS user_name, du.username
             FROM CommissionConfig cc
             JOIN DashboardUsers du ON du.id = cc.user_id
             ORDER BY du.name"
        )->fetchAll();
        echo json_encode(['data' => $rows]);
        exit;
    }

    // GET ?summary=1 → Ringkasan per user (aggregate)
    if (isset($_GET['summary'])) {
        $period = trim($_GET['period'] ?? '');
        if (!$period) $period = date('o') . '-W' . date('W');

        $stmt = $pdo->prepare(
            "SELECT user_id, user_name,
                    COUNT(*) as total_deals,
                    SUM(total_price) as total_sales,
                    SUM(commission_amount) as total_commission,
                    SUM(CASE WHEN status='earned' THEN 1 ELSE 0 END) as earned,
                    SUM(CASE WHEN status='paid' THEN 1 ELSE 0 END) as paid
             FROM Commissions
             WHERE period_week = ? AND status != 'cancelled'
             GROUP BY user_id, user_name
             ORDER BY user_name"
        );
        $stmt->execute([$period]);

        // Hitung period start/end dari ISO week
        $periodStart = date('Y-m-d', strtotime($period));
        $periodEnd   = date('Y-m-d', strtotime($period . ' +6 days'));

        echo json_encode([
            'success' => true,
            'period' => $period,
            'period_start' => $periodStart,
            'period_end'   => $periodEnd,
            'data' => $stmt->fetchAll(),
        ]);
        exit;
    }

    // GET ?export=1 → CSV download
    if (isset($_GET['export'])) {
        $period = trim($_GET['period'] ?? '');
        $where = "status != 'cancelled'";
        $vals  = [];
        if ($period) { $where .= " AND period_week = ?"; $vals[] = $period; }

        $stmt = $pdo->prepare("SELECT * FROM Commissions WHERE $where ORDER BY earned_at DESC");
        $stmt->execute($vals);
        $rows = $stmt->fetchAll();

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=komisi_' . ($period ?: 'all') . '.csv');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['ID','User','No. Order','Pelanggan','Total Nota','Tipe Komisi','Nilai','Jumlah Komisi','Status','Tanggal Earned','Tanggal Paid','Periode']);
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['id'], $r['user_name'], $r['order_number'], $r['customer_name'],
                $r['total_price'], $r['commission_type'], $r['commission_value'],
                $r['commission_amount'], $r['status'], $r['earned_at'], $r['paid_at'], $r['period_week']
            ]);
        }
        fclose($out);
        exit;
    }

    // GET → List komisi (filter: user_id, period, status)
    $where = "1=1";
    $vals  = [];
    if (!empty($_GET['user_id']))  { $where .= " AND user_id = ?";     $vals[] = (int)$_GET['user_id']; }
    if (!empty($_GET['period']))   { $where .= " AND period_week = ?";  $vals[] = $_GET['period']; }
    if (!empty($_GET['status']))   { $where .= " AND status = ?";       $vals[] = $_GET['status']; }

    $stmt = $pdo->prepare("SELECT * FROM Commissions WHERE $where ORDER BY earned_at DESC LIMIT 500");
    $stmt->execute($vals);
    echo json_encode(['data' => $stmt->fetchAll()]);
    exit;
}

// ── POST ─────────────────────────────────────────────────────────────────────
if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    // POST ?config=1 → Upsert CommissionConfig per user_id
    if (isset($_GET['config'])) {
        $userId = (int)($body['user_id'] ?? 0);
        $type   = in_array($body['type'] ?? '', ['percentage', 'fixed']) ? $body['type'] : 'percentage';
        $value  = (float)($body['value'] ?? 0);
        $maxAmt = isset($body['max_amount']) && $body['max_amount'] !== null ? (float)$body['max_amount'] : null;
        if (!$userId) jsonErr('user_id wajib');
        if ($value < 0) jsonErr('value tidak boleh negatif');

        $stmt = $pdo->prepare(
            "INSERT INTO CommissionConfig (user_id, type, value, max_amount)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE type = VALUES(type), value = VALUES(value), max_amount = VALUES(max_amount)"
        );
        $stmt->execute([$userId, $type, $value, $maxAmt]);
        notifySSE('commissions_changed', []);
        jsonOk(['message' => 'Config komisi disimpan']);
    }

    // POST ?generate-key=1 → Generate API key baru
    if (isset($_GET['generate-key'])) {
        $newKey = bin2hex(random_bytes(32)); // 64-char hex
        $pdo->prepare("UPDATE Settings SET value = ? WHERE `key` = 'n8n_api_key'")->execute([$newKey]);
        // Jika belum ada row, insert
        if ($pdo->prepare("SELECT COUNT(*) FROM Settings WHERE `key` = 'n8n_api_key'")->execute() &&
            $pdo->query("SELECT COUNT(*) FROM Settings WHERE `key` = 'n8n_api_key'")->fetchColumn() == 0) {
            $pdo->prepare("INSERT INTO Settings (`key`, value) VALUES ('n8n_api_key', ?)")->execute([$newKey]);
        }
        jsonOk(['api_key' => $newKey]);
    }

    jsonErr('Parameter tidak dikenal', 400);
}

// ── PUT ──────────────────────────────────────────────────────────────────────
if ($method === 'PUT') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    // PUT ?batch-pay=1 → Batch mark as paid
    if (isset($_GET['batch-pay'])) {
        $ids = $body['ids'] ?? [];
        if (!is_array($ids) || empty($ids)) jsonErr('ids array wajib');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("UPDATE Commissions SET status = 'paid', paid_at = NOW() WHERE id IN ($placeholders) AND status = 'earned'");
        $stmt->execute(array_map('intval', $ids));
        notifySSE('commissions_changed', []);
        jsonOk(['updated' => $stmt->rowCount()]);
    }

    // PUT ?setting=KEY → Update Setting value
    if (isset($_GET['setting'])) {
        $key = trim($_GET['setting']);
        $val = $body['value'] ?? '';
        if (!$key) jsonErr('setting key wajib');
        // Hanya izinkan setting tertentu
        $isInternetUser = preg_match('/^internet_(user|designer)_\d+$/', $key);
        $allowed = ['n8n_api_key'];
        if (!in_array($key, $allowed) && !$isInternetUser) jsonErr('Setting tidak diizinkan');

        $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt) VALUES (?, ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE value = VALUES(value), updatedAt = NOW()")
            ->execute([$key, $val]);
        jsonOk(['message' => "Setting $key berhasil diupdate"]);
    }

    // PUT ?id=X → Mark single commission as paid
    $id = (int)($_GET['id'] ?? 0);
    if ($id) {
        $stmt = $pdo->prepare("UPDATE Commissions SET status = 'paid', paid_at = NOW() WHERE id = ? AND status = 'earned'");
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) jsonErr('Komisi tidak ditemukan atau sudah dibayar');
        notifySSE('commissions_changed', []);
        jsonOk(['message' => 'Komisi ditandai dibayar']);
    }

    jsonErr('Parameter tidak dikenal', 400);
}

jsonErr('Method not allowed', 405);
