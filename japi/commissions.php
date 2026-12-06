<?php
/**
 * Commissions API: Sistem Komisi Penjualan
 *
 * Auth: JWT Admin, JWT Asisten baca data sendiri, atau X-API-Key integrasi.
 *
 * GET  /japi/commissions/                           → List komisi (filter: user_id, period, status)
 * GET  /japi/commissions/?summary=1&month=2026-11 → Ringkasan bulanan per user untuk Kerjo
 * Tambahkan paid_history=1 untuk menyertakan riwayat pencairan semua periode.
 * GET  /japi/commissions/?summary=1&period=2026-W09 → Ringkasan mingguan kompatibel n8n
 * GET  /japi/commissions/?export=1&month=2026-11  → CSV download bulanan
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

/** Caption periode: bulan kalender ditutup dengan batas akhir eksklusif agar jam terakhir tetap ikut. */
function commissionMonthRange(string $month): array {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $month, $match)) {
        jsonErr('Bulan komisi harus berformat YYYY-MM', 422);
    }
    $year = (int)$match[1];
    $monthNumber = (int)$match[2];
    if ($monthNumber < 1 || $monthNumber > 12) jsonErr('Bulan komisi tidak valid', 422);

    $start = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $monthNumber));
    $endExclusive = $start->modify('+1 month');
    return [
        'month' => $month,
        'start' => $start->format('Y-m-d H:i:s'),
        'end_exclusive' => $endExclusive->format('Y-m-d H:i:s'),
        'end' => $endExclusive->modify('-1 day')->format('Y-m-d'),
    ];
}

/** Caption integrasi: ID dipisah sebagai array agar Kerjo tidak menebak isi GROUP_CONCAT. */
function commissionIdList($value): array {
    if ($value === null || $value === '') return [];
    return array_values(array_filter(array_map('intval', explode(',', (string)$value)), static fn($id) => $id > 0));
}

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
 * authCheck - Verifikasi JWT pengguna ATAU X-API-Key dari Settings.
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

    return ['type' => 'jwt', 'jwt' => $jwt];
}

