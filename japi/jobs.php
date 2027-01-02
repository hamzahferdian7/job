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
require_once dirname(__DIR__) . '/app/Order/JobDeadlinePolicy.php';
require_once dirname(__DIR__) . '/app/Order/QuotationMalReference.php';
require_once dirname(__DIR__) . '/app/WhatsApp/DraftSizeAccess.php';

use App\Order\QuotationMalReference;

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, Idempotency-Key');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

const STATUSES = ['DP_MASUK','PROSES_DESAIN','REVIEW_DESAIN','SVG_TO_DXF',
                  'ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'];

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

/**
 * Caption respons: transaksi utama dikirim ke browser sebelum pekerjaan ringan
 * pascarespons; Mitra/Cashflow sudah dipindahkan ke worker outbox terpisah.
 */
function finishJsonForClient(array $payload): void {
    echo json_encode($payload);
    if (function_exists('fastcgi_finish_request')) {
        ignore_user_abort(true);
        fastcgi_finish_request();
    }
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
    foreach ($roles as $r) {
        if (in_array($r, $perms)) return true;
    }
    return false;
}

/**
 * Caption: koordinat realtime hanya boleh keluar kepada admin atau sales yang
 * namanya tercatat sebagai penanggung jawab nota tersebut.
 */
function redactDeliveryLocation(array $job, array $jwt): array {
    // Caption: tentukan tempo di server sebelum data pelanggan disamarkan.
    $job['mitra_tempo'] = MitraTempo::applies($job);
    $name = trim((string)($jwt['name'] ?? $jwt['username'] ?? ''));
    $isAdmin = hasPermission($jwt, ['job_admin']);
    $isResponsibleSales = hasPermission($jwt, ['job_finance'])
        && $name !== ''
        && strcasecmp(trim((string)($job['sales_name'] ?? '')), $name) === 0;
    if (!$isAdmin && !$isResponsibleSales) {
        foreach (['delivery_last_lat','delivery_last_lng','delivery_last_accuracy_m','delivery_last_seen_at'] as $field) {
            unset($job[$field]);
        }
    }
    return $job;
}

/** Caption: metode, alamat pelanggan, dan koordinat lama dinormalisasi sebelum SQL. */
function normalizeDeliveryInput(array &$body, bool $applyDefault = true): void {
    if ($applyDefault || array_key_exists('delivery_method', $body)) {
        $method = strtoupper(trim((string)($body['delivery_method'] ?? 'PICKUP')));
        $body['delivery_method'] = $method === 'DELIVERY' ? 'DELIVERY' : 'PICKUP';
    }
    // Caption: saat Diantar, alamat pelanggan otomatis menjadi alamat tujuan tunggal.
    if (($body['delivery_method'] ?? '') === 'DELIVERY' && array_key_exists('customer_address', $body)) {
        $body['delivery_address'] = trim((string)($body['customer_address'] ?? ''));
    }
    foreach (['delivery_lat', 'delivery_lng'] as $field) {
        if (array_key_exists($field, $body)) {
            $value = trim((string)($body[$field] ?? ''));
            $body[$field] = $value === '' ? null : (is_numeric($value) ? (float)$value : $value);
        }
    }
    // Caption: tanggal kosong disimpan sebagai NULL agar pembuatan nota dari SQ tidak ditolak kolom DATE.
    if (array_key_exists('delivery_scheduled_date', $body)) {
        $value = trim((string)($body['delivery_scheduled_date'] ?? ''));
        $body['delivery_scheduled_date'] = $value === '' ? null : $value;
    }
}

/** Caption: pengantaran memakai alamat pelanggan dan titik peta tanpa alamat tujuan kedua. */
function validateDeliveryInput(PDO $pdo, array $body): void {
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
            jsonErr('Tanggal pengantaran tidak sesuai jadwal armada atau merupakan hari libur');
        }
    }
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
    if (in_array($to, ['SELESAI', 'DELETE'], true)) {
        // Caption: reset fisik bersifat best-effort; resolver tetap fail-closed dari status/riwayat job.
        try { draftSizeAccessInvalidate($pdo, $jobId, $to); } catch (Throwable $error) {}
    }
}

function paymentMethodFrom($value): string {
    return in_array($value, ['transfer', 'tunai', 'qris', 'tempo'], true) ? $value : 'transfer';
}

