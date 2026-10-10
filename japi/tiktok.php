<?php
declare(strict_types=1);

ob_start();
require_once __DIR__ . '/tiktok-lib.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function tkErr(string $msg, int $code = 400): void
{
    ob_clean();
    http_response_code($code);
    echo json_encode(['error' => $msg, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function tkOk(array $data = []): void
{
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function tkVerifyJwt(string $token)
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $pad = fn($s) => $s . str_repeat('=', (4 - strlen($s) % 4) % 4);
    $sig = base64_decode(strtr($pad($parts[2]), '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($pad($parts[1]), '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

function tkRequireAdmin(PDO $pdo): array
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) tkErr('Token tidak ada', 401);
    $jwt = tkVerifyJwt($m[1]);
    if (!$jwt) tkErr('Token tidak valid', 401);
    enforceInternetAccess($pdo, $jwt);
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: explode(',', $perms);
    if (($jwt['role'] ?? '') !== 'ADMIN' && !in_array('job_admin', (array)$perms, true)) {
        tkErr('Hanya admin yang bisa mengakses TikTok QC', 403);
    }
    return $jwt;
}

function tkQueueRows(PDO $pdo, string $status): array
{
    tiktokEnsureTables($pdo);
    $allowed = ['queued', 'uploaded', 'failed', 'skipped'];
    $where = '';
    $params = [];
    if (in_array($status, $allowed, true)) {
        $where = 'WHERE status = ?';
        $params[] = $status;
    }
    $sql = "SELECT q.*, g.buffer_group_count, j.order_number, j.customer_name, j.customer_address, j.material_type, j.ukuran_items, j.status AS job_status
            FROM (
              SELECT MIN(id) AS id,
                     COUNT(*) AS buffer_group_count,
                     MAX(updatedAt) AS group_updatedAt
              FROM TikTokQcQueue
              {$where}
              GROUP BY CASE
                WHEN mode='buffer' AND publish_id IS NOT NULL AND TRIM(publish_id) <> ''
                  THEN CONCAT('buffer:', publish_id)
                ELSE CONCAT('row:', id)
              END
            ) g
            INNER JOIN TikTokQcQueue q ON q.id = g.id
            LEFT JOIN JobDetails j ON j.id = q.job_id
            ORDER BY
              CASE q.status WHEN 'failed' THEN 0 WHEN 'queued' THEN 1 WHEN 'uploaded' THEN 2 ELSE 3 END,
              g.group_updatedAt DESC
            LIMIT 200";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['total_m2'] = tiktokJobTotalM2($row);
    }
    return $rows;
}

$pdo = getDB();
$jwt = tkRequireAdmin($pdo);
tiktokEnsureTables($pdo);

$method = $_SERVER['REQUEST_METHOD'];
$action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? 'status')));
$body = json_decode((string)file_get_contents('php://input'), true) ?: [];
if (isset($body['action'])) $action = strtolower(trim((string)$body['action']));