/** Caption otorisasi: API key mewakili Admin, sedangkan JWT mengikuti permission akun. */
function commissionAuthHas(array $auth, string $permission): bool {
    if (($auth['type'] ?? '') === 'apikey') return $permission === 'job_admin';
    $perms = $auth['jwt']['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    return is_array($perms) && in_array($permission, $perms, true);
}

$pdo    = getDB();
$auth   = authCheck($pdo);
if (($auth['type'] ?? '') === 'jwt' && !empty($auth['jwt'])) {
    enforceInternetAccess($pdo, $auth['jwt']);
}
$method = $_SERVER['REQUEST_METHOD'];
$isAdmin = commissionAuthHas($auth, 'job_admin');
$isAssistant = commissionAuthHas($auth, 'job_asisten_sales') && !$isAdmin;
$actorUserId = (int)($auth['jwt']['id'] ?? 0);

// Caption akses keuangan: Asisten hanya membaca komisinya; semua mutasi tetap khusus Admin.
if (!$isAdmin && !$isAssistant) jsonErr('Akses komisi ditolak', 403);
if ($method !== 'GET' && !$isAdmin) jsonErr('Hanya admin yang dapat mengubah komisi', 403);

// ── GET ──────────────────────────────────────────────────────────────────────
if ($method === 'GET') {

    // GET ?settings=1 → Read multiple settings for komisi tab
    if (isset($_GET['settings'])) {
        if (!$isAdmin) jsonErr('Hanya admin', 403);
        $stmt = $pdo->query("SELECT `key`, value FROM Settings WHERE `key` = 'n8n_api_key' OR `key` LIKE 'internet_user_%' OR `key` LIKE 'internet_designer_%'");
        $settings = [];
        foreach ($stmt->fetchAll() as $r) $settings[$r['key']] = $r['value'];
        echo json_encode(['data' => $settings]);
        exit;
    }

    // GET ?config=1 → List commission config per user
    if (isset($_GET['config'])) {
        $configSql = "SELECT cc.*, du.name AS user_name, du.username
                      FROM CommissionConfig cc
                      JOIN DashboardUsers du ON du.id = cc.user_id";
        $configValues = [];
        if (!$isAdmin) {
            $configSql .= ' WHERE cc.user_id = ?';
            $configValues[] = $actorUserId;
        }
        $configSql .= ' ORDER BY du.name';
        $configStmt = $pdo->prepare($configSql);
        $configStmt->execute($configValues);
        $rows = $configStmt->fetchAll();
        echo json_encode(['data' => $rows]);
        exit;
    }

    // GET ?summary=1 → Ringkasan per user untuk periode bulan atau minggu.
    if (isset($_GET['summary'])) {
        if (!$isAdmin) jsonErr('Hanya admin', 403);
        $month = trim($_GET['month'] ?? '');
        $period = trim($_GET['period'] ?? '');
        $where = "status != 'cancelled'";
        $values = [];
        $responsePeriod = [];

        if ($month !== '') {
            $range = commissionMonthRange($month);
            $where .= ' AND earned_at >= ? AND earned_at < ?';
            $values[] = $range['start'];
            $values[] = $range['end_exclusive'];
            $responsePeriod = [
                'period_type' => 'month',
                'month' => $month,
                'period' => $month,
                'period_start' => substr($range['start'], 0, 10),
                'period_end' => $range['end'],
            ];
        } else {
            if (!$period) $period = date('o') . '-W' . date('W');
            if (!preg_match('/^\d{4}-W\d{2}$/', $period)) jsonErr('Periode komisi harus berformat YYYY-Www', 422);
            $where .= ' AND period_week = ?';
            $values[] = $period;
            $responsePeriod = [
                'period_type' => 'week',
                'period' => $period,
                'period_start' => date('Y-m-d', strtotime($period)),
                'period_end' => date('Y-m-d', strtotime($period . ' +6 days')),
            ];
        }

        $stmt = $pdo->prepare(
            "SELECT user_id, user_name,
                    COUNT(*) as total_deals,
                    SUM(total_price) as total_sales,
                    SUM(commission_amount) as total_commission,
                    SUM(CASE WHEN status='earned' THEN 1 ELSE 0 END) as earned,
                    SUM(CASE WHEN status='earned' THEN commission_amount ELSE 0 END) as pending_commission,
                    SUM(CASE WHEN status='paid' THEN 1 ELSE 0 END) as paid,
                    SUM(CASE WHEN status='paid' THEN commission_amount ELSE 0 END) as paid_commission,
                    GROUP_CONCAT(CASE WHEN status='earned' THEN id END ORDER BY id SEPARATOR ',') as pending_ids,
                    GROUP_CONCAT(CASE WHEN status='paid' THEN id END ORDER BY id SEPARATOR ',') as paid_ids
             FROM Commissions
             WHERE $where
             GROUP BY user_id, user_name
             ORDER BY user_name"
        );
        $stmt->execute($values);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['pending_ids'] = commissionIdList($row['pending_ids'] ?? '');
            $row['paid_ids'] = commissionIdList($row['paid_ids'] ?? '');
        }
        unset($row);

        $history = [];
        if (isset($_GET['paid_history'])) {
            // Status paid mencakup pencairan historis yang tanggal pastinya tidak tercatat.
            $history['paid_history'] = $pdo->query(
                "SELECT user_id, user_name, COUNT(*) AS paid_history_count,
                        SUM(commission_amount) AS paid_history_amount
                 FROM Commissions
                 WHERE status = 'paid'
                 GROUP BY user_id, user_name
                 ORDER BY user_name"
            )->fetchAll();
        }

        echo json_encode([
            'success' => true,
            ...$responsePeriod,
            ...$history,
            'caption' => 'Komisi Penjualan',
            'data' => $rows,
        ]);
        exit;
    }

    // GET ?export=1 → CSV download
    if (isset($_GET['export'])) {
        if (!$isAdmin) jsonErr('Hanya admin', 403);
        $month = trim($_GET['month'] ?? '');
        $period = trim($_GET['period'] ?? '');
        $where = "status != 'cancelled'";
        $vals  = [];
        $filePeriod = $period ?: 'all';
        if ($month !== '') {
            $range = commissionMonthRange($month);
            $where .= ' AND earned_at >= ? AND earned_at < ?';
            $vals[] = $range['start'];
            $vals[] = $range['end_exclusive'];
            $filePeriod = $month;
        } elseif ($period) {
            if (!preg_match('/^\d{4}-W\d{2}$/', $period)) jsonErr('Periode komisi harus berformat YYYY-Www', 422);
            $where .= " AND period_week = ?";
            $vals[] = $period;
        }

        $stmt = $pdo->prepare("SELECT * FROM Commissions WHERE $where ORDER BY earned_at DESC");
        $stmt->execute($vals);
        $rows = $stmt->fetchAll();

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=komisi_' . $filePeriod . '.csv');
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
    if (!$isAdmin) {
        $where .= " AND user_id = ?";
        $vals[] = $actorUserId;
    } elseif (!empty($_GET['user_id'])) {
        $where .= " AND user_id = ?";
        $vals[] = (int)$_GET['user_id'];
    } elseif (isset($_GET['assistant_only'])) {
        // Caption portal: ringkasan Asisten tidak boleh tercampur komisi Sales atau Admin.
        $where .= " AND EXISTS (
            SELECT 1 FROM DashboardUsers commission_user
            WHERE commission_user.id = Commissions.user_id
              AND commission_user.permissions LIKE '%\"job_asisten_sales\"%'
        )";
    }
    if (!empty($_GET['month'])) {
        $range = commissionMonthRange(trim($_GET['month']));
        $where .= ' AND earned_at >= ? AND earned_at < ?';
        $vals[] = $range['start'];
        $vals[] = $range['end_exclusive'];
    } elseif (!empty($_GET['period'])) {
        if (!preg_match('/^\d{4}-W\d{2}$/', (string)$_GET['period'])) jsonErr('Periode komisi harus berformat YYYY-Www', 422);
        $where .= " AND period_week = ?";
        $vals[] = $_GET['period'];
    }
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

    // PUT ?batch-pay=1 → Batch mark as paid secara idempoten untuk integrasi Kerjo.
    if (isset($_GET['batch-pay'])) {
        $ids = is_array($body['ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map('intval', $body['ids']), static fn($id) => $id > 0)))
            : [];
        if (empty($ids)) jsonErr('ids array wajib');
        if (count($ids) > 500) jsonErr('Maksimal 500 komisi per pencairan', 422);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        try {
            $pdo->beginTransaction();
            $locked = $pdo->prepare("SELECT id, status FROM Commissions WHERE id IN ($placeholders) FOR UPDATE");
            $locked->execute($ids);
            $rows = $locked->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== count($ids)) throw new RuntimeException('Ada komisi yang tidak ditemukan');
            foreach ($rows as $row) {
                if (!in_array($row['status'], ['earned', 'paid'], true)) {
                    throw new RuntimeException('Komisi batal tidak dapat dicairkan');
                }
            }

            $stmt = $pdo->prepare("UPDATE Commissions SET status = 'paid', paid_at = COALESCE(paid_at, NOW()) WHERE id IN ($placeholders) AND status = 'earned'");
            $stmt->execute($ids);
            $updated = $stmt->rowCount();
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonErr($error->getMessage(), 422);
        }
        notifySSE('commissions_changed', []);
        jsonOk(['updated' => $updated, 'paid_ids' => $ids, 'caption' => 'Komisi Penjualan']);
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