/** Caption metode Nota: input manual ditolak jika bukan Tunai atau Transfer; QRIS Toko dan histori tetap memakai jalurnya sendiri. */
function manualJobPaymentMethodFrom($value): string {
    $method = strtolower(trim((string)$value));
    if (!in_array($method, ['transfer', 'tunai'], true)) {
        throw new InvalidArgumentException('Metode pembayaran Nota hanya boleh Tunai atau Transfer.');
    }
    return $method;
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
// Caption performa GET: daftar/detail hanya membaca skema yang sudah terpasang;
// pemeriksaan migrasi tetap wajib untuk seluruh request yang mengubah data.
$pdo    = getDB($method !== 'GET');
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
        if (jobWaStageCanManage($jwt,(string)$job['sales_name']) && ($undoView = jobWaStageUndo($pdo))) {
            $job['wa_stage_history'] = $undoView->publicRows($id);
        }
        // Hanya detail tunggal yang menyiapkan QRIS untuk cetak dan pengiriman nota.
        require_once dirname(__DIR__) . '/app/Order/JobQris.php';
        $job['job_payment'] = JobQris::detail($job);
        // Rincian harga hanya untuk admin pada kartu tunggal, tanpa membebani daftar.
        if (hasPermission($jwt, ['job_admin']) && MitraTempo::applies($job) && !$job['is_paid']
            && in_array($job['status'], ['SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'], true)) {
            require_once dirname(__DIR__).'/app/Order/TempoDesign.php';
            try {
                $job['tempo_design'] = TempoDesign::quote($pdo, $job);
            } catch (DomainException $e) {
                $job['tempo_design'] = ['error'=>$e->getMessage()];
            } catch (Throwable $e) {
                error_log('Rincian desain: '.$e->getMessage());
                $job['tempo_design'] = ['error'=>'Belum bisa membaca harga Mitra.'];
            }
        }
        echo json_encode(redactDeliveryLocation($job, $jwt));
    } else {
        $limit          = max(1, min((int)($_GET['limit'] ?? 500), 1000));
        $statusFilter   = trim((string)($_GET['status'] ?? ''));
        $fromFilter     = trim((string)($_GET['from'] ?? ''));
        $deadlineFilter = trim((string)($_GET['deadline'] ?? ''));
        $scopeFilter    = trim((string)($_GET['scope'] ?? ''));
        $idsFilter      = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))), static fn(int $id): bool => $id > 0)));
        if (count($idsFilter) > 200) $idsFilter = array_slice($idsFilter, 0, 200);
        $viewMode       = (string)($_GET['view'] ?? '');
        $listView       = $viewMode === 'list';
        $warmView       = $viewMode === 'warm';

        // Caption Trash: DELETE valid hanya sebagai filter baca, bukan status alur produksi.
        if ($statusFilter !== '' && $statusFilter !== 'DELETE' && !in_array($statusFilter, STATUSES, true)) {
            jsonErr('Status tidak dikenal', 422);
        }
        if ($fromFilter !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromFilter)) {
            jsonErr('Filter tanggal awal tidak valid', 422);
        }
        if ($deadlineFilter !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadlineFilter)) {
            jsonErr('Filter deadline tidak valid', 422);
        }
        if ($scopeFilter !== '' && !in_array($scopeFilter, ['active', 'overdue', 'near-deadline', 'unpaid'], true)) {
            jsonErr('Scope daftar tidak dikenal', 422);
        }

        if ($statusFilter === 'DELETE') {
            $where = ["status = 'DELETE'"];
            $params = [];
            if ($fromFilter !== '') {
                $where[] = 'updatedAt >= ?';
                $params[] = $fromFilter . ' 00:00:00';
            }
            $stmt = $pdo->prepare('SELECT * FROM JobDetails WHERE ' . implode(' AND ', $where) . " ORDER BY updatedAt DESC LIMIT {$limit}");
            $stmt->execute($params);
        } else {
            // Caption payload daftar: kartu hanya menerima kolom yang dipakai;
            // catatan, foto, checklist, lokasi GPS, dan lampiran tetap di endpoint detail per ID.
            $select = $listView
                ? 'jd.id, jd.public_key, jd.order_number, jd.client_id, jd.invoice_id, jd.sales_name, jd.assistant_name,
                   jd.customer_name, jd.customer_phone, jd.customer_email, jd.customer_address,
                   jd.job_name, jd.material_type, jd.bahan_dari,
                   jd.ukuran_items, jd.qty_total, jd.priority, jd.status, jd.date_in, jd.deadline,
                   jd.total_price, jd.extra_charges, jd.diskon, jd.dp_amount, jd.is_paid,
                   jd.desain_referensi, jd.file_svg, jd.file_dxf, jd.delivery_method,
                   jd.delivery_address, jd.delivery_scheduled_date, jd.createdAt, jd.updatedAt'
                : 'jd.*';
            $where = ["jd.status != 'DELETE'"];
            $params = [];
            if ($statusFilter !== '') {
                $where[] = 'jd.status = ?';
                $params[] = $statusFilter;
            }
            if ($idsFilter) {
                $where[] = 'jd.id IN (' . implode(',', array_fill(0, count($idsFilter), '?')) . ')';
                array_push($params, ...$idsFilter);
            }
            if ($deadlineFilter !== '') {
                $where[] = 'jd.deadline = ?';
                $params[] = $deadlineFilter;
            }
            if ($scopeFilter === 'active') {
                $where[] = "jd.status != 'SELESAI'";
            } elseif ($scopeFilter === 'overdue') {
                // Caption sinkronisasi: panel memakai definisi yang sama dengan angka kartu statistik.
                $where[] = \App\Order\JobDeadlinePolicy::overdueSql('jd');
            } elseif ($scopeFilter === 'near-deadline') {
                $where[] = "jd.status NOT IN ('SELESAI','SIAP_JEMPUT','DALAM_PENGANTARAN')";
                $where[] = 'jd.deadline BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 2 DAY)';
            } elseif ($scopeFilter === 'unpaid') {
                $where[] = "(jd.status != 'SELESAI' OR " . MitraTempo::sql('jd') . ")";
                $where[] = '(jd.is_paid IS NULL OR jd.is_paid = 0)';
                $where[] = 'jd.total_price > 0';
                $where[] = '(jd.total_price - COALESCE(jd.diskon,0) - COALESCE(jd.dp_amount,0)) > 0';
            }
            if ($fromFilter !== '' && $scopeFilter !== 'unpaid') {
                if ($statusFilter === 'SELESAI') {
                    $where[] = 'jd.createdAt >= ?';
                    $params[] = $fromFilter . ' 00:00:00';
                } elseif ($statusFilter === '' && !$idsFilter) {
                    // Caption keselamatan produksi: rentang hanya memangkas histori
                    // Selesai; seluruh pekerjaan aktif tetap ikut walau dibuat lebih lama.
                    $where[] = "(jd.createdAt >= ? OR jd.status != 'SELESAI')";
                    $params[] = $fromFilter . ' 00:00:00';
                }
            }
            // Caption urutan histori: kandidat Selesai dipilih dari pembaruan terbaru sebelum LIMIT diterapkan.
            $orderBy = $statusFilter === 'SELESAI'
                ? 'jd.updatedAt DESC, jd.id DESC'
                : "CASE WHEN jd.deadline IS NOT NULL AND jd.deadline < CURDATE() THEN 0 ELSE 1 END ASC,
                      jd.deadline ASC, jd.id DESC";
            $sql = "SELECT {$select},
                       (SELECT MIN(h.createdAt) FROM JobOrderHistories h WHERE h.job_order_id = jd.id AND h.to_status = 'SIAP_JEMPUT') AS siap_jemput_at
                    FROM JobDetails jd WHERE " . implode(' AND ', $where) . "
                    ORDER BY {$orderBy}
                    LIMIT {$limit}";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        }
        $rows = $stmt->fetchAll();
        if ($warmView && $statusFilter !== 'DELETE' && $rows) {
            // Caption cache detail: satu query batch menyiapkan riwayat seluruh Nota
            // latar belakang agar klik kartu tidak membuat antrean request per Nota.
            $rowIndexes = [];
            foreach ($rows as $index => $row) {
                $rowIndexes[(int)$row['id']] = $index;
                $rows[$index]['history'] = [];
            }
            $jobIds = array_keys($rowIndexes);
            $historyStmt = $pdo->prepare(
                'SELECT * FROM JobOrderHistories WHERE job_order_id IN ('
                . implode(',', array_fill(0, count($jobIds), '?'))
                . ') ORDER BY job_order_id ASC, id ASC'
            );
            $historyStmt->execute($jobIds);
            foreach ($historyStmt->fetchAll(PDO::FETCH_ASSOC) as $history) {
                $jobId = (int)($history['job_order_id'] ?? 0);
                if (isset($rowIndexes[$jobId])) {
                    $rows[$rowIndexes[$jobId]]['history'][] = $history;
                }
            }
        }
        // Caption voucher utama: admin/sales menerima ringkasan aman agar tombol pakai tampil tanpa membuka detail.
        if ($statusFilter !== 'DELETE' && hasPermission($jwt, ['job_admin', 'job_finance'])) {
            $rows = (new ReviewVoucherService($pdo))->attachAvailableVoucherSummaries($rows);
        }
        $rows = array_map(static fn(array $row): array => redactDeliveryLocation($row, $jwt), $rows);
        echo json_encode(['data' => $rows]);
    }
    exit;
}