try {
    if ($method === 'GET') {
        if ($action === 'status') {
            $bufferLocal = tiktokFinalizeDueBufferPosts($pdo);
            tkOk([
                'config' => tiktokPublicConfig(tiktokReadConfig()),
                'account' => tiktokPublicAccount(tiktokActiveAccount($pdo)),
                'counts' => tiktokQueueCounts($pdo),
                'legacy_qc' => tiktokExistingQcStats($pdo),
                'buffer_local' => $bufferLocal,
            ]);
        }

        if ($action === 'queue') {
            $bufferLocal = tiktokFinalizeDueBufferPosts($pdo);
            $status = strtolower(trim((string)($_GET['status'] ?? 'all')));
            tkOk([
                'items' => tkQueueRows($pdo, $status),
                'counts' => tiktokQueueCounts($pdo),
                'buffer_local' => $bufferLocal,
            ]);
        }

        if ($action === 'item') {
            $id = (int)($_GET['id'] ?? 0);
            if (!$id) tkErr('id wajib diisi');
            $item = tiktokQueueItem($pdo, $id);
            if (!$item) tkErr('Queue tidak ditemukan', 404);
            tiktokFinalizeDueBufferPosts($pdo);
            $item = tiktokQueueItem($pdo, $id);
            tkOk(['item' => $item]);
        }

        if ($action === 'connect-url') {
            $cfg = tiktokReadConfig();
            if (empty($cfg['client_key'])) tkErr('Client key TikTok belum disimpan');
            $state = bin2hex(random_bytes(24));
            $_SESSION['tiktok_oauth_state'] = $state;
            $_SESSION['tiktok_oauth_created'] = time();
            $scopes = ['user.info.basic', 'video.upload'];
            if (!empty($cfg['request_publish_scope'])) $scopes[] = 'video.publish';
            $url = 'https://www.tiktok.com/v2/auth/authorize/?' . http_build_query([
                'client_key' => $cfg['client_key'],
                'response_type' => 'code',
                'scope' => implode(',', array_unique($scopes)),
                'redirect_uri' => $cfg['redirect_uri'] ?: TIKTOK_DEFAULT_REDIRECT_URI,
                'state' => $state,
            ]);
            tkOk(['url' => $url, 'scopes' => $scopes]);
        }

        tkErr('Action GET tidak dikenal', 404);
    }

    if ($method === 'POST') {
        if ($action === 'config') {
            $cfg = tiktokWriteConfig($body);
            tkOk(['config' => tiktokPublicConfig($cfg)]);
        }

        if ($action === 'disconnect') {
            $acct = tiktokActiveAccount($pdo);
            $cfg = tiktokReadConfig();
            if ($acct && !empty($acct['access_token']) && !empty($cfg['client_key']) && !empty($cfg['client_secret'])) {
                tiktokHttpForm('https://open.tiktokapis.com/v2/oauth/revoke/', [
                    'client_key' => $cfg['client_key'],
                    'client_secret' => $cfg['client_secret'],
                    'token' => $acct['access_token'],
                ], 15);
            }
            $pdo->prepare("UPDATE TikTokAccounts SET is_active=0, updatedAt=NOW() WHERE is_active=1")->execute();
            tkOk(['account' => null]);
        }

        if ($action === 'generate-caption') {
            $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
            if (!$id) tkErr('id wajib diisi');
            $item = tiktokQueueItem($pdo, $id);
            if (!$item) tkErr('Queue tidak ditemukan', 404);
            $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$item['job_id']]);
            $job = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) tkErr('Job tidak ditemukan', 404);
            // Caption: regenerasi tetap memakai waktu foto QC masuk antrean agar angka hari
            // tidak bertambah hanya karena admin membuka ulang caption beberapa hari kemudian.
            $cap = tiktokGenerateCaption(
                $pdo,
                $job,
                (string)$item['photo_url'],
                (string)($item['queuedAt'] ?? '')
            );
            $pdo->prepare("UPDATE TikTokQcQueue SET caption=?, caption_status=?, last_error=?, status=IF(status='uploaded', status, 'queued'), updatedAt=NOW() WHERE id=?")
                ->execute([$cap['caption'], $cap['status'], $cap['error'], $id]);
            if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $id]);
            tkOk(['item' => tiktokQueueItem($pdo, $id), 'caption_ai_status' => $cap['status']]);
        }

        if ($action === 'update-caption') {
            $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
            $caption = trim((string)($body['caption'] ?? ''));
            if (!$id) tkErr('id wajib diisi');
            if ($caption === '') tkErr('Caption tidak boleh kosong');
            if (mb_strlen($caption) > 2200) tkErr('Caption maksimal 2200 karakter');
            $pdo->prepare("UPDATE TikTokQcQueue SET caption=?, caption_status='generated', last_error=NULL, updatedAt=NOW() WHERE id=?")
                ->execute([$caption, $id]);
            if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $id]);
            tkOk(['item' => tiktokQueueItem($pdo, $id)]);
        }

        if ($action === 'upload-draft') {
            $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
            $caption = trim((string)($body['caption'] ?? ''));
            if (!$id) tkErr('id wajib diisi');
            if ($caption !== '') {
                if (mb_strlen($caption) > 2200) tkErr('Caption maksimal 2200 karakter');
                $pdo->prepare("UPDATE TikTokQcQueue SET caption=?, caption_status='generated', last_error=NULL, updatedAt=NOW() WHERE id=?")
                    ->execute([$caption, $id]);
            }
            $item = tiktokUploadDraft($pdo, $id);
            tkOk(['item' => $item]);
        }

        if ($action === 'direct-post') {
            $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
            $caption = trim((string)($body['caption'] ?? ''));
            if (!$id) tkErr('id wajib diisi');
            if ($caption !== '') {
                if (mb_strlen($caption) > 2200) tkErr('Caption maksimal 2200 karakter');
                $pdo->prepare("UPDATE TikTokQcQueue SET caption=?, caption_status='generated', last_error=NULL, updatedAt=NOW() WHERE id=?")
                    ->execute([$caption, $id]);
            }
            $item = tiktokDirectPostPhoto($pdo, $id);
            tkOk(['item' => $item]);
        }

        if ($action === 'publish-status') {
            $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
            if (!$id) tkErr('id wajib diisi');
            $item = tiktokQueueItem($pdo, $id);
            if (!$item) tkErr('Queue tidak ditemukan', 404);
            if (($item['mode'] ?? '') === 'buffer' && !empty($item['publish_id'])) {
                if (empty($body['confirm_api_usage'])) tkErr('Konfirmasi penggunaan API Buffer wajib diisi');
                $sync = tiktokSyncBufferStatuses($pdo, 50, [(string)$item['publish_id']]);
                tkOk(['publish_status' => ['source' => 'buffer', 'sync' => $sync], 'item' => tiktokQueueItem($pdo, $id)]);
            }
            $status = tiktokFetchPublishStatus($pdo, $id);
            tkOk(['publish_status' => $status]);
        }

        if ($action === 'sync-buffer') {
            if (empty($body['confirm_api_usage'])) tkErr('Konfirmasi penggunaan API Buffer wajib diisi');
            $sync = tiktokSyncBufferStatuses($pdo, (int)($body['limit'] ?? 200));
            tkOk(['buffer_sync' => $sync, 'counts' => tiktokQueueCounts($pdo)]);
        }

        if ($action === 'import-existing-qc') {
            $limit = (int)($body['limit'] ?? $_GET['limit'] ?? 500);
            $actor = (string)($jwt['name'] ?? $jwt['username'] ?? 'admin');
            $res = tiktokImportExistingQcPhotos($pdo, $actor, $limit);
            tkOk($res);
        }

        if ($action === 'retry') {
            $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
            if (!$id) tkErr('id wajib diisi');
            $pdo->prepare("UPDATE TikTokQcQueue
                           SET status='queued', mode='draft', publish_id=NULL,
                               buffer_status=NULL, buffer_due_at=NULL, buffer_sent_at=NULL, buffer_external_url=NULL,
                               last_error=NULL, uploadedAt=NULL, skippedAt=NULL, updatedAt=NOW()
                           WHERE id=?")
                ->execute([$id]);
            if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $id]);
            tkOk(['item' => tiktokQueueItem($pdo, $id)]);
        }

        if ($action === 'skip') {
            $id = (int)($body['id'] ?? $_GET['id'] ?? 0);
            if (!$id) tkErr('id wajib diisi');
            $pdo->prepare("UPDATE TikTokQcQueue SET status='skipped', skippedAt=NOW(), updatedAt=NOW() WHERE id=?")
                ->execute([$id]);
            if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $id]);
            tkOk(['item' => tiktokQueueItem($pdo, $id)]);
        }

        tkErr('Action POST tidak dikenal', 404);
    }

    tkErr('Method not allowed', 405);
} catch (Throwable $e) {
    tkErr($e->getMessage(), 500);
}
