<?php
/**
 * Assistant Job Requests API
 *
 * GET  /japi/assistant-job-requests.php
 * GET  /japi/assistant-job-requests.php?stats=1
 * GET  /japi/assistant-job-requests.php?sales_choices=1
 * POST /japi/assistant-job-requests.php
 * PUT  /japi/assistant-job-requests.php?id=X&action=approve
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Order/QuotationMalReference.php';

use App\Order\QuotationMalReference;

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg, 'message' => $msg]); exit; }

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

function permsOf($jwt): array {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    return is_array($perms) ? $perms : [];
}

function hasPermission($jwt, array $roles): bool {
    $perms = permsOf($jwt);
    foreach ($roles as $r) { if (in_array($r, $perms, true)) return true; }
    return false;
}

function actorName($jwt): string {
    return trim((string)($jwt['name'] ?? $jwt['username'] ?? ''));
}

function paymentMethodFrom($value): string {
    return in_array($value, ['transfer', 'tunai', 'qris', 'tempo'], true) ? $value : 'transfer';
}

/** Caption status SQ: konflik bisnis dijelaskan tanpa menyebutnya sebagai error server. */
function requestSqConflictMessage(string $status): string {
    return match ($status) {
        'DELETE' => 'SQ sudah dihapus. Pengajuan otomatis dibatalkan dan tidak dapat di-ACC.',
        'EXPIRED' => 'SQ sudah kedaluwarsa. Aktifkan kembali sebagai Penawaran sebelum ACC.',
        'DEAL' => 'SQ sudah berstatus Deal, tetapi nota terkait belum ditemukan. Hubungi admin untuk pemeriksaan data.',
        default => 'SQ sudah tidak berstatus Penawaran dan tidak dapat di-ACC.',
    };
}

function isFinanceUser(PDO $pdo, string $name): bool {
    if ($name === '') return false;
    $stmt = $pdo->prepare("SELECT permissions FROM DashboardUsers WHERE name = ? OR username = ? LIMIT 1");
    $stmt->execute([$name, $name]);
    $raw = (string)($stmt->fetchColumn() ?: '');
    $perms = json_decode($raw, true);
    return (is_array($perms) && in_array('job_finance', $perms, true)) || stripos($raw, 'job_finance') !== false;
}

function generateOrderNumber(PDO $pdo): string {
    $today  = date('Ymd');
    $prefix = 'JO-' . $today . '-';
    $stmt   = $pdo->prepare("SELECT order_number FROM JobDetails WHERE order_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $seq  = $last ? ((int)substr($last, -3) + 1) : 1;
    return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
}

function generatePublicKey(PDO $pdo): string {
    $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
    do {
        $key = '';
        for ($i = 0; $i < 7; $i++) $key .= $chars[random_int(0, strlen($chars) - 1)];
        $chk = $pdo->prepare("SELECT COUNT(*) FROM JobDetails WHERE public_key = ?");
        $chk->execute([$key]);
    } while ((int)$chk->fetchColumn() > 0);
    return $key;
}

function uploadProofFile(): string {
    if (empty($_FILES['proof']) || ($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        jsonErr('Bukti pembayaran wajib diupload');
    }
    $file = $_FILES['proof'];
    if (($file['size'] ?? 0) > 8 * 1024 * 1024) jsonErr('Ukuran bukti maksimal 8MB');

    $mime = mime_content_type($file['tmp_name']) ?: '';
    $extMap = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extMap[$mime])) jsonErr('Format bukti harus JPG, PNG, atau WEBP');

    $dir = dirname(__DIR__) . '/designs/bukti-pembayaran';
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) jsonErr('Gagal membuat folder bukti', 500);
    $name = 'assistant-job-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.' . $extMap[$mime];
    $target = $dir . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $target)) jsonErr('Gagal menyimpan bukti', 500);
    @chmod($target, 0644);
    jobStampImageTimestamp($target, 'Bukti Request Job');
    return '/designs/bukti-pembayaran/' . $name;
}

