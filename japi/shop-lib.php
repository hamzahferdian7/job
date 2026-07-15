<?php
require_once dirname(__DIR__) . '/db.php';

const SHOP_UPLOAD_DIR = JOB_ROOT . '/designs/shop-reference';
const SHOP_UPLOAD_URL = '/designs/shop-reference';
const SHOP_MASTER_SVG_DIR = JOB_ROOT . '/designs/shop-master-svg';
const SHOP_MASTER_SVG_URL = '/designs/shop-master-svg';
const SHOP_PAYMENT_PROOF_DIR = JOB_ROOT . '/designs/bukti-pembayaran';
const SHOP_PAYMENT_PROOF_URL = '/designs/bukti-pembayaran';

function shopJsonErr(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['error' => $msg, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function shopJsonOk(array $data = []): void {
    echo json_encode(array_merge(['success' => true], $data), JSON_UNESCAPED_UNICODE);
    exit;
}

function shopBase64Url(string $raw): string {
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function shopMakeJwt(array $payload): string {
    $header = shopBase64Url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $body = shopBase64Url(json_encode($payload, JSON_UNESCAPED_UNICODE));
    $sig = shopBase64Url(hash_hmac('sha256', $header . '.' . $body, JWT_SECRET . ':shop', true));
    return $header . '.' . $body . '.' . $sig;
}

function shopVerifyJwt(string $token): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET . ':shop', true);
    if (!$sig || !hash_equals($expected, $sig)) return null;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || ($payload['scope'] ?? '') !== 'shop_customer') return null;
    if (isset($payload['exp']) && (int)$payload['exp'] < time()) return null;
    return $payload;
}

function shopRequireAccount(): array {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) shopJsonErr('Token shop tidak ada', 401);
    $jwt = shopVerifyJwt($m[1]);
    if (!$jwt) shopJsonErr('Token shop tidak valid', 401);

    $shop = getShopDB();
    if (!$shop) shopJsonErr('Database shop belum tersedia', 500);
    $stmt = $shop->prepare("SELECT * FROM accounts WHERE id=? AND status='active' LIMIT 1");
    $stmt->execute([(int)$jwt['account_id']]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$account) shopJsonErr('Akun shop tidak aktif', 403);
    return $account;
}

function shopAccountAllowsTempo(array $account): bool {
    return !empty($account['allow_tempo']) || (int)($account['dashboard_user_id'] ?? 0) > 0;
}

function shopVerifyDashboardJwt(string $token): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!$sig || !hash_equals($expected, $sig)) return null;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && (int)$payload['exp'] < time())) return null;
    return $payload;
}

function shopDashboardHasPerm(array $jwt, string $perm): bool {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    return is_array($perms) && in_array($perm, $perms, true);
}

function shopRequireDashboardAdmin(): array {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) shopJsonErr('Token tidak ada', 401);
    $jwt = shopVerifyDashboardJwt($m[1]);
    if (!$jwt) shopJsonErr('Token tidak valid', 401);
    $dashboard = getDB();
    enforceInternetAccess($dashboard, $jwt);
    if (!shopDashboardHasPerm($jwt, 'job_admin')) shopJsonErr('Hanya admin', 403);
    return $jwt;
}

function shopEnsureExternalJobTables(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS ExternalJobSources (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(120) NOT NULL,
        slug VARCHAR(80) NOT NULL,
        source_type VARCHAR(40) NOT NULL DEFAULT 'api',
        api_key VARCHAR(80) NOT NULL,
        folder_path VARCHAR(500) NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_external_source_slug (slug),
        UNIQUE KEY uq_external_source_key (api_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ExternalJobRequests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        source_id INT NOT NULL,
        source_name VARCHAR(120) NOT NULL,
        source_type VARCHAR(40) NOT NULL DEFAULT 'api',
        external_id VARCHAR(160) NULL,
        customer_name VARCHAR(180) NOT NULL,
        customer_phone VARCHAR(60) NOT NULL,
        customer_address TEXT NULL,
        sales_name VARCHAR(120) NULL,
        work_name VARCHAR(220) NOT NULL,
        material_type VARCHAR(100) NULL,
        bahan_dari VARCHAR(50) NULL,
        dxf_path VARCHAR(500) NULL,
        dxf_hash VARCHAR(64) NULL,
        dxf_mtime INT NULL,
        line_length_cm DECIMAL(12,2) NOT NULL DEFAULT 0,
        thickness_mm DECIMAL(5,2) NULL,
        line_rate INT NOT NULL DEFAULT 80,
        line_price INT NOT NULL DEFAULT 0,
        design_fee INT NOT NULL DEFAULT 0,
        total_price DECIMAL(15,2) NOT NULL DEFAULT 0,
        deadline DATE NULL,
        notes TEXT NULL,
        items_json JSON NULL,
        attachments_json JSON NULL,
        raw_payload JSON NULL,
        status ENUM('PENDING','IMPORTED','REJECTED') NOT NULL DEFAULT 'PENDING',
        reviewed_by VARCHAR(120) NULL,
        reviewed_at DATETIME NULL,
        imported_job_id INT NULL,
        imported_sq_id INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_source_external_id (source_id, external_id),
        KEY idx_status_created (status, created_at),
        KEY idx_source_status (source_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function shopEnsureWebShopSource(PDO $pdo): array {
    shopEnsureExternalJobTables($pdo);
    $stmt = $pdo->prepare("SELECT * FROM ExternalJobSources WHERE slug='web-shop' LIMIT 1");
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $pdo->prepare("UPDATE ExternalJobSources SET name='Web Shop', source_type='api', is_active=1 WHERE id=?")
            ->execute([(int)$row['id']]);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    $key = 'bcm_' . bin2hex(random_bytes(18));
    $pdo->prepare("INSERT INTO ExternalJobSources (name, slug, source_type, api_key, is_active) VALUES ('Web Shop','web-shop','api',?,1)")
        ->execute([$key]);
    $stmt->execute();
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function shopUniqueSlug(PDO $pdo, string $table, string $name, int $ignoreId = 0): string {
    $slugBase = shopSlugify($name);
    $slug = $slugBase;
    $i = 2;
    $table = preg_replace('/[^A-Za-z0-9_]/', '', $table);
    while (true) {
        $sql = "SELECT id FROM `$table` WHERE slug=?";
        $vals = [$slug];
        if ($ignoreId > 0) {
            $sql .= " AND id != ?";
            $vals[] = $ignoreId;
        }
        $stmt = $pdo->prepare($sql . " LIMIT 1");
        $stmt->execute($vals);
        if (!$stmt->fetchColumn()) return $slug;
        $slug = $slugBase . '-' . $i++;
    }
}

function shopDecodeJson($raw, $fallback = []) {
    if (is_array($raw)) return $raw;
    $data = json_decode((string)$raw, true);
    return is_array($data) ? $data : $fallback;
}

function shopProductDefaultSizes(array $product): array {
    $rows = [];
    foreach (shopDecodeJson($product['default_sizes_json'] ?? null, []) as $row) {
        if (!is_array($row)) continue;
        $panjang = shopNum($row['panjang'] ?? $row['panjang_cm'] ?? 0);
        $lebar = shopNum($row['lebar'] ?? $row['lebar_cm'] ?? $row['tinggi'] ?? 0);
        $tebal = shopNum($row['tebal'] ?? $row['tebal_mm'] ?? $row['thickness'] ?? 0);
        if ($panjang <= 0 || $lebar <= 0) continue;
        $rows[] = [
            'panjang' => $panjang,
            'lebar' => $lebar,
            'tebal' => $tebal > 0 ? $tebal : '',
        ];
    }
    if (!$rows) {
        $panjang = shopNum($product['default_panjang_cm'] ?? 0);
        $lebar = shopNum($product['default_lebar_cm'] ?? 0);
        if ($panjang > 0 && $lebar > 0) $rows[] = ['panjang' => $panjang, 'lebar' => $lebar, 'tebal' => ''];
    }
    return $rows;
}

function shopEnsureWritableDir(string $dir, string $label): void {
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    if (is_dir($dir) && !is_writable($dir)) @chmod($dir, 0777);
    if (!is_dir($dir) || !is_writable($dir)) shopJsonErr("Folder {$label} tidak bisa ditulis", 500);
}

function shopFileBase(string $name, string $fallback = 'file'): string {
    $base = pathinfo($name, PATHINFO_FILENAME);
    $base = preg_replace('/[^A-Za-z0-9_\-]+/', '_', trim($base));
    $base = trim($base, '_-');
    return substr($base ?: $fallback, 0, 90);
}

function shopPublicPath(string $url): string {
    $path = parse_url(trim($url), PHP_URL_PATH);
    if (!$path) $path = trim($url);
    if ($path === '') return '';
    return '/' . ltrim($path, '/');
}

function shopPublicPathToLocal(string $url): ?string {
    $path = shopPublicPath($url);
    if ($path === '' || str_contains($path, '..')) return null;
    return JOB_ROOT . $path;
}

function shopUploadedMasterFile(array $file): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) shopJsonErr('Upload file master gagal: ' . ($file['error'] ?? 'unknown'));
    if (($file['size'] ?? 0) > 15 * 1024 * 1024) shopJsonErr('Ukuran file master maksimal 15 MB');

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['svg', 'dxf'], true)) shopJsonErr('File master harus berformat .svg atau .dxf');

    $head = (string)@file_get_contents($file['tmp_name'], false, null, 0, 4096);
    if ($head === '') shopJsonErr('Isi file master tidak valid');
    if ($ext === 'svg' && stripos($head, '<svg') === false) shopJsonErr('Isi file SVG tidak valid');

    shopEnsureWritableDir(SHOP_MASTER_SVG_DIR, 'master file shop');
    $base = shopFileBase((string)($file['name'] ?? ''), 'master-file');
    $name = $base . '-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;
    $dest = SHOP_MASTER_SVG_DIR . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest)) shopJsonErr('Gagal menyimpan file master', 500);
    @chmod($dest, 0644);
    return ['url' => SHOP_MASTER_SVG_URL . '/' . $name, 'name' => (string)($file['name'] ?? $name), 'type' => $ext];
}

