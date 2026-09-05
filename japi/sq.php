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
require_once dirname(__DIR__) . '/app/CustomerRequest/CustomerRequestRepository.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

/**
 * Caption: kegagalan database diterjemahkan menjadi alasan yang aman bagi sales,
 * sementara detail teknis lengkap tetap masuk log untuk troubleshooting admin.
 */
function sqStorageErrorMessage(Throwable $error): string {
    $code = (string)$error->getCode();
    $detail = strtolower($error->getMessage());

    if ($code === '22007' || str_contains($detail, 'incorrect date value')) {
        return 'Tanggal pengantaran tidak valid. Pilih ulang metode penyerahan lalu simpan.';
    }
    if ($code === '23000' || str_contains($detail, 'duplicate entry')) {
        return 'Nomor SQ sedang dipakai proses lain. Silakan tekan Simpan sekali lagi.';
    }
    if ($code === '22032' || str_contains($detail, 'invalid json')) {
        return 'Data ukuran atau desain tidak valid. Periksa kembali baris ukuran.';
    }
    if ($code === '22001' || str_contains($detail, 'data too long')) {
        return 'Ada isian SQ yang terlalu panjang. Ringkas catatan atau data pelanggan.';
    }
    if ($code === '22003' || str_contains($detail, 'out of range')) {
        return 'Ada nominal atau angka SQ yang melebihi batas penyimpanan.';
    }

    return 'Server belum dapat menyimpan SQ. Detail teknis sudah dicatat; silakan coba lagi.';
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

/** Caption: data tujuan SQ memakai alamat pelanggan dan menjaga koordinat lama bila ada. */
function normalizeSqDelivery(array &$body, bool $applyDefault = true): void {
    if ($applyDefault || array_key_exists('delivery_method', $body)) {
        $method = strtoupper(trim((string)($body['delivery_method'] ?? 'PICKUP')));
        $body['delivery_method'] = $method === 'DELIVERY' ? 'DELIVERY' : 'PICKUP';
    }
    // Caption: satu alamat pelanggan otomatis menjadi tujuan ketika SQ memilih Diantar.
    if (($body['delivery_method'] ?? '') === 'DELIVERY' && array_key_exists('customer_address', $body)) {
        $body['delivery_address'] = trim((string)($body['customer_address'] ?? ''));
    }
    foreach (['delivery_lat','delivery_lng'] as $field) {
        if (array_key_exists($field, $body)) {
            $value = trim((string)($body[$field] ?? ''));
            $body[$field] = $value === '' ? null : (is_numeric($value) ? (float)$value : $value);
        }
    }
    // Caption: input tanggal kosong wajib menjadi NULL agar kolom DATE MySQL tidak menolak SQ Dijemput.
    if (array_key_exists('delivery_scheduled_date', $body)) {
        $value = trim((string)($body['delivery_scheduled_date'] ?? ''));
        $body['delivery_scheduled_date'] = $value === '' ? null : $value;
    }
}

/** Caption: opsi Diantar pada SQ memakai alamat pelanggan dan titik peta yang valid. */
function validateSqDelivery(PDO $pdo, array $body): void {
    if (($body['delivery_method'] ?? 'PICKUP') !== 'DELIVERY') return;
    $address = trim((string)($body['customer_address'] ?? $body['delivery_address'] ?? ''));
    if ($address === '') jsonErr('Alamat pelanggan wajib diisi untuk pengantaran');
    $mapsUrl = trim((string)($body['delivery_maps_url'] ?? ''));
    if ($mapsUrl === '' || !preg_match('~^https?://~i', $mapsUrl)) jsonErr('Pilih titik tujuan pada peta');
    $mapsHost = strtolower((string)(parse_url($mapsUrl, PHP_URL_HOST) ?: ''));
    if (!preg_match('/(^|\.)(google\.com|google\.co\.id|maps\.app\.goo\.gl|goo\.gl)$/', $mapsHost)) {
        jsonErr('Titik tujuan pengantaran tidak valid');
    }
    $lat = $body['delivery_lat'] ?? null;
    $lng = $body['delivery_lng'] ?? null;
    if ($lat === null || $lng === null || !is_numeric($lat) || !is_numeric($lng)) jsonErr('Pilih titik tujuan pada peta');
    if ($lat < -90 || $lat > 90) jsonErr('Latitude tujuan tidak valid');
    if ($lng < -180 || $lng > 180) jsonErr('Longitude tujuan tidak valid');
    $scheduled = trim((string)($body['delivery_scheduled_date'] ?? ''));
    if ($scheduled !== '') {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $scheduled, new DateTimeZone('Asia/Jakarta'));
        $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
        if (!$date || $date->format('Y-m-d') !== $scheduled || $date < $today || !deliveryIsValidDate($pdo, $date)) {
            jsonErr('Tanggal pengantaran harus Senin, Rabu, atau Sabtu dan bukan hari libur');
        }
    }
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
        // Caption: SQ asisten memakai rekening sales yang dibantu; SQ biasa memakai sales pembuatnya.
        $assistForSales = trim((string)($sq['assist_for_sales'] ?? ''));
        $bankSalesName = $assistForSales !== '' ? $assistForSales : ($sq['sales_name'] ?? '');
        $sq['bank'] = findSalesBankInfo($pdo, $bankSalesName);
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
    normalizeSqDelivery($body);
    validateSqDelivery($pdo, $body);
    if (empty($body['customer_name'])) jsonErr('customer_name wajib diisi');

    // Caption: bila SQ berasal dari formulir publik, request dikunci agar klik ganda tidak membuat dua SQ.
    $customerRequestId = (int)($body['customer_request_id'] ?? 0);
    $customerRequestRepo = null;
    $customerRequestOwnerId = 0;
    if ($customerRequestId > 0) {
        try {
            $identity = CustomerRequestRepository::dashboardIdentity($jwt);
            $customerRequestOwnerId = (int)$identity['id'];
            $customerRequestRepo = new CustomerRequestRepository($pdo);
            $customerRequestRepo->ensureSchema();
            $pdo->beginTransaction();
            $customerRequest = $customerRequestRepo->lockForConversion($customerRequestId, $customerRequestOwnerId);
            if (($customerRequest['status'] ?? '') === 'QUOTED' && (int)($customerRequest['converted_sq_id'] ?? 0) > 0) {
                $existingStmt = $pdo->prepare('SELECT * FROM SalesQuotations WHERE id=? LIMIT 1');
                $existingStmt->execute([(int)$customerRequest['converted_sq_id']]);
                $existingSq = $existingStmt->fetch(PDO::FETCH_ASSOC);
                $pdo->commit();
                if (!$existingSq) jsonErr('SQ hasil formulir tidak ditemukan. Hubungi admin.', 409);
                $existingSq['already_converted'] = true;
                echo json_encode($existingSq);
                exit;
            }
        } catch (CustomerRequestException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $status = $e->getCode() >= 400 && $e->getCode() <= 599 ? (int)$e->getCode() : 400;
            jsonErr($e->getMessage(), $status);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[customer-request-to-sq] ' . $e->getMessage());
            jsonErr('Gagal menyiapkan permintaan pelanggan.', 500);
        }
    }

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
    try {
        $pdo->prepare(
            "INSERT INTO SalesQuotations
             (quote_number, sales_name, assistant_name, assist_for_sales, customer_name, customer_phone, customer_address,
              delivery_method, delivery_address, delivery_lat, delivery_lng, delivery_maps_url, delivery_scheduled_date, material_type,
              bahan_dari, ukuran_items, stair_details, qty_total, total_price, extra_charges, diskon, notes, referensi_motif,
              status, createdAt, updatedAt)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            generateSqNumber($pdo),
            $salesName,
            $assistantName,
            $assistForSales,
            $body['customer_name'],
            $body['customer_phone']     ?? null,
            $body['customer_address']   ?? null,
            $body['delivery_method']    ?? 'PICKUP',
            $body['delivery_address']   ?? null,
            $body['delivery_lat']       ?? null,
            $body['delivery_lng']       ?? null,
            $body['delivery_maps_url']  ?? null,
            $body['delivery_scheduled_date'] ?? null,
            $body['material_type']      ?? null,
            $body['bahan_dari']         ?? $body['bahan_status'] ?? null,
            $body['ukuran_items']       ?? $body['size'] ?? null,
            $body['stair_details']      ?? null,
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
        if ($customerRequestRepo && $customerRequestId > 0) {
            $customerRequestRepo->markConverted($customerRequestId, $customerRequestOwnerId, $newId);
            $pdo->commit();
        }
    } catch (CustomerRequestException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $status = $e->getCode() >= 400 && $e->getCode() <= 599 ? (int)$e->getCode() : 409;
        jsonErr($e->getMessage(), $status);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[sq-create] ' . $e->getMessage());
        jsonErr(sqStorageErrorMessage($e), 500);
    }
    notifySSE('sq_changed', ['action' => 'created', 'id' => $newId]);
    if ($customerRequestId > 0) {
        notifySSE('customer_request_changed', ['action' => 'quoted', 'owner_user_id' => $customerRequestOwnerId, 'id' => $customerRequestId]);
    }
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
    normalizeSqDelivery($body, false);
    $fullSqStmt = $pdo->prepare("SELECT * FROM SalesQuotations WHERE id = ? LIMIT 1");
    $fullSqStmt->execute([$id]);
    validateSqDelivery($pdo, array_merge($fullSqStmt->fetch(PDO::FETCH_ASSOC) ?: [], $body));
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
                'delivery_method','delivery_address','delivery_lat','delivery_lng','delivery_maps_url','delivery_scheduled_date',
                'bahan_dari','ukuran_items','stair_details','qty_total','total_price','extra_charges','diskon','notes','referensi_motif',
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
