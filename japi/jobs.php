<?php
/**
 * Job Orders API
 *
 * GET  /japi/joborders/              → list semua job (non-DELETE)
 * GET  /japi/joborders/?id=X         → detail job + history
 * POST /japi/joborders/              → buat job baru
 * PUT  /japi/joborders/?id=X         → update job fields
 * PUT  /japi/joborders/?id=X&action=advance → advance status
 * PUT  /japi/joborders/?id=X&action=demote  → demote status
 * DELETE /japi/joborders/?id=X       → soft delete (status=DELETE)
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/design-image-lib.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

const STATUSES = ['DP_MASUK','PROSES_DESAIN','REVIEW_DESAIN','SVG_TO_DXF',
                  'ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','SELESAI'];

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
    foreach ($roles as $r) {
        if (in_array($r, $perms)) return true;
    }
    return false;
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

function generateSqNumber(PDO $pdo): string {
    $today  = date('Ymd');
    $prefix = 'SQ-' . $today . '-';
    $stmt   = $pdo->prepare("SELECT quote_number FROM SalesQuotations WHERE quote_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $seq  = $last ? ((int)substr($last, -3) + 1) : 1;
    return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
}

function addHistory(PDO $pdo, int $jobId, ?string $from, string $to, string $by, ?string $note = null) {
    $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
                   VALUES (?,?,?,?,?,NOW())")
        ->execute([$jobId, $from, $to, $by, $note]);
}

function paymentMethodFrom($value): string {
    return in_array($value, ['transfer', 'tunai', 'qris', 'tempo'], true) ? $value : 'transfer';
}

function cleanPaymentProofUrl($url): ?string {
    $url = trim((string)$url);
    if ($url === '') return null;
    $path = parse_url($url, PHP_URL_PATH) ?: $url;
    if (!str_starts_with($path, '/')) $path = '/' . ltrim($path, '/');
    $allowed = ['/payment/', '/designs/bukti-pembayaran/', '/designs/bukti-pelunasan/', '/designs/bukti-tf/'];
    foreach ($allowed as $prefix) {
        if (str_starts_with($path, $prefix)) return $path;
    }
    return null;
}

function rememberPaymentProof(int $jobId, ?string $proofUrl): void {
    if (!$jobId || !$proofUrl) return;
    $paymentDir = dirname(__DIR__) . '/payment';
    if (!is_dir($paymentDir)) @mkdir($paymentDir, 0755, true);

    $manifestPath = $paymentDir . '/manifest.json';
    $manifest = file_exists($manifestPath) ? (json_decode(file_get_contents($manifestPath), true) ?: []) : [];
    if (!isset($manifest[$jobId]) || !is_array($manifest[$jobId])) $manifest[$jobId] = [];
    if (!in_array($proofUrl, $manifest[$jobId], true)) $manifest[$jobId][] = $proofUrl;
    @file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT));

    $proofIndexPath = $paymentDir . '/proof_index.json';
    $proofIndex = file_exists($proofIndexPath) ? (json_decode(file_get_contents($proofIndexPath), true) ?: []) : [];
    if (!isset($proofIndex[$jobId]) || !is_array($proofIndex[$jobId])) $proofIndex[$jobId] = [];
    $proofIndex[$jobId]['DP_MASUK'] = $proofUrl;
    @file_put_contents($proofIndexPath, json_encode($proofIndex, JSON_PRETTY_PRINT));
}

function syncInitialPayment(PDO $pdo, int $jobId, float $amount, string $method, ?string $proofUrl, string $recordedBy, string $note): void {
    if ($jobId <= 0 || $amount <= 0) return;
    $method = paymentMethodFrom($method);
    $proofUrl = cleanPaymentProofUrl($proofUrl);

    $stmt = $pdo->prepare("SELECT id, notes, proof_url FROM Payments WHERE job_id = ? ORDER BY id ASC");
    $stmt->execute([$jobId]);
    $payments = $stmt->fetchAll();

    if (!$payments) {
        $pdo->prepare("INSERT INTO Payments (job_id, amount, method, proof_url, recorded_by, notes) VALUES (?,?,?,?,?,?)")
            ->execute([$jobId, $amount, $method, $proofUrl, $recordedBy, $note]);
        rememberPaymentProof($jobId, $proofUrl);
        return;
    }

    if (count($payments) === 1) {
        $p = $payments[0];
        $isInitial = str_contains((string)($p['notes'] ?? ''), 'DP saat buat nota') || str_contains((string)($p['notes'] ?? ''), 'backfill');
        if ($isInitial) {
            $pdo->prepare("UPDATE Payments SET amount = ?, method = ?, proof_url = COALESCE(?, proof_url), recorded_by = COALESCE(NULLIF(?, ''), recorded_by) WHERE id = ?")
                ->execute([$amount, $method, $proofUrl, $recordedBy, (int)$p['id']]);
            rememberPaymentProof($jobId, $proofUrl);
            return;
        }
    }

    if ($proofUrl) {
        $pdo->prepare("UPDATE Payments SET proof_url = ? WHERE job_id = ? AND (proof_url IS NULL OR proof_url = '') ORDER BY id ASC LIMIT 1")
            ->execute([$proofUrl, $jobId]);
        rememberPaymentProof($jobId, $proofUrl);
    }
}

// ─── Route ────────────────────────────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$jwt    = requireAuth();
$pdo    = getDB();
enforceInternetAccess($pdo, $jwt);
$id     = (int)($_GET['id'] ?? 0);
$action = $_GET['action'] ?? '';

// ─── GET ──────────────────────────────────────────────────────────────────────
if ($method === 'GET') {
    if ($id) {
        // Detail + history
        $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $job = $stmt->fetch();
        if (!$job) jsonErr('Job tidak ditemukan', 404);
        $histStmt = $pdo->prepare("SELECT * FROM JobOrderHistories WHERE job_order_id = ? ORDER BY id ASC");
        $histStmt->execute([$id]);
        $job['history'] = $histStmt->fetchAll();
        echo json_encode($job);
    } else {
        $limit        = min((int)($_GET['limit'] ?? 500), 1000);
        $statusFilter = $_GET['status'] ?? null;

        if ($statusFilter === 'DELETE') {
            $stmt = $pdo->query(
                "SELECT * FROM JobDetails WHERE status = 'DELETE'
                 ORDER BY updatedAt DESC LIMIT $limit"
            );
        } else {
            $stmt = $pdo->query(
                "SELECT jd.*,
                   (SELECT MIN(h.createdAt) FROM JobOrderHistories h WHERE h.job_order_id = jd.id AND h.to_status = 'SIAP_JEMPUT') AS siap_jemput_at
                 FROM JobDetails jd WHERE jd.status != 'DELETE'
                 ORDER BY
                   CASE WHEN jd.deadline IS NOT NULL AND jd.deadline < CURDATE() THEN 0 ELSE 1 END ASC,
                   jd.deadline ASC, jd.id DESC
                 LIMIT $limit"
            );
        }
        echo json_encode(['data' => $stmt->fetchAll()]);
    }
    exit;
}

// ─── POST: buat job baru ──────────────────────────────────────────────────────
if ($method === 'POST') {
    if (!hasPermission($jwt, ['job_admin', 'job_finance'])) jsonErr('Akses ditolak', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    $required = ['customer_name', 'job_name'];
    foreach ($required as $f) {
        if (empty($body[$f])) jsonErr("Field $f wajib diisi");
    }

    // Validasi deadline: hanya tolak jika tanggal ada di tabel Holidays (Minggu tetap masuk kerja)
    $dl = $body['deadline'] ?? null;
    if ($dl && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dl)) {
        $dlDate = new \DateTime($dl);
        $md = $dlDate->format('m-d');
        $hStmt = $pdo->prepare("SELECT name FROM Holidays WHERE date = ? OR (recurring = 1 AND DATE_FORMAT(date, '%m-%d') = ?) LIMIT 1");
        $hStmt->execute([$dl, $md]);
        $hName = $hStmt->fetchColumn();
        if ($hName) jsonErr("Deadline tidak bisa di hari libur: $hName");
    }

    $sourceSqId = (int)($body['source_sq_id'] ?? 0);
    $orderNum   = null;
    $newId      = 0;

    try {
        $pdo->beginTransaction();

        if ($sourceSqId > 0) {
            $sqStmt = $pdo->prepare("SELECT id, status, converted_jo_id FROM SalesQuotations WHERE id = ? LIMIT 1 FOR UPDATE");
            $sqStmt->execute([$sourceSqId]);
            $sourceSq = $sqStmt->fetch(PDO::FETCH_ASSOC);
            if (!$sourceSq) throw new RuntimeException('SQ tidak ditemukan');

            $existingJobId = (int)($sourceSq['converted_jo_id'] ?? 0);
            if ($existingJobId > 0) {
                $jobStmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
                $jobStmt->execute([$existingJobId]);
                $existingJob = $jobStmt->fetch(PDO::FETCH_ASSOC);
                if (!$existingJob) throw new RuntimeException('SQ ini sudah tercatat menjadi nota, tapi notanya tidak ditemukan');

                $existingJob['already_converted'] = true;
                $pdo->commit();
                echo json_encode($existingJob);
                exit;
            }

            if (($sourceSq['status'] ?? '') !== 'PENAWARAN') {
                throw new RuntimeException('SQ ini sudah tidak berstatus Penawaran');
            }
        }

        $orderNum   = generateOrderNumber($pdo);
        $now        = date('Y-m-d H:i:s');
        $dateIn     = $body['date_in'] ?? date('Y-m-d');
        $status     = 'DP_MASUK';
        $salesName  = $body['sales_name'] ?? ($jwt['name'] ?? $jwt['username'] ?? '');
        $assistantName = trim((string)($body['assistant_name'] ?? '')) ?: null;

        // Generate unique 7-char public key
        $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
        do {
            $pubKey = '';
            for ($i = 0; $i < 7; $i++) $pubKey .= $chars[random_int(0, strlen($chars) - 1)];
            $chk = $pdo->prepare("SELECT COUNT(*) FROM JobDetails WHERE public_key = ?");
            $chk->execute([$pubKey]);
        } while ($chk->fetchColumn() > 0);

        $pdo->prepare(
            "INSERT INTO JobDetails
             (public_key, order_number, client_id, invoice_id, sales_name, assistant_name,
              customer_name, customer_phone, customer_email, customer_address,
              job_name, material_type, bahan_dari, ukuran_items, qty_total, priority,
              status, date_in, deadline, total_price, extra_charges, diskon, dp_amount, is_paid,
              notes, catatan_desainer, catatan_produksi, catatan_konsumen,
              desain_referensi, createdAt, updatedAt)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        )->execute([
            $pubKey,
            $orderNum,
            $body['client_id']          ?? null,
            $body['invoice_id']         ?? null,
            $salesName,
            $assistantName,
            $body['customer_name'],
            $body['customer_phone']     ?? null,
            $body['customer_email']     ?? null,
            $body['customer_address']   ?? null,
            $body['job_name'],
            $body['material_type']      ?? null,
            $body['bahan_dari']         ?? null,
            $body['ukuran_items']       ?? $body['size'] ?? null,
            (int)($body['qty_total']    ?? $body['qty'] ?? 1),
            $body['priority']           ?? 'normal',
            $status,
            $dateIn,
            $body['deadline']           ?? null,
            (float)($body['total_price'] ?? 0),
            $body['extra_charges']      ?? null,
            (float)($body['diskon']      ?? 0),
            (float)($body['dp_amount']   ?? 0),
            (int)($body['is_paid']       ?? 0),
            $body['notes']              ?? null,
            $body['catatan_desainer']   ?? null,
            $body['catatan_produksi']   ?? null,
            $body['catatan_konsumen']   ?? null,
            $body['desain_referensi']   ?? $body['design_file'] ?? null,
            $now, $now,
        ]);
        $newId = (int)$pdo->lastInsertId();
        addHistory($pdo, $newId, null, $status, $jwt['name'] ?? $jwt['username'] ?? 'system');

        if ($sourceSqId > 0) {
            $updSq = $pdo->prepare("UPDATE SalesQuotations SET status = 'DEAL', converted_jo_id = ?, updatedAt = NOW() WHERE id = ? AND (converted_jo_id IS NULL OR converted_jo_id = 0)");
            $updSq->execute([$newId, $sourceSqId]);
            if ($updSq->rowCount() < 1) {
                throw new RuntimeException('SQ ini baru saja diproses oleh request lain');
            }
        }

        // Buat folder fiber langsung di backend (tidak lagi fire-and-forget dari frontend)
        // Folder fiber: pakai sales_name (pembuat nota), bukan nama login
        // Jika admin buat nota tapi sales_name diisi -> pakai sales_name, bukan "ADMIN"
        $financeName = $salesName ?: ($jwt['name'] ?? $jwt['username'] ?? 'unknown');
        createFiberFolder($pdo, $newId, $financeName,
            $body['customer_name'] ?? '',
            $body['customer_address'] ?? '',
            $body['customer_phone'] ?? ''
        );

        // Auto-insert Payment record jika DP > 0
        $dpAmt = (float)($body['dp_amount'] ?? 0);
        if ($dpAmt > 0) {
            syncInitialPayment(
                $pdo,
                $newId,
                $dpAmt,
                paymentMethodFrom($body['dp_payment_method'] ?? 'transfer'),
                cleanPaymentProofUrl($body['dp_payment_proof_url'] ?? null),
                $salesName,
                'DP saat buat nota'
            );
        }

        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonErr('Gagal membuat job: ' . $e->getMessage(), 500);
    }

    notifySSE('job_changed', ['action' => 'created', 'id' => $newId]);
    if ($sourceSqId > 0) notifySSE('sq_changed', ['action' => 'updated', 'id' => $sourceSqId]);
    syncToMitra($pdo, $newId);
    syncClientOmset($pdo, $newId);
    syncCashflowJobPaymentsForJob($pdo, $newId);

    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
    $stmt->execute([$newId]);
    echo json_encode($stmt->fetch());
    exit;
}

// ─── PUT: update / advance / demote ──────────────────────────────────────────
if ($method === 'PUT') {
    if (!$id) jsonErr('id wajib ada');
    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $job = $stmt->fetch();
    if (!$job) jsonErr('Job tidak ditemukan', 404);

    $actor = $jwt['name'] ?? $jwt['username'] ?? 'system';

    $myName  = $jwt['name'] ?? $jwt['username'] ?? '';
    $isAdmin = hasPermission($jwt, ['job_admin']);
    $isOwner = ($myName !== '' && (string)($job['sales_name'] ?? '') === $myName);

    if ($action === 'restore') {
        if (!$isAdmin) jsonErr('Akses ditolak: hanya admin yang bisa memulihkan job', 403);
        if (($job['status'] ?? '') !== 'DELETE') {
            jsonErr('Job ini tidak sedang berada di Trash', 422);
        }

        $restoreStatus = null;
        $hStmt = $pdo->prepare("
            SELECT from_status
            FROM JobOrderHistories
            WHERE job_order_id = ? AND to_status = 'DELETE' AND from_status IS NOT NULL AND from_status <> ''
            ORDER BY id DESC
            LIMIT 1
        ");
        $hStmt->execute([$id]);
        $restoreStatus = $hStmt->fetchColumn() ?: null;

        if (!$restoreStatus || !in_array($restoreStatus, STATUSES, true)) {
            $hStmt = $pdo->prepare("
                SELECT to_status
                FROM JobOrderHistories
                WHERE job_order_id = ? AND to_status <> 'DELETE'
                ORDER BY id DESC
                LIMIT 1
            ");
            $hStmt->execute([$id]);
            $restoreStatus = $hStmt->fetchColumn() ?: null;
        }

        if (!$restoreStatus || !in_array($restoreStatus, STATUSES, true)) {
            $restoreStatus = 'DP_MASUK';
        }

        $pdo->prepare("UPDATE JobDetails SET status = ?, updatedAt = NOW() WHERE id = ?")
            ->execute([$restoreStatus, $id]);
        addHistory($pdo, $id, 'DELETE', $restoreStatus, $actor, 'Dipulihkan dari Trash');
        notifySSE('job_changed', ['action' => 'restored', 'id' => $id, 'status' => $restoreStatus]);
        syncToMitra($pdo, $id);
        syncClientOmset($pdo, $id);
        $stmt->execute([$id]);
        echo json_encode($stmt->fetch());
        exit;
    }

    if (in_array($action, ['return-to-sq', 'return_to_sq', 'penawaran'], true)) {
        if (!$isAdmin && !$isOwner) jsonErr('Akses ditolak: bukan admin atau pembuat nota', 403);
        if ($job['status'] !== 'DP_MASUK') {
            jsonErr('Hanya nota berstatus DP Masuk yang bisa dikembalikan ke Penawaran', 422);
        }

        $payStmt = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total FROM Payments WHERE job_id = ?");
        $payStmt->execute([$id]);
        $pay = $payStmt->fetch() ?: ['cnt' => 0, 'total' => 0];
        if ((float)$pay['total'] > 0 || (float)($job['dp_amount'] ?? 0) > 0 || (int)($job['is_paid'] ?? 0) === 1) {
            jsonErr('Nota ini sudah memiliki pembayaran/DP. Hapus atau nolkan pembayaran dulu sebelum dikembalikan ke Penawaran.', 422);
        }

        $sqId = null;
        $sqNumber = null;
        $sqAction = 'updated';

        try {
            $pdo->beginTransaction();

            $sqStmt = $pdo->prepare("
                SELECT id, quote_number
                FROM SalesQuotations
                WHERE converted_jo_id = ? AND status != 'DELETE'
                ORDER BY id DESC
                LIMIT 1
            ");
            $sqStmt->execute([$id]);
            $sq = $sqStmt->fetch();

            if ($sq) {
                $sqId = (int)$sq['id'];
                $sqNumber = $sq['quote_number'];
                $pdo->prepare("
                    UPDATE SalesQuotations
                    SET status = 'PENAWARAN',
                        converted_jo_id = NULL,
                        createdAt = CASE WHEN createdAt < DATE_SUB(NOW(), INTERVAL 7 DAY) THEN NOW() ELSE createdAt END,
                        updatedAt = NOW()
                    WHERE id = ?
                ")->execute([$sqId]);
            } else {
                $sqAction = 'created';
                $sqNumber = generateSqNumber($pdo);
                $pdo->prepare(
                    "INSERT INTO SalesQuotations
	                     (quote_number, sales_name, assistant_name, customer_name, customer_phone, customer_address, material_type,
	                      bahan_dari, ukuran_items, qty_total, total_price, extra_charges, diskon, notes, referensi_motif,
	                      status, createdAt, updatedAt)
	                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())"
                )->execute([
                    $sqNumber,
                    $job['sales_name']        ?? null,
                    $job['assistant_name']    ?? null,
                    $job['customer_name']     ?? '',
                    $job['customer_phone']    ?? null,
                    $job['customer_address']  ?? null,
                    $job['material_type']     ?? null,
                    $job['bahan_dari']        ?? null,
                    $job['ukuran_items']      ?? null,
	                    (int)($job['qty_total']     ?? 0),
	                    (float)($job['total_price'] ?? 0),
	                    $job['extra_charges']      ?? null,
	                    (float)($job['diskon']      ?? 0),
                    $job['notes']            ?? null,
                    $job['desain_referensi'] ?? null,
                    'PENAWARAN',
                ]);
                $sqId = (int)$pdo->lastInsertId();
            }

            $pdo->prepare("UPDATE JobDetails SET status = 'DELETE', updatedAt = NOW() WHERE id = ?")
                ->execute([$id]);
            addHistory($pdo, $id, $job['status'], 'DELETE', $actor, 'Dikembalikan ke Penawaran' . ($sqNumber ? ' (' . $sqNumber . ')' : ''));

            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonErr('Gagal mengembalikan ke Penawaran: ' . $e->getMessage(), 500);
        }

        notifySSE('job_changed', ['action' => 'deleted', 'id' => $id]);
        notifySSE('sq_changed', ['action' => $sqAction, 'id' => $sqId]);
        syncToMitra($pdo, $id);
        syncClientOmset($pdo, $id);
        echo json_encode(['success' => true, 'jobId' => $id, 'sqId' => $sqId, 'quote_number' => $sqNumber, 'status' => 'PENAWARAN']);
        exit;
    }

    if ($action === 'advance' || $action === 'demote') {
        $canChangeStatus = $isAdmin || $isOwner || hasPermission($jwt, ['job_produksi', 'job_finishing']);
        if (!$canChangeStatus) jsonErr('Akses ditolak: bukan admin, pembuat nota, produksi, atau finishing', 403);
        $actionBody = json_decode(file_get_contents('php://input'), true) ?: [];
        $expectedStatus = trim((string)($actionBody['expected_status'] ?? ''));
        if ($expectedStatus !== '' && $expectedStatus !== (string)$job['status']) {
            $job['already_changed'] = true;
            echo json_encode($job);
            exit;
        }

        $fromStatus = (string)$job['status'];
        $idx = array_search($fromStatus, STATUSES, true);
        if ($idx === false) jsonErr('Status tidak dikenal');
        if ($action === 'advance') {
            if ($idx >= count(STATUSES) - 1) jsonErr('Sudah di status akhir');
            $newStatus = STATUSES[$idx + 1];
        } else {
            if ($idx <= 0) jsonErr('Sudah di status awal');
            $newStatus = STATUSES[$idx - 1];
        }
        if (!$isAdmin && $action === 'advance' && jobStatusRequiresDxf($newStatus) && !jobHasActiveDxf($pdo, $id)) {
            jsonErr('Tidak bisa masuk Antri Cutting: file DXF belum terhubung ke nota ini.', 422);
        }
        $upd = $pdo->prepare("UPDATE JobDetails SET status=?, updatedAt=NOW() WHERE id=? AND status=?");
        $upd->execute([$newStatus, $id, $fromStatus]);
        if ($upd->rowCount() < 1) {
            $stmt->execute([$id]);
            $fresh = $stmt->fetch();
            if ($fresh) $fresh['already_changed'] = true;
            echo json_encode($fresh ?: ['already_changed' => true, 'id' => $id]);
            exit;
        }

        $approvedStatuses = ['SVG_TO_DXF','ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','SELESAI'];
        if (in_array($newStatus, $approvedStatuses, true)) {
            try {
                designImageEnsureColumns($pdo);
                $subStmt = $pdo->prepare(
                    "SELECT COALESCE(NULLIF(jpg_clean_path, ''), NULLIF(jpg_path, '')) AS approved_path
                     FROM DesignSubmissions
                     WHERE job_order_id = ?
                       AND (COALESCE(jpg_clean_path, '') != '' OR COALESCE(jpg_path, '') != '')
                       AND (notes IS NULL OR notes NOT LIKE 'REVISI:%')
                     ORDER BY revision_num DESC, id DESC
                     LIMIT 1"
                );
                $subStmt->execute([$id]);
                $latestJpg = $subStmt->fetchColumn();
                if ($latestJpg) {
                    $pdo->prepare("UPDATE JobDetails SET foto_approved = ? WHERE id = ?")
                        ->execute([$latestJpg, $id]);
                }
            } catch (Exception $e) { /* non-fatal */ }
        }

        addHistory($pdo, $id, $fromStatus, $newStatus, $actor,
            $action === 'advance' ? 'Maju status' : 'Mundur status');
        notifySSE('job_changed', ['action' => 'status', 'id' => $id, 'status' => $newStatus]);
        syncToMitra($pdo, $id);
        $stmt->execute([$id]);
        echo json_encode($stmt->fetch());
        exit;
    }

    // Update fields biasa
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    // QC checklist: produksi/finishing boleh update tanpa harus admin/owner
    $isQcCheckOnly  = (count($body) === 1 && array_key_exists('qc_checklist', $body));
    $isCutOnly      = (count($body) === 1 && array_key_exists('cutting_checklist', $body));
    // QC checklist: admin, owner, produksi, finishing
    $canQc = $isAdmin || $isOwner || hasPermission($jwt, ['job_produksi', 'job_finishing']);
    // Cutting checklist: HANYA admin + produksi (sales/finishing tidak boleh)
    $canCut = $isAdmin || hasPermission($jwt, ['job_produksi']);
    if ($isQcCheckOnly && !$canQc) jsonErr('Akses ditolak: tidak bisa update QC checklist', 403);
    if ($isCutOnly && !$canCut) jsonErr('Akses ditolak: hanya admin & produksi yang bisa update progress cutting', 403);
    if (!$isQcCheckOnly && !$isCutOnly && !$isAdmin && !$isOwner) jsonErr('Akses ditolak: bukan admin atau pembuat nota', 403);
    if (($job['status'] ?? '') === 'SELESAI' && (array_key_exists('extra_charges', $body) || array_key_exists('total_price', $body))) {
        jsonErr('Job selesai tidak bisa diubah biaya tambahan', 403);
    }

    // PROTEKSI: jangan overwrite phone dengan masked value (****XXXX)
    if (isset($body['customer_phone']) && str_starts_with($body['customer_phone'], '****')) {
        unset($body['customer_phone']);
    }

    // Validasi deadline: hanya tolak jika tanggal ada di tabel Holidays (Minggu tetap masuk kerja)
    if (!empty($body['deadline']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $body['deadline'])) {
        $dlDate = new \DateTime($body['deadline']);
        $md = $dlDate->format('m-d');
        $hStmt = $pdo->prepare("SELECT name FROM Holidays WHERE date = ? OR (recurring = 1 AND DATE_FORMAT(date, '%m-%d') = ?) LIMIT 1");
        $hStmt->execute([$body['deadline'], $md]);
        $hName = $hStmt->fetchColumn();
        if ($hName) jsonErr("Deadline tidak bisa di hari libur: $hName");
    }

    $allowed = [
        'customer_name','customer_phone','customer_email','customer_address',
        'job_name','material_type','bahan_dari','ukuran_items','qty_total','priority',
        'status','date_in','deadline','total_price','extra_charges','diskon','dp_amount','is_paid',
        'notes','catatan_desainer','catatan_produksi','catatan_konsumen',
        'desain_referensi','assistant_name','client_id','qc_checklist','cutting_checklist',
        // sales_name TIDAK boleh diubah saat edit — tetap milik pembuat asli
    ];
    $sets = []; $vals = [];
    $intFields = ['is_paid', 'qty_total', 'priority_order'];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $body)) {
            $sets[] = "`$f` = ?";
            $v = $body[$f];
            if (in_array($f, $intFields)) {
                $vals[] = ($v === '' || $v === null) ? 0 : (int)$v;
            } else {
                $vals[] = $v === '' ? null : $v;
            }
        }
    }
    // Backward compat: frontend masih kirim 'size' atau 'qty'
    if (!array_key_exists('ukuran_items', $body) && array_key_exists('size', $body)) {
        $sets[] = '`ukuran_items` = ?';
        $vals[] = $body['size'] === '' ? null : $body['size'];
    }
    if (!array_key_exists('qty_total', $body) && array_key_exists('qty', $body)) {
        $sets[] = '`qty_total` = ?';
        $vals[] = (int)$body['qty'];
    }
    if (!array_key_exists('desain_referensi', $body) && array_key_exists('design_file', $body)) {
        $sets[] = '`desain_referensi` = ?';
        $vals[] = $body['design_file'] === '' ? null : $body['design_file'];
    }

    if (!$sets) jsonErr('Tidak ada field yang diupdate');
    if (!$isAdmin && isset($body['status']) && $body['status'] !== $job['status'] && jobStatusRequiresDxf((string)$body['status']) && !jobHasActiveDxf($pdo, $id)) {
        jsonErr('Tidak bisa masuk status cutting: file DXF belum terhubung ke nota ini.', 422);
    }
    $sets[] = 'updatedAt = NOW()';
    $vals[] = $id;

	    $extraChargeChanged = array_key_exists('extra_charges', $body)
	        && (string)($body['extra_charges'] ?? '') !== (string)($job['extra_charges'] ?? '');
	    $totalChanged = array_key_exists('total_price', $body)
	        && abs((float)$body['total_price'] - (float)($job['total_price'] ?? 0)) >= 0.5;

	    $pdo->prepare("UPDATE JobDetails SET " . implode(', ', $sets) . " WHERE id = ?")
	        ->execute($vals);

	    if ($extraChargeChanged || $totalChanged) {
	        addHistory($pdo, $id, $job['status'], $body['status'] ?? $job['status'], $actor, 'Biaya tambahan diperbarui');
	    }

	    $replaceCashflowAttachment = array_key_exists('dp_payment_proof_url', $body);
	    if (array_key_exists('dp_amount', $body) || array_key_exists('dp_payment_method', $body) || $replaceCashflowAttachment) {
	        $dpAmt = array_key_exists('dp_amount', $body) ? (float)$body['dp_amount'] : (float)($job['dp_amount'] ?? 0);
	        if ($dpAmt > 0) {
	            syncInitialPayment(
	                $pdo,
	                $id,
	                $dpAmt,
	                paymentMethodFrom($body['dp_payment_method'] ?? 'transfer'),
	                cleanPaymentProofUrl($body['dp_payment_proof_url'] ?? null),
	                $actor,
	                'DP saat buat nota'
	            );
	        }
	    }

	    if (isset($body['status']) && $body['status'] !== $job['status']) {
	        addHistory($pdo, $id, $job['status'], $body['status'], $actor, 'Update manual');
	    }

    // Jika is_paid berubah dari 0 → 1, hitung komisi (sama seperti tandai-lunas.php)
    if (isset($body['is_paid']) && (int)$body['is_paid'] === 1 && !$job['is_paid']) {
        try { calculateCommission($pdo, $id); } catch (Exception $e) { /* silent */ }
    }

    notifySSE('job_changed', ['action' => 'updated', 'id' => $id]);
    syncToMitra($pdo, $id);
    syncClientOmset($pdo, $id);
    syncCashflowJobPaymentsForJob($pdo, $id, $replaceCashflowAttachment ?? false);
    $stmt->execute([$id]);
    echo json_encode($stmt->fetch());
    exit;
}