function shopUploadedSvgFile(array $file): array {
    return shopUploadedMasterFile($file);
}

function shopProductMasterSvgs(array $product): array {
    $rows = [];
    foreach (shopDecodeJson($product['master_svgs_json'] ?? null, []) as $row) {
        if (!is_array($row)) continue;
        $url = trim((string)($row['url'] ?? $row['path'] ?? ''));
        if ($url === '') continue;
        $rows[] = [
            'url' => shopPublicPath($url),
            'name' => trim((string)($row['name'] ?? basename($url))),
            'type' => strtolower(trim((string)($row['type'] ?? pathinfo($url, PATHINFO_EXTENSION)))),
        ];
    }
    $legacyUrl = trim((string)($product['master_svg_url'] ?? ''));
    if ($legacyUrl !== '') {
        $legacyUrl = shopPublicPath($legacyUrl);
        $hasLegacy = false;
        foreach ($rows as $row) {
            if (($row['url'] ?? '') === $legacyUrl) {
                $hasLegacy = true;
                break;
            }
        }
        if (!$hasLegacy) {
            array_unshift($rows, [
                'url' => $legacyUrl,
                'name' => trim((string)($product['master_svg_name'] ?? basename($legacyUrl))),
                'type' => strtolower(pathinfo($legacyUrl, PATHINFO_EXTENSION)),
            ]);
        }
    }
    return array_values($rows);
}

function shopUploadedPaymentProofUrl(array $file): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) shopJsonErr('Upload bukti pembayaran gagal: ' . ($file['error'] ?? 'unknown'));
    if (($file['size'] ?? 0) > 8 * 1024 * 1024) shopJsonErr('Ukuran bukti pembayaran maksimal 8 MB');
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($exts[$mime])) shopJsonErr('Bukti pembayaran harus berupa JPG, PNG, atau WEBP');
    shopEnsureWritableDir(SHOP_PAYMENT_PROOF_DIR, 'bukti pembayaran');
    $name = 'shop-pay-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $exts[$mime];
    $dest = SHOP_PAYMENT_PROOF_DIR . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest)) shopJsonErr('Gagal menyimpan bukti pembayaran', 500);
    @chmod($dest, 0644);
    return SHOP_PAYMENT_PROOF_URL . '/' . $name;
}

function shopEnvValue(string $key): string {
    $value = getenv($key);
    return $value === false ? '' : trim((string)$value);
}

function shopSettingValue(PDO $dashboard, string $key, string $fallback = ''): string {
    try {
        $stmt = $dashboard->prepare("SELECT value FROM Settings WHERE `key`=? LIMIT 1");
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        if ($value !== false && trim((string)$value) !== '') return trim((string)$value);
    } catch (Throwable $e) {}
    return $fallback;
}

function shopSettingRawValue(PDO $dashboard, string $key): ?string {
    try {
        $stmt = $dashboard->prepare("SELECT value FROM Settings WHERE `key`=? LIMIT 1");
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string)$value;
    } catch (Throwable $e) {
        return null;
    }
}

function shopPublicBaseUrl(PDO $dashboard): string {
    $base = shopEnvValue('SHOP_PUBLIC_BASE_URL') ?: shopEnvValue('PUBLIC_BASE_URL');
    if ($base === '') $base = shopSettingValue($dashboard, 'shop_public_base_url');
    if ($base === '' && is_file(SETTINGS_FILE)) {
        $cfg = json_decode((string)file_get_contents(SETTINGS_FILE), true);
        if (is_array($cfg)) $base = trim((string)($cfg['base_url'] ?? ''));
    }
    return rtrim($base ?: 'https://job.barokahcncmadura.my.id', '/');
}

function shopAbsoluteUrl(PDO $dashboard, string $path): string {
    return shopPublicBaseUrl($dashboard) . '/' . ltrim($path, '/');
}

function shopBoolValue(string $value, bool $fallback = false): bool {
    if ($value === '') return $fallback;
    return in_array(strtolower($value), ['1', 'true', 'yes', 'on', 'live', 'production'], true);
}