function requestListSql(bool $isAdmin, bool $isFinance, bool $isAssistant, string $name, ?string $status = null): array {
    $where = [];
    $vals = [];

    if ($status) {
        $where[] = 'r.status = ?';
        $vals[] = $status;
        // Caption antrean: request hanya disebut menunggu bila SQ sumber masih dapat diproses.
        if ($status === 'PENDING') $where[] = "sq.status = 'PENAWARAN'";
    }

    if (!$isAdmin) {
        if ($isFinance) {
            $where[] = 'r.target_sales_name = ?';
            $vals[] = $name;
        } elseif ($isAssistant) {
            $where[] = 'r.assistant_name = ?';
            $vals[] = $name;
        } else {
            jsonErr('Akses ditolak', 403);
        }
    }

    $sql = "SELECT r.*,
                   sq.quote_number, sq.sales_name AS sq_sales_name, sq.assistant_name AS sq_assistant_name,
                   sq.assist_for_sales, sq.customer_name, sq.customer_phone, sq.customer_address,
                   sq.material_type, sq.bahan_dari, sq.ukuran_items, sq.stair_details, sq.qty_total, sq.total_price, sq.extra_charges,
                   sq.diskon, sq.notes AS sq_notes, sq.referensi_motif, sq.status AS sq_status,
                   jo.order_number
            FROM AssistantJobRequests r
            JOIN SalesQuotations sq ON sq.id = r.sq_id
            LEFT JOIN JobDetails jo ON jo.id = r.converted_jo_id";
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    $sql .= " ORDER BY CASE r.status WHEN 'PENDING' THEN 0 ELSE 1 END, r.created_at ASC, r.id ASC";
    return [$sql, $vals];
}

function insertInitialPayment(PDO $pdo, int $jobId, float $amount, string $method, string $proofUrl, string $recordedBy): void {
    if ($amount <= 0) return;
    $pdo->prepare("INSERT INTO Payments (job_id, amount, method, proof_url, recorded_by, notes) VALUES (?,?,?,?,?,?)")
        ->execute([$jobId, $amount, paymentMethodFrom($method), $proofUrl, $recordedBy, 'DP diterima asisten saat pengajuan job']);
}

$method = $_SERVER['REQUEST_METHOD'];
$jwt    = requireAuth();
$pdo    = getDB();
enforceInternetAccess($pdo, $jwt);

$name        = actorName($jwt);
$isAdmin     = hasPermission($jwt, ['job_admin']);
$isFinance   = hasPermission($jwt, ['job_finance']);
$isAssistant = hasPermission($jwt, ['job_asisten_sales']) && !$isAdmin && !$isFinance;

if ($method === 'GET' && isset($_GET['sales_choices'])) {
    if (!$isAdmin && !$isFinance && !$isAssistant) jsonErr('Akses ditolak', 403);
    $stmt = $pdo->query("SELECT id, name, username, permissions FROM DashboardUsers WHERE permissions LIKE '%job_finance%' ORDER BY name ASC");
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $rows[] = ['id' => (int)$u['id'], 'name' => $u['name'], 'username' => $u['username']];
    }
    echo json_encode(['data' => $rows]);
    exit;
}

if ($method === 'GET' && isset($_GET['stats'])) {
    if (!$isAdmin && !$isFinance) jsonErr('Akses ditolak', 403);
    [$sql, $vals] = requestListSql($isAdmin, $isFinance, false, $name, 'PENDING');
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    $count = count($stmt->fetchAll(PDO::FETCH_ASSOC));
    echo json_encode(['count' => $count, 'breakdown' => ['PENDING' => $count]]);
    exit;
}

