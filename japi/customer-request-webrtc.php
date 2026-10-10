<?php
declare(strict_types=1);

/**
 * Signaling WebRTC Form Pelanggan.
 *
 * Caption bisnis: endpoint ini hanya mempertemukan browser pelanggan dan
 * dashboard pemilik link. Video mengalir peer-to-peer dan tidak direkam server.
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/CustomerRequest/CustomerRequestRepository.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/** Caption: seluruh kegagalan signaling memakai format yang aman untuk UI. */
function customerWebrtcError(string $message, int $status = 400): never
{
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Caption: JWT dashboard diperiksa signature dan masa berlakunya sebelum sesi kamera dibaca. */
function customerWebrtcJwt(): array
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $match)) customerWebrtcError('Token tidak ada.', 401);
    $parts = explode('.', $match[1]);
    if (count($parts) !== 3) customerWebrtcError('Token tidak valid.', 401);
    $signature = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!is_string($signature) || !hash_equals($expected, $signature)) customerWebrtcError('Token tidak valid.', 401);
    $payload = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!is_array($payload) || (isset($payload['exp']) && (int)$payload['exp'] < time())) customerWebrtcError('Token kedaluwarsa.', 401);
    return $payload;
}

/** Caption: fingerprint membatasi tebakan kode tanpa menyimpan alamat IP mentah. */
function customerWebrtcFingerprint(): string
{
    $ip = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    return CustomerRequestRepository::fingerprint($ip, (string)($_SERVER['HTTP_USER_AGENT'] ?? ''), JWT_SECRET);
}

/** Caption: state signaling bersifat sementara dan terpisah dari folder backup pelanggan. */
function customerWebrtcDir(): string
{
    $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'bcm-customer-webrtc';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) customerWebrtcError('Signaling kamera belum siap.', 500);
    return $dir;
}

/** Caption: sesi tanpa heartbeat dibersihkan agar SDP dan kandidat jaringan tidak menjadi arsip. */
function customerWebrtcCleanup(string $dir): void
{
    $threshold = time() - 900;
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $path) {
        if (is_file($path) && (int)@filemtime($path) < $threshold) @unlink($path);
    }
}

/** Caption: ID acak dibatasi ke 24 digit heksadesimal agar aman dipakai sebagai nama file. */
function customerWebrtcId(mixed $value, string $label): string
{
    $id = strtolower(trim((string)$value));
    if (!preg_match('/^[a-f0-9]{24}$/D', $id)) customerWebrtcError($label . ' tidak valid.', 422);
    return $id;
}

/** Caption: hanya offer/answer SDP WebRTC berukuran wajar yang boleh masuk ke signaling. */
function customerWebrtcDescription(mixed $value, string $expectedType): array
{
    if (!is_array($value) || ($value['type'] ?? '') !== $expectedType) customerWebrtcError('Deskripsi WebRTC tidak valid.', 422);
    $sdp = (string)($value['sdp'] ?? '');
    if ($sdp === '' || strlen($sdp) > 131072 || !str_starts_with($sdp, 'v=0')) customerWebrtcError('SDP WebRTC tidak valid.', 422);
    return ['type' => $expectedType, 'sdp' => $sdp];
}

/**
 * Caption troubleshooting: flock menjamin offer dan answer tidak saling menimpa
 * ketika heartbeat pelanggan dan polling dashboard tiba bersamaan.
 */