// ─── POST: buat job baru ──────────────────────────────────────────────────────
if ($method === 'POST') {
    if (!hasPermission($jwt, ['job_admin', 'job_finance'])) jsonErr('Akses ditolak', 403);
    $rawBody = file_get_contents('php://input') ?: '';
    $body = json_decode($rawBody, true) ?: [];

    // Caption idempotensi: retry pembuatan Nota memakai respons pertama dan tidak membuat nomor baru.
    try {
        $idempotencyClaim = beginMutationIdempotency($pdo, 'jobs:create', $rawBody);
    } catch (InvalidArgumentException $error) {
        jsonErr($error->getMessage(), 422);
    }
    if (replayMutationIdempotency($idempotencyClaim)) exit;
    if (rejectProcessingMutationIdempotency($idempotencyClaim)) exit;
    register_shutdown_function(static function () use ($pdo, &$idempotencyClaim): void {
        if (!empty($idempotencyClaim['owner'])) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            releaseMutationIdempotency($pdo, $idempotencyClaim);
        }
    });

    $required = ['customer_name', 'job_name'];
    foreach ($required as $f) {
        if (empty($body[$f])) jsonErr("Field $f wajib diisi");
    }

    try {
        $dpPaymentMethod = manualJobPaymentMethodFrom($body['dp_payment_method'] ?? 'transfer');
        $settlementMethod = manualJobPaymentMethodFrom($body['settlement_method'] ?? $body['dp_payment_method'] ?? 'tunai');
    } catch (InvalidArgumentException $error) {
        jsonErr($error->getMessage(), 422);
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
            $sqStmt = $pdo->prepare("SELECT * FROM SalesQuotations WHERE id = ? LIMIT 1 FOR UPDATE");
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
                $existingJobResponse = redactDeliveryLocation($existingJob, $jwt);
                completeMutationIdempotency($pdo, $idempotencyClaim, $existingJobResponse);
                $pdo->commit();
                $idempotencyClaim['owner'] = false;
                echo json_encode($existingJobResponse);
                exit;
            }

            if (($sourceSq['status'] ?? '') !== 'PENAWARAN') {
                throw new RuntimeException('SQ ini sudah tidak berstatus Penawaran');
            }
            // Caption identitas pelanggan: nilai kosong dari cache/form lama tidak boleh
            // menghapus nama, nomor HP, atau alamat yang sudah sah tersimpan pada SQ.
            foreach (['customer_name','customer_phone','customer_address'] as $field) {
                if (trim((string)($body[$field] ?? '')) === '') {
                    $body[$field] = $sourceSq[$field] ?? null;
                }
            }
            foreach (['delivery_method','delivery_address','delivery_lat','delivery_lng','delivery_maps_url','delivery_scheduled_date'] as $field) {
                if (!array_key_exists($field, $body)) $body[$field] = $sourceSq[$field] ?? null;
            }
            // Caption +Mal: payload browser lama boleh kehilangan tautan foto, tetapi data transaksi Nota tetap dipertahankan.
            $body['ukuran_items'] = QuotationMalReference::mergeItemPayload(
                $body['ukuran_items'] ?? $body['size'] ?? null,
                $sourceSq['ukuran_items'] ?? null
            );
            $body['desain_referensi'] = QuotationMalReference::transferReferenceGallery(
                $body['desain_referensi'] ?? $body['design_file'] ?? null,
                $sourceSq['referensi_motif'] ?? null,
                $body['ukuran_items']
            );
        }

        // Caption pemisahan: semua jalur pembuatan Nota menolak foto +Mal di galeri desain.
        $body['desain_referensi'] = QuotationMalReference::filterReferenceGallery(
            $body['desain_referensi'] ?? $body['design_file'] ?? null,
            $body['ukuran_items'] ?? $body['size'] ?? null
        );

        normalizeDeliveryInput($body);
        validateDeliveryInput($pdo, $body);

        $orderNum   = generateOrderNumber($pdo);
        $now        = date('Y-m-d H:i:s');
        $dateIn     = $body['date_in'] ?? date('Y-m-d');
        // Caption: pesanan tempo baru tidak boleh membuat transaksi kas lokal.
        if (MitraTempo::applies(['date_in' => $dateIn] + $body) && (!empty($body['is_paid']) || (float)($body['dp_amount'] ?? 0) != 0)) {
            throw new RuntimeException(MitraTempo::MESSAGE);
        }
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
              delivery_method, delivery_address, delivery_lat, delivery_lng, delivery_maps_url, delivery_scheduled_date,
              job_name, material_type, bahan_dari, ukuran_items, stair_details, qty_total, priority,
              status, date_in, deadline, total_price, extra_charges, diskon, dp_amount, is_paid,
              notes, catatan_desainer, catatan_produksi, catatan_konsumen,
              desain_referensi, createdAt, updatedAt)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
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
            $body['delivery_method']    ?? 'PICKUP',
            $body['delivery_address']   ?? null,
            $body['delivery_lat']       ?? null,
            $body['delivery_lng']       ?? null,
            $body['delivery_maps_url']  ?? null,
            $body['delivery_scheduled_date'] ?? null,
            $body['job_name'],
            $body['material_type']      ?? null,
            $body['bahan_dari']         ?? null,
            $body['ukuran_items']       ?? $body['size'] ?? null,
            $body['stair_details']      ?? null,
            (int)($body['qty_total']    ?? $body['qty'] ?? 1),
            $body['priority']           ?? 'normal',
            $status,
            $dateIn,
            $body['deadline']           ?? null,
            (float)($body['total_price'] ?? 0),
            $body['extra_charges']      ?? null,
            (float)($body['diskon']      ?? 0),
            (float)($body['dp_amount']   ?? 0),
            0,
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

        // Caption: DP dan status Lunas selalu dibentuk dari ledger Payments;
        // kolom ringkasan JobDetails tidak lagi menjadi sumber data mandiri.
        $dpAmt = (float)($body['dp_amount'] ?? 0);
        if ($dpAmt > 0) {
            syncInitialPayment(
                $pdo,
                $newId,
                $dpAmt,
                $dpPaymentMethod,
                cleanPaymentProofUrl($body['dp_payment_proof_url'] ?? null),
                $salesName,
                'DP saat buat nota'
            );
        }
        if ((int)($body['is_paid'] ?? 0) === 1) {
            settleJobRemainingPayment(
                $pdo,
                $newId,
                $salesName,
                $settlementMethod,
                cleanPaymentProofUrl($body['dp_payment_proof_url'] ?? null),
                false
            );
        } elseif ($dpAmt > 0) {
            recalcJobPayment($pdo, $newId);
        }

        // Caption atomik: job, outbox, dan respons idempotensi disahkan dalam transaksi yang sama.
        enqueueJobIntegrationSync($pdo, $newId, true, true);
        $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
        $stmt->execute([$newId]);
        $jobResponse = redactDeliveryLocation($stmt->fetch(), $jwt);
        completeMutationIdempotency($pdo, $idempotencyClaim, $jobResponse);
        $pdo->commit();
        $idempotencyClaim['owner'] = false;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        releaseMutationIdempotency($pdo, $idempotencyClaim ?? []);
        $idempotencyClaim['owner'] = false;
        if ($e->getMessage() === MitraTempo::MESSAGE) jsonErr(MitraTempo::MESSAGE, 422);
        jsonErr('Gagal membuat job: ' . $e->getMessage(), 500);
    }

    syncClientOmset($pdo, $newId);
    finishJsonForClient($jobResponse);

    // Caption realtime: integrasi berat sudah menjadi tanggung jawab worker outbox.
    notifySSE('job_changed', ['action' => 'created', 'id' => $newId]);
    if ($sourceSqId > 0) notifySSE('sq_changed', ['action' => 'updated', 'id' => $sourceSqId]);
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

    $myName  = trim((string)($jwt['name'] ?? $jwt['username'] ?? ''));
    $isAdmin = hasPermission($jwt, ['job_admin']);
    $isOwner = ($myName !== '' && strcasecmp(trim((string)($job['sales_name'] ?? '')), $myName) === 0);

    // Izin khusus harga desain tidak membuka edit umum pada pekerjaan selesai.
    if ($action === 'tempo-design') {
        if (!$isAdmin) jsonErr('Hanya admin yang dapat mengisi biaya desain.', 403);
        require_once dirname(__DIR__).'/app/Order/TempoDesign.php';
        $pdo->beginTransaction();
        try {
            TempoDesign::save($pdo,$id,json_decode(file_get_contents('php://input'),true) ?: [],$actor);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof DomainException) jsonErr($e->getMessage(),409);
            error_log('Simpan desain: '.$e->getMessage());
            jsonErr('Biaya desain gagal disimpan.',500);
        }
        $synced = false;
        try {
            TempoWebhook::send($pdo,$id);
            $stmt->execute([$id]);
            $current = $stmt->fetch();
            $synced = !TempoDesign::quote($pdo,$current)['pending'];
        } catch (Throwable $e) {
            error_log('Sinkron desain: '.$e->getMessage());
        }
        syncClientOmset($pdo,$id);
        notifySSE('job_changed',['action'=>'updated','id'=>$id]);
        echo json_encode(['synced'=>$synced]);
        exit;
    }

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
        enqueueJobIntegrationSync($pdo, $id, true, false);
        syncClientOmset($pdo, $id);
        shopNotifyWaGroupForJob($pdo, $id, 'status', [
            'from_status' => 'DELETE',
            'to_status' => $restoreStatus,
            'actor' => $actor,
            'note' => 'Dipulihkan dari Trash',
        ]);
        $stmt->execute([$id]);
        echo json_encode(redactDeliveryLocation($stmt->fetch(), $jwt));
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

            // Caption voucher: kembali ke Penawaran juga menghapus job, jadi subsidi harus dilepas sebelum diskon disalin ke SQ.
            $voucherRelease = (new ReviewVoucherService($pdo))->releaseFromDeletedJob($id, $actor);
            $job['diskon'] = $voucherRelease['new_discount'];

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
                        stair_details = ?,
                        delivery_method = ?,
                        delivery_address = ?,
                        delivery_lat = ?,
                        delivery_lng = ?,
                        delivery_maps_url = ?,
                        delivery_scheduled_date = ?,
                        createdAt = CASE WHEN createdAt < DATE_SUB(NOW(), INTERVAL 7 DAY) THEN NOW() ELSE createdAt END,
                        updatedAt = NOW()
                    WHERE id = ?
                ")->execute([
                    $job['stair_details'] ?? null,
                    $job['delivery_method'] ?? 'PICKUP',
                    $job['delivery_address'] ?? null,
                    $job['delivery_lat'] ?? null,
                    $job['delivery_lng'] ?? null,
                    $job['delivery_maps_url'] ?? null,
                    $job['delivery_scheduled_date'] ?? null,
                    $sqId,
                ]);
            } else {
                $sqAction = 'created';
                $sqNumber = generateSqNumber($pdo);
                $pdo->prepare(
                    "INSERT INTO SalesQuotations
	                     (quote_number, sales_name, assistant_name, customer_name, customer_phone, customer_address,
                          delivery_method, delivery_address, delivery_lat, delivery_lng, delivery_maps_url, delivery_scheduled_date, material_type,
	                      bahan_dari, ukuran_items, stair_details, qty_total, total_price, extra_charges, diskon, notes, referensi_motif,
	                      status, createdAt, updatedAt)
	                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())"
                )->execute([
                    $sqNumber,
                    $job['sales_name']        ?? null,
                    $job['assistant_name']    ?? null,
                    $job['customer_name']     ?? '',
                    $job['customer_phone']    ?? null,
                    $job['customer_address']  ?? null,
                    $job['delivery_method']   ?? 'PICKUP',
                    $job['delivery_address']  ?? null,
                    $job['delivery_lat']      ?? null,
                    $job['delivery_lng']      ?? null,
                    $job['delivery_maps_url'] ?? null,
                    $job['delivery_scheduled_date'] ?? null,
                    $job['material_type']     ?? null,
                    $job['bahan_dari']        ?? null,
                    $job['ukuran_items']      ?? null,
	                    $job['stair_details']      ?? null,
	                    (int)($job['qty_total']     ?? 0),
	                    (float)($job['total_price'] ?? 0),
	                    $job['extra_charges']      ?? null,
	                    (float)($job['diskon']      ?? 0),
                    $job['notes']            ?? null,
                    QuotationMalReference::filterReferenceGallery(
                        $job['desain_referensi'] ?? null,
                        $job['ukuran_items'] ?? null
                    ),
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
        if (!empty($voucherRelease['released'])) {
            notifySSE('review_voucher_changed', ['action' => 'released', 'job_id' => $id]);
        }
        notifySSE('sq_changed', ['action' => $sqAction, 'id' => $sqId]);
        enqueueJobIntegrationSync($pdo, $id, true, false);
        syncClientOmset($pdo, $id);
        shopNotifyWaGroupForJob($pdo, $id, 'cancelled', [
            'event_key' => 'return-to-sq:' . $id . ':' . ($sqId ?: 0),
            'reason' => 'Dikembalikan ke Penawaran' . ($sqNumber ? ' (' . $sqNumber . ')' : ''),
        ]);
        echo json_encode(['success' => true, 'jobId' => $id, 'sqId' => $sqId, 'quote_number' => $sqNumber, 'status' => 'PENAWARAN']);
        exit;
    }

    if ($action === 'advance' || $action === 'demote') {
        $isSales = hasPermission($jwt, ['job_finance']);
        $canChangeStatus = $isAdmin || $isOwner || hasPermission($jwt, ['job_produksi', 'job_finishing']);
        if (!$canChangeStatus) jsonErr('Akses ditolak: bukan admin, pembuat nota, produksi, atau finishing', 403);
        $actionBody = json_decode(file_get_contents('php://input'), true) ?: [];
        // Caption: flag bypass hanya dipercaya dari JWT super admin; pengguna lain
        // tetap wajib memenuhi alur bisnis normal walaupun memalsukan body request.
        $adminBypass = $isAdmin && !empty($actionBody['admin_bypass']);
        // Caption: pilihan Tidak pada dialog Joko hanya membuka satu transisi
        // DP_MASUK → PROSES_DESAIN dan tidak dapat dipakai pada status lain.
        $skipJoko = $action === 'advance'
            && (string)($job['status'] ?? '') === 'DP_MASUK'
            && (string)($actionBody['dp_designer_action'] ?? '') === 'skip_joko';
        $expectedStatus = trim((string)($actionBody['expected_status'] ?? ''));
        if ($expectedStatus !== '' && $expectedStatus !== (string)$job['status']) {
            $job['already_changed'] = true;
            echo json_encode(redactDeliveryLocation($job, $jwt));
            exit;
        }

        $fromStatus = (string)$job['status'];
        if ($fromStatus === 'DALAM_PENGANTARAN' && !$isAdmin) {
            jsonErr('Status perjalanan hanya dapat dibatalkan oleh admin', 403);
        }
        // Caption: status DP hanya dapat maju melalui kirim ke grup/Joko, pilihan
        // Tidak yang eksplisit, atau bypass detail milik super admin.
        if (!$adminBypass && !$skipJoko && $action === 'advance' && $fromStatus === 'DP_MASUK') {
            jsonErr('Pilih kirim ke Joko atau naikkan tanpa kirim melalui tombol segitiga.', 422);
        }
        if (!$isAdmin && $isSales && $isOwner && $fromStatus === 'SIAP_JEMPUT') {
            jsonErr('Sales harus menyelesaikan job melalui konfirmasi pembayaran dan jemput', 403);
        }
        $idx = array_search($fromStatus, STATUSES, true);
        if ($idx === false) jsonErr('Status tidak dikenal');
        if ($action === 'advance') {
            if ($idx >= count(STATUSES) - 1) jsonErr('Sudah di status akhir');
            $newStatus = STATUSES[$idx + 1];
            if ($fromStatus === 'SIAP_JEMPUT' && ($job['delivery_method'] ?? 'PICKUP') === 'PICKUP') {
                $newStatus = 'SELESAI';
            } elseif (!$adminBypass && $fromStatus === 'SIAP_JEMPUT' && ($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY') {
                jsonErr('Pengantaran harus dimulai dari aplikasi driver setelah barang dinaikkan', 422);
            }
        } else {
            if ($idx <= 0) jsonErr('Sudah di status awal');
            $newStatus = STATUSES[$idx - 1];
            if ($fromStatus === 'SELESAI' && ($job['delivery_method'] ?? 'PICKUP') === 'PICKUP') {
                $newStatus = 'SIAP_JEMPUT';
            }
        }
        $statusNote = $adminBypass
            ? ($action === 'advance' ? 'Bypass super admin: maju status tanpa WA/syarat' : 'Bypass super admin: mundur status tanpa WA/syarat')
            : ($skipJoko ? 'Maju ke Proses Desain tanpa kirim WA ke Joko (dikonfirmasi operator)' : ($action === 'advance' ? 'Maju status' : 'Mundur status'));
        if ($action === 'advance' && $fromStatus === 'SVG_TO_DXF' && $newStatus === 'ANTRI_CUTTING') {
            $detailState = clientDxfDetailState($job);
            if (!empty($detailState['is_client_dxf']) && empty($detailState['complete'])) {
                if (!$adminBypass && (!$isAdmin || empty($actionBody['admin_override_details']))) {
                    jsonErr($isAdmin ? clientDxfIncompleteMessage($detailState) : 'Minta admin untuk melengkapi data', 422);
                }
                if (!$adminBypass) {
                    $statusNote = 'Admin skip kelengkapan data custom file client: ' . implode(', ', $detailState['missing'] ?? []);
                }
            }
        }
        if (!$isAdmin && $action === 'advance' && jobStatusRequiresDxf($newStatus) && !jobHasActiveDxf($pdo, $id)) {
            jsonErr('Tidak bisa masuk Antri Cutting: file DXF belum terhubung ke nota ini.', 422);
        }
        $waUndo = $action === 'demote' && (\App\WhatsApp\JobStageUndo::STAGES[$fromStatus] ?? null) === $newStatus
            && ($isAdmin || ($isSales && $isOwner)) ? jobWaStageUndo($pdo) : null;
        if ($waUndo) {
            $undone = $waUndo->demote($id,$fromStatus,$newStatus,$actor);
            if ($undone) {
                notifySSE('job_changed',['action'=>'status','id'=>$id,'status'=>$newStatus]);
                enqueueJobIntegrationSync($pdo,$id,true,false);
            }
            $stmt->execute([$id]);
            echo json_encode(redactDeliveryLocation($stmt->fetch(),$jwt));
            exit;
        }
        $statusSet = ($fromStatus === 'DALAM_PENGANTARAN' && $newStatus === 'SIAP_JEMPUT')
            ? 'status=?, delivery_tracking_active=0, updatedAt=NOW()'
            : 'status=?, updatedAt=NOW()';
        $upd = $pdo->prepare("UPDATE JobDetails SET {$statusSet} WHERE id=? AND status=?");
        $upd->execute([$newStatus, $id, $fromStatus]);
        if ($upd->rowCount() < 1) {
            $stmt->execute([$id]);
            $fresh = $stmt->fetch();
            if ($fresh) $fresh['already_changed'] = true;
            echo json_encode($fresh ? redactDeliveryLocation($fresh, $jwt) : ['already_changed' => true, 'id' => $id]);
            exit;
        }

        $approvedStatuses = ['SVG_TO_DXF','ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'];
        if (in_array($newStatus, $approvedStatuses, true)) {
            try {
                designImageBackfillApprovedFromLatest($pdo, $id, $job);
            } catch (Exception $e) { /* non-fatal */ }
        }

        addHistory($pdo, $id, $fromStatus, $newStatus, $actor, $statusNote);
        notifySSE('job_changed', ['action' => 'status', 'id' => $id, 'status' => $newStatus]);
        enqueueJobIntegrationSync($pdo, $id, true, false);
        // Caption: bypass super admin murni mengubah status; karena tidak ada
        // percobaan kirim WA, kegiatannya juga tidak boleh membuat antrean WA.
        if (!$adminBypass) {
            shopNotifyWaGroupForJob($pdo, $id, 'status', [
                'from_status' => $fromStatus,
                'to_status' => $newStatus,
                'actor' => $actor,
                'note' => $statusNote,
            ]);
        }
        $stmt->execute([$id]);
        echo json_encode(redactDeliveryLocation($stmt->fetch(), $jwt));
        exit;
    }

    // Update fields biasa
    $rawBody = file_get_contents('php://input') ?: '';
    $body = json_decode($rawBody, true) ?: [];
    try {
        $dpPaymentMethod = manualJobPaymentMethodFrom($body['dp_payment_method'] ?? 'transfer');
        $settlementMethod = manualJobPaymentMethodFrom($body['settlement_method'] ?? $body['dp_payment_method'] ?? 'tunai');
    } catch (InvalidArgumentException $error) {
        jsonErr($error->getMessage(), 422);
    }
    normalizeDeliveryInput($body, false);
    $deliveryFieldsTouched = array_intersect(
        array_keys($body),
        ['delivery_method','delivery_address','delivery_lat','delivery_lng','delivery_maps_url','delivery_scheduled_date']
    );
    if ($deliveryFieldsTouched) validateDeliveryInput($pdo, array_merge($job, $body));
    if (isset($body['status']) && !in_array((string)$body['status'], STATUSES, true)) jsonErr('Status tidak dikenal');
    // Caption: update field biasa juga tidak boleh menjadi pintu belakang untuk
    // melewati pengiriman draft ke Grup Desain dan pencatatan antrean WA.
    if (($job['status'] ?? '') === 'DP_MASUK'
        && array_key_exists('status', $body)
        && (string)$body['status'] !== 'DP_MASUK') {
        jsonErr('Kirim job ke Grup Desain melalui tombol Kirim ke Desainer.', 422);
    }
    if (($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY'
        && isset($body['status'])
        && in_array((string)$body['status'], ['DALAM_PENGANTARAN','SELESAI'], true)
        && (string)$body['status'] !== (string)$job['status']) {
        jsonErr('Status perjalanan hanya dapat diubah melalui aplikasi driver', 422);
    }
    $isSales = hasPermission($jwt, ['job_finance']);
    $editUndo = null;
    if (isset($body['status']) && $body['status'] !== $job['status'] && ($isAdmin || ($isSales && $isOwner)) && ($stageUndo = jobWaStageUndo($pdo))) {
        $currentIndex = array_search($job['status'],STATUSES,true);
        $targetIndex = array_search($body['status'],STATUSES,true);
        if ($currentIndex !== false && $targetIndex !== false && $targetIndex < $currentIndex) {
            $crossed = array_slice(STATUSES,$targetIndex + 1,$currentIndex - $targetIndex);
            if (array_intersect($crossed,array_keys(\App\WhatsApp\JobStageUndo::STAGES))) {
                if ((\App\WhatsApp\JobStageUndo::STAGES[$job['status']] ?? null) !== $body['status']) {
                    jsonErr('Turunkan status satu tahap untuk membatalkan paket WA dengan tepat.',422);
                }
                $editUndo = $stageUndo;
            }
        }
    }

    // Sales wajib memakai alur pembayaran + konfirmasi jemput saat menyelesaikan job.
    // Ini mencegah perubahan status langsung yang melewati pencatatan serah-terima.
    if (!$isAdmin && $isSales && $isOwner && ($job['status'] ?? '') === 'SIAP_JEMPUT'
        && array_key_exists('status', $body) && (string)$body['status'] !== 'SIAP_JEMPUT') {
        jsonErr('Sales harus menyelesaikan job melalui konfirmasi pembayaran dan jemput', 403);
    }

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

    // Caption: cegah perubahan pemilik tagihan dan penulisan ulang DP dari formulir lama.
    $nextJob = array_replace($job, $body);
    if (str_starts_with((string)($body['customer_phone'] ?? ''), '****')) $nextJob['customer_phone'] = $job['customer_phone'];
    if (MitraTempo::applies($job) !== MitraTempo::applies($nextJob)) {
        jsonErr('Perubahan identitas atau tanggal mengubah aturan tempo. Periksa nota terlebih dahulu.', 422);
    }
    if (MitraTempo::applies($job)) {
        if ((isset($body['is_paid']) && (int)$body['is_paid'] !== (int)$job['is_paid'])
            || (isset($body['dp_amount']) && (float)$body['dp_amount'] !== (float)$job['dp_amount'])
            || !empty($body['dp_payment_proof_url'])) jsonErr(MitraTempo::MESSAGE, 422);
        unset($body['is_paid'], $body['dp_amount'], $body['dp_payment_method'], $body['dp_payment_proof_url']);
    }
    // Caption hak akses pembayaran: status hanya boleh diubah oleh peran keuangan,
    // dan pembatalan transaksi wajib dilakukan lewat riwayat + Pembayaran.
    $requestedPaid = array_key_exists('is_paid', $body) ? ((int)$body['is_paid'] === 1 ? 1 : 0) : null;
    $paymentStatusChanged = $requestedPaid !== null && $requestedPaid !== (int)($job['is_paid'] ?? 0);
    if ($paymentStatusChanged && !$isAdmin && !$isSales) {
        jsonErr('Akses ditolak: hanya admin atau sales yang bisa mengubah pembayaran', 403);
    }
    if ($requestedPaid === 0 && (int)($job['is_paid'] ?? 0) === 1) {
        jsonErr('Status Lunas berasal dari riwayat pembayaran. Koreksi transaksi melalui menu + Pembayaran agar nominal kas tetap terlacak.', 422);
    }

    // Caption proteksi nota selesai: nilai yang sama dari form tetap diterima,
    // tetapi perubahan total, biaya tambahan, atau diskon baru ditolak.
    $completedExtraChanged = array_key_exists('extra_charges', $body)
        && (string)($body['extra_charges'] ?? '') !== (string)($job['extra_charges'] ?? '');
    $completedTotalChanged = array_key_exists('total_price', $body)
        && abs((float)$body['total_price'] - (float)($job['total_price'] ?? 0)) >= 0.5;
    $completedDiscountChanged = array_key_exists('diskon', $body)
        && abs((float)$body['diskon'] - (float)($job['diskon'] ?? 0)) >= 0.5;
    // Caption: perubahan harga nota yang sudah masuk rekap perlu pembatalan rekap lebih dahulu.
    if (MitraTempo::applies($job) && ($completedTotalChanged || $completedDiscountChanged)) {
        $linked = $pdo->prepare("SELECT 1 FROM mitra.helmi h JOIN mitra.rekap_items i
            ON i.source_id=h.id AND i.source_table='helmi' AND i.user_id=h.user_id WHERE h.job_id=? LIMIT 1");
        $linked->execute([$id]);
        if ($linked->fetchColumn()) jsonErr('Batalkan rekap Mitra sebelum mengubah harga nota tempo.', 422);
    }
    if (($job['status'] ?? '') === 'SELESAI'
        && ($completedExtraChanged || $completedTotalChanged || $completedDiscountChanged)) {
        jsonErr('Job selesai tidak bisa diubah total, biaya tambahan, atau diskon', 403);
    }

    // PROTEKSI: jangan overwrite phone dengan masked value (****XXXX)
    if (isset($body['customer_phone']) && str_starts_with($body['customer_phone'], '****')) {
        unset($body['customer_phone']);
    }

    // Caption pemisahan: edit dari browser lama juga membersihkan irisan foto +Mal dari galeri desain.
    if (
        array_key_exists('desain_referensi', $body)
        || array_key_exists('design_file', $body)
        || array_key_exists('ukuran_items', $body)
        || array_key_exists('size', $body)
    ) {
        $body['desain_referensi'] = QuotationMalReference::filterReferenceGallery(
            $body['desain_referensi'] ?? $body['design_file'] ?? $job['desain_referensi'] ?? null,
            $body['ukuran_items'] ?? $body['size'] ?? $job['ukuran_items'] ?? null
        );
        unset($body['design_file']);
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
        'delivery_method','delivery_address','delivery_lat','delivery_lng','delivery_maps_url','delivery_scheduled_date',
        'job_name','material_type','bahan_dari','ukuran_items','stair_details','qty_total','priority',
        'status','date_in','deadline','total_price','extra_charges','diskon','dp_amount',
        'notes','catatan_desainer','catatan_produksi','catatan_konsumen',
        'desain_referensi','assistant_name','client_id','qc_checklist','cutting_checklist',
        // sales_name TIDAK boleh diubah saat edit — tetap milik pembuat asli
    ];
    $sets = []; $vals = [];
    $intFields = ['qty_total', 'priority_order'];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $body) && !($f === 'status' && $editUndo)) {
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

    if (!$sets && $requestedPaid === null && !$editUndo) jsonErr('Tidak ada field yang diupdate');
    $manualStatusNote = 'Update manual';
    if (isset($body['status']) && $body['status'] !== $job['status'] && $job['status'] === 'SVG_TO_DXF' && $body['status'] === 'ANTRI_CUTTING') {
        $candidateJob = $job;
        foreach (['total_price', 'material_type', 'ukuran_items', 'size', 'qty_total', 'qty'] as $field) {
            if (array_key_exists($field, $body)) $candidateJob[$field] = $body[$field];
        }
        $detailState = clientDxfDetailState($candidateJob);
        if (!empty($detailState['is_client_dxf']) && empty($detailState['complete'])) {
            if (!$isAdmin || empty($body['admin_override_details'])) {
                jsonErr($isAdmin ? clientDxfIncompleteMessage($detailState) : 'Minta admin untuk melengkapi data', 422);
            }
            $manualStatusNote = 'Admin skip kelengkapan data custom file client: ' . implode(', ', $detailState['missing'] ?? []);
        }
    }
    if (!$isAdmin && isset($body['status']) && $body['status'] !== $job['status'] && jobStatusRequiresDxf((string)$body['status']) && !jobHasActiveDxf($pdo, $id)) {
        jsonErr('Tidak bisa masuk status cutting: file DXF belum terhubung ke nota ini.', 422);
    }
    $sets[] = 'updatedAt = NOW()';
    $vals[] = $id;

	    $extraChargeChanged = array_key_exists('extra_charges', $body)
	        && (string)($body['extra_charges'] ?? '') !== (string)($job['extra_charges'] ?? '');
	    $totalChanged = array_key_exists('total_price', $body)
	        && abs((float)$body['total_price'] - (float)($job['total_price'] ?? 0)) >= 0.5;
	    $diskonChanged = array_key_exists('diskon', $body)
	        && abs((float)$body['diskon'] - (float)($job['diskon'] ?? 0)) >= 0.5;

        // Caption idempotensi: satu sesi Edit memakai satu kunci walau tombol/retry terkirim ulang.
        try {
            $idempotencyClaim = beginMutationIdempotency($pdo, 'jobs:update:' . $id, $rawBody);
        } catch (InvalidArgumentException $error) {
            jsonErr($error->getMessage(), 422);
        }
        if (replayMutationIdempotency($idempotencyClaim)) exit;
        if (rejectProcessingMutationIdempotency($idempotencyClaim)) exit;
        register_shutdown_function(static function () use ($pdo, &$idempotencyClaim): void {
            if (!empty($idempotencyClaim['owner'])) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                releaseMutationIdempotency($pdo, $idempotencyClaim);
            }
        });

        try {
            // Caption atomik: data Nota, ledger, outbox, dan replay disahkan bersamaan.
            $pdo->beginTransaction();
            if ($editUndo && !$editUndo->demote($id,$job['status'],$body['status'],$actor)) {
                throw new RuntimeException('Status Nota sudah berubah. Muat ulang sebelum menurunkannya.');
            }
	        $pdo->prepare("UPDATE JobDetails SET " . implode(', ', $sets) . " WHERE id = ?")
	            ->execute($vals);

        $approvedStatuses = ['SVG_TO_DXF','ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'];
        if (!$editUndo && isset($body['status']) && $body['status'] !== $job['status'] && in_array((string)$body['status'], $approvedStatuses, true)) {
            try {
                designImageBackfillApprovedFromLatest($pdo, $id, $job);
            } catch (Exception $e) { /* non-fatal */ }
        }

	    if ($extraChargeChanged || $totalChanged) {
	        addHistory($pdo, $id, $job['status'], $body['status'] ?? $job['status'], $actor, 'Biaya tambahan diperbarui');
	    }

	    $replaceCashflowAttachment = array_key_exists('dp_payment_proof_url', $body);
	    $dpPaymentTouched = array_key_exists('dp_amount', $body)
	        || array_key_exists('dp_payment_method', $body)
	        || $replaceCashflowAttachment;
	    if ($dpPaymentTouched) {
	        $dpAmt = array_key_exists('dp_amount', $body) ? (float)$body['dp_amount'] : (float)($job['dp_amount'] ?? 0);
	        if ($dpAmt > 0) {
		            syncInitialPayment(
		                $pdo,
		                $id,
		                $dpAmt,
		                $dpPaymentMethod,
		                cleanPaymentProofUrl($body['dp_payment_proof_url'] ?? null),
		                $actor,
		                'DP saat buat nota'
		            );
		        }
	    }

	    // Caption ledger pembayaran: Lunas membuat transaksi tepat sebesar sisa
	    // setelah diskon; request berulang hanya menghitung ulang tanpa duplikasi.
	    if ($requestedPaid === 1) {
	        try {
	            settleJobRemainingPayment(
	                $pdo,
	                $id,
	                $actor,
	                $settlementMethod,
	                cleanPaymentProofUrl($body['dp_payment_proof_url'] ?? null),
	                false
	            );
	        } catch (Throwable $error) {
	            error_log('Gagal mencatat pelunasan dari Edit Nota #' . $id . ': ' . $error->getMessage());
	            throw new RuntimeException('Pelunasan gagal dicatat; perubahan Nota dibatalkan. ' . $error->getMessage(), 0, $error);
	        }
	    } elseif ($dpPaymentTouched || $totalChanged || $diskonChanged || $requestedPaid !== null) {
	        recalcJobPayment($pdo, $id);
	    }

	    if (!$editUndo && isset($body['status']) && $body['status'] !== $job['status']) {
	        addHistory($pdo, $id, $job['status'], $body['status'], $actor, $manualStatusNote);
	    }

    // Caption outbox: Mitra dan Cashflow berjalan terpisah dari respons Edit Nota.
    enqueueJobIntegrationSync($pdo, $id, true, true, $replaceCashflowAttachment ?? false);
    syncClientOmset($pdo, $id);

    $stmt->execute([$id]);
    $jobResponse = redactDeliveryLocation($stmt->fetch(), $jwt);
    completeMutationIdempotency($pdo, $idempotencyClaim, $jobResponse);
    $pdo->commit();
    $idempotencyClaim['owner'] = false;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            releaseMutationIdempotency($pdo, $idempotencyClaim);
            $idempotencyClaim['owner'] = false;
            jsonErr('Gagal memperbarui job: ' . $error->getMessage(), 500);
        }
    finishJsonForClient($jobResponse);

    // Caption realtime: browser diberi event setelah mutasi utama dan enqueue selesai.
    notifySSE('job_changed', ['action' => 'updated', 'id' => $id]);
    if (!$editUndo && isset($body['status']) && $body['status'] !== $job['status']) {
        shopNotifyWaGroupForJob($pdo, $id, 'status', [
            'from_status' => $job['status'],
            'to_status' => $body['status'],
            'actor' => $actor,
            'note' => $manualStatusNote,
        ]);
    }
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
    $actor = $jwt['name'] ?? $jwt['username'] ?? 'system';
    try {
        $pdo->beginTransaction();
        // Caption voucher: penghapusan job dan pengaktifan kembali voucher harus berhasil atau gagal bersama.
        $voucherRelease = (new ReviewVoucherService($pdo))->releaseFromDeletedJob($id, $actor);
        $pdo->prepare("UPDATE JobDetails SET status='DELETE', updatedAt=NOW() WHERE id=?")->execute([$id]);
        addHistory($pdo, $id, $dJob['status'] ?? null, 'DELETE', $actor, 'Dihapus');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonErr('Gagal menghapus job: ' . $e->getMessage(), 500);
    }
    notifySSE('job_changed', ['action' => 'deleted', 'id' => $id]);
    if (!empty($voucherRelease['released'])) {
        notifySSE('review_voucher_changed', ['action' => 'released', 'job_id' => $id]);
    }
    enqueueJobIntegrationSync($pdo, $id, true, false);
    syncClientOmset($pdo, $id);
    shopNotifyWaGroupForJob($pdo, $id, 'cancelled', [
        'event_key' => 'deleted:' . $id,
        'reason' => 'Dihapus oleh ' . $actor,
    ]);
    echo json_encode(['success' => true, 'voucher_release' => $voucherRelease]);
    exit;
}

jsonErr('Method not allowed', 405);
