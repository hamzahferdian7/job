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
require_once dirname(__DIR__) . '/app/Order/QuotationMalReference.php';
require_once dirname(__DIR__) . '/app/Order/NotaPriceGuard.php';
require_once dirname(__DIR__) . '/app/WhatsApp/QuoteIntakeStore.php';

use App\Order\NotaPriceGuard;
use App\Order\QuotationMalReference;
use App\WhatsApp\QuoteIntakeStore;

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
$action = trim((string)($_GET['action'] ?? ''));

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

require_once dirname(__DIR__).'/app/Order/SqPaymentLink.php';
// ── Auto-expire: PENAWARAN > 7 hari → EXPIRED ──────────────────────────────
try {
    $pdo->exec("UPDATE SalesQuotations SET status = 'EXPIRED', updatedAt = NOW()
        WHERE status = 'PENAWARAN' AND createdAt < DATE_SUB(NOW(), INTERVAL 7 DAY)");
} catch (Exception $e) { /* silent */ }

// Lepas kaitan saat penawaran berakhir. Pembayaran publik tetap memeriksa status langsung.
if ($method === 'GET' && !$id) {
    $pdo->exec("UPDATE SqPaymentLinks l LEFT JOIN SalesQuotations s ON s.id=l.sq_id
        LEFT JOIN JobDetails j ON j.id=s.converted_jo_id SET l.sq_id=NULL,l.binding=NULL
        WHERE l.sq_id IS NOT NULL AND (s.id IS NULL OR s.status IN ('DELETE','EXPIRED')
        OR (s.status='DEAL' AND (j.status IN ('SELESAI','DELETE','BATAL') OR j.is_paid=1)))");
}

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
        // Gunakan pemilik rekening SQ dan cegah tagihan ulang saat bukti DP diproses.
        require_once dirname(__DIR__) . '/app/Order/JobQris.php';
        $sq['job_payment'] = ['settled' => false, 'qr' => null];
        if (($offer = JobQris::offer($pdo, $sq)) && ($url = SqPaymentLink::url($pdo, (int)$sq['id']))) {
            // QR pada RAB membuka pemilih nominal. Kode pembayaran dibuat setelah pelanggan memilih.
            $sq['job_payment']['checkout'] = [
                'url' => $url,
                'net' => $offer['net'], 'min' => $offer['min'], 'max' => $offer['max'],
            ];
            header('Cache-Control: private, no-store');
        } elseif ($sq['status'] === 'DEAL' && !empty($sq['converted_jo_id'])) {
            $linked = $pdo->prepare("SELECT total_price, diskon, dp_amount, is_paid, sales_name, status FROM JobDetails WHERE id=? AND status <> 'DELETE'");
            $linked->execute([$sq['converted_jo_id']]);
            if ($nota = $linked->fetch()) {
                $sq['job_payment']['settled'] = JobQris::detail($nota)['settled'];
            }
        }
        echo json_encode($sq);
    } else {
        $statusFilter = trim((string)($_GET['status'] ?? ''));
        if ($statusFilter !== '' && !in_array($statusFilter, ['PENAWARAN', 'DEAL', 'EXPIRED', 'DELETE'], true)) {
            jsonErr('Status SQ tidak dikenal', 422);
        }
        if ($statusFilter === 'DELETE') {
            if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak: hanya admin yang bisa membuka Trash SQ', 403);
            $limit = max(1, min((int)($_GET['limit'] ?? 200), 500));
            // Caption Trash SQ: pembayaran pengajuan terakhir ikut ditampilkan agar data DP tidak terlewat saat pemulihan.
            $stmt = $pdo->query(
                "SELECT sq.*,
                        req.id AS assistant_request_id,
                        req.dp_amount AS request_dp_amount,
                        req.method AS request_payment_method,
                        req.proof_url AS request_proof_url,
                        req.status AS request_status
                 FROM SalesQuotations sq
                 LEFT JOIN (
                     SELECT r.*
                     FROM AssistantJobRequests r
                     INNER JOIN (
                         SELECT sq_id, MAX(id) AS latest_id
                         FROM AssistantJobRequests
                         GROUP BY sq_id
                     ) latest ON latest.latest_id = r.id
                 ) req ON req.sq_id = sq.id
                 WHERE sq.status = 'DELETE'
                 ORDER BY sq.updatedAt DESC
                 LIMIT {$limit}"
            );
            echo json_encode(['data' => $stmt->fetchAll()]);
            exit;
        }
        $from = trim((string)($_GET['from'] ?? ''));
        if ($from !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T].*)?$/', $from)) {
            jsonErr('Rentang tanggal SQ tidak valid', 422);
        }
        $limit = max(1, min((int)($_GET['limit'] ?? 200), 500));
        $listView = (string)($_GET['view'] ?? '') === 'list';
        // Caption payload ringkas: daftar dashboard tidak membawa JSON ukuran, foto, atau catatan SQ.
        $fields = $listView
            ? 'id, quote_number, customer_name, customer_address, material_type, sales_name, assistant_name, assist_for_sales, total_price, diskon, status, createdAt, updatedAt'
            : '*';
        $where = ["status != 'DELETE'"];
        $values = [];
        if ($statusFilter !== '') {
            $where[] = 'status = ?';
            $values[] = $statusFilter;
        }
        if ($from !== '') {
            $where[] = 'createdAt >= ?';
            $values[] = $from;
        }
        $whereSql = implode(' AND ', $where);
        // Asisten: hanya SQ milik sendiri + shared, HP di-mask
        if ($isAsisten) {
            $myName   = $jwt['name'] ?? $jwt['username'] ?? '';
            $myUname  = $jwt['username'] ?? '';
            $stmt = $pdo->prepare(
                "SELECT {$fields} FROM SalesQuotations
                 WHERE {$whereSql}
                 AND (sales_name = ? OR assistant_name = ? OR FIND_IN_SET(?, COALESCE(shared_with,'')))
                 ORDER BY createdAt DESC LIMIT {$limit}"
            );
            $stmt->execute([...$values, $myName, $myName, $myUname]);
            $rows = $stmt->fetchAll();
            foreach ($rows as &$r) {
                $ph = $r['customer_phone'] ?? '';
                $r['customer_phone'] = $ph ? '****' . substr(preg_replace('/\D/', '', $ph), -4) : '';
            }
            unset($r);
            echo json_encode(['data' => $rows]);
        } else if (isset($_GET['asisten_only'])) {
            // Admin/sales: hanya SQ yang dibuat oleh user asisten sales
            $qualifiedFields = $listView
                ? 'sq.id, sq.quote_number, sq.customer_name, sq.customer_address, sq.material_type, sq.sales_name, sq.assistant_name, sq.assist_for_sales, sq.total_price, sq.diskon, sq.status, sq.createdAt, sq.updatedAt'
                : 'sq.*';
            $qualifiedWhere = str_replace(['status', 'createdAt'], ['sq.status', 'sq.createdAt'], $whereSql);
            $stmt = $pdo->prepare(
                "SELECT {$qualifiedFields} FROM SalesQuotations sq
                 INNER JOIN DashboardUsers du ON du.name = sq.sales_name
                 WHERE {$qualifiedWhere}
                 AND du.permissions LIKE '%job_asisten_sales%'
                 ORDER BY sq.createdAt DESC LIMIT {$limit}"
            );
            $stmt->execute($values);
            echo json_encode(['data' => $stmt->fetchAll()]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT {$fields} FROM SalesQuotations WHERE {$whereSql}
                 ORDER BY createdAt DESC LIMIT {$limit}"
            );
            $stmt->execute($values);
            echo json_encode(['data' => $stmt->fetchAll()]);
        }
    }
    exit;
}