function shopQrisConfig(PDO $dashboard): array {
    $serverKey = shopEnvValue('SHOP_MIDTRANS_SERVER_KEY')
        ?: shopEnvValue('MIDTRANS_SERVER_KEY')
        ?: shopSettingValue($dashboard, 'shop_midtrans_server_key');
    $clientKey = shopEnvValue('SHOP_MIDTRANS_CLIENT_KEY')
        ?: shopEnvValue('MIDTRANS_CLIENT_KEY')
        ?: shopSettingValue($dashboard, 'shop_midtrans_client_key');
    $prodRaw = shopEnvValue('SHOP_MIDTRANS_PRODUCTION')
        ?: shopEnvValue('MIDTRANS_IS_PRODUCTION')
        ?: shopSettingValue($dashboard, 'shop_midtrans_production');
    $isProduction = $prodRaw !== ''
        ? shopBoolValue($prodRaw)
        : ($serverKey !== '' && !str_starts_with($serverKey, 'SB-'));
    $staticUrl = shopEnvValue('SHOP_QRIS_STATIC_URL') ?: shopSettingValue($dashboard, 'shop_qris_static_url');
    $provider = strtolower(shopEnvValue('SHOP_QRIS_PROVIDER') ?: shopSettingValue($dashboard, 'shop_qris_provider'));
    if ($provider === '') $provider = $serverKey !== '' ? 'midtrans' : ($staticUrl !== '' ? 'static' : 'manual');
    $acquirer = strtolower(shopEnvValue('SHOP_QRIS_ACQUIRER') ?: shopSettingValue($dashboard, 'shop_qris_acquirer', 'gopay'));
    if (!in_array($acquirer, ['gopay', 'airpay shopee'], true)) $acquirer = 'gopay';
    $expiry = (int)(shopEnvValue('SHOP_QRIS_EXPIRE_MINUTES') ?: shopSettingValue($dashboard, 'shop_qris_expire_minutes', '60'));
    $expiry = max(15, min(24 * 60, $expiry));
    return [
        'provider' => $provider,
        'server_key' => $serverKey,
        'client_key' => $clientKey,
        'is_production' => $isProduction,
        'acquirer' => $acquirer,
        'expiry_minutes' => $expiry,
        'static_url' => $staticUrl,
        'notification_url' => shopAbsoluteUrl($dashboard, '/japi/shop-qris-webhook.php'),
        'enabled' => $provider === 'midtrans' && $serverKey !== '',
    ];
}

function shopCancellationFee(PDO $dashboard): int {
    $raw = shopEnvValue('SHOP_CANCELLATION_FEE') ?: shopSettingValue($dashboard, 'shop_cancellation_fee', '20000');
    return max(0, (int)round(shopNum($raw)));
}

function shopCleanPaymentBankAccounts($value): array {
    $rows = [];
    $input = is_array($value) ? $value : [];
    foreach ($input as $i => $row) {
        if (!is_array($row)) continue;
        $accountNo = trim((string)($row['bank_account'] ?? ''));
        if ($accountNo === '') continue;
        $paymentId = trim((string)($row['payment_id'] ?? ''));
        if ($paymentId === '') {
            $paymentId = 'bank-' . substr(sha1($accountNo . '|' . ($row['bank_holder'] ?? '') . '|' . $i), 0, 12);
        }
        $rows[] = [
            'payment_id' => preg_replace('/[^A-Za-z0-9_\-]/', '-', $paymentId),
            'id' => isset($row['id']) ? (int)$row['id'] : 0,
            'user_name' => trim((string)($row['user_name'] ?? '')),
            'label' => trim((string)($row['label'] ?? '')),
            'session_id' => trim((string)($row['session_id'] ?? '')),
            'bank_name' => trim((string)($row['bank_name'] ?? '')),
            'bank_account' => $accountNo,
            'bank_holder' => trim((string)($row['bank_holder'] ?? '')),
            'source' => trim((string)($row['source'] ?? 'settings')) ?: 'settings',
        ];
    }
    return array_values($rows);
}