// ─── DELETE ───────────────────────────────────────────────────────────────────
if ($method === 'DELETE') {
    if (!$id) jsonErr('id wajib ada');
    $dStmt = $pdo->prepare("SELECT sales_name, status FROM JobDetails WHERE id = ? LIMIT 1");
    $dStmt->execute([$id]);
    $dJob = $dStmt->fetch();
    if (!$dJob) jsonErr('Job tidak ditemukan', 404);
    $dMyName  = $jwt['name'] ?? $jwt['username'] ?? '';
    $dIsAdmin = hasPermission($jwt, ['job_admin']);
    $dIsOwner = ($dMyName !== '' && (string)($dJob['sales_name'] ?? '') === $dMyName);
    if (!$dIsAdmin && !$dIsOwner) jsonErr('Akses ditolak: bukan admin atau pembuat nota', 403);
    $pdo->prepare("UPDATE JobDetails SET status='DELETE', updatedAt=NOW() WHERE id=?")->execute([$id]);
    $actor = $jwt['name'] ?? $jwt['username'] ?? 'system';
    addHistory($pdo, $id, $dJob['status'] ?? null, 'DELETE', $actor, 'Dihapus');
    notifySSE('job_changed', ['action' => 'deleted', 'id' => $id]);
    syncToMitra($pdo, $id);
    syncClientOmset($pdo, $id);
    echo json_encode(['success' => true]);
    exit;
}

jsonErr('Method not allowed', 405);