// ─── POST ─────────────────────────────────────────────────────────────────────
if ($method === 'POST') {
    if (!hasPermission($jwt, ['job_admin', 'job_finance', 'job_asisten_sales'])) jsonErr('Akses ditolak', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    // Caption pemisahan: browser lama tidak boleh menyimpan foto kerja +Mal sebagai motif.
    $body['referensi_motif'] = QuotationMalReference::filterReferenceGallery(
        $body['referensi_motif'] ?? null,
        $body['ukuran_items'] ?? $body['size'] ?? null
    );
    normalizeSqDelivery($body);
    validateSqDelivery($pdo, $body);
    if (empty($body['customer_name'])) jsonErr('customer_name wajib diisi');

    // Caption: bila SQ berasal dari formulir publik, request dikunci agar klik ganda tidak membuat dua SQ.
    $customerRequestId = (int)($body['customer_request_id'] ?? 0);
    $waIntakeId = (int)($body['wa_intake_id'] ?? 0);
    $waIntakeStore = null;
    if ($waIntakeId > 0) {
        if (!QuoteIntakeStore::canReview($jwt)) jsonErr('WA Intake hanya untuk admin dan sales.', 403);
        if ($customerRequestId > 0) jsonErr('Pilih satu sumber calon SQ.', 422);
        $waIntakeStore = new QuoteIntakeStore($pdo);
        $body['status'] = 'PENAWARAN';
        $body['assistant_name'] = $body['assist_for_sales'] = null;
        if (!hasPermission($jwt, ['job_admin'])) $body['sales_name'] = $jwt['name'] ?? $jwt['username'] ?? '';
    }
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
        if ($waIntakeStore) {
            $pdo->beginTransaction();
            $intake = $waIntakeStore->lockForQuote($waIntakeId);
            if ($intake['state'] === 'CONVERTED') {
                $existingStmt = $pdo->prepare('SELECT * FROM SalesQuotations WHERE id=? LIMIT 1');
                $existingStmt->execute([(int)$intake['converted_sq_id']]);
                $existingSq = $existingStmt->fetch(PDO::FETCH_ASSOC);
                if (!$existingSq) throw new DomainException('SQ yang terhubung tidak ditemukan. Hubungi admin.', 409);
                $pdo->commit();
                echo json_encode($existingSq + ['already_converted' => true]);
                exit;
            }
            // Caption: revisi selama editor terbuka wajib ditinjau ulang sebelum nomor SQ diterbitkan.
            if ((int)$intake['revision'] !== (int)($body['wa_intake_revision'] ?? 0)) {
                throw new DomainException('Rincian WhatsApp sudah berubah. Buka kembali WA Intake untuk meninjau revisi.', 409);
            }
            if ((float)($body['total_price'] ?? 0) - (float)($body['diskon'] ?? 0) <= 0
                || NotaPriceGuard::missingPriceRows($body['ukuran_items'] ?? null)) {
                throw new DomainException('Isi harga setiap item dan pastikan grand total positif.', 422);
            }
            $items = json_decode((string)($body['ukuran_items'] ?? ''), true)['items'] ?? [];
            if (!is_array($items) || !$items || array_filter($items, static fn ($item) => !is_array($item)
                || filter_var($item['qty'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
                throw new DomainException('Isi ukuran dan jumlah yang akan ditawarkan.', 422);
            }
        }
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
        if ($waIntakeStore) {
            $waIntakeStore->convert($waIntakeId, $newId, (string)($jwt['name'] ?? $jwt['username'] ?? ''));
            $pdo->commit();
        }
    } catch (CustomerRequestException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $status = $e->getCode() >= 400 && $e->getCode() <= 599 ? (int)$e->getCode() : 409;
        jsonErr($e->getMessage(), $status);
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonErr($e->getMessage(), in_array($e->getCode(), [404, 409, 422], true) ? $e->getCode() : 409);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[sq-create] ' . $e->getMessage());
        jsonErr(sqStorageErrorMessage($e), 500);
    }
    notifySSE('sq_changed', ['action' => 'created', 'id' => $newId]);
    if ($waIntakeStore) notifySSE('wa_quote_intake_changed');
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
    if ($action === 'restore') {
        if (!$sqIsAdmin) jsonErr('Akses ditolak: hanya admin yang bisa memulihkan SQ', 403);
        if (($sqRow['status'] ?? '') !== 'DELETE') jsonErr('SQ ini tidak sedang berada di Trash', 422);
        try {
            $pdo->beginTransaction();
            SqPaymentLink::retire($pdo,(int)$id);
            // Caption pemulihan: SQ kembali menjadi penawaran tanpa mengubah ledger pengajuan DP yang sudah tersimpan.
            $pdo->prepare("UPDATE SalesQuotations SET status='PENAWARAN', updatedAt=NOW() WHERE id=? AND status='DELETE'")
                ->execute([$id]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[sq-restore] ' . $error->getMessage());
            jsonErr('Gagal memulihkan SQ. Detail teknis sudah dicatat.', 500);
        }
        notifySSE('sq_changed', ['action' => 'restored', 'id' => $id]);
        notifySSE('assistant_job_request_changed', ['action' => 'sq_restored', 'sq_id' => $id]);
        $restoredStmt = $pdo->prepare("SELECT * FROM SalesQuotations WHERE id = ? LIMIT 1");
        $restoredStmt->execute([$id]);
        echo json_encode(['data' => $restoredStmt->fetch()]);
        exit;
    }
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    normalizeSqDelivery($body, false);
    $fullSqStmt = $pdo->prepare("SELECT * FROM SalesQuotations WHERE id = ? LIMIT 1");
    $fullSqStmt->execute([$id]);
    $fullSqRow = $fullSqStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    if (array_key_exists('referensi_motif', $body)) {
        $body['referensi_motif'] = QuotationMalReference::filterReferenceGallery(
            $body['referensi_motif'],
            $body['ukuran_items'] ?? $fullSqRow['ukuran_items'] ?? null
        );
    }
    validateSqDelivery($pdo, array_merge($fullSqRow, $body));
    $reactivatingExpired = ($sqRow['status'] ?? '') === 'EXPIRED' && (($body['status'] ?? '') === 'PENAWARAN');
    // Asisten tidak boleh edit SQ yang sudah DEAL, tapi boleh mengaktifkan lagi SQ expired miliknya.
    if ($reactivatingExpired) SqPaymentLink::retire($pdo,(int)$id);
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
    try {
        $pdo->beginTransaction();
        // Caption konsistensi: SQ dan pengajuan yang menunggunya dikunci serta ditutup bersama.
        $dSqStmt = $pdo->prepare("SELECT sales_name, status FROM SalesQuotations WHERE id = ? LIMIT 1 FOR UPDATE");
        $dSqStmt->execute([$id]);
        $dSqRow = $dSqStmt->fetch();
        if (!$dSqRow) {
            throw new DomainException('SQ tidak ditemukan', 404);
        }
        $dSqMyName  = $jwt['name'] ?? $jwt['username'] ?? '';
        $dSqIsAdmin = hasPermission($jwt, ['job_admin']);
        $dSqIsOwner = ($dSqMyName !== '' && (string)($dSqRow['sales_name'] ?? '') === $dSqMyName);
        if (!$dSqIsAdmin && !$dSqIsOwner) {
            throw new DomainException('Akses ditolak: bukan admin atau pembuat SQ', 403);
        }
        // Asisten tidak boleh hapus SQ yang sudah DEAL.
        if ($isAsisten && ($dSqRow['status'] ?? '') !== 'PENAWARAN') {
            throw new DomainException('SQ sudah DEAL/diproses, tidak bisa dihapus', 403);
        }
        // Caption perlindungan DP: SQ dengan pengajuan pembayaran aktif wajib dipulihkan/diproses, bukan dihapus.
        $activeRequestStmt = $pdo->prepare(
            "SELECT id, dp_amount, status
             FROM AssistantJobRequests
             WHERE sq_id=? AND status IN ('PENDING','APPROVED')
             ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        $activeRequestStmt->execute([$id]);
        $activeRequest = $activeRequestStmt->fetch();
        if ($activeRequest) {
            $dpLabel = 'Rp ' . number_format((float)($activeRequest['dp_amount'] ?? 0), 0, ',', '.');
            throw new DomainException("SQ memiliki pengajuan DP {$dpLabel}. Selesaikan pengajuan terlebih dahulu; SQ tidak dihapus.", 409);
        }
        $pdo->prepare("UPDATE SalesQuotations SET status='DELETE', updatedAt=NOW() WHERE id=?")->execute([$id]);
        SqPaymentLink::retire($pdo,(int)$id);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $httpStatus = (int)$error->getCode();
        if ($error instanceof DomainException && in_array($httpStatus, [403, 404, 409], true)) {
            jsonErr($error->getMessage(), $httpStatus);
        }
        error_log('[sq-delete] ' . $error->getMessage());
        jsonErr('Gagal menghapus SQ. Detail teknis sudah dicatat.', 500);
    }
    notifySSE('sq_changed', ['action' => 'deleted', 'id' => $id]);
    echo json_encode(['success' => true]);
    exit;
}

jsonErr('Method not allowed', 405);