function shopPaymentBankAccounts(PDO $dashboard): array {
    $rawSettings = shopSettingRawValue($dashboard, 'shop_bank_accounts_json');
    if ($rawSettings !== null) {
        $decoded = json_decode($rawSettings, true);
        return shopCleanPaymentBankAccounts(is_array($decoded) ? $decoded : []);
    }

    try {
        $rows = $dashboard->query("
            SELECT id, user_name, label, session_id, bank_name, bank_account, bank_holder
            FROM WASales
            WHERE bank_account IS NOT NULL AND bank_account != ''
            ORDER BY CASE WHEN session_id='sales1' THEN 0 WHEN session_id='main' THEN 1 ELSE 2 END, id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($rows as $row) {
        $accountNo = trim((string)($row['bank_account'] ?? ''));
        if ($accountNo === '') continue;
        $out[] = [
            'payment_id' => 'wasales-' . (int)($row['id'] ?? 0),
            'id' => (int)($row['id'] ?? 0),
            'user_name' => trim((string)($row['user_name'] ?? '')),
            'label' => trim((string)($row['label'] ?? '')),
            'session_id' => trim((string)($row['session_id'] ?? '')),
            'bank_name' => trim((string)($row['bank_name'] ?? '')),
            'bank_account' => $accountNo,
            'bank_holder' => trim((string)($row['bank_holder'] ?? '')),
            'source' => 'wasales',
        ];
    }
    return $out;
}

function shopPaymentInfo(PDO $dashboard): array {
    $qrisCfg = shopQrisConfig($dashboard);
    $bankAccounts = shopPaymentBankAccounts($dashboard);
    return [
        'bank' => $bankAccounts[0] ?? null,
        'bank_accounts' => $bankAccounts,
        'cancellation_fee' => shopCancellationFee($dashboard),
        'qris_url' => $qrisCfg['static_url'] ?? '',
        'qris' => [
            'enabled' => !empty($qrisCfg['enabled']) || !empty($qrisCfg['static_url']),
            'mode' => !empty($qrisCfg['enabled']) ? 'dynamic' : (!empty($qrisCfg['static_url']) ? 'static' : 'manual'),
            'provider' => !empty($qrisCfg['enabled']) ? 'midtrans' : '',
            'acquirer' => $qrisCfg['acquirer'] ?? 'gopay',
        ],
    ];
}

function shopQrisGatewayEnabled(array $cfg): bool {
    return ($cfg['provider'] ?? '') === 'midtrans' && trim((string)($cfg['server_key'] ?? '')) !== '';
}

function shopMidtransBaseUrl(array $cfg): string {
    return !empty($cfg['is_production']) ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';
}

function shopMidtransRequest(array $cfg, string $method, string $path, ?array $payload = null): array {
    $serverKey = trim((string)($cfg['server_key'] ?? ''));
    if ($serverKey === '') throw new RuntimeException('Server key Midtrans belum dikonfigurasi');
    $ch = curl_init(shopMidtransBaseUrl($cfg) . $path);
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Authorization: Basic ' . base64_encode($serverKey . ':'),
    ];
    if (!empty($cfg['notification_url'])) {
        $headers[] = 'X-Override-Notification: ' . $cfg['notification_url'];
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
    }
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('Gagal menghubungi Midtrans: ' . $err);
    $body = json_decode((string)$raw, true);
    if (!is_array($body)) throw new RuntimeException('Response Midtrans tidak valid');
    if ($code < 200 || $code >= 300) {
        $msg = $body['status_message'] ?? $body['message'] ?? ('HTTP ' . $code);
        throw new RuntimeException('Midtrans menolak QRIS: ' . $msg);
    }
    return ['http_code' => $code, 'body' => $body, 'raw' => (string)$raw];
}

function shopQrisActionUrl(array $response): string {
    $fallback = '';
    foreach (($response['actions'] ?? []) as $action) {
        if (!is_array($action)) continue;
        $name = (string)($action['name'] ?? '');
        $url = trim((string)($action['url'] ?? ''));
        if ($url === '') continue;
        if ($name === 'generate-qr-code-v2') return $url;
        if ($name === 'generate-qr-code') $fallback = $url;
    }
    return $fallback;
}

function shopQrisDeeplinkUrl(array $response): string {
    foreach (($response['actions'] ?? []) as $action) {
        if (!is_array($action)) continue;
        $name = (string)($action['name'] ?? '');
        $url = trim((string)($action['url'] ?? ''));
        if ($url !== '' && preg_match('/deeplink|mobile|redirect/i', $name)) return $url;
    }
    return '';
}

function shopCreateQrisPaymentIntent(PDO $shop, PDO $dashboard, int $submissionId, array $submission, float $amount): array {
    $cfg = shopQrisConfig($dashboard);
    if (!shopQrisGatewayEnabled($cfg)) throw new RuntimeException('QRIS otomatis belum aktif. Isi server key Midtrans dulu.');
    $amountInt = (int)round($amount);
    if ($amountInt <= 0) throw new RuntimeException('Nominal QRIS tidak valid');

    $checkoutCode = (string)($submission['checkout_code'] ?? ('SHOP-' . $submissionId));
    $customer = shopDecodeJson($submission['customer_snapshot'] ?? null, []);
    $request = [
        'payment_type' => 'qris',
        'transaction_details' => [
            'order_id' => $checkoutCode,
            'gross_amount' => $amountInt,
        ],
        'item_details' => [[
            'id' => 'shop-payment',
            'price' => $amountInt,
            'quantity' => 1,
            'name' => substr('Pembayaran ' . $checkoutCode, 0, 50),
        ]],
        'customer_details' => [
            'first_name' => substr((string)($customer['name'] ?? 'Pelanggan Shop'), 0, 80),
            'phone' => (string)($customer['phone'] ?? ''),
        ],
        'qris' => [
            'acquirer' => $cfg['acquirer'],
        ],
        'custom_expiry' => [
            'expiry_duration' => (int)$cfg['expiry_minutes'],
            'unit' => 'minute',
        ],
    ];
    $res = shopMidtransRequest($cfg, 'POST', '/v2/charge', $request);
    $body = $res['body'];
    $qrUrl = shopQrisActionUrl($body);
    $deeplink = shopQrisDeeplinkUrl($body);
    $expiresAt = '';
    if (!empty($body['expiry_time'])) {
        $expiresAt = date('Y-m-d H:i:s', strtotime((string)$body['expiry_time']));
    } else {
        $expiresAt = date('Y-m-d H:i:s', time() + ((int)$cfg['expiry_minutes'] * 60));
    }

    $stmt = $shop->prepare("INSERT INTO payment_intents
        (submission_id, account_id, checkout_code, provider, provider_order_id, provider_transaction_id, method, amount, status, qr_url, deeplink_url, raw_request, raw_response, expires_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE
            submission_id=VALUES(submission_id),
            account_id=VALUES(account_id),
            provider_transaction_id=VALUES(provider_transaction_id),
            amount=VALUES(amount),
            status=VALUES(status),
            qr_url=VALUES(qr_url),
            deeplink_url=VALUES(deeplink_url),
            raw_request=VALUES(raw_request),
            raw_response=VALUES(raw_response),
            expires_at=VALUES(expires_at),
            updated_at=NOW()");
    $stmt->execute([
        $submissionId,
        (int)($submission['account_id'] ?? 0),
        $checkoutCode,
        'midtrans',
        (string)($body['order_id'] ?? $checkoutCode),
        (string)($body['transaction_id'] ?? ''),
        'qris',
        $amount,
        'pending',
        $qrUrl ?: null,
        $deeplink ?: null,
        json_encode($request, JSON_UNESCAPED_UNICODE),
        json_encode($body, JSON_UNESCAPED_UNICODE),
        $expiresAt,
    ]);
    $intentId = (int)$shop->lastInsertId();
    if (!$intentId) {
        $q = $shop->prepare("SELECT id FROM payment_intents WHERE provider='midtrans' AND provider_order_id=? LIMIT 1");
        $q->execute([(string)($body['order_id'] ?? $checkoutCode)]);
        $intentId = (int)$q->fetchColumn();
    }
    $q = $shop->prepare("SELECT * FROM payment_intents WHERE id=? LIMIT 1");
    $q->execute([$intentId]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}

function shopPaymentIntentPublic(?array $intent): ?array {
    if (!$intent) return null;
    return [
        'id' => (int)($intent['id'] ?? 0),
        'checkout_code' => (string)($intent['checkout_code'] ?? ''),
        'provider' => (string)($intent['provider'] ?? ''),
        'provider_order_id' => (string)($intent['provider_order_id'] ?? ''),
        'method' => (string)($intent['method'] ?? 'qris'),
        'amount' => (float)($intent['amount'] ?? 0),
        'status' => (string)($intent['status'] ?? ''),
        'qr_url' => (string)($intent['qr_url'] ?? ''),
        'deeplink_url' => (string)($intent['deeplink_url'] ?? ''),
        'expires_at' => (string)($intent['expires_at'] ?? ''),
        'paid_at' => (string)($intent['paid_at'] ?? ''),
    ];
}

function shopNum($value): float {
    $s = trim((string)$value);
    if ($s === '') return 0.0;
    $s = str_replace(',', '.', $s);
    $s = preg_replace('/[^\d.\-]+/', '', $s);
    return (float)$s;
}

function shopMaterialFromText(string $text): array {
    $raw = trim($text);
    $s = strtolower(str_replace(',', '.', $raw));
    $tebal = 0.0;
    if (preg_match('/(\d+(?:\.\d+)?)\s*mm/i', $s, $m)) {
        $tebal = (float)$m[1];
    } elseif (preg_match('/\b(\d+(?:\.\d+)?)\b/', $s, $m)) {
        $tebal = (float)$m[1];
    }

    $material = '';
    if (str_contains($s, 'galv') || str_contains($s, 'gav') || str_contains($s, 'galvanis')) {
        $material = 'Galvanis';
        if ($tebal <= 0) $tebal = 1.2;
    } elseif (str_contains($s, 'hitam') || str_contains($s, 'baja')) {
        $material = 'Plat Baja Hitam';
        if ($tebal <= 0) $tebal = 1.5;
    } elseif (str_contains($s, 'stainless')) {
        $material = 'Stainless Steel';
    } elseif (str_contains($s, 'titanium')) {
        $material = 'Titanium';
    }

    return [
        'label' => $raw,
        'material_type' => $material,
        'tebal' => $tebal > 0 ? $tebal : null,
    ];
}

function shopMaterialFromOptions(array $selectedOptions): array {
    foreach ($selectedOptions as $opt) {
        if (!is_array($opt)) continue;
        $name = strtolower((string)($opt['name'] ?? ''));
        $value = (string)($opt['value'] ?? '');
        if ($value === '') continue;
        $isMaterialOption = preg_match('/bahan|plat|material|tebal/i', $name) || preg_match('/galv|gav|hitam|galvanis|stainless|titanium/i', $value);
        if (!$isMaterialOption) continue;
        $mapped = shopMaterialFromText($value);
        if (($mapped['material_type'] ?? '') !== '' || !empty($mapped['tebal'])) return $mapped;
    }
    return ['label' => '', 'material_type' => '', 'tebal' => null];
}

function shopGenerateOrderNumber(PDO $pdo): string {
    $today = date('Ymd');
    $prefix = 'JO-' . $today . '-';
    $stmt = $pdo->prepare("SELECT order_number FROM JobDetails WHERE order_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $seq = $last ? ((int)substr((string)$last, -3) + 1) : 1;
    return $prefix . str_pad((string)$seq, 3, '0', STR_PAD_LEFT);
}

function shopGeneratePublicKey(PDO $pdo): string {
    $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
    do {
        $key = '';
        for ($i = 0; $i < 7; $i++) $key .= $chars[random_int(0, strlen($chars) - 1)];
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM JobDetails WHERE public_key=?");
        $stmt->execute([$key]);
    } while ((int)$stmt->fetchColumn() > 0);
    return $key;
}

function shopAddJobHistory(PDO $pdo, int $jobId, ?string $from, string $to, string $by, ?string $note = null): void {
    $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
                   VALUES (?,?,?,?,?,NOW())")
        ->execute([$jobId, $from, $to, $by, $note]);
}

function shopSubmissionUpsertClient(PDO $dashboard, array $customer): ?int {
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

function shopSubmissionJobItems(array $items): array {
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

function shopCreateDashboardJobFromSubmission(PDO $shop, PDO $dashboard, int $submissionId, string $actor = 'Web Shop'): array {
    if ($submissionId <= 0) throw new RuntimeException('submission_id tidak valid');
    $startedShop = !$shop->inTransaction();
    $startedDashboard = !$dashboard->inTransaction();
    if ($startedShop) $shop->beginTransaction();
    if ($startedDashboard) $dashboard->beginTransaction();

    try {
        $subStmt = $shop->prepare("SELECT * FROM submissions WHERE id=? LIMIT 1 FOR UPDATE");
        $subStmt->execute([$submissionId]);
        $submission = $subStmt->fetch(PDO::FETCH_ASSOC);
        if (!$submission) throw new RuntimeException('Order shop tidak ditemukan');
        if ((int)($submission['imported_job_id'] ?? 0) > 0) {
            $jobId = (int)$submission['imported_job_id'];
            $jobStmt = $dashboard->prepare("SELECT id, order_number, public_key FROM JobDetails WHERE id=? LIMIT 1");
            $jobStmt->execute([$jobId]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC) ?: ['id' => $jobId, 'order_number' => '', 'public_key' => ''];
            if ($startedDashboard) $dashboard->commit();
            if ($startedShop) $shop->commit();
            return [
                'job_id' => $jobId,
                'order_number' => (string)($job['order_number'] ?? ''),
                'public_key' => (string)($job['public_key'] ?? ''),
                'already_imported' => true,
            ];
        }

        $customer = shopDecodeJson($submission['customer_snapshot'] ?? null, []);
        $items = shopDecodeJson($submission['items_json'] ?? null, []);
        $attachments = shopDecodeJson($submission['attachments_json'] ?? null, []);
        if (!$items) throw new RuntimeException('Item order shop kosong');

        $clientId = shopSubmissionUpsertClient($dashboard, $customer);
        $customer['client_id'] = $clientId ?: null;
        $customerName = trim((string)($customer['name'] ?? 'Pelanggan Shop'));
        $customerPhone = shopNormalizePhone((string)($customer['phone'] ?? ''));
        $customerAddress = trim((string)($customer['address'] ?? ''));
        $checkoutCode = (string)($submission['checkout_code'] ?? '');
        $subtotal = (float)($submission['subtotal'] ?? 0);
        $paymentMethod = 'tempo';
        $dpAmount = 0;
        $paymentProofUrl = '';

        $names = array_map(fn($it) => (string)($it['product_name'] ?? $it['name'] ?? 'Produk Shop'), $items);
        $workName = implode(', ', array_slice($names, 0, 2));
        if (count($names) > 2) $workName .= ' +' . (count($names) - 2) . ' produk';
        $material = '';
        foreach ($items as $it) {
            $itemMaterial = trim((string)($it['material_type'] ?? ''));
            if ($itemMaterial !== '') {
                $material = $itemMaterial;
                break;
            }
        }

        $itemNoteLines = [];
        foreach ($items as $it) {
            $optTxt = array_map(fn($o) => (string)($o['name'] ?? '') . ': ' . (string)($o['value'] ?? ''), $it['selected_options'] ?? []);
            $itemNote = trim((string)($it['note'] ?? ''));
            $itemNoteLines[] = ($it['product_name'] ?? $it['name'] ?? 'Produk Shop') . ' x' . ($it['qty'] ?? 1) . ($optTxt ? ' (' . implode(', ', $optTxt) . ')' : '') . ($itemNote ? ' - ' . $itemNote : '');
        }
        $notesFull = trim(implode("\n", $itemNoteLines));

        $jobItems = shopSubmissionJobItems($items);
        $qtyTotal = array_reduce($jobItems, fn($sum, $it) => $sum + max(1, (int)($it['qty'] ?? 1)), 0);
        $sizePayload = [
            'items' => $jobItems,
            'motif_tipe' => 'standar',
            'source' => 'web_shop',
            'checkout_code' => $checkoutCode,
            'shop_submission_id' => $submissionId,
        ];

        $orderNumber = shopGenerateOrderNumber($dashboard);
        $publicKey = shopGeneratePublicKey($dashboard);
        $createdAt = (string)($submission['created_at'] ?? '');
        $deadlineBase = $createdAt !== '' ? strtotime($createdAt) : time();
        $deadline = date('Y-m-d', strtotime('+4 days', $deadlineBase ?: time()));
        $now = date('Y-m-d H:i:s');
        $jobName = ($workName ?: 'Order Web Shop') . ' total ' . max(1, $qtyTotal) . 'pcs - ' . $customerName;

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
                $customerName,
                $customerPhone,
                null,
                $customerAddress,
                $jobName,
                $material ?: null,
                'perusahaan',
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

        shopAddJobHistory($dashboard, $jobId, null, 'DP_MASUK', $actor, 'Checkout Web Shop');
        createFiberFolder($dashboard, $jobId, 'Web Shop', $customerName, $customerAddress, $customerPhone);
        $masterSvgSnapshot = shopAttachMasterSvgToJob($dashboard, $jobId, $orderNumber, $items);

        if ($dpAmount > 0) {
            recordPaymentWithAllocation(
                $dashboard,
                $jobId,
                $dpAmount,
                $paymentMethod,
                $paymentProofUrl ?: null,
                $actor,
                'DP checkout ' . $checkoutCode,
                true,
                false
            );
        } else {
            recalcJobPayment($dashboard, $jobId);
        }

        $shop->prepare("UPDATE submissions SET imported_job_id=?, status='imported_job', updated_at=NOW() WHERE id=?")
            ->execute([$jobId, $submissionId]);

        if ($startedDashboard) $dashboard->commit();
        if ($startedShop) $shop->commit();
        return [
            'job_id' => $jobId,
            'order_number' => $orderNumber,
            'public_key' => $publicKey,
            'master_svg' => $masterSvgSnapshot,
            'already_imported' => false,
        ];
    } catch (Throwable $e) {
        if ($startedDashboard && $dashboard->inTransaction()) $dashboard->rollBack();
        if ($startedShop && $shop->inTransaction()) $shop->rollBack();
        throw $e;
    }
}

function shopMidtransSignatureValid(PDO $dashboard, array $body): bool {
    $cfg = shopQrisConfig($dashboard);
    $key = trim((string)($cfg['server_key'] ?? ''));
    $sig = trim((string)($body['signature_key'] ?? ''));
    if ($key === '' || $sig === '') return false;
    $raw = (string)($body['order_id'] ?? '') . (string)($body['status_code'] ?? '') . (string)($body['gross_amount'] ?? '') . $key;
    return hash_equals(hash('sha512', $raw), $sig);
}

function shopQrisMappedStatus(array $body): array {
    $status = strtolower(trim((string)($body['transaction_status'] ?? 'pending')));
    $fraud = strtolower(trim((string)($body['fraud_status'] ?? 'accept')));
    $isAccepted = $fraud === '' || $fraud === 'accept';
    if (in_array($status, ['settlement', 'capture'], true) && $isAccepted) return ['paid', $status];
    if ($status === 'expire') return ['expired', $status];
    if (in_array($status, ['deny', 'failure'], true)) return ['failed', $status];
    if ($status === 'cancel') return ['cancelled', $status];
    return ['pending', $status ?: 'pending'];
}

function shopApplyQrisProviderStatus(PDO $shop, PDO $dashboard, array $intent, array $body, string $actor = 'Midtrans QRIS'): array {
    $startedShop = !$shop->inTransaction();
    $startedDashboard = !$dashboard->inTransaction();
    if ($startedShop) $shop->beginTransaction();
    if ($startedDashboard) $dashboard->beginTransaction();

    try {
        $stmt = $shop->prepare("SELECT * FROM payment_intents WHERE id=? LIMIT 1 FOR UPDATE");
        $stmt->execute([(int)$intent['id']]);
        $fresh = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$fresh) throw new RuntimeException('Payment intent tidak ditemukan');

        [$mapped, $providerStatus] = shopQrisMappedStatus($body);
        $paidAt = null;
        if ($mapped === 'paid') {
            $time = trim((string)($body['settlement_time'] ?? $body['transaction_time'] ?? ''));
            $paidAt = $time !== '' ? date('Y-m-d H:i:s', strtotime($time)) : date('Y-m-d H:i:s');
        }

        $shop->prepare("UPDATE payment_intents
            SET status=?, provider_transaction_id=COALESCE(NULLIF(?,''), provider_transaction_id),
                raw_notification=?, paid_at=COALESCE(?, paid_at), updated_at=NOW()
            WHERE id=?")
            ->execute([
                $mapped,
                (string)($body['transaction_id'] ?? ''),
                json_encode($body, JSON_UNESCAPED_UNICODE),
                $paidAt,
                (int)$fresh['id'],
            ]);

        $job = null;
        if ($mapped === 'paid') {
            $job = shopCreateDashboardJobFromSubmission($shop, $dashboard, (int)$fresh['submission_id'], $actor);
        } else {
            $submissionStatus = [
                'pending' => 'waiting_payment',
                'expired' => 'payment_expired',
                'failed' => 'payment_failed',
                'cancelled' => 'cancelled',
            ][$mapped] ?? 'waiting_payment';
            $shop->prepare("UPDATE submissions SET status=?, updated_at=NOW() WHERE id=? AND imported_job_id IS NULL")
                ->execute([$submissionStatus, (int)$fresh['submission_id']]);
        }

        if ($startedDashboard) $dashboard->commit();
        if ($startedShop) $shop->commit();
        return [
            'intent_id' => (int)$fresh['id'],
            'status' => $mapped,
            'provider_status' => $providerStatus,
            'job' => $job,
        ];
    } catch (Throwable $e) {
        if ($startedDashboard && $dashboard->inTransaction()) $dashboard->rollBack();
        if ($startedShop && $shop->inTransaction()) $shop->rollBack();
        throw $e;
    }
}

function shopRefreshQrisPaymentIntent(PDO $shop, PDO $dashboard, array $intent): array {
    if (($intent['provider'] ?? '') !== 'midtrans') return ['intent' => $intent, 'refreshed' => false];
    if (!in_array((string)($intent['status'] ?? ''), ['pending', ''], true)) return ['intent' => $intent, 'refreshed' => false];
    $cfg = shopQrisConfig($dashboard);
    if (!shopQrisGatewayEnabled($cfg)) return ['intent' => $intent, 'refreshed' => false];
    $orderId = rawurlencode((string)($intent['provider_order_id'] ?? $intent['checkout_code'] ?? ''));
    if ($orderId === '') return ['intent' => $intent, 'refreshed' => false];
    $res = shopMidtransRequest($cfg, 'GET', '/v2/' . $orderId . '/status');
    $applied = shopApplyQrisProviderStatus($shop, $dashboard, $intent, $res['body'], 'Midtrans QRIS');
    $stmt = $shop->prepare("SELECT * FROM payment_intents WHERE id=? LIMIT 1");
    $stmt->execute([(int)$intent['id']]);
    return ['intent' => $stmt->fetch(PDO::FETCH_ASSOC) ?: $intent, 'refreshed' => true, 'applied' => $applied];
}

function shopAttachMasterSvgToJob(PDO $pdo, int $jobId, string $orderNumber, array $items): ?string {
    $picked = [];
    $seen = [];
    foreach ($items as $it) {
        $svgs = is_array($it['master_svgs'] ?? null) ? $it['master_svgs'] : [];
        if (!$svgs && trim((string)($it['master_svg_url'] ?? '')) !== '') {
            $svgs[] = [
                'url' => trim((string)($it['master_svg_url'] ?? '')),
                'name' => trim((string)($it['master_svg_name'] ?? '')),
            ];
        }
        foreach ($svgs as $svg) {
            if (!is_array($svg)) continue;
            $url = shopPublicPath((string)($svg['url'] ?? $svg['path'] ?? ''));
            if ($url === '' || isset($seen[$url])) continue;
            $seen[$url] = true;
            $picked[] = [
                'url' => $url,
                'name' => trim((string)($svg['name'] ?? '')) ?: basename($url),
                'type' => strtolower(trim((string)($svg['type'] ?? pathinfo($url, PATHINFO_EXTENSION)))),
                'product_name' => trim((string)($it['product_name'] ?? $it['name'] ?? 'Produk Shop')),
                'product_id' => (int)($it['product_id'] ?? 0),
            ];
        }
        if (!$svgs) {
            $url = trim((string)($it['master_svg_url'] ?? ''));
            if ($url !== '') {
                $url = shopPublicPath($url);
                if (isset($seen[$url])) continue;
                $seen[$url] = true;
                $picked[] = [
                    'url' => $url,
                    'name' => trim((string)($it['master_svg_name'] ?? '')),
                    'type' => strtolower(pathinfo($url, PATHINFO_EXTENSION)),
                    'product_name' => trim((string)($it['product_name'] ?? $it['name'] ?? 'Produk Shop')),
                    'product_id' => (int)($it['product_id'] ?? 0),
                ];
            }
        }
    }
    if (!$picked) return null;

    $destDir = JOB_ROOT . '/designs/submissions';
    if (!is_dir($destDir)) @mkdir($destDir, 0777, true);
    if (is_dir($destDir) && !is_writable($destDir)) @chmod($destDir, 0777);
    if (!is_dir($destDir) || !is_writable($destDir)) return null;
    $orderSlug = preg_replace('/[^A-Za-z0-9\-]+/', '-', $orderNumber);

    $firstDestUrl = null;
    foreach ($picked as $pick) {
        $src = shopPublicPathToLocal($pick['url']);
        if (!$src || !is_file($src)) continue;

        $ext = strtolower((string)($pick['type'] ?? '')) ?: strtolower(pathinfo($pick['url'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['svg', 'dxf'], true)) $ext = 'svg';
        $base = shopFileBase($pick['name'] ?: $pick['product_name'], 'shop-master');
        $destName = $base . '_' . $orderSlug . '.' . $ext;
        $dest = $destDir . '/' . $destName;
        $n = 2;
        while (file_exists($dest)) {
            $destName = $base . '_' . $orderSlug . '_' . $n++ . '.' . $ext;
            $dest = $destDir . '/' . $destName;
        }
        if (!copy($src, $dest)) continue;
        @chmod($dest, 0644);
        $destUrl = '/designs/submissions/' . $destName;
        if (!$firstDestUrl) $firstDestUrl = $destUrl;

        $stmt = $pdo->prepare("SELECT COALESCE(MAX(revision_num),0) FROM DesignSubmissions WHERE job_order_id=?");
        $stmt->execute([$jobId]);
        $rev = max(1, (int)$stmt->fetchColumn() + 1);
        $pdo->prepare("INSERT INTO DesignSubmissions (job_order_id, designer_id, revision_num, jpg_path, svg_path, notes, wa_sent)
                       VALUES (?,0,?,?,?,?,0)")
            ->execute([$jobId, $rev, null, $destUrl, 'Shop Master ' . strtoupper($ext) . ': ' . ($pick['product_name'] ?: 'Produk Shop') . ' - ' . ($pick['name'] ?: basename($destUrl))]);

        try {
            $stmt = $pdo->prepare("SELECT file_svg FROM JobDetails WHERE id=? LIMIT 1");
            $stmt->execute([$jobId]);
            $existing = $stmt->fetchColumn();
            $arr = json_decode((string)($existing ?: '[]'), true);
            if (!is_array($arr)) $arr = $existing ? [['path' => (string)$existing, 'rev' => 0, 'at' => date('Y-m-d H:i:s')]] : [];
            $paths = array_map(fn($x) => is_array($x) ? (string)($x['path'] ?? '') : (string)$x, $arr);
            if (!in_array($destUrl, $paths, true)) {
                $arr[] = [
                    'path' => $destUrl,
                    'rev' => count($arr),
                    'at' => date('Y-m-d H:i:s'),
                    'source' => 'shop_master',
                    'type' => $ext,
                    'product_id' => $pick['product_id'] ?: null,
                    'name' => $pick['name'] ?: basename($destUrl),
                ];
                $pdo->prepare("UPDATE JobDetails SET file_svg=?, updatedAt=NOW() WHERE id=?")
                    ->execute([json_encode($arr, JSON_UNESCAPED_UNICODE), $jobId]);
            }
        } catch (Throwable $e) {}
        }

    return $firstDestUrl;
}

function shopListCategories(PDO $shop, bool $includeInactive = false): array {
    $sql = "SELECT * FROM categories";
    if (!$includeInactive) $sql .= " WHERE is_active=1";
    $sql .= " ORDER BY sort_order ASC, name ASC";
    $rows = $shop->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['is_active'] = (int)$r['is_active'];
    }
    return $rows;
}

function shopListProducts(PDO $shop, bool $includeInactive = false): array {
    $sql = "SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id";
    if (!$includeInactive) $sql .= " WHERE p.is_active=1";
    $sql .= " ORDER BY p.sort_order ASC, p.id DESC";
    $rows = $shop->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    if (!$ids) return [];

    $in = implode(',', array_fill(0, count($ids), '?'));
    $images = [];
    $stmt = $shop->prepare("SELECT * FROM product_images WHERE product_id IN ($in) ORDER BY sort_order ASC, id ASC");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $img) $images[(int)$img['product_id']][] = $img;

    $options = [];
    $stmt = $shop->prepare("SELECT * FROM product_options WHERE product_id IN ($in) AND is_active=1 ORDER BY sort_order ASC, id ASC");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $opt) {
        $opt['id'] = (int)$opt['id'];
        $opt['product_id'] = (int)$opt['product_id'];
        $opt['values'] = shopDecodeJson($opt['values_json'], []);
        $opt['price_delta'] = (float)$opt['price_delta'];
        $opt['is_required'] = (int)$opt['is_required'];
        unset($opt['values_json']);
        $options[(int)$opt['product_id']][] = $opt;
    }

    $specs = [];
    $stmt = $shop->prepare("SELECT * FROM product_specs WHERE product_id IN ($in) ORDER BY sort_order ASC, id ASC");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $spec) $specs[(int)$spec['product_id']][] = $spec;

    $faqs = [];
    $stmt = $shop->prepare("SELECT * FROM product_faqs WHERE product_id IN ($in) ORDER BY sort_order ASC, id ASC");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $faq) $faqs[(int)$faq['product_id']][] = $faq;

    foreach ($rows as &$r) {
        $id = (int)$r['id'];
        $r['id'] = $id;
        $r['category_id'] = $r['category_id'] !== null ? (int)$r['category_id'] : null;
        $r['price'] = (float)$r['price'];
        $r['sale_price'] = $r['sale_price'] !== null ? (float)$r['sale_price'] : null;
        $r['custom_enabled'] = (int)$r['custom_enabled'];
        $r['default_panjang_cm'] = $r['default_panjang_cm'] !== null ? (float)$r['default_panjang_cm'] : null;
        $r['default_lebar_cm'] = $r['default_lebar_cm'] !== null ? (float)$r['default_lebar_cm'] : null;
        $r['default_sizes'] = shopProductDefaultSizes($r);
        if ($r['default_sizes']) {
            $r['default_panjang_cm'] = (float)$r['default_sizes'][0]['panjang'];
            $r['default_lebar_cm'] = (float)$r['default_sizes'][0]['lebar'];
        }
        $r['master_svgs'] = shopProductMasterSvgs($r);
        if (!$r['master_svg_url'] && $r['master_svgs']) {
            $r['master_svg_url'] = $r['master_svgs'][0]['url'];
            $r['master_svg_name'] = $r['master_svgs'][0]['name'];
        }
        unset($r['default_sizes_json']);
        unset($r['master_svgs_json']);
        $r['is_active'] = (int)$r['is_active'];
        $r['images'] = $images[$id] ?? [];
        $r['options'] = $options[$id] ?? [];
        $r['specs'] = $specs[$id] ?? [];
        $r['faqs'] = $faqs[$id] ?? [];
    }
    return $rows;
}

function shopUploadedImageUrl(array $file): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) shopJsonErr('Upload gambar gagal: ' . ($file['error'] ?? 'unknown'));
    if (($file['size'] ?? 0) > 8 * 1024 * 1024) shopJsonErr('Ukuran gambar maksimal 8 MB');
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($exts[$mime])) shopJsonErr('Tipe gambar tidak didukung');
    shopEnsureWritableDir(SHOP_UPLOAD_DIR, 'upload shop');
    $name = 'shop-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $exts[$mime];
    $dest = SHOP_UPLOAD_DIR . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest)) shopJsonErr('Gagal menyimpan gambar', 500);
    @chmod($dest, 0644);
    return SHOP_UPLOAD_URL . '/' . $name;
}

