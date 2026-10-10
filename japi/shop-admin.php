<?php
ob_start();
require_once __DIR__ . '/shop-lib.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function shopAdminBody(): array {
    $raw = file_get_contents('php://input');
    $body = $raw ? json_decode($raw, true) : [];
    return is_array($body) ? $body : [];
}

function shopAdminCleanArray($value): array {
    return is_array($value) ? array_values(array_filter($value, fn($v) => is_array($v))) : [];
}

function shopAdminCleanDefaultSizes($value): array {
    $rows = [];
    foreach (shopAdminCleanArray($value) as $row) {
        $panjang = shopNum($row['panjang'] ?? $row['panjang_cm'] ?? 0);
        $lebar = shopNum($row['lebar'] ?? $row['lebar_cm'] ?? $row['tinggi'] ?? 0);
        $tebal = shopNum($row['tebal'] ?? $row['tebal_mm'] ?? $row['thickness'] ?? 0);
        if ($panjang <= 0 || $lebar <= 0) continue;
        $pricing = shopProductDefaultSizePricing(['panjang' => $panjang, 'lebar' => $lebar, 'tebal' => $tebal]);
        $rows[] = [
            'panjang' => $panjang,
            'lebar' => $lebar,
            'tebal' => $tebal > 0 ? $tebal : '',
            'harga_cm2' => $pricing['harga_cm2'] > 0 ? $pricing['harga_cm2'] : '',
            'harga_pcs' => $pricing['harga_pcs'] > 0 ? $pricing['harga_pcs'] : '',
        ];
    }
    return $rows;
}

function shopAdminCleanMasterSvgs($value): array {
    $rows = [];
    foreach (shopAdminCleanArray($value) as $row) {
        $url = shopPublicPath((string)($row['url'] ?? $row['path'] ?? ''));
        if ($url === '') continue;
        $rows[] = [
            'url' => $url,
            'name' => trim((string)($row['name'] ?? basename($url))),
            'type' => strtolower(trim((string)($row['type'] ?? pathinfo($url, PATHINFO_EXTENSION)))),
        ];
    }
    return $rows;
}

function shopAdminSaveSetting(PDO $dashboard, string $key, string $value): void {
    $dashboard->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt)
        VALUES (?,?,NOW(),NOW())
        ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()")
        ->execute([$key, $value]);
}

function shopAdminWaSettingsPayload(PDO $dashboard): array {
    $waCfg = shopWaNotificationConfig($dashboard);
    $waTarget = shopWaNotificationTarget($waCfg);
    return [
        'grup_shop' => (string)($waCfg['grup_shop'] ?? ''),
        'grup_produksi' => (string)($waCfg['grup_produksi'] ?? ''),
        'effective_target' => $waTarget,
        'fallback_to_produksi' => false,
        'bot_configured' => trim((string)($waCfg['wa_api_key'] ?? '')) !== '' && trim((string)($waCfg['wa_bot_url'] ?? '')) !== '' && $waTarget !== '',
    ];
}

