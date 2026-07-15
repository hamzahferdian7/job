<?php
/**
 * Sales Quotations API
 *
 * GET    /japi/salesquotations/       → list SQ (non-DELETE)
 * GET    /japi/salesquotations/?id=X  → detail SQ
 * POST   /japi/salesquotations/       → buat SQ baru
 * PUT    /japi/salesquotations/?id=X  → update SQ
 * DELETE /japi/salesquotations/?id=X  → soft delete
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

function requireAuth() {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
    $jwt = verifyJwt($m[1], JWT_SECRET);
    if (!$jwt) jsonErr('Token tidak valid', 401);
    return $jwt;
}

function hasPermission($jwt, array $roles) {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    foreach ($roles as $r) { if (in_array($r, $perms)) return true; }
    return false;
}

function isFinanceUser(PDO $pdo, string $name): bool {
    $name = trim($name);
    if ($name === '') return false;
    $stmt = $pdo->prepare("SELECT permissions FROM DashboardUsers WHERE name = ? OR username = ? LIMIT 1");
    $stmt->execute([$name, $name]);
    $raw = (string)($stmt->fetchColumn() ?: '');
    $perms = json_decode($raw, true);
    return (is_array($perms) && in_array('job_finance', $perms, true)) || stripos($raw, 'job_finance') !== false;
}

function generateSqNumber(PDO $pdo): string {
    $today  = date('Ymd');
    $prefix = 'SQ-' . $today . '-';
    $stmt   = $pdo->prepare("SELECT quote_number FROM SalesQuotations WHERE quote_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $seq  = $last ? ((int)substr($last, -3) + 1) : 1;
    return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
}

$method = $_SERVER['REQUEST_METHOD'];
$jwt    = requireAuth();
$pdo    = getDB();
$id     = (int)($_GET['id'] ?? 0);

// ── Cek apakah user adalah asisten sales (bukan admin/finance) ──────────────
$isAsisten = hasPermission($jwt, ['job_asisten_sales']) && !hasPermission($jwt, ['job_admin', 'job_finance']);

// ── Kontrol akses internet per user ──────────────────────────────────────────
enforceInternetAccess($pdo, $jwt);

// ─── GET /japi/salesquotations/stats ──────────────────────────────────────────
if ($method === 'GET' && isset($_GET['stats'])) {
    $from  = $_GET['from'] ?? null;
    $where = "status NOT IN ('DELETE')";
    $vals  = [];
    if ($from) { $where .= " AND createdAt >= ?"; $vals[] = $from; }
    $rows  = $pdo->prepare("SELECT status, COUNT(*) as cnt FROM SalesQuotations WHERE $where GROUP BY status");
    $rows->execute($vals);
    $breakdown = [];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $breakdown[$r['status']] = (int)$r['cnt'];
    }
    echo json_encode(['breakdown' => $breakdown]);
    exit;
}

// ── Auto-expire: PENAWARAN > 7 hari → EXPIRED ──────────────────────────────
try {
    $pdo->exec("UPDATE SalesQuotations SET status = 'EXPIRED', updatedAt = NOW()
        WHERE status = 'PENAWARAN' AND createdAt < DATE_SUB(NOW(), INTERVAL 7 DAY)");
} catch (Exception $e) { /* silent */ }