function shopResolveCheckoutItems(PDO $shop, array $items): array {
    if (!$items) shopJsonErr('Keranjang kosong');
    $out = [];
    $subtotal = 0.0;

    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $productId = (int)($item['product_id'] ?? $item['id'] ?? 0);
        $qty = max(1, min(999, (int)($item['qty'] ?? 1)));
        if (!$productId) continue;

        $pStmt = $shop->prepare("SELECT * FROM products WHERE id=? AND is_active=1 LIMIT 1");
        $pStmt->execute([$productId]);
        $product = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$product) shopJsonErr('Produk tidak ditemukan atau nonaktif');
        $primaryImage = trim((string)($product['primary_image'] ?? ''));
        if ($primaryImage === '') {
            $imgStmt = $shop->prepare("SELECT image_url FROM product_images WHERE product_id=? ORDER BY sort_order ASC, id ASC LIMIT 1");
            $imgStmt->execute([$productId]);
            $primaryImage = trim((string)($imgStmt->fetchColumn() ?: ''));
        }

        $unit = $product['sale_price'] !== null ? (float)$product['sale_price'] : (float)$product['price'];
        $selectedOptions = [];
        $selected = is_array($item['selected_options'] ?? null) ? $item['selected_options'] : [];
        if ($selected) {
            $optStmt = $shop->prepare("SELECT * FROM product_options WHERE product_id=? AND is_active=1");
            $optStmt->execute([$productId]);
            $options = [];
            foreach ($optStmt->fetchAll(PDO::FETCH_ASSOC) as $opt) $options[(int)$opt['id']] = $opt;
            foreach ($selected as $sel) {
                if (!is_array($sel)) continue;
                $optId = (int)($sel['option_id'] ?? 0);
                if (!$optId || empty($options[$optId])) continue;
                $opt = $options[$optId];
                $value = trim((string)($sel['value'] ?? ''));
                $delta = (float)$opt['price_delta'];
                $values = shopDecodeJson($opt['values_json'], []);
                if ($values) {
                    foreach ($values as $v) {
                        if (!is_array($v)) continue;
                        $label = trim((string)($v['label'] ?? $v['value'] ?? ''));
                        if ($label !== '' && strcasecmp($label, $value) === 0) {
                            $delta = (float)($v['price_delta'] ?? $v['delta'] ?? $delta);
                            break;
                        }
                    }
                }
                $unit += $delta;
                $selectedOptions[] = [
                    'option_id' => $optId,
                    'name' => $opt['name'],
                    'value' => $value,
                    'price_delta' => $delta,
                ];
            }
        }

        $custom = is_array($item['custom'] ?? null) ? $item['custom'] : [];
        $panjang = trim((string)($custom['panjang'] ?? ''));
        $lebar = trim((string)($custom['lebar'] ?? ''));
        $tebal = trim((string)($custom['tebal'] ?? ''));
        $defaultSizes = shopProductDefaultSizes($product);
        $materialMap = shopMaterialFromOptions($selectedOptions);
        if ($tebal === '' && !empty($materialMap['tebal'])) {
            $tebal = rtrim(rtrim(number_format((float)$materialMap['tebal'], 2, '.', ''), '0'), '.');
            $custom['tebal'] = $tebal;
        }

        if ((int)($product['custom_enabled'] ?? 0) !== 1 && (shopNum($panjang) <= 0 || shopNum($lebar) <= 0)) {
            $sizeIndex = max(0, (int)($custom['size_index'] ?? $item['size_index'] ?? 0));
            if (!isset($defaultSizes[$sizeIndex])) $sizeIndex = 0;
            $defaultSize = $defaultSizes[$sizeIndex] ?? null;
            if ($defaultSize) {
                $defaultPanjang = shopNum($defaultSize['panjang'] ?? 0);
                $defaultLebar = shopNum($defaultSize['lebar'] ?? 0);
                $defaultTebal = shopNum($defaultSize['tebal'] ?? 0);
                $panjang = rtrim(rtrim(number_format($defaultPanjang, 2, '.', ''), '0'), '.');
                $lebar = rtrim(rtrim(number_format($defaultLebar, 2, '.', ''), '0'), '.');
                $custom['panjang'] = $panjang;
                $custom['lebar'] = $lebar;
                $custom['size_index'] = $sizeIndex;
                if ($tebal === '' && $defaultTebal > 0) {
                    $tebal = rtrim(rtrim(number_format($defaultTebal, 2, '.', ''), '0'), '.');
                    $custom['tebal'] = $tebal;
                }
            }
        }

        if ((int)($product['custom_enabled'] ?? 0) === 1) {
            if (shopNum($panjang) <= 0 || shopNum($lebar) <= 0) {
                shopJsonErr('Ukuran panjang dan tinggi/lebar wajib diisi untuk produk: ' . $product['name']);
            }
        }

        $lineTotal = max(0, $unit) * $qty;
        $subtotal += $lineTotal;
        $note = trim((string)($item['note'] ?? ''));
        $out[] = [
            'product_id' => $productId,
            'name' => $product['name'],
            'product_name' => $product['name'],
            'sku' => $product['sku'],
            'qty' => $qty,
            'unit_price' => max(0, $unit),
            'harga_pcs' => max(0, $unit),
            'total' => $lineTotal,
            'selected_options' => $selectedOptions,
            'custom' => $custom,
            'panjang' => $panjang,
            'lebar' => $lebar,
            'tebal' => $tebal,
            'material_type' => $materialMap['material_type'] ?? '',
            'material_label' => $materialMap['label'] ?? '',
            'opsi' => 'bahan',
            'note' => $note,
            'catatan' => $note,
            'size_required' => (int)($product['custom_enabled'] ?? 0),
            'default_sizes' => $defaultSizes,
            'master_svgs' => shopProductMasterSvgs($product),
            'master_svg_url' => trim((string)($product['master_svg_url'] ?? '')),
            'master_svg_name' => trim((string)($product['master_svg_name'] ?? '')),
            'price_snapshot' => [
                'base_price' => (float)$product['price'],
                'sale_price' => $product['sale_price'] !== null ? (float)$product['sale_price'] : null,
                'primary_image' => $primaryImage,
                'master_svgs' => shopProductMasterSvgs($product),
                'master_svg_url' => trim((string)($product['master_svg_url'] ?? '')),
                'master_svg_name' => trim((string)($product['master_svg_name'] ?? '')),
            ],
        ];
    }

    if (!$out) shopJsonErr('Keranjang kosong');
    return ['items' => $out, 'subtotal' => $subtotal];
}
