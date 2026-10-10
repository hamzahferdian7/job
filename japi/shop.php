<?php
ob_start();
require_once __DIR__ . '/shop-lib.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function shopRequestPayload(): array {
    if (!empty($_POST['payload'])) {
        $data = json_decode((string)$_POST['payload'], true);
        if (!is_array($data)) shopJsonErr('Payload JSON tidak valid');
        return $data;
    }
    $raw = file_get_contents('php://input');
    if ($raw !== '') {
        $data = json_decode($raw, true);
        if (!is_array($data)) shopJsonErr('Body JSON tidak valid');
        return $data;
    }
    return [];
}

function shopUploadedFiles(string $field): array {
    if (empty($_FILES[$field])) return [];
    $f = $_FILES[$field];
    if (!is_array($f['name'])) return [$f];
    $out = [];
    for ($i = 0; $i < count($f['name']); $i++) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $out[] = [
            'name' => $f['name'][$i],
            'type' => $f['type'][$i],
            'tmp_name' => $f['tmp_name'][$i],
            'error' => $f['error'][$i],
            'size' => $f['size'][$i],
        ];
    }
    return $out;
}

function shopCheckoutUpsertClient(PDO $dashboard, array $customer): ?int {
    $clientId = (int)($customer['client_id'] ?? 0);
    if ($clientId > 0) return $clientId;
    $name = trim((string)($customer['name'] ?? ''));
    $phone = shopNormalizePhone((string)($customer['phone'] ?? ''));
    $address = trim((string)($customer['address'] ?? ''));
    if ($name === '' || $phone === '') return null;

    $stmt = $dashboard->prepare("SELECT id FROM Clients WHERE phone=? LIMIT 1");
    $stmt->execute([$phone]);
    $id = (int)($stmt->fetchColumn() ?: 0);
    if ($id > 0) {
        $dashboard->prepare("UPDATE Clients SET name=?, address=COALESCE(NULLIF(?,''), address), status='ACTIVE', updatedAt=NOW() WHERE id=?")
            ->execute([$name, $address, $id]);
        return $id;
    }

    $dashboard->prepare("INSERT INTO Clients (name, phone, address, status, createdAt, updatedAt) VALUES (?,?,?,'ACTIVE',NOW(),NOW())")
        ->execute([$name, $phone, $address ?: null]);
    return (int)$dashboard->lastInsertId();
}

function shopCheckoutJobItems(array $items): array {
    $out = [];
    foreach ($items as $it) {
        $opts = array_map(fn($o) => trim((string)($o['name'] ?? '')) . ': ' . trim((string)($o['value'] ?? '')), $it['selected_options'] ?? []);
        $opts = array_values(array_filter($opts, fn($v) => trim($v) !== ':'));
        $noteParts = [trim((string)($it['product_name'] ?? $it['name'] ?? 'Produk Shop'))];
        if ($opts) $noteParts[] = implode(', ', $opts);
        if (!empty($it['note'])) $noteParts[] = trim((string)$it['note']);

        $p = shopNum($it['panjang'] ?? '');
        $l = shopNum($it['lebar'] ?? '');
        $t = shopNum($it['tebal'] ?? '');
        $out[] = [
            'panjang' => $p > 0 ? $p : '',
            'lebar' => $l > 0 ? $l : '',
            'tebal' => $t > 0 ? $t : '',
            'qty' => max(1, (int)($it['qty'] ?? 1)),
            'opsi' => 'bahan',
            'harga_m2' => '',
            'harga_cm2' => (float)($it['harga_cm2'] ?? 0),
            'harga_pcs' => (float)($it['unit_price'] ?? $it['harga_pcs'] ?? 0),
            'total' => (float)($it['total'] ?? 0),
            'catatan' => implode(' - ', array_filter($noteParts)),
            'shop_product_id' => (int)($it['product_id'] ?? 0),
            'shop_product_name' => trim((string)($it['product_name'] ?? $it['name'] ?? '')),
            'selected_options' => $it['selected_options'] ?? [],
            'attachments' => is_array($it['attachments'] ?? null) ? $it['attachments'] : [],
            'master_svgs' => is_array($it['master_svgs'] ?? null) ? $it['master_svgs'] : [],
            'master_svg_url' => trim((string)($it['master_svg_url'] ?? '')),
            'master_svg_name' => trim((string)($it['master_svg_name'] ?? '')),
        ];
    }
    return $out;
}

