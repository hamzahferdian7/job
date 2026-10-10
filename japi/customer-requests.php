<?php
declare(strict_types=1);

/**
 * API Formulir Pelanggan.
 *
 * Caption rute: GET/POST publik memakai token tautan, sedangkan pengelolaan
 * link dan inbox selalu memakai JWT admin/sales serta filter ID pemilik.
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/CustomerRequest/CustomerRequestRepository.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/** Caption: semua error API memiliki format konsisten agar mudah ditampilkan dan dilacak. */
function customerRequestError(string $message, int $status = 400): never
{
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Caption: signature dan masa aktif JWT diperiksa sebelum data inbox dibaca. */
function customerRequestJwt(): array
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $match)) customerRequestError('Token tidak ada.', 401);
    $parts = explode('.', $match[1]);
    if (count($parts) !== 3) customerRequestError('Token tidak valid.', 401);
    $signature = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!is_string($signature) || !hash_equals($expected, $signature)) customerRequestError('Token tidak valid.', 401);
    $payload = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!is_array($payload) || (isset($payload['exp']) && (int)$payload['exp'] < time())) {
        customerRequestError('Token kedaluwarsa.', 401);
    }
    return $payload;
}

/** Caption: IP dari tunnel hanya dipakai untuk hash rate-limit dan tidak disimpan mentah. */
function customerRequestClientIp(): string
{
    $cloudflare = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cloudflare !== '' && filter_var($cloudflare, FILTER_VALIDATE_IP)) return $cloudflare;
    return trim((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}

/** Caption: link pelanggan memakai domain publik yang stabil walau admin bekerja dari LAN. */
function customerRequestPublicUrl(PDO $pdo, string $token): string
{
    $baseUrl = 'https://job.barokahcncmadura.my.id';
    try {
        $stmt = $pdo->query(
            "SELECT value FROM Settings WHERE `key` IN ('customer_form_public_base_url','shop_public_base_url') AND TRIM(COALESCE(value,'')) != ''
             ORDER BY FIELD(`key`,'customer_form_public_base_url','shop_public_base_url') LIMIT 1"
        );
        $saved = trim((string)($stmt->fetchColumn() ?: ''));
        if ($saved !== '' && preg_match('~^https://[^/]+~i', $saved)) $baseUrl = $saved;
    } catch (Throwable $e) {
        // Caption troubleshooting: setting opsional tidak boleh membuat link utama gagal dibuat.
    }
    return rtrim($baseUrl, '/') . '/form-pelanggan/?token=' . rawurlencode($token);
}

/** Caption: respons link selalu membawa pilihan form yang sudah dinormalisasi untuk UI centang dashboard. */
function customerRequestLinkPayload(PDO $pdo, array $link): array
{
    return [
        'token' => (string)($link['public_token'] ?? ''),
        'url' => customerRequestPublicUrl($pdo, (string)($link['public_token'] ?? '')),
        'is_active' => (bool)($link['is_active'] ?? true),
        'last_used_at' => $link['last_used_at'] ?? null,
        'form_options' => CustomerRequestRepository::normalizeFormOptions($link['form_options'] ?? null),
    ];
}

try {
    $pdo = getDB();
    $repo = new CustomerRequestRepository($pdo);
    $repo->ensureSchema();
    $method = $_SERVER['REQUEST_METHOD'];
    $publicToken = strtolower(trim((string)($_GET['token'] ?? '')));

    // Caption: endpoint publik tidak membaca JWT dan hanya mengungkap nama sales penanggung jawab.
    if ($publicToken !== '') {
        $publicFingerprint = CustomerRequestRepository::fingerprint(
            customerRequestClientIp(),
            (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
            JWT_SECRET
        );
        CustomerRequestRepository::assertPublicTokenAttemptAllowed($publicFingerprint);
        $link = $repo->publicLink($publicToken);
        if (!$link) {
            CustomerRequestRepository::recordInvalidPublicTokenAttempt($publicFingerprint);
            customerRequestError('Tautan formulir tidak valid atau sudah diganti.', 404);
        }
        if ($method === 'GET') {
            echo json_encode([
                'business_name' => 'Barokah CNC Madura',
                'owner_name' => $link['owner_name'],
                'price_visible' => false,
                'form_options' => $link['form_options'],
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($method !== 'POST') customerRequestError('Method not allowed.', 405);
        $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $request = $repo->createPublic($publicToken, $body, $publicFingerprint);
        notifySSE('customer_request_changed', [
            'action' => 'created',
            'owner_user_id' => (int)$link['owner_user_id'],
            'id' => (int)($request['id'] ?? 0),
        ]);
        http_response_code(201);
        echo json_encode([
            'success' => true,
            'request_number' => $request['request_number'] ?? '',
            'owner_name' => $link['owner_name'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Caption: seluruh operasi dashboard di bawah ini wajib lolos autentikasi dan internet policy.
    $jwt = customerRequestJwt();
    enforceInternetAccess($pdo, $jwt);
    $identity = CustomerRequestRepository::dashboardIdentity($jwt);
    $ownerId = (int)$identity['id'];
    $ownerName = (string)$identity['name'];

    if ($method === 'GET' && isset($_GET['link'])) {
        $link = $repo->findOwnerLink($ownerId);
        echo json_encode(['link' => $link ? customerRequestLinkPayload($pdo, $link) : null], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method === 'GET' && isset($_GET['stats'])) {
        echo json_encode(['count' => $repo->countOwnedSubmitted($ownerId, $_GET['from'] ?? null)]);
        exit;
    }

    if ($method === 'GET' && isset($_GET['id'])) {
        $request = $repo->ownedById((int)$_GET['id'], $ownerId);
        if (!$request) customerRequestError('Permintaan pelanggan tidak ditemukan.', 404);
        echo json_encode($request, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method === 'GET') {
        $status = strtoupper(trim((string)($_GET['status'] ?? 'SUBMITTED')));
        if (!in_array($status, ['SUBMITTED', 'QUOTED', 'REJECTED', 'ALL'], true)) $status = 'SUBMITTED';
        echo json_encode(['data' => $repo->listOwned($ownerId, $_GET['from'] ?? null, $status)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($method === 'POST') {
        $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $action = strtolower(trim((string)($_GET['action'] ?? $body['action'] ?? '')));
        if ($action === 'link') {
            $link = $repo->getOrCreateOwnerLink($ownerId, $ownerName);
            echo json_encode(['link' => customerRequestLinkPayload($pdo, $link)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($action === 'update-link-options') {
            $link = $repo->updateOwnerLinkOptions($ownerId, $ownerName, $body['form_options'] ?? []);
            echo json_encode(['link' => customerRequestLinkPayload($pdo, $link)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($action === 'regenerate-link') {
            $link = $repo->regenerateOwnerLink($ownerId, $ownerName);
            echo json_encode(['link' => customerRequestLinkPayload($pdo, $link)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($action === 'reject' && isset($_GET['id'])) {
            $repo->rejectOwned((int)$_GET['id'], $ownerId);
            notifySSE('customer_request_changed', ['action' => 'rejected', 'owner_user_id' => $ownerId]);
            echo json_encode(['success' => true]);
            exit;
        }
        customerRequestError('Aksi tidak dikenal.', 400);
    }

    customerRequestError('Method not allowed.', 405);
} catch (InvalidArgumentException $e) {
    customerRequestError($e->getMessage(), 422);
} catch (CustomerRequestException $e) {
    $status = $e->getCode() >= 400 && $e->getCode() <= 599 ? (int)$e->getCode() : 500;
    customerRequestError($e->getMessage(), $status);
} catch (Throwable $e) {
    error_log('[customer-request] ' . $e->getMessage());
    customerRequestError('Formulir pelanggan sedang bermasalah. Silakan coba lagi.', 500);
}