// ─── GET ──────────────────────────────────────────────────────────────────────
if ($method === 'GET') {
    if ($id) {
        $stmt = $pdo->prepare("SELECT * FROM SalesQuotations WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $sq = $stmt->fetch();
        if (!$sq) jsonErr('SQ tidak ditemukan', 404);
        // Asisten: cek ownership + mask phone
        if ($isAsisten) {
            $myName = $jwt['name'] ?? $jwt['username'] ?? '';
            $owner  = $sq['sales_name'] ?? '';
            $assistant = $sq['assistant_name'] ?? '';
            $shared = $sq['shared_with'] ?? '';
            if ($owner !== $myName && $assistant !== $myName && !in_array($jwt['username'] ?? '', explode(',', $shared))) {
                jsonErr('SQ ini bukan milik Anda', 403);
            }
            $ph = $sq['customer_phone'] ?? '';
            $sq['customer_phone'] = $ph ? '****' . substr(preg_replace('/\D/', '', $ph), -4) : '';
        }
        // Include bank info dari WASales berdasarkan sales_name
        $bankSalesName = $sq['assist_for_sales'] ?? $sq['sales_name'] ?? '';
        if (!empty($bankSalesName)) {
            $bStmt = $pdo->prepare("SELECT bank_name, bank_account, bank_holder FROM WASales WHERE user_name = ? LIMIT 1");
            $bStmt->execute([$bankSalesName]);
            $sq['bank'] = $bStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        echo json_encode($sq);
    } else {
        // Asisten: hanya SQ milik sendiri + shared, HP di-mask
        if ($isAsisten) {
            $myName   = $jwt['name'] ?? $jwt['username'] ?? '';
            $myUname  = $jwt['username'] ?? '';
            $stmt = $pdo->prepare(
                "SELECT * FROM SalesQuotations
                 WHERE status != 'DELETE'
                 AND (sales_name = ? OR assistant_name = ? OR FIND_IN_SET(?, COALESCE(shared_with,'')))
                 ORDER BY createdAt DESC LIMIT 200"
            );
            $stmt->execute([$myName, $myName, $myUname]);
            $rows = $stmt->fetchAll();
            foreach ($rows as &$r) {
                $ph = $r['customer_phone'] ?? '';
                $r['customer_phone'] = $ph ? '****' . substr(preg_replace('/\D/', '', $ph), -4) : '';
            }
            unset($r);
            echo json_encode(['data' => $rows]);
        } else if (isset($_GET['asisten_only'])) {
            // Admin/sales: hanya SQ yang dibuat oleh user asisten sales
            $stmt = $pdo->query(
                "SELECT sq.* FROM SalesQuotations sq
                 INNER JOIN DashboardUsers du ON du.name = sq.sales_name
                 WHERE sq.status != 'DELETE'
                 AND du.permissions LIKE '%job_asisten_sales%'
                 ORDER BY sq.createdAt DESC LIMIT 500"
            );
            echo json_encode(['data' => $stmt->fetchAll()]);
        } else {
            $stmt = $pdo->query(
                "SELECT * FROM SalesQuotations WHERE status != 'DELETE'
                 ORDER BY createdAt DESC LIMIT 200"
            );
            echo json_encode(['data' => $stmt->fetchAll()]);
        }
    }
    exit;
}

// ─── POST ─────────────────────────────────────────────────────────────────────
if ($method === 'POST') {
    if (!hasPermission($jwt, ['job_admin', 'job_finance', 'job_asisten_sales'])) jsonErr('Akses ditolak', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    if (empty($body['customer_name'])) jsonErr('customer_name wajib diisi');

    $now        = date('Y-m-d H:i:s');
    $salesName  = $body['sales_name'] ?? ($jwt['name'] ?? $jwt['username'] ?? '');
    $assistantName = trim((string)($body['assistant_name'] ?? '')) ?: null;
    $assistForSales = trim((string)($body['assist_for_sales'] ?? '')) ?: null;
    if ($isAsisten) {
        $salesName = $jwt['name'] ?? $jwt['username'] ?? '';
        $assistantName = $salesName;
        if (!$assistForSales) jsonErr('Pilih dulu asisten sales siapa');
        if (!isFinanceUser($pdo, $assistForSales)) jsonErr('Sales tujuan tidak valid');
    }
    $pdo->prepare(
        "INSERT INTO SalesQuotations
         (quote_number, sales_name, assistant_name, assist_for_sales, customer_name, customer_phone, customer_address, material_type,
          bahan_dari, ukuran_items, qty_total, total_price, extra_charges, diskon, notes, referensi_motif,
          status, createdAt, updatedAt)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
    )->execute([
        generateSqNumber($pdo),
        $salesName,
        $assistantName,
        $assistForSales,
        $body['customer_name'],
        $body['customer_phone']     ?? null,
        $body['customer_address']   ?? null,
        $body['material_type']      ?? null,
        $body['bahan_dari']         ?? $body['bahan_status'] ?? null,
        $body['ukuran_items']       ?? $body['size'] ?? null,
        (int)($body['qty_total']    ?? 0),
        (float)($body['total_price'] ?? 0),
        $body['extra_charges']      ?? null,
        (float)($body['diskon']      ?? 0),
        $body['notes']              ?? null,
        $body['referensi_motif']    ?? null,
        $body['status']             ?? 'PENAWARAN',
        $now, $now,
    ]);
    $newId = (int)$pdo->lastInsertId();
    notifySSE('sq_changed', ['action' => 'created', 'id' => $newId]);
    $stmt  = $pdo->prepare("SELECT * FROM SalesQuotations WHERE id = ? LIMIT 1");
    $stmt->execute([$newId]);
    echo json_encode($stmt->fetch());
    exit;
}

// ─── PUT ──────────────────────────────────────────────────────────────────────
if ($method === 'PUT') {
    if (!$id) jsonErr('id wajib ada');
    $sqStmt = $pdo->prepare("SELECT sales_name, assistant_name, status FROM SalesQuotations WHERE id = ? LIMIT 1");
    $sqStmt->execute([$id]);
    $sqRow = $sqStmt->fetch();
    if (!$sqRow) jsonErr('SQ tidak ditemukan', 404);
    $sqMyName  = $jwt['name'] ?? $jwt['username'] ?? '';
    $sqIsAdmin = hasPermission($jwt, ['job_admin']);
    $sqIsOwner = ($sqMyName !== '' && ((string)($sqRow['sales_name'] ?? '') === $sqMyName || (string)($sqRow['assistant_name'] ?? '') === $sqMyName));
    if (!$sqIsAdmin && !$sqIsOwner) jsonErr('Akses ditolak: bukan admin atau pembuat SQ', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $reactivatingExpired = ($sqRow['status'] ?? '') === 'EXPIRED' && (($body['status'] ?? '') === 'PENAWARAN');
    // Asisten tidak boleh edit SQ yang sudah DEAL, tapi boleh mengaktifkan lagi SQ expired miliknya.
    if ($isAsisten && ($sqRow['status'] ?? '') !== 'PENAWARAN' && !$reactivatingExpired) {
        jsonErr('SQ sudah DEAL/diproses, tidak bisa diedit', 403);
    }
    // PROTEKSI: jangan overwrite phone dengan masked value (****XXXX)
    if (isset($body['customer_phone']) && str_starts_with($body['customer_phone'], '****')) {
        unset($body['customer_phone']); // skip — biarkan phone asli di DB
    }
    if ($isAsisten && !$reactivatingExpired) {
        $body['sales_name'] = $sqMyName;
        $body['assistant_name'] = $sqMyName;
        $assistForSales = trim((string)($body['assist_for_sales'] ?? ''));
        if (!$assistForSales) jsonErr('Pilih dulu asisten sales siapa');
        if (!isFinanceUser($pdo, $assistForSales)) jsonErr('Sales tujuan tidak valid');
    }
    $allowed = ['customer_name','customer_phone','customer_address','material_type',
                'bahan_dari','ukuran_items','qty_total','total_price','extra_charges','diskon','notes','referensi_motif',
                'status','converted_jo_id','sales_name','assistant_name','assist_for_sales'];
    $sets = []; $vals = [];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $body)) { $sets[] = "`$f` = ?"; $vals[] = $body[$f]; }
    }
    if (!$sets) jsonErr('Tidak ada field yang diupdate');
    if ($reactivatingExpired) {
        $sets[] = 'createdAt = NOW()';
    }
    $sets[] = 'updatedAt = NOW()';
    $vals[] = $id;
    $pdo->prepare("UPDATE SalesQuotations SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
    if (!empty($body['converted_jo_id']) && function_exists('shopLinkJobFromSq')) {
        shopLinkJobFromSq($pdo, $id, (int)$body['converted_jo_id']);
    }
    notifySSE('sq_changed', ['action' => 'updated', 'id' => $id]);
    $stmt = $pdo->prepare("SELECT * FROM SalesQuotations WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    echo json_encode($stmt->fetch());
    exit;
}

// ─── DELETE ───────────────────────────────────────────────────────────────────
if ($method === 'DELETE') {
    if (!$id) jsonErr('id wajib ada');
    $dSqStmt = $pdo->prepare("SELECT sales_name, status FROM SalesQuotations WHERE id = ? LIMIT 1");
    $dSqStmt->execute([$id]);
    $dSqRow = $dSqStmt->fetch();
    if (!$dSqRow) jsonErr('SQ tidak ditemukan', 404);
    $dSqMyName  = $jwt['name'] ?? $jwt['username'] ?? '';
    $dSqIsAdmin = hasPermission($jwt, ['job_admin']);
    $dSqIsOwner = ($dSqMyName !== '' && (string)($dSqRow['sales_name'] ?? '') === $dSqMyName);
    if (!$dSqIsAdmin && !$dSqIsOwner) jsonErr('Akses ditolak: bukan admin atau pembuat SQ', 403);
    // Asisten tidak boleh hapus SQ yang sudah DEAL
    if ($isAsisten && ($dSqRow['status'] ?? '') !== 'PENAWARAN') {
        jsonErr('SQ sudah DEAL/diproses, tidak bisa dihapus', 403);
    }
    $pdo->prepare("UPDATE SalesQuotations SET status='DELETE', updatedAt=NOW() WHERE id=?")->execute([$id]);
    notifySSE('sq_changed', ['action' => 'deleted', 'id' => $id]);
    echo json_encode(['success' => true]);
    exit;
}

jsonErr('Method not allowed', 405);