function shopCustomerCancelBlockedStatus(string $status): bool {
    // Caption: pesanan yang sudah dibawa driver tidak boleh dibatalkan pelanggan.
    return in_array(strtoupper(trim($status)), ['PROSES_CUTTING', 'FINISHING', 'QC', 'SIAP_JEMPUT', 'DALAM_PENGANTARAN', 'SELESAI'], true);
}

function shopCustomerCancelNeedsFee(string $status): bool {
    return strtoupper(trim($status)) === 'ANTRI_CUTTING';
}

function shopRupiahText($amount): string {
    return 'Rp ' . number_format((float)$amount, 0, ',', '.');
}

$method = $_SERVER['REQUEST_METHOD'];
$account = shopRequireAccount();
$shop = getShopDB();
if (!$shop) shopJsonErr('Database shop belum tersedia', 500);
$dashboard = getDB();

if ($method === 'GET') {
    $action = $_GET['action'] ?? 'bootstrap';

    if ($action === 'bootstrap' || $action === 'catalog') {
        $accountOut = $account;
        unset($accountOut['password_hash']);
        $accountOut['allow_tempo'] = shopAccountAllowsTempo($account) ? 1 : 0;
        shopJsonOk([
            'account' => $accountOut,
            'categories' => shopListCategories($shop, false),
            'products' => shopListProducts($shop, false),
            'payment_info' => shopPaymentInfo($dashboard),
            'shop_settings' => shopClientSettings($dashboard),
        ]);
    }

    if ($action === 'history') {
        $subStmt = $shop->prepare("SELECT s.*, l.status AS mitra_status, l.http_code AS mitra_http_code, l.error_message AS mitra_error
            FROM submissions s
            LEFT JOIN mitra_sync_logs l ON l.submission_id = s.id
            WHERE s.account_id=?
            ORDER BY s.created_at DESC LIMIT 80");
        $subStmt->execute([(int)$account['id']]);
        $submissions = $subStmt->fetchAll(PDO::FETCH_ASSOC);
        $jobIds = [];
        foreach ($submissions as &$s) {
            $s['id'] = (int)$s['id'];
            if ((int)($s['imported_job_id'] ?? 0) > 0) $jobIds[] = (int)$s['imported_job_id'];
            $s['items'] = shopDecodeJson($s['items_json'], []);
            $s['attachments'] = shopDecodeJson($s['attachments_json'], []);
            unset($s['items_json'], $s['attachments_json']);
        }
        unset($s);

        $jobs = [];
        $jobIds = array_values(array_unique(array_filter($jobIds)));
        if ($jobIds) {
            $placeholders = implode(',', array_fill(0, count($jobIds), '?'));
            $stmt = $dashboard->prepare("SELECT id, public_key, order_number, customer_name, job_name, material_type, status, deadline, total_price, diskon, dp_amount, is_paid, createdAt, updatedAt
                FROM JobDetails WHERE id IN ($placeholders)
                ORDER BY createdAt DESC LIMIT 80");
            $stmt->execute($jobIds);
            $jobs = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        shopJsonOk([
            'submissions' => $submissions,
            'quotations' => [],
            'jobs' => $jobs,
            'settings' => [
                'cancellation_fee' => shopCancellationFee($dashboard),
            ],
        ]);
    }

    if ($action === 'payment-status') {
        $checkoutCode = trim((string)($_GET['checkout_code'] ?? ''));
        if ($checkoutCode === '') shopJsonErr('checkout_code wajib ada');
        $stmt = $shop->prepare("SELECT * FROM submissions WHERE account_id=? AND checkout_code=? LIMIT 1");
        $stmt->execute([(int)$account['id'], $checkoutCode]);
        $submission = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$submission) shopJsonErr('Order tidak ditemukan', 404);
        $intentStmt = $shop->prepare("SELECT * FROM payment_intents WHERE submission_id=? ORDER BY id DESC LIMIT 1");
        $intentStmt->execute([(int)$submission['id']]);
        $intent = $intentStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $refreshError = '';
        $createdJob = null;
        if ($intent && ($intent['provider'] ?? '') === 'midtrans' && ($intent['status'] ?? '') === 'pending') {
            try {
                $refreshed = shopRefreshQrisPaymentIntent($shop, $dashboard, $intent);
                $intent = $refreshed['intent'] ?? $intent;
                $createdJob = $refreshed['applied']['job'] ?? null;
                if ($createdJob && empty($createdJob['already_imported']) && !empty($createdJob['job_id'])) {
                    notifySSE('job_changed', ['action' => 'created', 'id' => (int)$createdJob['job_id'], 'source' => 'shop']);
                    enqueueJobIntegrationSync($dashboard, (int)$createdJob['job_id'], true, false);
                    syncClientOmset($dashboard, (int)$createdJob['job_id']);
                    shopNotifyWaGroupForJob($dashboard, (int)$createdJob['job_id'], 'created', [
                        'event_key' => 'created',
                        'note' => 'Pembayaran QRIS terkonfirmasi.',
                    ]);
                }
            } catch (Throwable $e) {
                $refreshError = $e->getMessage();
            }
        }
        $stmt = $shop->prepare("SELECT * FROM submissions WHERE id=? LIMIT 1");
        $stmt->execute([(int)$submission['id']]);
        $submission = $stmt->fetch(PDO::FETCH_ASSOC) ?: $submission;
        shopJsonOk([
            'submission' => [
                'id' => (int)$submission['id'],
                'checkout_code' => $submission['checkout_code'],
                'status' => $submission['status'],
                'imported_job_id' => $submission['imported_job_id'] ? (int)$submission['imported_job_id'] : null,
            ],
            'payment' => shopPaymentIntentPublic($intent),
            'refresh_error' => $refreshError,
        ]);
    }

    shopJsonErr('Action tidak dikenal', 404);
}

if ($method === 'POST') {
    $action = $_GET['action'] ?? 'checkout';

    if ($action === 'custom-dxf-submit') {
        if ((int)shopClientSettings($dashboard)['client_custom_upload_enabled'] !== 1) {
            shopJsonErr('Upload custom file sedang dinonaktifkan admin', 403);
        }
        $designFile = $_FILES['design_file'] ?? $_FILES['dxf_file'] ?? null;
        if (empty($designFile)) shopJsonErr('File desain wajib diupload');
        if (empty($_FILES['preview_image'])) shopJsonErr('Preview file wajib dikirim');
        $payload = $_POST;
        $categoryId = (int)($payload['category_id'] ?? 0);
        if ($categoryId <= 0) shopJsonErr('Kategori wajib dipilih');
        $catStmt = $shop->prepare("SELECT id, name FROM categories WHERE id=? AND is_active=1 LIMIT 1");
        $catStmt->execute([$categoryId]);
        $category = $catStmt->fetch(PDO::FETCH_ASSOC);
        if (!$category) shopJsonErr('Kategori tidak valid');
        $payload['category_id'] = (int)$category['id'];
        $payload['category_name'] = (string)$category['name'];

        $mode = strtolower(trim((string)($payload['file_mode'] ?? '')));
        $referenceSource = strtolower(trim((string)($payload['reference_source'] ?? 'upload')));
        if (!in_array($referenceSource, ['upload', 'catalog'], true)) $referenceSource = 'upload';
        $reference = null;
        if ($referenceSource === 'catalog') {
            $referenceProductId = (int)($payload['reference_product_id'] ?? 0);
            if ($referenceProductId <= 0 && $mode === 'raw') shopJsonErr('Produk katalog referensi wajib dipilih');
            if ($referenceProductId > 0) {
                $prodStmt = $shop->prepare("SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE p.id=? AND p.is_active=1 LIMIT 1");
                $prodStmt->execute([$referenceProductId]);
                $refProduct = $prodStmt->fetch(PDO::FETCH_ASSOC);
                if (!$refProduct) shopJsonErr('Produk katalog referensi tidak valid');
                $imageUrl = trim((string)($refProduct['primary_image'] ?? ''));
                if ($imageUrl === '') {
                    $imgStmt = $shop->prepare("SELECT image_url FROM product_images WHERE product_id=? ORDER BY sort_order ASC, id ASC LIMIT 1");
                    $imgStmt->execute([$referenceProductId]);
                    $imageUrl = trim((string)($imgStmt->fetchColumn() ?: ''));
                }
                if ($imageUrl === '') shopJsonErr('Produk katalog referensi belum punya gambar utama');
                $publicImage = shopPublicPath($imageUrl);
                $localImage = shopPublicPathToLocal($publicImage);
                $ext = strtolower(pathinfo($publicImage, PATHINFO_EXTENSION)) ?: 'jpg';
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) $ext = 'jpg';
                $payload['reference_product_id'] = (int)$refProduct['id'];
                $payload['reference_product_name'] = (string)$refProduct['name'];
                $payload['reference_image_url'] = $publicImage;
                $reference = [
                    'tmp_name' => '',
                    'local_path' => $localImage && is_file($localImage) ? $localImage : '',
                    'url' => $publicImage,
                    'name' => (string)$refProduct['name'],
                    'type' => $ext === 'jpeg' ? 'jpg' : $ext,
                    'label' => 'KATALOG',
                    'source' => 'catalog_product',
                    'copy_only' => true,
                    'product_id' => (int)$refProduct['id'],
                    'product_name' => (string)$refProduct['name'],
                ];
            }
        }
        if (!$reference && $mode === 'raw') {
            if (empty($_FILES['reference_image'])) shopJsonErr('Gambar referensi motif wajib dimasukkan');
            $reference = shopStageUploadedClientReferenceImage($_FILES['reference_image']);
        } elseif ($referenceSource !== 'catalog' && !empty($_FILES['reference_image']) && ($_FILES['reference_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $reference = shopStageUploadedClientReferenceImage($_FILES['reference_image']);
        }

        $dxf = shopStageUploadedClientDesignFile($designFile);
        $preview = shopStageUploadedClientPreviewImage($_FILES['preview_image']);
        try {
            $result = shopCreateClientDxfJob($dashboard, $account, $payload, $dxf, $preview, 'Web Shop Client', $reference);
        } catch (Throwable $e) {
            shopJsonErr('Gagal membuat job custom file: ' . $e->getMessage(), 500);
        }
        $warning = '';
        $wa = $result['wa'] ?? [];
        if (empty($wa['ok'])) {
            $warning = 'Job berhasil dibuat, tapi notifikasi WA Shop belum terkirim.';
        } elseif (!empty($wa['failed'])) {
            $warning = 'Job berhasil dibuat, sebagian notifikasi WA Shop gagal.';
        }
        shopJsonOk([
            'job' => $result,
            'submission_id' => $result['submission_id'] ?? null,
            'checkout_code' => $result['checkout_code'] ?? '',
            'wa_warning' => $warning,
            'message' => 'Custom file berhasil masuk' . (!empty($result['order_number']) ? ': ' . $result['order_number'] : ''),
        ]);
    }

    if ($action === 'cancel-order') {
        $payload = shopRequestPayload();
        $submissionId = (int)($payload['submission_id'] ?? $payload['id'] ?? 0);
        $checkoutCode = trim((string)($payload['checkout_code'] ?? ''));
        if (!$submissionId && $checkoutCode === '') shopJsonErr('Order tidak valid');

        $shop->beginTransaction();
        $dashboard->beginTransaction();
        try {
            if ($submissionId > 0) {
                $stmt = $shop->prepare("SELECT * FROM submissions WHERE id=? AND account_id=? LIMIT 1 FOR UPDATE");
                $stmt->execute([$submissionId, (int)$account['id']]);
            } else {
                $stmt = $shop->prepare("SELECT * FROM submissions WHERE checkout_code=? AND account_id=? LIMIT 1 FOR UPDATE");
                $stmt->execute([$checkoutCode, (int)$account['id']]);
            }
            $submission = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$submission) {
                $dashboard->rollBack();
                $shop->rollBack();
                shopJsonErr('Order tidak ditemukan', 404);
            }
            $submissionId = (int)$submission['id'];
            $checkoutCode = (string)$submission['checkout_code'];

            if (($submission['status'] ?? '') === 'cancelled') {
                $dashboard->commit();
                $shop->commit();
                shopJsonOk([
                    'submission_id' => $submissionId,
                    'checkout_code' => $checkoutCode,
                    'status' => 'cancelled',
                    'cancel_fee' => (float)($submission['cancel_fee'] ?? 0),
                    'message' => 'Order sudah dibatalkan.',
                ]);
            }

            $jobId = (int)($submission['imported_job_id'] ?? 0);
            $jobStatus = '';
            $cancelFee = 0;
            $reason = 'Dibatalkan pelanggan dari Web Shop.';
            $voucherRelease = ['released' => false, 'amount' => 0.0, 'vouchers' => []];

            if ($jobId > 0) {
                $jStmt = $dashboard->prepare("SELECT id, status, notes, order_number FROM JobDetails WHERE id=? LIMIT 1 FOR UPDATE");
                $jStmt->execute([$jobId]);
                $job = $jStmt->fetch(PDO::FETCH_ASSOC);
                if (!$job) {
                    $dashboard->rollBack();
                    $shop->rollBack();
                    shopJsonErr('Nota produksi tidak ditemukan', 404);
                }
                $jobStatus = (string)($job['status'] ?? '');
                if ($jobStatus === 'DELETE') {
                    // Caption voucher: pembatalan lama yang sudah masuk Trash tetap direkonsiliasi sebelum respons idempoten.
                    $voucherRelease = (new ReviewVoucherService($dashboard))->releaseFromDeletedJob($jobId, 'Web Shop');
                    $shop->prepare("UPDATE submissions SET status='cancelled', cancelled_at=COALESCE(cancelled_at,NOW()), cancel_reason=COALESCE(cancel_reason,?), updated_at=NOW() WHERE id=?")
                        ->execute([$reason, $submissionId]);
                    $dashboard->commit();
                    $shop->commit();
                    if (!empty($voucherRelease['released'])) {
                        notifySSE('review_voucher_changed', ['action' => 'released', 'job_id' => $jobId]);
                    }
                    shopJsonOk([
                        'submission_id' => $submissionId,
                        'checkout_code' => $checkoutCode,
                        'status' => 'cancelled',
                        'job_id' => $jobId,
                        'job_status' => 'DELETE',
                        'cancel_fee' => 0,
                        'voucher_release' => $voucherRelease,
                        'message' => 'Order sudah dibatalkan.',
                    ]);
                }
                if (shopCustomerCancelBlockedStatus($jobStatus)) {
                    $dashboard->rollBack();
                    $shop->rollBack();
                    shopJsonErr('Pesanan sudah masuk proses cutting atau tahap setelahnya. Pembatalan dari shop tidak tersedia, silakan hubungi admin.', 409);
                }
                if (shopCustomerCancelNeedsFee($jobStatus)) {
                    $cancelFee = shopCancellationFee($dashboard);
                    $reason = 'Dibatalkan pelanggan dari Web Shop. Biaya pembatalan ' . shopRupiahText($cancelFee) . ' karena pesanan sudah masuk Antri Cutting.';
                }

                // Caption voucher: voucher aktif kembali sebelum job pembatalan Web Shop dipindahkan ke Trash.
                $voucherRelease = (new ReviewVoucherService($dashboard))->releaseFromDeletedJob($jobId, 'Web Shop');

                $dashboard->prepare("UPDATE JobDetails
                    SET status='DELETE',
                        notes=TRIM(CONCAT(COALESCE(notes,''), IF(COALESCE(notes,'')='', '', '\n\n'), ?)),
                        updatedAt=NOW()
                    WHERE id=?")
                    ->execute([$reason, $jobId]);
                shopAddJobHistory($dashboard, $jobId, $jobStatus, 'DELETE', 'Web Shop', $reason);
            }

            $shop->prepare("UPDATE submissions SET status='cancelled', cancel_fee=?, cancelled_at=NOW(), cancel_reason=?, updated_at=NOW() WHERE id=?")
                ->execute([$cancelFee, $reason, $submissionId]);
            $shop->prepare("UPDATE payment_intents SET status='cancelled', updated_at=NOW() WHERE submission_id=? AND status='pending'")
                ->execute([$submissionId]);

            $dashboard->commit();
            $shop->commit();

            if ($jobId > 0) {
                try { enqueueJobIntegrationSync($dashboard, $jobId, true, false); } catch (Throwable $e) {}
                if (!empty($voucherRelease['released'])) {
                    notifySSE('review_voucher_changed', ['action' => 'released', 'job_id' => $jobId]);
                }
                shopNotifyWaGroupForJob($dashboard, $jobId, 'cancelled', [
                    'event_key' => 'cancelled:' . $submissionId,
                    'reason' => $reason,
                    'cancel_fee' => $cancelFee,
                ]);
            }

            shopJsonOk([
                'submission_id' => $submissionId,
                'checkout_code' => $checkoutCode,
                'status' => 'cancelled',
                'job_id' => $jobId ?: null,
                'job_status' => $jobId ? 'DELETE' : null,
                'cancel_fee' => $cancelFee,
                'voucher_release' => $voucherRelease,
                'message' => $cancelFee > 0
                    ? 'Order dibatalkan. Biaya pembatalan ' . shopRupiahText($cancelFee) . ' tercatat.'
                    : 'Order berhasil dibatalkan.',
            ]);
        } catch (Throwable $e) {
            if ($dashboard->inTransaction()) $dashboard->rollBack();
            if ($shop->inTransaction()) $shop->rollBack();
            shopJsonErr('Gagal membatalkan order: ' . $e->getMessage(), 500);
        }
    }
    if ($action !== 'checkout') shopJsonErr('Action tidak dikenal', 404);

    $payload = shopRequestPayload();
    $resolved = shopResolveCheckoutItems($shop, is_array($payload['items'] ?? null) ? $payload['items'] : []);
    $items = $resolved['items'];
    $subtotal = (float)$resolved['subtotal'];

    $productRefs = [];
    foreach ($items as $it) {
        $img = trim((string)($it['price_snapshot']['primary_image'] ?? ''));
        if ($img !== '') $productRefs[] = $img;
    }
    $attachments = $productRefs;
    foreach ($items as $idx => &$it) {
        $itemAttachments = [];
        $payloadItem = is_array($payload['items'][$idx] ?? null) ? $payload['items'][$idx] : [];
        foreach ((array)($payloadItem['attachments'] ?? []) as $url) {
            $url = trim((string)$url);
            if ($url !== '') $itemAttachments[] = $url;
        }
        foreach (array_slice(shopUploadedFiles('item_files_' . $idx), 0, 5) as $file) {
            $itemAttachments[] = shopUploadedImageUrl($file, 'Shop Referensi');
        }
        $itemAttachments = array_values(array_unique($itemAttachments));
        if ($itemAttachments) {
            $it['attachments'] = array_values(array_unique(array_merge(is_array($it['attachments'] ?? null) ? $it['attachments'] : [], $itemAttachments)));
            $attachments = array_merge($attachments, $itemAttachments);
        }
    }
    unset($it);
    $files = array_slice(shopUploadedFiles('files'), 0, 5);
    foreach ($files as $file) $attachments[] = shopUploadedImageUrl($file, 'Shop Referensi');
    $payloadAttachments = is_array($payload['attachments'] ?? null) ? $payload['attachments'] : [];
    foreach ($payloadAttachments as $url) {
        $url = trim((string)$url);
        if ($url !== '') $attachments[] = $url;
    }
    $attachments = array_values(array_unique($attachments));

    $deadline = trim((string)($payload['deadline'] ?? ''));
    if ($deadline === '') $deadline = date('Y-m-d', strtotime('+4 days'));
    if ($deadline !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) shopJsonErr('Format deadline harus YYYY-MM-DD');
    $customerName = trim((string)($payload['customer_name'] ?? '')) ?: (string)$account['name'];
    $customerPhone = shopNormalizePhone((string)($payload['customer_phone'] ?? $account['phone'] ?? ''));
    $checkoutCode = 'SHOP-' . date('Ymd-Hi') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    $customer = [
        'name' => $customerName,
        'phone' => $customerPhone,
        'address' => trim((string)($payload['customer_address'] ?? '')) ?: ($account['address'] ?? ''),
        'client_id' => (int)($account['client_id'] ?? 0) ?: null,
        'account_id' => (int)$account['id'],
        'username' => $account['username'],
    ];
    if ($customer['phone'] === '') shopJsonErr('Nomor WA akun belum diisi. Hubungi admin.');

    $workName = trim((string)($payload['work_name'] ?? ''));
    if ($workName === '') {
        $names = array_map(fn($it) => (string)$it['product_name'], $items);
        $workName = implode(', ', array_slice($names, 0, 2));
        if (count($names) > 2) $workName .= ' +' . (count($names) - 2) . ' produk';
    }
    $material = trim((string)($payload['material_type'] ?? ''));
    if ($material === '') {
        foreach ($items as $it) {
            $itemMaterial = trim((string)($it['material_type'] ?? ''));
            if ($itemMaterial !== '') {
                $material = $itemMaterial;
                break;
            }
        }
    }
    $bahanDari = trim((string)($payload['bahan_dari'] ?? 'perusahaan')) ?: 'perusahaan';
    if (!in_array($bahanDari, ['perusahaan', 'pelanggan', 'campuran'], true)) $bahanDari = 'perusahaan';

    $payment = is_array($payload['payment'] ?? null) ? $payload['payment'] : [];
    $paymentMethod = 'tempo';
    $qrisAuto = false;
    $dpAmount = 0;
    $paymentProofUrl = '';

    $notes = trim((string)($payload['notes'] ?? ''));
    $itemNoteLines = [];
    foreach ($items as $it) {
        $optTxt = array_map(fn($o) => $o['name'] . ': ' . $o['value'], $it['selected_options'] ?? []);
        $itemNote = trim((string)($it['note'] ?? ''));
        $itemNoteLines[] = $it['product_name'] . ' x' . $it['qty'] . ($optTxt ? ' (' . implode(', ', $optTxt) . ')' : '') . ($itemNote ? ' - ' . $itemNote : '');
    }
    $notesFull = trim(($notes ? $notes . "\n" : '') . implode("\n", $itemNoteLines));
    $jobItems = shopCheckoutJobItems($items);
    $qtyTotal = array_reduce($jobItems, fn($sum, $it) => $sum + max(1, (int)($it['qty'] ?? 1)), 0);
    $sizePayload = [
        'items' => $jobItems,
        'motif_tipe' => 'standar',
        'source' => 'web_shop',
        'checkout_code' => $checkoutCode,
    ];

    if ($qrisAuto) {
        if ($dpAmount <= 0) shopJsonErr('Nominal QRIS tidak valid');
        $shop->beginTransaction();
        try {
            $shop->prepare("INSERT INTO submissions
                (account_id, checkout_code, customer_snapshot, items_json, attachments_json, payment_method, dp_amount, payment_proof_url, subtotal, status)
                VALUES (?,?,?,?,?,?,?,?,?,'waiting_payment')")
                ->execute([
                    (int)$account['id'],
                    $checkoutCode,
                    json_encode($customer, JSON_UNESCAPED_UNICODE),
                    json_encode($items, JSON_UNESCAPED_UNICODE),
                    json_encode($attachments, JSON_UNESCAPED_UNICODE),
                    $paymentMethod,
                    $dpAmount,
                    null,
                    $subtotal,
                ]);
            $submissionId = (int)$shop->lastInsertId();
            $submission = [
                'id' => $submissionId,
                'account_id' => (int)$account['id'],
                'checkout_code' => $checkoutCode,
                'customer_snapshot' => json_encode($customer, JSON_UNESCAPED_UNICODE),
            ];
            $intent = shopCreateQrisPaymentIntent($shop, $dashboard, $submissionId, $submission, $dpAmount);
            $shop->commit();
            shopJsonOk([
                'submission_id' => $submissionId,
                'checkout_code' => $checkoutCode,
                'payment' => shopPaymentIntentPublic($intent),
                'message' => 'QRIS berhasil dibuat. Scan QRIS untuk menyelesaikan pembayaran.',
            ]);
        } catch (Throwable $e) {
            if ($shop->inTransaction()) $shop->rollBack();
            shopJsonErr('Gagal membuat QRIS: ' . $e->getMessage(), 500);
        }
    }

    $shop->beginTransaction();
    $dashboard->beginTransaction();
    try {
        $clientId = shopCheckoutUpsertClient($dashboard, $customer);
        $customer['client_id'] = $clientId ?: null;

        $shop->prepare("INSERT INTO submissions
            (account_id, checkout_code, customer_snapshot, items_json, attachments_json, payment_method, dp_amount, payment_proof_url, subtotal, status)
            VALUES (?,?,?,?,?,?,?,?,?,'imported_job')")
            ->execute([
                (int)$account['id'],
                $checkoutCode,
                json_encode($customer, JSON_UNESCAPED_UNICODE),
                json_encode($items, JSON_UNESCAPED_UNICODE),
                json_encode($attachments, JSON_UNESCAPED_UNICODE),
                $paymentMethod,
                $dpAmount,
                $paymentProofUrl ?: null,
                $subtotal,
            ]);
        $submissionId = (int)$shop->lastInsertId();
        $sizePayload['shop_submission_id'] = $submissionId;

        $orderNumber = shopGenerateOrderNumber($dashboard);
        $publicKey = shopGeneratePublicKey($dashboard);
        $now = date('Y-m-d H:i:s');
        $jobName = $workName . ' total ' . max(1, $qtyTotal) . 'pcs - ' . $customer['name'];
        $dashboard->prepare("INSERT INTO JobDetails
            (public_key, order_number, client_id, invoice_id, sales_name, assistant_name,
             customer_name, customer_phone, customer_email, customer_address,
             job_name, material_type, bahan_dari, ukuran_items, qty_total, priority,
             status, date_in, deadline, total_price, extra_charges, diskon, dp_amount, is_paid,
             notes, catatan_desainer, catatan_produksi, catatan_konsumen,
             desain_referensi, createdAt, updatedAt)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([
                $publicKey,
                $orderNumber,
                $clientId,
                null,
                'Web Shop',
                null,
                $customer['name'],
                $customer['phone'],
                null,
                $customer['address'],
                $jobName,
                $material ?: null,
                $bahanDari,
                json_encode($sizePayload, JSON_UNESCAPED_UNICODE),
                max(1, $qtyTotal),
                'normal',
                'DP_MASUK',
                date('Y-m-d'),
                $deadline ?: null,
                $subtotal,
                null,
                0,
                $dpAmount,
                0,
                $notesFull,
                null,
                null,
                null,
                $attachments ? json_encode($attachments, JSON_UNESCAPED_UNICODE) : null,
                $now,
                $now,
            ]);
        $jobId = (int)$dashboard->lastInsertId();

        shopAddJobHistory($dashboard, $jobId, null, 'DP_MASUK', 'Web Shop', 'Checkout Web Shop');
        createFiberFolder($dashboard, $jobId, 'Web Shop', $customer['name'], $customer['address'], $customer['phone']);
        $masterSvgSnapshot = shopAttachMasterSvgToJob($dashboard, $jobId, $orderNumber, $items);

        if ($dpAmount > 0) {
            recordPaymentWithAllocation(
                $dashboard,
                $jobId,
                $dpAmount,
                $paymentMethod,
                $paymentProofUrl ?: null,
                'Web Shop',
                'DP checkout ' . $checkoutCode,
                true,
                false
            );
        } else {
            recalcJobPayment($dashboard, $jobId);
        }

        $shop->prepare("UPDATE submissions SET imported_job_id=?, status='imported_job', updated_at=NOW() WHERE id=?")
            ->execute([$jobId, $submissionId]);

        $dashboard->commit();
        $shop->commit();
        notifySSE('job_changed', ['action' => 'created', 'id' => $jobId, 'source' => 'shop']);
        enqueueJobIntegrationSync($dashboard, $jobId, true, false);
        syncClientOmset($dashboard, $jobId);
        shopNotifyWaGroupForJob($dashboard, $jobId, 'created', [
            'event_key' => 'created',
            'note' => 'Checkout Web Shop.',
        ]);
        shopJsonOk([
            'submission_id' => $submissionId,
            'job_id' => $jobId,
            'order_number' => $orderNumber,
            'public_key' => $publicKey,
            'master_svg' => $masterSvgSnapshot,
            'checkout_code' => $checkoutCode,
            'message' => 'Checkout berhasil. Nota masuk ke dashboard dengan status DP Masuk.',
        ]);
    } catch (Throwable $e) {
        if ($dashboard->inTransaction()) $dashboard->rollBack();
        if ($shop->inTransaction()) $shop->rollBack();
        if ((string)$e->getCode() === '23000') shopJsonErr('Checkout ini sudah pernah masuk', 409);
        shopJsonErr('Gagal checkout: ' . $e->getMessage(), 500);
    }
}

shopJsonErr('Method not allowed', 405);