if ($method === 'GET') {
    $status = $_GET['status'] ?? 'PENDING';
    if ($status === 'all') $status = null;
    [$sql, $vals] = requestListSql($isAdmin, $isFinance, $isAssistant, $name, $status);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    echo json_encode(['data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    exit;
}

if ($method === 'POST') {
    if (!$isAssistant) jsonErr('Hanya akun asisten sales yang bisa mengajukan job', 403);
    $sqId = (int)($_POST['sq_id'] ?? 0);
    $targetSales = trim((string)($_POST['target_sales_name'] ?? ''));
    $dpAmount = (float)str_replace(',', '.', (string)($_POST['dp_amount'] ?? '0'));
    $payMethod = paymentMethodFrom($_POST['method'] ?? 'transfer');
    $notes = trim((string)($_POST['notes'] ?? ''));

    if (!$sqId) jsonErr('SQ wajib dipilih');
    if (!$targetSales || !isFinanceUser($pdo, $targetSales)) jsonErr('Sales tujuan tidak valid');
    if ($dpAmount <= 0) jsonErr('Nominal DP wajib lebih dari 0');

    $sqStmt = $pdo->prepare("SELECT * FROM SalesQuotations WHERE id = ? LIMIT 1");
    $sqStmt->execute([$sqId]);
    $sq = $sqStmt->fetch(PDO::FETCH_ASSOC);
    if (!$sq) jsonErr('SQ tidak ditemukan', 404);
    if (($sq['status'] ?? '') !== 'PENAWARAN') jsonErr('Hanya SQ berstatus PENAWARAN yang bisa diajukan', 422);
    $owned = ($sq['sales_name'] ?? '') === $name || ($sq['assistant_name'] ?? '') === $name;
    if (!$owned) jsonErr('SQ ini bukan milik Anda', 403);

    $grand = max(0.0, (float)($sq['total_price'] ?? 0) - (float)($sq['diskon'] ?? 0));
    if ($grand > 0 && $dpAmount > $grand) jsonErr('DP melebihi grand total');

    $dup = $pdo->prepare("SELECT id, status FROM AssistantJobRequests WHERE sq_id = ? LIMIT 1");
    $dup->execute([$sqId]);
    if ($old = $dup->fetch(PDO::FETCH_ASSOC)) {
        jsonErr('SQ ini sudah memiliki pengajuan job (' . $old['status'] . ')', 422);
    }

    $proofUrl = uploadProofFile();
    $pdo->prepare(
        "INSERT INTO AssistantJobRequests
         (sq_id, assistant_name, target_sales_name, dp_amount, method, proof_url, notes, status)
         VALUES (?,?,?,?,?,?,?,'PENDING')"
    )->execute([$sqId, $name, $targetSales, $dpAmount, $payMethod, $proofUrl, $notes ?: null]);

    $pdo->prepare("UPDATE SalesQuotations SET assistant_name = ?, assist_for_sales = ?, updatedAt = NOW() WHERE id = ?")
        ->execute([$name, $targetSales, $sqId]);

    $newId = (int)$pdo->lastInsertId();
    notifySSE('assistant_job_request_changed', ['action' => 'created', 'id' => $newId]);
    notifySSE('sq_changed', ['action' => 'updated', 'id' => $sqId]);
    echo json_encode(['success' => true, 'id' => $newId, 'status' => 'PENDING']);
    exit;
}

if ($method === 'PUT') {
    $id = (int)($_GET['id'] ?? 0);
    $action = $_GET['action'] ?? '';
    if (!$id) jsonErr('id wajib ada');
    if ($action !== 'approve') jsonErr('Action tidak dikenal', 400);

    $approveSql =
        "SELECT r.id AS request_id, r.sq_id, r.assistant_name AS req_assistant_name,
                r.target_sales_name, r.dp_amount, r.method, r.proof_url,
                r.notes AS request_notes, r.status AS request_status,
                r.converted_jo_id AS request_converted_jo_id,
                sq.quote_number, sq.sales_name AS sq_sales_name, sq.assistant_name AS sq_assistant_name,
                sq.assist_for_sales, sq.customer_name, sq.customer_phone, sq.customer_address,
                sq.material_type, sq.bahan_dari, sq.ukuran_items, sq.stair_details, sq.qty_total, sq.total_price, sq.extra_charges,
                sq.diskon, sq.notes AS sq_notes, sq.referensi_motif, sq.status AS sq_status,
                sq.converted_jo_id AS sq_converted_jo_id
         FROM AssistantJobRequests r
         JOIN SalesQuotations sq ON sq.id = r.sq_id
         WHERE r.id = ?
         LIMIT 1";
    $stmt = $pdo->prepare($approveSql);
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) jsonErr('Pengajuan tidak ditemukan', 404);
    if (($row['request_status'] ?? '') !== 'PENDING') {
        $existingJobId = (int)($row['request_converted_jo_id'] ?: $row['sq_converted_jo_id'] ?: 0);
        if ($existingJobId > 0) {
            $jobStmt = $pdo->prepare("SELECT id, order_number FROM JobDetails WHERE id = ? LIMIT 1");
            $jobStmt->execute([$existingJobId]);
            if ($existing = $jobStmt->fetch(PDO::FETCH_ASSOC)) {
                echo json_encode([
                    'success' => true,
                    'already_processed' => true,
                    'job_id' => (int)$existing['id'],
                    'order_number' => $existing['order_number'],
                ]);
                exit;
            }
        }
        jsonErr('Pengajuan ini sudah diproses', 422);
    }

    $targetSales = (string)$row['target_sales_name'];
    $canApprove = $isAdmin || ($isFinance && $name === $targetSales);
    if (!$canApprove) jsonErr('Akses ditolak: hanya sales tujuan atau admin yang bisa ACC', 403);

    if (($row['sq_status'] ?? '') !== 'PENAWARAN') {
        jsonErr(requestSqConflictMessage((string)($row['sq_status'] ?? '')), 409);
    }

    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    if ($isAdmin && $name !== $targetSales && empty($body['admin_override'])) {
        jsonErr('Pengajuan ini sebenarnya butuh ACC ' . $targetSales . '. Kirim admin_override=true untuk melanjutkan.', 409);
    }

    try {
        $pdo->beginTransaction();

        $lockStmt = $pdo->prepare($approveSql . " FOR UPDATE");
        $lockStmt->execute([$id]);
        $row = $lockStmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Pengajuan tidak ditemukan');

        if (($row['request_status'] ?? '') !== 'PENDING') {
            $existingJobId = (int)($row['request_converted_jo_id'] ?: $row['sq_converted_jo_id'] ?: 0);
            if ($existingJobId > 0) {
                $jobStmt = $pdo->prepare("SELECT id, order_number FROM JobDetails WHERE id = ? LIMIT 1");
                $jobStmt->execute([$existingJobId]);
                if ($existing = $jobStmt->fetch(PDO::FETCH_ASSOC)) {
                    $pdo->commit();
                    echo json_encode([
                        'success' => true,
                        'already_processed' => true,
                        'job_id' => (int)$existing['id'],
                        'order_number' => $existing['order_number'],
                    ]);
                    exit;
                }
            }
            throw new RuntimeException('Pengajuan ini sudah diproses');
        }

        $alreadyJobId = (int)($row['sq_converted_jo_id'] ?? 0);
        if ($alreadyJobId > 0) {
            $jobStmt = $pdo->prepare("SELECT id, order_number FROM JobDetails WHERE id = ? LIMIT 1");
            $jobStmt->execute([$alreadyJobId]);
            $existing = $jobStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) throw new RuntimeException('SQ sudah tercatat menjadi nota, tapi notanya tidak ditemukan');

            $pdo->prepare(
                "UPDATE AssistantJobRequests
                 SET status = 'APPROVED', reviewed_by = ?, reviewed_at = NOW(), converted_jo_id = ?, updated_at = NOW()
                 WHERE id = ? AND status = 'PENDING'"
            )->execute([$name, $alreadyJobId, $id]);

            $pdo->commit();
            echo json_encode([
                'success' => true,
                'already_processed' => true,
                'job_id' => (int)$existing['id'],
                'order_number' => $existing['order_number'],
            ]);
            exit;
        }

        if (($row['sq_status'] ?? '') !== 'PENAWARAN') {
            throw new DomainException(requestSqConflictMessage((string)($row['sq_status'] ?? '')), 409);
        }

        $orderNum = generateOrderNumber($pdo);
        $pubKey = generatePublicKey($pdo);
        $now = date('Y-m-d H:i:s');
        $dateIn = date('Y-m-d');
        $deadline = date('Y-m-d', strtotime('+4 days'));
        $totalPrice = (float)($row['total_price'] ?? 0);
        $diskon = (float)($row['diskon'] ?? 0);
        $dpAmount = (float)($row['dp_amount'] ?? 0);
        if ($dpAmount > 0) MitraTempo::requireLocal(['date_in' => $dateIn] + $row);
        $grand = max(0.0, $totalPrice - $diskon);
        $isPaid = ($grand > 0 && $dpAmount >= $grand) ? 1 : 0;
        $qtyTotal = (int)($row['qty_total'] ?? 0);
        $jobName = trim((string)($row['material_type'] ?? 'Job'));
        $jobName .= ' total ' . max(1, $qtyTotal) . 'pcs - ' . trim((string)($row['customer_name'] ?? ''));

        $pdo->prepare(
            "INSERT INTO JobDetails
             (public_key, order_number, sales_name, assistant_name,
              customer_name, customer_phone, customer_address,
              job_name, material_type, bahan_dari, ukuran_items, stair_details, qty_total, priority,
              status, date_in, deadline, total_price, extra_charges, diskon, dp_amount, is_paid,
              notes, desain_referensi, createdAt, updatedAt)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $pubKey,
            $orderNum,
            $targetSales,
            $row['req_assistant_name'],
            $row['customer_name'],
            $row['customer_phone'] ?? null,
            $row['customer_address'] ?? null,
            $jobName,
            $row['material_type'] ?? null,
            $row['bahan_dari'] ?? null,
            $row['ukuran_items'] ?? null,
            $row['stair_details'] ?? null,
            $qtyTotal,
            'normal',
            'DP_MASUK',
            $dateIn,
            $deadline,
            $totalPrice,
            $row['extra_charges'] ?? null,
            $diskon,
            $dpAmount,
            $isPaid,
            $row['sq_notes'] ?? null,
            QuotationMalReference::filterReferenceGallery(
                $row['referensi_motif'] ?? null,
                $row['ukuran_items'] ?? null
            ),
            $now, $now,
        ]);
        $jobId = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt) VALUES (?,?,?,?,?,NOW())")
            ->execute([$jobId, null, 'DP_MASUK', $name ?: 'system', 'ACC Pengajuan Job dari ' . $row['req_assistant_name']]);

        $folder = createFiberFolder(
            $pdo,
            $jobId,
            $targetSales,
            (string)($row['customer_name'] ?? ''),
            (string)($row['customer_address'] ?? ''),
            (string)($row['customer_phone'] ?? '')
        );
        if (!$folder) throw new RuntimeException('Gagal membuat folder fiber');

        insertInitialPayment($pdo, $jobId, $dpAmount, (string)$row['method'], (string)$row['proof_url'], (string)$row['req_assistant_name']);

        $updSq = $pdo->prepare(
            "UPDATE SalesQuotations
             SET status = 'DEAL', converted_jo_id = ?, assistant_name = ?, assist_for_sales = ?, updatedAt = NOW()
             WHERE id = ? AND (converted_jo_id IS NULL OR converted_jo_id = 0)"
        );
        $updSq->execute([$jobId, $row['req_assistant_name'], $targetSales, (int)$row['sq_id']]);
        if ($updSq->rowCount() < 1) {
            throw new RuntimeException('SQ ini baru saja diproses oleh request lain');
        }

        $updRequest = $pdo->prepare(
            "UPDATE AssistantJobRequests
             SET status = 'APPROVED', reviewed_by = ?, reviewed_at = NOW(), converted_jo_id = ?, updated_at = NOW()
             WHERE id = ? AND status = 'PENDING'"
        );
        $updRequest->execute([$name, $jobId, $id]);
        if ($updRequest->rowCount() < 1) throw new RuntimeException('Pengajuan ini baru saja diproses');

        if ($isPaid) {
            try { calculateCommission($pdo, $jobId); } catch (Exception $e) { /* non-fatal */ }
        }

        $pdo->commit();
        enqueueJobIntegrationSync($pdo, $jobId, false, true);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof DomainException && $e->getCode() === 409) {
            jsonErr($e->getMessage(), 409);
        }
        jsonErr('Gagal ACC pengajuan: ' . $e->getMessage(), 500);
    }

    notifySSE('assistant_job_request_changed', ['action' => 'approved', 'id' => $id, 'job_id' => $jobId]);
    notifySSE('sq_changed', ['action' => 'updated', 'id' => (int)$row['sq_id']]);
    notifySSE('job_changed', ['action' => 'created', 'id' => $jobId]);
    try { enqueueJobIntegrationSync($pdo, $jobId, true, false); } catch (Exception $e) { /* non-fatal */ }
    try { syncClientOmset($pdo, $jobId); } catch (Exception $e) { /* non-fatal */ }

    echo json_encode(['success' => true, 'job_id' => $jobId, 'order_number' => $orderNum]);
    exit;
}

jsonErr('Method not allowed', 405);