function shopAdminUpsertClient(PDO $dashboard, array $body): ?int {
    $clientId = (int)($body['client_id'] ?? 0);
    if ($clientId > 0) return $clientId;
    $name = trim((string)($body['name'] ?? ''));
    $phone = shopNormalizePhone((string)($body['phone'] ?? ''));
    $address = trim((string)($body['address'] ?? ''));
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

$jwt = shopRequireDashboardAdmin();
$shop = getShopDB();
if (!$shop) shopJsonErr('Database shop belum tersedia', 500);
$dashboard = getDB();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $clients = $dashboard->query("SELECT id, name, phone, address, is_reseller, total_nota, total_omset FROM Clients WHERE status != 'DELETE' ORDER BY updatedAt DESC LIMIT 500")
        ->fetchAll(PDO::FETCH_ASSOC);
    $accounts = $shop->query("SELECT id, client_id, name, username, phone, email, address, allow_tempo, wa_notify_targets, status, last_login_at, created_at, updated_at FROM accounts WHERE status != 'delete' AND dashboard_user_id IS NULL ORDER BY id DESC LIMIT 500")
        ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($accounts as &$a) {
        $a['id'] = (int)$a['id'];
        $a['client_id'] = $a['client_id'] !== null ? (int)$a['client_id'] : null;
        $a['allow_tempo'] = (int)($a['allow_tempo'] ?? 0);
    }
    unset($a);
    $logs = $shop->query("SELECT * FROM mitra_sync_logs ORDER BY updated_at DESC LIMIT 80")->fetchAll(PDO::FETCH_ASSOC);
    $submissions = $shop->query("
        SELECT s.id, s.account_id, s.external_request_id, s.imported_sq_id, s.imported_job_id, s.checkout_code,
               s.customer_snapshot, s.items_json, s.attachments_json, s.payment_method, s.dp_amount, s.payment_proof_url,
               s.subtotal, s.status, s.cancel_fee, s.cancelled_at, s.cancel_reason, s.created_at, s.updated_at,
               a.name AS account_name, a.username AS account_username, a.phone AS account_phone,
               l.status AS mitra_status, l.http_code AS mitra_http_code, l.error_message AS mitra_error, l.updated_at AS mitra_updated_at
        FROM submissions s
        LEFT JOIN accounts a ON a.id=s.account_id
        LEFT JOIN mitra_sync_logs l ON l.submission_id=s.id
        ORDER BY s.id DESC
        LIMIT 200
    ")->fetchAll(PDO::FETCH_ASSOC);
    $jobIds = array_values(array_unique(array_filter(array_map(fn($s) => (int)($s['imported_job_id'] ?? 0), $submissions))));
    $jobsById = [];
    if ($jobIds) {
        $placeholders = implode(',', array_fill(0, count($jobIds), '?'));
        $jobStmt = $dashboard->prepare("SELECT id, order_number, customer_name, customer_address FROM JobDetails WHERE id IN ($placeholders)");
        $jobStmt->execute($jobIds);
        foreach ($jobStmt->fetchAll(PDO::FETCH_ASSOC) as $job) {
            $jobsById[(int)$job['id']] = $job;
        }
    }
    foreach ($submissions as &$s) {
        $s['id'] = (int)$s['id'];
        $s['account_id'] = $s['account_id'] !== null ? (int)$s['account_id'] : null;
        $s['external_request_id'] = $s['external_request_id'] !== null ? (int)$s['external_request_id'] : null;
        $s['imported_sq_id'] = $s['imported_sq_id'] !== null ? (int)$s['imported_sq_id'] : null;
        $s['imported_job_id'] = $s['imported_job_id'] !== null ? (int)$s['imported_job_id'] : null;
        $job = $s['imported_job_id'] ? ($jobsById[(int)$s['imported_job_id']] ?? null) : null;
        $s['job_order_number'] = $job['order_number'] ?? null;
        $s['job_customer_name'] = $job['customer_name'] ?? null;
        $s['job_customer_address'] = $job['customer_address'] ?? null;
    }
    unset($s);
    $qrisCfg = shopQrisConfig($dashboard);
    shopJsonOk([
        'clients' => $clients,
        'accounts' => $accounts,
        'categories' => shopListCategories($shop, true),
        'products' => shopListProducts($shop, true),
        'submissions' => $submissions,
        'mitra_logs' => $logs,
        'payment_info' => shopPaymentInfo($dashboard),
        'qris_settings' => [
            'provider' => $qrisCfg['provider'],
            'enabled' => !empty($qrisCfg['enabled']),
            'has_server_key' => trim((string)$qrisCfg['server_key']) !== '',
            'server_key_source' => (shopEnvValue('SHOP_MIDTRANS_SERVER_KEY') || shopEnvValue('MIDTRANS_SERVER_KEY')) ? 'env' : 'settings',
            'is_production' => !empty($qrisCfg['is_production']) ? 1 : 0,
            'acquirer' => $qrisCfg['acquirer'],
            'expiry_minutes' => (int)$qrisCfg['expiry_minutes'],
            'static_url' => $qrisCfg['static_url'],
            'notification_url' => $qrisCfg['notification_url'],
            'cancellation_fee' => shopCancellationFee($dashboard),
        ],
        'wa_settings' => shopAdminWaSettingsPayload($dashboard),
        'shop_settings' => shopClientSettings($dashboard),
    ]);
}

if ($method === 'POST' && ($_GET['action'] ?? '') === 'upload-image') {
    if (empty($_FILES['image'])) shopJsonErr('Gambar tidak ada');
    shopJsonOk(['url' => shopUploadedImageUrl($_FILES['image'])]);
}

if ($method === 'POST' && in_array(($_GET['action'] ?? ''), ['upload-svg', 'upload-master-file'], true)) {
    $file = $_FILES['master'] ?? $_FILES['svg'] ?? null;
    if (empty($file)) shopJsonErr('File master tidak ada');
    shopJsonOk(shopUploadedMasterFile($file));
}

if ($method === 'POST') {
    $body = shopAdminBody();
    $action = (string)($body['action'] ?? '');

    if ($action === 'save_wa_settings') {
        $current = [];
        if (is_file(SETTINGS_FILE)) {
            $decoded = json_decode((string)file_get_contents(SETTINGS_FILE), true);
            if (is_array($decoded)) $current = $decoded;
        }
        $current['grup_shop'] = trim((string)($body['grup_shop'] ?? ''));
        if (file_put_contents(SETTINGS_FILE, json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
            shopJsonErr('Gagal menyimpan grup WA Shop', 500);
        }
        shopJsonOk(['wa_settings' => shopAdminWaSettingsPayload($dashboard)]);
    }

    if ($action === 'save_custom_upload_settings') {
        $enabled = !empty($body['client_custom_upload_enabled']) ? '1' : '0';
        shopAdminSaveSetting($dashboard, 'shop_client_custom_upload_enabled', $enabled);
        shopJsonOk(['shop_settings' => shopClientSettings($dashboard)]);
    }

    if ($action === 'test_wa_settings') {
        $cfg = shopWaNotificationConfig($dashboard);
        $targetRaw = trim((string)($body['number'] ?? '')) ?: shopWaNotificationTarget($cfg);
        $targets = shopParseWaNotifyTargets($targetRaw);
        $target = $targets[0] ?? $targetRaw;
        $apiKey = trim((string)($cfg['wa_api_key'] ?? ''));
        $botUrl = rtrim((string)($cfg['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
        if ($target === '') shopJsonErr('Nomor/ID grup WA Shop belum diisi');
        if ($apiKey === '') shopJsonErr('API key WA Bot belum diisi');
        $r = sendWaToGrup($botUrl, $apiKey, '/send-message', [
            'number' => $target,
            'message' => '✅ Test notifikasi Shop BCM. Rincian pesanan dan update shop akan dikirim ke grup ini.',
        ], 'Test WA Shop Admin');
        if (!empty($r['ok']) || !empty($r['buffered'])) {
            shopJsonOk([
                'message' => !empty($r['ok']) ? 'Pesan test berhasil dikirim.' : 'WA belum siap, pesan test masuk antrean.',
                'wa' => $r,
                'wa_settings' => shopAdminWaSettingsPayload($dashboard),
            ]);
        }
        shopJsonErr('Gagal mengirim test WA: ' . ($r['error'] ?? 'WA bot tidak merespons'), 502);
    }

    if ($action === 'save_account') {
        $id = (int)($body['id'] ?? 0);
        $name = trim((string)($body['name'] ?? ''));
        $username = trim((string)($body['username'] ?? ''));
        $phone = shopNormalizePhone((string)($body['phone'] ?? ''));
        $email = trim((string)($body['email'] ?? ''));
        $address = trim((string)($body['address'] ?? ''));
        $waNotifyTargets = implode("\n", shopParseWaNotifyTargets($body['wa_notify_targets'] ?? ''));
        $allowTempo = !empty($body['allow_tempo']) ? 1 : 0;
        $status = in_array(($body['status'] ?? 'active'), ['active','inactive'], true) ? $body['status'] : 'active';
        if ($name === '' || $username === '') shopJsonErr('Nama dan username wajib diisi');
        $clientId = shopAdminUpsertClient($dashboard, ['client_id' => $body['client_id'] ?? 0, 'name' => $name, 'phone' => $phone, 'address' => $address]);
        if ($id > 0) {
            $stmt = $shop->prepare("SELECT id FROM accounts WHERE username=? AND id!=? LIMIT 1");
            $stmt->execute([$username, $id]);
            if ($stmt->fetchColumn()) shopJsonErr('Username sudah dipakai');
            $shop->prepare("UPDATE accounts SET client_id=?, name=?, username=?, phone=?, email=?, address=?, allow_tempo=?, wa_notify_targets=?, status=?, updated_at=NOW() WHERE id=?")
                ->execute([$clientId, $name, $username, $phone ?: null, $email ?: null, $address ?: null, $allowTempo, $waNotifyTargets ?: null, $status, $id]);
            shopJsonOk(['id' => $id]);
        }
        $password = (string)($body['password'] ?? '');
        if ($password === '') shopJsonErr('Password wajib diisi untuk akun baru');
        $stmt = $shop->prepare("SELECT id FROM accounts WHERE username=? LIMIT 1");
        $stmt->execute([$username]);
        if ($stmt->fetchColumn()) shopJsonErr('Username sudah dipakai');
        $shop->prepare("INSERT INTO accounts (client_id, name, username, password_hash, phone, email, address, allow_tempo, wa_notify_targets, status) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$clientId, $name, $username, password_hash($password, PASSWORD_DEFAULT), $phone ?: null, $email ?: null, $address ?: null, $allowTempo, $waNotifyTargets ?: null, $status]);
        shopJsonOk(['id' => (int)$shop->lastInsertId()]);
    }

    if ($action === 'reset_account_password') {
        $id = (int)($body['id'] ?? 0);
        $password = (string)($body['password'] ?? '');
        if (!$id || $password === '') shopJsonErr('id dan password wajib ada');
        $shop->prepare("UPDATE accounts SET password_hash=?, updated_at=NOW() WHERE id=?")
            ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
        shopJsonOk(['id' => $id]);
    }

    if ($action === 'delete_account') {
        $id = (int)($body['id'] ?? 0);
        if (!$id) shopJsonErr('id wajib ada');
        $shop->prepare("UPDATE accounts SET status='delete', updated_at=NOW() WHERE id=?")->execute([$id]);
        shopJsonOk(['id' => $id]);
    }

    if ($action === 'save_bank_account') {
        $paymentId = trim((string)($body['payment_id'] ?? ''));
        if ($paymentId === '') $paymentId = 'bank-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $clean = shopCleanPaymentBankAccounts([[
            'payment_id' => $paymentId,
            'bank_name' => trim((string)($body['bank_name'] ?? '')),
            'bank_account' => trim((string)($body['bank_account'] ?? '')),
            'bank_holder' => trim((string)($body['bank_holder'] ?? '')),
            'user_name' => trim((string)($body['user_name'] ?? '')),
            'label' => trim((string)($body['label'] ?? '')),
            'session_id' => trim((string)($body['session_id'] ?? '')),
            'source' => 'settings',
        ]]);
        if (!$clean) shopJsonErr('Nomor rekening wajib diisi');
        $bank = $clean[0];

        $rows = shopPaymentBankAccounts($dashboard);
        $found = false;
        foreach ($rows as $i => $row) {
            if ((string)($row['payment_id'] ?? '') === $paymentId) {
                $rows[$i] = $bank;
                $found = true;
                break;
            }
        }
        if (!$found) $rows[] = $bank;
        shopAdminSaveSetting($dashboard, 'shop_bank_accounts_json', json_encode(shopCleanPaymentBankAccounts($rows), JSON_UNESCAPED_UNICODE));
        shopJsonOk(['payment_info' => shopPaymentInfo($dashboard)]);
    }

    if ($action === 'delete_bank_account') {
        $paymentId = trim((string)($body['payment_id'] ?? ''));
        if ($paymentId === '') shopJsonErr('Rekening tidak valid');
        $rows = array_values(array_filter(shopPaymentBankAccounts($dashboard), fn($row) => (string)($row['payment_id'] ?? '') !== $paymentId));
        shopAdminSaveSetting($dashboard, 'shop_bank_accounts_json', json_encode(shopCleanPaymentBankAccounts($rows), JSON_UNESCAPED_UNICODE));
        shopJsonOk(['payment_info' => shopPaymentInfo($dashboard)]);
    }

    if ($action === 'save_qris_settings') {
        $provider = strtolower(trim((string)($body['provider'] ?? 'midtrans')));
        if (!in_array($provider, ['midtrans', 'static', 'manual'], true)) $provider = 'midtrans';
        $serverKey = trim((string)($body['server_key'] ?? ''));
        $isProduction = !empty($body['is_production']) ? '1' : '0';
        $acquirer = strtolower(trim((string)($body['acquirer'] ?? 'gopay')));
        if (!in_array($acquirer, ['gopay', 'airpay shopee'], true)) $acquirer = 'gopay';
        $expiry = max(15, min(24 * 60, (int)($body['expiry_minutes'] ?? 60)));
        $staticUrl = trim((string)($body['static_url'] ?? ''));
        $cancellationFee = max(0, (int)round(shopNum($body['cancellation_fee'] ?? shopCancellationFee($dashboard))));

        shopAdminSaveSetting($dashboard, 'shop_qris_provider', $provider);
        shopAdminSaveSetting($dashboard, 'shop_midtrans_production', $isProduction);
        shopAdminSaveSetting($dashboard, 'shop_qris_acquirer', $acquirer);
        shopAdminSaveSetting($dashboard, 'shop_qris_expire_minutes', (string)$expiry);
        shopAdminSaveSetting($dashboard, 'shop_qris_static_url', $staticUrl);
        shopAdminSaveSetting($dashboard, 'shop_cancellation_fee', (string)$cancellationFee);
        if ($serverKey !== '' && !preg_match('/^\*+$/', $serverKey)) {
            shopAdminSaveSetting($dashboard, 'shop_midtrans_server_key', $serverKey);
        }
        $savedCfg = shopQrisConfig($dashboard);
        shopJsonOk(['qris_settings' => [
            'provider' => $savedCfg['provider'],
            'enabled' => !empty($savedCfg['enabled']),
            'has_server_key' => trim((string)$savedCfg['server_key']) !== '',
            'server_key_source' => (shopEnvValue('SHOP_MIDTRANS_SERVER_KEY') || shopEnvValue('MIDTRANS_SERVER_KEY')) ? 'env' : 'settings',
            'is_production' => !empty($savedCfg['is_production']) ? 1 : 0,
            'acquirer' => $savedCfg['acquirer'],
            'expiry_minutes' => (int)$savedCfg['expiry_minutes'],
            'static_url' => $savedCfg['static_url'],
            'notification_url' => $savedCfg['notification_url'],
            'cancellation_fee' => shopCancellationFee($dashboard),
        ]]);
    }

    if ($action === 'save_category') {
        $id = (int)($body['id'] ?? 0);
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '') shopJsonErr('Nama kategori wajib diisi');
        $sort = (int)($body['sort_order'] ?? 0);
        $active = !empty($body['is_active']) ? 1 : 0;
        $slug = shopUniqueSlug($shop, 'categories', $name, $id);
        if ($id > 0) {
            $shop->prepare("UPDATE categories SET name=?, slug=?, sort_order=?, is_active=?, updated_at=NOW() WHERE id=?")
                ->execute([$name, $slug, $sort, $active, $id]);
            shopJsonOk(['id' => $id]);
        }
        $shop->prepare("INSERT INTO categories (name, slug, sort_order, is_active) VALUES (?,?,?,?)")
            ->execute([$name, $slug, $sort, $active]);
        shopJsonOk(['id' => (int)$shop->lastInsertId()]);
    }

    if ($action === 'delete_category') {
        $id = (int)($body['id'] ?? 0);
        if (!$id) shopJsonErr('id wajib ada');
        $shop->prepare("UPDATE categories SET is_active=0, updated_at=NOW() WHERE id=?")->execute([$id]);
        shopJsonOk(['id' => $id]);
    }

    if ($action === 'save_product') {
        $id = (int)($body['id'] ?? 0);
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '') shopJsonErr('Nama produk wajib diisi');
        $categoryId = (int)($body['category_id'] ?? 0) ?: null;
        $sku = trim((string)($body['sku'] ?? ''));
        $price = max(0, (float)($body['price'] ?? 0));
        $salePriceRaw = $body['sale_price'] ?? null;
        $salePrice = ($salePriceRaw === '' || $salePriceRaw === null) ? null : max(0, (float)$salePriceRaw);
        $description = trim((string)($body['description'] ?? ''));
        $customEnabled = !empty($body['custom_enabled']) ? 1 : 0;
        $defaultSizes = shopAdminCleanDefaultSizes($body['default_sizes'] ?? []);
        if (!$defaultSizes) {
            $fallbackPanjang = shopNum($body['default_panjang_cm'] ?? 0);
            $fallbackLebar = shopNum($body['default_lebar_cm'] ?? 0);
            if ($fallbackPanjang > 0 && $fallbackLebar > 0) {
                $defaultSizes[] = ['panjang' => $fallbackPanjang, 'lebar' => $fallbackLebar, 'tebal' => ''];
            }
        }
        if ($price <= 0 && $defaultSizes) {
            $autoPrice = shopDefaultSizePrice($defaultSizes[0]);
            if ($autoPrice > 0) $price = $autoPrice;
        }
        $defaultPanjang = $defaultSizes ? $defaultSizes[0]['panjang'] : null;
        $defaultLebar = $defaultSizes ? $defaultSizes[0]['lebar'] : null;
        $defaultSizesJson = $defaultSizes ? json_encode($defaultSizes, JSON_UNESCAPED_UNICODE) : null;
        $active = !empty($body['is_active']) ? 1 : 0;
        $sort = (int)($body['sort_order'] ?? 0);
        $primaryImage = trim((string)($body['primary_image'] ?? ''));
        $masterSvgs = shopAdminCleanMasterSvgs($body['master_svgs'] ?? []);
        $legacySvgUrl = trim((string)($body['master_svg_url'] ?? ''));
        if (!$masterSvgs && $legacySvgUrl !== '') {
            $masterSvgs[] = [
                'url' => shopPublicPath($legacySvgUrl),
                'name' => trim((string)($body['master_svg_name'] ?? basename($legacySvgUrl))),
                'type' => strtolower(pathinfo($legacySvgUrl, PATHINFO_EXTENSION)),
            ];
        }
        $masterSvgUrl = $masterSvgs[0]['url'] ?? '';
        $masterSvgName = $masterSvgs[0]['name'] ?? '';
        $masterSvgsJson = $masterSvgs ? json_encode($masterSvgs, JSON_UNESCAPED_UNICODE) : null;
        $slug = shopUniqueSlug($shop, 'products', $name, $id);

        if ($id > 0) {
            $shop->prepare("UPDATE products SET category_id=?, name=?, slug=?, sku=?, price=?, sale_price=?, description=?, custom_enabled=?, default_panjang_cm=?, default_lebar_cm=?, default_sizes_json=?, is_active=?, sort_order=?, primary_image=?, master_svg_url=?, master_svg_name=?, master_svgs_json=?, updated_at=NOW() WHERE id=?")
                ->execute([$categoryId, $name, $slug, $sku ?: null, $price, $salePrice, $description ?: null, $customEnabled, $defaultPanjang, $defaultLebar, $defaultSizesJson, $active, $sort, $primaryImage ?: null, $masterSvgUrl ?: null, $masterSvgName ?: null, $masterSvgsJson, $id]);
            $productId = $id;
        } else {
            $shop->prepare("INSERT INTO products (category_id, name, slug, sku, price, sale_price, description, custom_enabled, default_panjang_cm, default_lebar_cm, default_sizes_json, is_active, sort_order, primary_image, master_svg_url, master_svg_name, master_svgs_json)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$categoryId, $name, $slug, $sku ?: null, $price, $salePrice, $description ?: null, $customEnabled, $defaultPanjang, $defaultLebar, $defaultSizesJson, $active, $sort, $primaryImage ?: null, $masterSvgUrl ?: null, $masterSvgName ?: null, $masterSvgsJson]);
            $productId = (int)$shop->lastInsertId();
        }

        $shop->prepare("DELETE FROM product_images WHERE product_id=?")->execute([$productId]);
        foreach (array_values(array_filter((array)($body['images'] ?? []))) as $i => $url) {
            $shop->prepare("INSERT INTO product_images (product_id, image_url, sort_order) VALUES (?,?,?)")
                ->execute([$productId, trim((string)$url), $i]);
        }

        $shop->prepare("DELETE FROM product_options WHERE product_id=?")->execute([$productId]);
        foreach (shopAdminCleanArray($body['options'] ?? []) as $i => $opt) {
            $shop->prepare("INSERT INTO product_options (product_id, name, option_type, values_json, price_delta, is_required, is_active, sort_order)
                VALUES (?,?,?,?,?,?,1,?)")
                ->execute([
                    $productId,
                    trim((string)($opt['name'] ?? 'Opsi')),
                    in_array(($opt['option_type'] ?? 'variant'), ['variant','addon','text','number'], true) ? $opt['option_type'] : 'variant',
                    json_encode(is_array($opt['values'] ?? null) ? $opt['values'] : [], JSON_UNESCAPED_UNICODE),
                    (float)($opt['price_delta'] ?? 0),
                    !empty($opt['is_required']) ? 1 : 0,
                    $i,
                ]);
        }

        $shop->prepare("DELETE FROM product_specs WHERE product_id=?")->execute([$productId]);
        foreach (shopAdminCleanArray($body['specs'] ?? []) as $i => $spec) {
            $key = trim((string)($spec['key'] ?? $spec['spec_key'] ?? ''));
            if ($key === '') continue;
            $shop->prepare("INSERT INTO product_specs (product_id, spec_key, spec_value, sort_order) VALUES (?,?,?,?)")
                ->execute([$productId, $key, trim((string)($spec['value'] ?? $spec['spec_value'] ?? '')), $i]);
        }

        $shop->prepare("DELETE FROM product_faqs WHERE product_id=?")->execute([$productId]);
        foreach (shopAdminCleanArray($body['faqs'] ?? []) as $i => $faq) {
            $q = trim((string)($faq['question'] ?? ''));
            if ($q === '') continue;
            $shop->prepare("INSERT INTO product_faqs (product_id, question, answer, sort_order) VALUES (?,?,?,?)")
                ->execute([$productId, $q, trim((string)($faq['answer'] ?? '')), $i]);
        }

        shopJsonOk(['id' => $productId]);
    }

    if ($action === 'delete_product') {
        $id = (int)($body['id'] ?? 0);
        if (!$id) shopJsonErr('id wajib ada');
        $shop->prepare("UPDATE products SET is_active=0, updated_at=NOW() WHERE id=?")->execute([$id]);
        shopJsonOk(['id' => $id]);
    }

    if ($action === 'retry_mitra') {
        $jobId = (int)($body['job_id'] ?? 0);
        if (!$jobId) shopJsonErr('job_id wajib ada');
        $stmt = $dashboard->prepare("SELECT * FROM JobDetails WHERE id=? LIMIT 1");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) shopJsonErr('Job tidak ditemukan', 404);
        $origin = shopFindOriginForJob($dashboard, $jobId);
        if (!$origin) shopJsonErr('Job ini bukan order shop', 404);
        // Caption retry: permintaan admin masuk outbox agar halaman Shop tidak menunggu API Mitra.
        enqueueJobIntegrationSync($dashboard, $jobId, true, false);
        shopJsonOk(['job_id' => $jobId, 'queued' => true]);
    }

    shopJsonErr('Action tidak dikenal', 404);
}

shopJsonErr('Method not allowed', 405);