function customerWebrtcState(array $link, string $visitId, callable $callback): mixed
{
    $dir = customerWebrtcDir();
    customerWebrtcCleanup($dir);
    $linkId = (int)($link['id'] ?? 0);
    $ownerId = (int)($link['owner_user_id'] ?? 0);
    if ($linkId <= 0 || $ownerId <= 0) customerWebrtcError('Link kamera tidak valid.', 404);
    $path = $dir . DIRECTORY_SEPARATOR . $linkId . '-' . $visitId . '.json';
    $handle = @fopen($path, 'c+');
    if (!$handle) customerWebrtcError('State kamera tidak dapat dibuka.', 500);
    @chmod($path, 0600);
    try {
        if (!flock($handle, LOCK_EX)) customerWebrtcError('State kamera sedang sibuk.', 503);
        rewind($handle);
        $state = json_decode((string)stream_get_contents($handle), true);
        if (!is_array($state)) {
            $state = [
                'visit_id' => $visitId,
                'link_id' => $linkId,
                'owner_user_id' => $ownerId,
                'publisher_at' => 0,
                'publisher_facing' => '',
                'requested_facing' => '',
                'camera_request_id' => '',
                'watchers' => [],
            ];
        }
        if ((int)($state['link_id'] ?? 0) !== $linkId || (int)($state['owner_user_id'] ?? 0) !== $ownerId) {
            customerWebrtcError('Pemilik sesi kamera tidak sesuai.', 403);
        }
        $watchers = is_array($state['watchers'] ?? null) ? $state['watchers'] : [];
        foreach ($watchers as $watchId => $watcher) {
            if (!is_array($watcher) || time() - (int)($watcher['updated_at'] ?? 0) > 120) unset($watchers[$watchId]);
        }
        $state['watchers'] = $watchers;
        $result = $callback($state);
        $state['updated_at'] = time();
        ftruncate($handle, 0); rewind($handle);
        if (fwrite($handle, json_encode($state, JSON_UNESCAPED_SLASHES)) === false) customerWebrtcError('State kamera gagal disimpan.', 500);
        fflush($handle);
        return $result;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** Caption: body JSON dibaca sekali agar action dashboard dan publik konsisten. */
function customerWebrtcBody(): array
{
    $body = json_decode((string)file_get_contents('php://input'), true);
    return is_array($body) ? $body : [];
}

try {
    $pdo = getDB();
    $repo = new CustomerRequestRepository($pdo);
    $method = $_SERVER['REQUEST_METHOD'];
    $body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? customerWebrtcBody() : [];
    $action = strtolower(trim((string)($_GET['action'] ?? $body['action'] ?? '')));
    $publicToken = strtolower(trim((string)($_GET['token'] ?? '')));

    // Caption: publisher pelanggan hanya boleh hidup bila token aktif dan opsi Kamera dicentang.
    if ($publicToken !== '') {
        if ($method !== 'POST') customerWebrtcError('Method not allowed.', 405);
        $fingerprint = customerWebrtcFingerprint();
        CustomerRequestRepository::assertPublicTokenAttemptAllowed($fingerprint);
        $link = $repo->publicLink($publicToken);
        if (!$link) {
            CustomerRequestRepository::recordInvalidPublicTokenAttempt($fingerprint);
            customerWebrtcError('Tautan formulir tidak valid atau sudah diganti.', 404);
        }
        $options = CustomerRequestRepository::normalizeFormOptions($link['form_options'] ?? null);
        if (!$options['kamera']) customerWebrtcError('Kamera tidak diaktifkan untuk link ini.', 403);
        $visitId = customerWebrtcId($body['visit_id'] ?? '', 'ID sesi kamera');

        if ($action === 'publisher-poll') {
            $publisherFacing = in_array(($body['camera_facing'] ?? ''), ['user', 'environment'], true)
                ? (string)$body['camera_facing']
                : '';
            $cameraRequestAck = preg_match('/^[a-f0-9]{12}$/D', (string)($body['camera_request_id_ack'] ?? ''))
                ? (string)$body['camera_request_id_ack']
                : '';
            $pollResult = customerWebrtcState($link, $visitId, static function (array &$state) use ($publisherFacing, $cameraRequestAck): array {
                $state['publisher_at'] = time();
                if ($publisherFacing !== '') {
                    $state['publisher_facing'] = $publisherFacing;
                }
                if ($cameraRequestAck !== '' && hash_equals((string)($state['camera_request_id'] ?? ''), $cameraRequestAck)) {
                    $state['requested_facing'] = '';
                }
                $watchers = [];
                foreach ($state['watchers'] as $watchId => &$watcher) {
                    $watchers[] = [
                        'watch_id' => $watchId,
                        'needs_offer' => empty($watcher['offer']),
                        'answer' => is_array($watcher['answer'] ?? null) ? $watcher['answer'] : null,
                    ];
                }
                unset($watcher);
                return [
                    'watchers' => $watchers,
                    'camera_facing' => in_array(($state['requested_facing'] ?? ''), ['user', 'environment'], true)
                        ? $state['requested_facing']
                        : null,
                    'camera_request_id' => preg_match('/^[a-f0-9]{12}$/D', (string)($state['camera_request_id'] ?? ''))
                        ? $state['camera_request_id']
                        : null,
                ];
            });
            echo json_encode($pollResult, JSON_UNESCAPED_SLASHES);
            exit;
        }

        if ($action === 'publisher-offer') {
            $watchId = customerWebrtcId($body['watch_id'] ?? '', 'ID penonton');
            $offer = customerWebrtcDescription($body['offer'] ?? null, 'offer');
            customerWebrtcState($link, $visitId, static function (array &$state) use ($watchId, $offer): void {
                if (!isset($state['watchers'][$watchId])) customerWebrtcError('Permintaan penonton sudah berakhir.', 409);
                $state['publisher_at'] = time();
                $state['watchers'][$watchId]['offer'] = $offer;
                $state['watchers'][$watchId]['answer'] = null;
                $state['watchers'][$watchId]['updated_at'] = time();
            });
            echo json_encode(['success' => true]);
            exit;
        }
        customerWebrtcError('Aksi signaling publik tidak dikenal.', 404);
    }

    // Caption: seluruh operasi penonton setelah titik ini wajib JWT pemilik link.
    $jwt = customerWebrtcJwt();
    enforceInternetAccess($pdo, $jwt);
    $identity = CustomerRequestRepository::dashboardIdentity($jwt);
    $link = $repo->findOwnerLink((int)$identity['id']);
    if (!$link) customerWebrtcError('Link Form Pelanggan belum dibuat.', 404);
    $dir = customerWebrtcDir();
    customerWebrtcCleanup($dir);

    if ($method === 'GET' && $action === 'status') {
        $sessions = [];
        foreach (glob($dir . DIRECTORY_SEPARATOR . (int)$link['id'] . '-*.json') ?: [] as $path) {
            $state = json_decode((string)file_get_contents($path), true);
            if (!is_array($state) || (int)($state['owner_user_id'] ?? 0) !== (int)$identity['id']) continue;
            $publisherAt = (int)($state['publisher_at'] ?? 0);
            if ($publisherAt < time() - 90) continue;
            $sessions[] = [
                'visit_id' => (string)($state['visit_id'] ?? ''),
                'updated_at' => $publisherAt,
                'online' => $publisherAt >= time() - 8,
                'camera_facing' => in_array(($state['publisher_facing'] ?? ''), ['user', 'environment'], true)
                    ? $state['publisher_facing']
                    : null,
            ];
        }
        usort($sessions, static fn(array $a, array $b): int => $b['updated_at'] <=> $a['updated_at']);
        echo json_encode(['sessions' => array_slice($sessions, 0, 10)]);
        exit;
    }

    if ($method === 'POST' && $action === 'watch') {
        $visitId = customerWebrtcId($body['visit_id'] ?? '', 'ID sesi kamera');
        $watchId = bin2hex(random_bytes(12));
        customerWebrtcState($link, $visitId, static function (array &$state) use ($watchId): void {
            if ((int)($state['publisher_at'] ?? 0) < time() - 12) customerWebrtcError('Kamera pelanggan sedang tidak aktif.', 409);
            if (count($state['watchers']) >= 4) {
                uasort($state['watchers'], static fn(array $a, array $b): int => (int)($a['updated_at'] ?? 0) <=> (int)($b['updated_at'] ?? 0));
                array_shift($state['watchers']);
            }
            $state['watchers'][$watchId] = ['requested_at' => time(), 'updated_at' => time(), 'offer' => null, 'answer' => null];
        });
        echo json_encode(['watch_id' => $watchId]);
        exit;
    }

    // Caption: pemilik link dapat meminta kamera depan/belakang tanpa memperoleh akses ke sesi milik akun lain.
    if ($method === 'POST' && $action === 'camera-facing') {
        $visitId = customerWebrtcId($body['visit_id'] ?? '', 'ID sesi kamera');
        $facing = strtolower(trim((string)($body['camera_facing'] ?? '')));
        if (!in_array($facing, ['user', 'environment'], true)) customerWebrtcError('Pilihan kamera tidak valid.', 422);
        customerWebrtcState($link, $visitId, static function (array &$state) use ($facing): void {
            if ((int)($state['publisher_at'] ?? 0) < time() - 12) customerWebrtcError('Kamera pelanggan sedang tidak aktif.', 409);
            $state['requested_facing'] = $facing;
            $state['camera_request_id'] = bin2hex(random_bytes(6));
            // Caption troubleshooting: offer lama dibuang agar stream kamera baru dinegosiasikan ulang pada watch yang sama.
            foreach ($state['watchers'] as &$watcher) {
                $watcher['offer'] = null;
                $watcher['answer'] = null;
                $watcher['updated_at'] = time();
            }
            unset($watcher);
        });
        echo json_encode(['success' => true, 'camera_facing' => $facing]);
        exit;
    }

    if ($method === 'GET' && $action === 'watch-poll') {
        $visitId = customerWebrtcId($_GET['visit'] ?? '', 'ID sesi kamera');
        $watchId = customerWebrtcId($_GET['watch'] ?? '', 'ID penonton');
        $result = customerWebrtcState($link, $visitId, static function (array &$state) use ($watchId): array {
            if (!isset($state['watchers'][$watchId])) customerWebrtcError('Sesi menonton sudah berakhir.', 410);
            $state['watchers'][$watchId]['updated_at'] = time();
            return [
                'online' => (int)($state['publisher_at'] ?? 0) >= time() - 8,
                'offer' => is_array($state['watchers'][$watchId]['offer'] ?? null) ? $state['watchers'][$watchId]['offer'] : null,
            ];
        });
        echo json_encode($result, JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($method === 'POST' && $action === 'answer') {
        $visitId = customerWebrtcId($body['visit_id'] ?? '', 'ID sesi kamera');
        $watchId = customerWebrtcId($body['watch_id'] ?? '', 'ID penonton');
        $answer = customerWebrtcDescription($body['answer'] ?? null, 'answer');
        customerWebrtcState($link, $visitId, static function (array &$state) use ($watchId, $answer): void {
            if (!isset($state['watchers'][$watchId]) || empty($state['watchers'][$watchId]['offer'])) customerWebrtcError('Offer kamera belum tersedia.', 409);
            $state['watchers'][$watchId]['answer'] = $answer;
            $state['watchers'][$watchId]['updated_at'] = time();
        });
        echo json_encode(['success' => true]);
        exit;
    }

    if ($method === 'POST' && $action === 'watch-stop') {
        $visitId = customerWebrtcId($body['visit_id'] ?? '', 'ID sesi kamera');
        $watchId = customerWebrtcId($body['watch_id'] ?? '', 'ID penonton');
        customerWebrtcState($link, $visitId, static function (array &$state) use ($watchId): void {
            unset($state['watchers'][$watchId]);
        });
        echo json_encode(['success' => true]);
        exit;
    }

    customerWebrtcError('Aksi signaling tidak dikenal.', 404);
} catch (CustomerRequestException $e) {
    customerWebrtcError($e->getMessage(), $e->getCode() >= 400 ? (int)$e->getCode() : 500);
} catch (Throwable $e) {
    error_log('[customer-request-webrtc] ' . $e->getMessage());
    customerWebrtcError('Kamera realtime sedang bermasalah.', 500);
}
