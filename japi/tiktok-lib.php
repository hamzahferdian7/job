<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/TikTok/ProductionSpeed.php';

require_once dirname(__DIR__) . '/db.php';

const TIKTOK_OAUTH_FILE = __DIR__ . '/../tiktok-oauth.json';
const TIKTOK_DEFAULT_REDIRECT_URI = 'https://job.barokahcncmadura.my.id/tiktok-callback.php';
const TIKTOK_DEFAULT_PUBLIC_BASE_URL = 'https://job.barokahcncmadura.my.id';

function tiktokConfigDefaults(): array
{
    return [
        'client_key' => '',
        'client_secret' => '',
        'redirect_uri' => TIKTOK_DEFAULT_REDIRECT_URI,
        'public_base_url' => TIKTOK_DEFAULT_PUBLIC_BASE_URL,
        'auto_queue_enabled' => true,
        'auto_direct_enabled' => false,
        'auto_add_music' => true,
        'request_publish_scope' => false,
        'direct_review_approved' => false,
        'default_privacy_level' => '',
    ];
}

function tiktokReadConfig(): array
{
    $cfg = tiktokConfigDefaults();
    if (file_exists(TIKTOK_OAUTH_FILE)) {
        $saved = json_decode((string)file_get_contents(TIKTOK_OAUTH_FILE), true);
        if (is_array($saved)) $cfg = array_merge($cfg, $saved);
    }
    try {
        $pdo = getDB();
        $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key` = 'tiktok_oauth_config' LIMIT 1");
        $stmt->execute();
        $dbRaw = $stmt->fetchColumn();
        $dbCfg = $dbRaw ? json_decode((string)$dbRaw, true) : null;
        if (is_array($dbCfg)) $cfg = array_merge($cfg, $dbCfg);
    } catch (Throwable $e) {
        // File defaults are enough for read-only states.
    }
    if (getenv('TIKTOK_CLIENT_KEY')) $cfg['client_key'] = trim((string)getenv('TIKTOK_CLIENT_KEY'));
    if (getenv('TIKTOK_CLIENT_SECRET')) $cfg['client_secret'] = trim((string)getenv('TIKTOK_CLIENT_SECRET'));
    if (getenv('TIKTOK_REDIRECT_URI')) $cfg['redirect_uri'] = trim((string)getenv('TIKTOK_REDIRECT_URI'));
    return $cfg;
}

function tiktokWriteConfig(array $input): array
{
    $current = tiktokReadConfig();
    $allowed = [
        'client_key', 'client_secret', 'redirect_uri', 'public_base_url',
        'default_privacy_level',
    ];
    foreach ($allowed as $key) {
        if (array_key_exists($key, $input)) {
            $val = trim((string)$input[$key]);
            if ($key === 'client_secret' && $val === '') continue;
            $current[$key] = $val;
        }
    }
    foreach (['auto_queue_enabled', 'auto_direct_enabled', 'auto_add_music', 'request_publish_scope', 'direct_review_approved'] as $key) {
        if (array_key_exists($key, $input)) {
            $bool = filter_var($input[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $current[$key] = $bool === null ? false : $bool;
        }
    }
    if (empty($current['redirect_uri'])) $current['redirect_uri'] = TIKTOK_DEFAULT_REDIRECT_URI;
    if (empty($current['public_base_url'])) $current['public_base_url'] = TIKTOK_DEFAULT_PUBLIC_BASE_URL;

    $pdo = getDB();
    $json = json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt)
                   VALUES ('tiktok_oauth_config', ?, NOW(), NOW())
                   ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()")
        ->execute([$json]);

    $publicFile = $current;
    $publicFile['client_secret'] = '';
    $publicFile['client_secret_configured'] = trim((string)($current['client_secret'] ?? '')) !== '';
    @file_put_contents(TIKTOK_OAUTH_FILE, json_encode($publicFile, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return $current;
}

function tiktokPublicConfig(array $cfg): array
{
    $out = $cfg;
    $out['client_secret'] = '';
    $out['client_secret_configured'] = trim((string)($cfg['client_secret'] ?? '')) !== '';
    return $out;
}

function tiktokPublicBaseUrl(): string
{
    $cfg = tiktokReadConfig();
    $base = trim((string)($cfg['public_base_url'] ?? ''));
    if ($base === '' && file_exists(SETTINGS_FILE)) {
        $wa = json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: [];
        $base = trim((string)($wa['base_url'] ?? ''));
    }
    if (!preg_match('#^https://#i', $base)) $base = TIKTOK_DEFAULT_PUBLIC_BASE_URL;
    return rtrim($base, '/');
}

function tiktokEnsureTables(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS TikTokAccounts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        open_id VARCHAR(160) NOT NULL,
        display_name VARCHAR(190) NULL,
        avatar_url TEXT NULL,
        scope TEXT NULL,
        access_token TEXT NOT NULL,
        refresh_token TEXT NULL,
        expires_at DATETIME NULL,
        refresh_expires_at DATETIME NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_tiktok_open_id (open_id),
        KEY idx_tiktok_active (is_active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS TikTokQcQueue (
        id INT AUTO_INCREMENT PRIMARY KEY,
        job_id INT NOT NULL,
        photo_path VARCHAR(500) NOT NULL,
        photo_url VARCHAR(700) NOT NULL,
        caption TEXT NULL,
        caption_status ENUM('pending','generated','failed') NOT NULL DEFAULT 'pending',
        status ENUM('queued','uploaded','failed','skipped') NOT NULL DEFAULT 'queued',
        mode ENUM('draft','direct','buffer') NOT NULL DEFAULT 'draft',
        publish_id VARCHAR(220) NULL,
        last_error TEXT NULL,
        attempts INT NOT NULL DEFAULT 0,
        created_by VARCHAR(120) NULL,
        queuedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        uploadedAt DATETIME NULL,
        skippedAt DATETIME NULL,
        createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_tiktok_qc_job (job_id),
        KEY idx_tiktok_qc_status (status),
        KEY idx_tiktok_qc_updated (updatedAt)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    try {
        $cols = [];
        $stmt = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                             WHERE TABLE_SCHEMA = DATABASE()
                               AND TABLE_NAME = 'TikTokQcQueue'");
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $col) $cols[(string)$col] = true;
        if (empty($cols['buffer_status'])) {
            $pdo->exec("ALTER TABLE TikTokQcQueue
                        ADD COLUMN buffer_status VARCHAR(40) NULL AFTER publish_id");
        }
        if (empty($cols['buffer_due_at'])) {
            $pdo->exec("ALTER TABLE TikTokQcQueue
                        ADD COLUMN buffer_due_at DATETIME NULL AFTER buffer_status");
        }
        if (empty($cols['buffer_sent_at'])) {
            $pdo->exec("ALTER TABLE TikTokQcQueue
                        ADD COLUMN buffer_sent_at DATETIME NULL AFTER buffer_due_at");
        }
        if (empty($cols['buffer_external_url'])) {
            $pdo->exec("ALTER TABLE TikTokQcQueue
                        ADD COLUMN buffer_external_url TEXT NULL AFTER buffer_sent_at");
        }
    } catch (Throwable $e) {
        // Existing installs can continue; Buffer metadata is best-effort.
    }

    try {
        $stmt = $pdo->query("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
                             WHERE TABLE_SCHEMA = DATABASE()
                               AND TABLE_NAME = 'TikTokQcQueue'
                               AND COLUMN_NAME = 'mode'
                             LIMIT 1");
        $type = (string)$stmt->fetchColumn();
        if ($type !== '' && strpos($type, "'buffer'") === false) {
            $pdo->exec("ALTER TABLE TikTokQcQueue
                        MODIFY mode ENUM('draft','direct','buffer') NOT NULL DEFAULT 'draft'");
        }
    } catch (Throwable $e) {
        // Older installs can still use draft/direct; Buffer marking will surface DB errors if needed.
    }
}

function tiktokHttpJson(string $url, array $payload, array $headers = [], int $timeout = 35): array
{
    return tiktokHttpJsonBody($url, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $headers, $timeout);
}

function tiktokHttpJsonBody(string $url, string $jsonBody = '{}', array $headers = [], int $timeout = 35): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $jsonBody !== '' ? $jsonBody : '{}',
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json; charset=UTF-8'], $headers),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['ok' => !$err && $code >= 200 && $code < 300, 'code' => $code, 'error' => $err, 'body' => $resp, 'json' => json_decode((string)$resp, true)];
}

function tiktokHttpForm(string $url, array $payload, int $timeout = 35): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Cache-Control: no-cache'],
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['ok' => !$err && $code >= 200 && $code < 300, 'code' => $code, 'error' => $err, 'body' => $resp, 'json' => json_decode((string)$resp, true)];
}

function tiktokUpsertToken(PDO $pdo, array $token): array
{
    tiktokEnsureTables($pdo);
    $openId = trim((string)($token['open_id'] ?? ''));
    if ($openId === '') throw new RuntimeException('TikTok tidak mengembalikan open_id');
    $accessToken = trim((string)($token['access_token'] ?? ''));
    if ($accessToken === '') throw new RuntimeException('TikTok tidak mengembalikan access_token');

    $expiresAt = date('Y-m-d H:i:s', time() + max(60, (int)($token['expires_in'] ?? 86400)) - 60);
    $refreshExpiresAt = date('Y-m-d H:i:s', time() + max(60, (int)($token['refresh_expires_in'] ?? 31536000)) - 60);

    $pdo->prepare("UPDATE TikTokAccounts SET is_active=0")->execute();
    $pdo->prepare("INSERT INTO TikTokAccounts
        (open_id, display_name, avatar_url, scope, access_token, refresh_token, expires_at, refresh_expires_at, is_active, createdAt, updatedAt)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(), NOW())
        ON DUPLICATE KEY UPDATE
          display_name=VALUES(display_name), avatar_url=VALUES(avatar_url), scope=VALUES(scope),
          access_token=VALUES(access_token), refresh_token=VALUES(refresh_token),
          expires_at=VALUES(expires_at), refresh_expires_at=VALUES(refresh_expires_at),
          is_active=1, updatedAt=NOW()")
        ->execute([
            $openId,
            trim((string)($token['display_name'] ?? '')) ?: null,
            trim((string)($token['avatar_url'] ?? '')) ?: null,
            trim((string)($token['scope'] ?? '')),
            $accessToken,
            trim((string)($token['refresh_token'] ?? '')) ?: null,
            $expiresAt,
            $refreshExpiresAt,
        ]);
    return tiktokActiveAccount($pdo) ?: [];
}

function tiktokActiveAccount(PDO $pdo): ?array
{
    tiktokEnsureTables($pdo);
    $row = $pdo->query("SELECT * FROM TikTokAccounts WHERE is_active=1 ORDER BY updatedAt DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function tiktokPublicAccount(?array $acct): ?array
{
    if (!$acct) return null;
    $scope = array_filter(array_map('trim', explode(',', (string)($acct['scope'] ?? ''))));
    return [
        'id' => (int)$acct['id'],
        'open_id' => $acct['open_id'],
        'display_name' => $acct['display_name'] ?: '',
        'avatar_url' => $acct['avatar_url'] ?: '',
        'scope' => $scope,
        'has_video_upload' => in_array('video.upload', $scope, true),
        'has_video_publish' => in_array('video.publish', $scope, true),
        'expires_at' => $acct['expires_at'],
        'refresh_expires_at' => $acct['refresh_expires_at'],
    ];
}

function tiktokRefreshAccount(PDO $pdo, array $acct): array
{
    $cfg = tiktokReadConfig();
    if (empty($cfg['client_key']) || empty($cfg['client_secret'])) throw new RuntimeException('Client key/secret TikTok belum disimpan');
    if (empty($acct['refresh_token'])) throw new RuntimeException('Refresh token TikTok tidak tersedia');

    if (!empty($acct['expires_at']) && strtotime((string)$acct['expires_at']) > time() + 300) {
        return $acct;
    }

    $res = tiktokHttpForm('https://open.tiktokapis.com/v2/oauth/token/', [
        'client_key' => $cfg['client_key'],
        'client_secret' => $cfg['client_secret'],
        'grant_type' => 'refresh_token',
        'refresh_token' => $acct['refresh_token'],
    ]);
    if (!$res['ok'] || !is_array($res['json'])) {
        $msg = $res['json']['error_description'] ?? $res['json']['error'] ?? $res['error'] ?: ('HTTP ' . $res['code']);
        throw new RuntimeException('Gagal refresh token TikTok: ' . $msg);
    }
    return tiktokUpsertToken($pdo, $res['json']);
}

function tiktokJobTotalM2(array $job): float
{
    $raw = $job['ukuran_items'] ?? '';
    $data = is_array($raw) ? $raw : (json_decode((string)$raw, true) ?: []);
    $items = $data['items'] ?? (array_is_list($data) ? $data : []);
    $total = 0.0;
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $p = (float)str_replace(',', '.', (string)($it['panjang'] ?? $it['p'] ?? $it['length'] ?? 0));
        $t = (float)str_replace(',', '.', (string)($it['tinggi'] ?? $it['lebar'] ?? $it['l'] ?? $it['height'] ?? 0));
        $q = (int)((float)str_replace(',', '.', (string)($it['qty'] ?? $it['jumlah'] ?? $it['quantity'] ?? 1)));
        if ($p > 0 && $t > 0) $total += ($p * $t * max(1, $q)) / 10000;
    }
    return round($total, 2);
}

function tiktokMaterialText(array $job): string
{
    $material = trim((string)($job['material_type'] ?? ''));
    return $material ?: 'material plat';
}

function tiktokFallbackCaption(array $job, array $speedMetadata = []): string
{
    $m2 = number_format(tiktokJobTotalM2($job), 2, ',', '.');
    $material = tiktokMaterialText($job);
    $speedLead = $speedMetadata ? TikTokProductionSpeed::captionLead($speedMetadata) : '';
    if ($speedLead !== '') $speedLead .= "\n\n";
    return $speedLead
        . "Hasil laser cutting luas {$m2} m2, material {$material}.\n"
        . "Butuh cutting custom yang rapi dan presisi? Hubungi Barokah CNC Madura.\n\n"
        . "#lasercutting #pamekasan #barokahcncmadura #platcutting #ornament";
}

function tiktokCleanPostText(string $text, int $maxLen): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/[^\P{C}\n\t]/u', '', $text) ?? $text;
    $text = preg_replace("/[ \t]+\n/u", "\n", $text) ?? $text;
    $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;
    $text = trim($text);
    if ($text === '') return '';
    return mb_substr($text, 0, $maxLen);
}

function tiktokPhotoPostInfo(string $caption): array
{
    $description = tiktokCleanPostText($caption, 3900);
    if ($description === '') $description = 'Hasil laser cutting Barokah CNC Madura.';

    return [
        // TikTok limits photo title to 90 UTF-16 runes; keep it short and single-line.
        'title' => 'Hasil Laser Cutting Barokah CNC',
        'description' => $description,
    ];
}

function tiktokPhotoDirectPostInfo(string $caption, array $creatorInfo, array $cfg): array
{
    $postInfo = tiktokPhotoPostInfo($caption);
    $privacyOptions = array_values(array_filter(array_map('strval', (array)($creatorInfo['privacy_level_options'] ?? []))));
    $preferred = trim((string)($cfg['default_privacy_level'] ?? ''));
    $reviewApproved = !empty($cfg['direct_review_approved']);
    if ($preferred !== '' && in_array($preferred, $privacyOptions, true)) {
        $privacy = $preferred;
    } elseif ($reviewApproved && in_array('PUBLIC_TO_EVERYONE', $privacyOptions, true)) {
        $privacy = 'PUBLIC_TO_EVERYONE';
    } elseif (in_array('SELF_ONLY', $privacyOptions, true)) {
        $privacy = 'SELF_ONLY';
    } else {
        $privacy = $privacyOptions[0] ?? 'SELF_ONLY';
    }

    $postInfo['privacy_level'] = $privacy;
    $postInfo['disable_comment'] = false;
    $postInfo['auto_add_music'] = !empty($cfg['auto_add_music']);
    $postInfo['brand_content_toggle'] = false;
    $postInfo['brand_organic_toggle'] = true;
    return $postInfo;
}

function tiktokApiErrorMessage(array $res): string
{
    $err = is_array($res['json']['error'] ?? null) ? $res['json']['error'] : [];
    $code = trim((string)($err['code'] ?? $res['json']['code'] ?? ''));
    $msg = trim((string)($err['message'] ?? $res['json']['error_description'] ?? $res['error'] ?? ''));
    if ($msg === '') $msg = 'HTTP ' . (int)($res['code'] ?? 0);
    $logId = trim((string)($err['log_id'] ?? $err['logid'] ?? $res['json']['log_id'] ?? ''));
    $out = $code && $code !== 'ok' ? "{$code}: {$msg}" : $msg;
    if ($logId !== '') $out .= " (log_id: {$logId})";
    return $out;
}

function tiktokCreatorInfo(PDO $pdo, ?array $acct = null): array
{
    $acct = $acct ?: tiktokActiveAccount($pdo);
    if (!$acct) throw new RuntimeException('Akun TikTok belum terhubung');
    $acct = tiktokRefreshAccount($pdo, $acct);
    $res = tiktokHttpJsonBody('https://open.tiktokapis.com/v2/post/publish/creator_info/query/', '{}', [
        'Authorization: Bearer ' . $acct['access_token'],
    ]);
    $errCode = $res['json']['error']['code'] ?? '';
    if (!$res['ok'] || $errCode !== 'ok' || !is_array($res['json']['data'] ?? null)) {
        throw new RuntimeException(tiktokApiErrorMessage($res));
    }
    return $res['json']['data'];
}

function tiktokGenerateCaption(PDO $pdo, array $job, string $photoUrl = '', ?string $finishedAt = null): array
{
    // Jangan pakai AI bebas untuk bahan; caption harus persis mengikuti material di nota job.
    $speedMetadata = TikTokProductionSpeed::resolve(
        $pdo,
        (int)($job['job_id'] ?? $job['id'] ?? 0),
        tiktokJobTotalM2($job),
        $finishedAt ?: date('Y-m-d H:i:s')
    );
    return ['caption' => tiktokFallbackCaption($job, $speedMetadata), 'status' => 'generated', 'error' => null];
}

function tiktokQueueQcPhoto(PDO $pdo, int $jobId, string $photoRelPath, string $actor = ''): array
{
    tiktokEnsureTables($pdo);
    $cfg = tiktokReadConfig();
    if (empty($cfg['auto_queue_enabled'])) {
        return ['queued' => false, 'reason' => 'auto_queue_disabled'];
    }

    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? LIMIT 1");
    $stmt->execute([$jobId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) throw new RuntimeException('Job tidak ditemukan untuk queue TikTok');

    $photoPath = '/' . ltrim($photoRelPath, '/');
    $photoUrl = tiktokPublicBaseUrl() . $photoPath;
    $cap = tiktokGenerateCaption($pdo, $job, $photoUrl);

    $pdo->prepare("INSERT INTO TikTokQcQueue
        (job_id, photo_path, photo_url, caption, caption_status, status, mode, publish_id, last_error, attempts, created_by, queuedAt, createdAt, updatedAt)
        VALUES (?, ?, ?, ?, ?, 'queued', 'draft', NULL, ?, 0, ?, NOW(), NOW(), NOW())
        ON DUPLICATE KEY UPDATE
          photo_path=VALUES(photo_path), photo_url=VALUES(photo_url), caption=VALUES(caption),
          caption_status=VALUES(caption_status), status='queued', mode='draft', publish_id=NULL,
          buffer_status=NULL, buffer_due_at=NULL, buffer_sent_at=NULL, buffer_external_url=NULL,
          last_error=VALUES(last_error), attempts=0, created_by=VALUES(created_by),
          queuedAt=NOW(), uploadedAt=NULL, skippedAt=NULL, updatedAt=NOW()")
        ->execute([
            $jobId,
            $photoPath,
            $photoUrl,
            $cap['caption'],
            $cap['status'],
            $cap['error'],
            mb_substr($actor, 0, 120),
        ]);

    if (function_exists('notifySSE')) {
        notifySSE('tiktok_queue_changed', ['job_id' => $jobId]);
    }

    $q = $pdo->prepare("SELECT * FROM TikTokQcQueue WHERE job_id = ? LIMIT 1");
    $q->execute([$jobId]);
    return ['queued' => true, 'item' => $q->fetch(PDO::FETCH_ASSOC), 'caption_ai_status' => $cap['status']];
}

function tiktokNormalizeQcPhoto(string $raw): ?array
{
    $raw = trim($raw);
    if ($raw === '') return null;

    if (preg_match('#^https?://#i', $raw)) {
        $path = parse_url($raw, PHP_URL_PATH) ?: $raw;
        $url = $raw;
        $baseHost = parse_url(tiktokPublicBaseUrl(), PHP_URL_HOST);
        $urlHost = parse_url($raw, PHP_URL_HOST);
        if ($baseHost && $urlHost && strcasecmp($baseHost, $urlHost) !== 0 && str_starts_with($path, '/designs/')) {
            $url = tiktokPublicBaseUrl() . $path;
        }
    } else {
        $path = '/' . ltrim($raw, '/');
        $url = tiktokPublicBaseUrl() . $path;
    }

    if (!preg_match('#^https://#i', $url)) {
        $path = '/' . ltrim(parse_url($url, PHP_URL_PATH) ?: $path, '/');
        $url = tiktokPublicBaseUrl() . $path;
    }

    return ['path' => $path, 'url' => $url];
}

function tiktokQcPhotoExistsLocally(string $photoPath): bool
{
    $path = parse_url($photoPath, PHP_URL_PATH) ?: $photoPath;
    if ($path === '' || !str_starts_with($path, '/designs/')) return false;
    $local = dirname(__DIR__) . '/' . ltrim($path, '/');
    return is_file($local);
}

function tiktokLocalPathFromPublicPath(string $photoPath): string
{
    $path = parse_url($photoPath, PHP_URL_PATH) ?: $photoPath;
    if ($path === '' || !str_starts_with($path, '/designs/')) {
        throw new RuntimeException('Path foto TikTok tidak valid');
    }
    $local = dirname(__DIR__) . '/' . ltrim($path, '/');
    if (!is_file($local)) throw new RuntimeException('File foto TikTok tidak ditemukan');
    return $local;
}

function tiktokEnsureUploadablePhoto(PDO $pdo, array $item): array
{
    $path = (string)($item['photo_path'] ?? '');
    $url = (string)($item['photo_url'] ?? '');
    $local = tiktokLocalPathFromPublicPath($path);
    $info = @getimagesize($local);
    if (!$info || empty($info[0]) || empty($info[1])) {
        throw new RuntimeException('File foto TikTok tidak bisa dibaca');
    }

    $width = (int)$info[0];
    $height = (int)$info[1];
    $mime = strtolower((string)($info['mime'] ?? ''));
    $allowedMime = in_array($mime, ['image/jpeg', 'image/webp'], true);
    if ($width <= 1080 && $height <= 1080 && $allowedMime) {
        return ['path' => $path, 'url' => $url, 'width' => $width, 'height' => $height, 'converted' => false];
    }

    if (!function_exists('imagecreatetruecolor')) {
        throw new RuntimeException('GD PHP belum aktif untuk resize foto TikTok');
    }

    if ($mime === 'image/jpeg') {
        $src = @imagecreatefromjpeg($local);
    } elseif ($mime === 'image/png') {
        $src = @imagecreatefrompng($local);
    } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
        $src = @imagecreatefromwebp($local);
    } else {
        $src = false;
    }
    if (!$src) throw new RuntimeException('Format foto TikTok tidak didukung untuk resize');

    $scale = min(1080 / max(1, $width), 1080 / max(1, $height), 1);
    $newW = max(1, (int)floor($width * $scale));
    $newH = max(1, (int)floor($height * $scale));
    $dst = imagecreatetruecolor($newW, $newH);
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $width, $height);

    $outDir = dirname(__DIR__) . '/designs/qc-photos/tiktok';
    if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
        imagedestroy($src);
        imagedestroy($dst);
        throw new RuntimeException('Gagal membuat folder resize TikTok');
    }

    $base = pathinfo($local, PATHINFO_FILENAME);
    $outFile = $outDir . '/' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) . '-1080.jpg';
    if (is_file($outFile) && !is_writable($outFile)) {
        @unlink($outFile);
    }
    if (is_file($outFile) && !is_writable($outFile)) {
        $outFile = $outDir . '/' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) . '-' . time() . '-1080.jpg';
    }
    if (!imagejpeg($dst, $outFile, 86)) {
        imagedestroy($src);
        imagedestroy($dst);
        throw new RuntimeException('Gagal menyimpan foto resize TikTok');
    }
    imagedestroy($src);
    imagedestroy($dst);

    $newPath = '/designs/qc-photos/tiktok/' . basename($outFile);
    $newUrl = tiktokPublicBaseUrl() . $newPath;
    if ((int)($item['id'] ?? 0) > 0) {
        $pdo->prepare("UPDATE TikTokQcQueue SET photo_path=?, photo_url=?, updatedAt=NOW() WHERE id=?")
            ->execute([$newPath, $newUrl, (int)$item['id']]);
    }
    return ['path' => $newPath, 'url' => $newUrl, 'width' => $newW, 'height' => $newH, 'converted' => true];
}

function tiktokExistingQcStats(PDO $pdo): array
{
    tiktokEnsureTables($pdo);
    $total = (int)$pdo->query("SELECT COUNT(*) FROM JobDetails
        WHERE foto_qc IS NOT NULL AND TRIM(foto_qc) <> '' AND status <> 'DELETE'")->fetchColumn();
    $queued = (int)$pdo->query("SELECT COUNT(*) FROM JobDetails j
        INNER JOIN TikTokQcQueue q ON q.job_id = j.id
        WHERE j.foto_qc IS NOT NULL AND TRIM(j.foto_qc) <> '' AND j.status <> 'DELETE'")->fetchColumn();
    return [
        'with_qc' => $total,
        'queued' => $queued,
        'missing_queue' => max(0, $total - $queued),
    ];
}

function tiktokImportExistingQcPhotos(PDO $pdo, string $actor = '', int $limit = 500): array
{
    tiktokEnsureTables($pdo);
    $limit = max(1, min(1000, $limit));
    $sql = "SELECT j.*
            FROM JobDetails j
            LEFT JOIN TikTokQcQueue q ON q.job_id = j.id
            WHERE j.foto_qc IS NOT NULL
              AND TRIM(j.foto_qc) <> ''
              AND j.status <> 'DELETE'
              AND q.id IS NULL
            ORDER BY j.updatedAt DESC
            LIMIT {$limit}";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $insert = $pdo->prepare("INSERT INTO TikTokQcQueue
        (job_id, photo_path, photo_url, caption, caption_status, status, mode, publish_id, last_error, attempts, created_by, queuedAt, createdAt, updatedAt)
        VALUES (?, ?, ?, ?, 'failed', 'queued', 'draft', NULL, NULL, 0, ?, ?, NOW(), ?)");

    $imported = 0;
    $skippedMissing = 0;
    $skippedInvalid = 0;
    $items = [];
    foreach ($rows as $job) {
        $photo = tiktokNormalizeQcPhoto((string)($job['foto_qc'] ?? ''));
        if (!$photo) {
            $skippedInvalid++;
            continue;
        }
        if (!tiktokQcPhotoExistsLocally($photo['path'])) {
            $skippedMissing++;
            continue;
        }

        $queuedAt = $job['updatedAt'] ?: date('Y-m-d H:i:s');
        $speedMetadata = TikTokProductionSpeed::resolve(
            $pdo,
            (int)$job['id'],
            tiktokJobTotalM2($job),
            (string)$queuedAt
        );
        $caption = tiktokFallbackCaption($job, $speedMetadata);
        $insert->execute([
            (int)$job['id'],
            $photo['path'],
            $photo['url'],
            $caption,
            mb_substr($actor, 0, 120),
            $queuedAt,
            $queuedAt,
        ]);
        $imported++;
        $items[] = [
            'job_id' => (int)$job['id'],
            'order_number' => $job['order_number'] ?? '',
            'photo_url' => $photo['url'],
        ];
    }

    if ($imported > 0 && function_exists('notifySSE')) {
        notifySSE('tiktok_queue_changed', ['imported' => $imported]);
    }

    return [
        'imported' => $imported,
        'checked' => count($rows),
        'skipped_missing_file' => $skippedMissing,
        'skipped_invalid_photo' => $skippedInvalid,
        'items' => $items,
        'stats' => tiktokExistingQcStats($pdo),
        'counts' => tiktokQueueCounts($pdo),
    ];
}

function tiktokQueueCounts(PDO $pdo): array
{
    tiktokEnsureTables($pdo);
    tiktokFinalizeDueBufferPosts($pdo);
    $rows = $pdo->query("SELECT status,
                                COUNT(DISTINCT CASE
                                  WHEN mode='buffer' AND publish_id IS NOT NULL AND TRIM(publish_id) <> ''
                                    THEN CONCAT('buffer:', publish_id)
                                  ELSE CONCAT('row:', id)
                                END) cnt
                         FROM TikTokQcQueue
                         GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
    $out = ['queued' => 0, 'uploaded' => 0, 'failed' => 0, 'skipped' => 0];
    foreach ($rows as $r) $out[$r['status']] = (int)$r['cnt'];
    return $out;
}

function tiktokFinalizeDueBufferPosts(PDO $pdo, int $graceMinutes = 10): array
{
    tiktokEnsureTables($pdo);
    $graceMinutes = max(1, min(180, $graceMinutes));
    $cutoff = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))
        ->modify('-' . $graceMinutes . ' minutes')
        ->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare("UPDATE TikTokQcQueue
                           SET status='uploaded',
                               buffer_status='sent',
                               uploadedAt=COALESCE(buffer_sent_at, buffer_due_at, NOW()),
                               buffer_sent_at=COALESCE(buffer_sent_at, buffer_due_at, NOW()),
                               last_error=NULL,
                               skippedAt=NULL,
                               updatedAt=NOW()
                           WHERE mode='buffer'
                             AND status='queued'
                             AND buffer_due_at IS NOT NULL
                             AND buffer_due_at <= ?");
    $stmt->execute([$cutoff]);
    $changed = $stmt->rowCount();
    if ($changed > 0 && function_exists('notifySSE')) {
        notifySSE('tiktok_queue_changed', ['source' => 'buffer_local_due', 'changed' => $changed]);
    }
    return ['changed' => $changed, 'cutoff' => $cutoff, 'grace_minutes' => $graceMinutes];
}

function tiktokBufferSyncConfig(PDO $pdo): array
{
    $cfg = [
        'api_key' => '',
        'public_base_url' => TIKTOK_DEFAULT_PUBLIC_BASE_URL,
    ];
    try {
        $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key` = 'buffer_publish_config' LIMIT 1");
        $stmt->execute();
        $saved = json_decode((string)$stmt->fetchColumn(), true);
        if (is_array($saved)) $cfg = array_merge($cfg, $saved);
    } catch (Throwable $e) {
        // A missing Buffer config just disables sync.
    }

    $fn = $GLOBALS['jobCfg'] ?? null;
    $envKey = getenv('BUFFER_API_KEY');
    if ($envKey !== false && trim((string)$envKey) !== '') {
        $cfg['api_key'] = trim((string)$envKey);
    } elseif (is_callable($fn)) {
        $cfgKey = trim((string)$fn('BUFFER_API_KEY', ''));
        if ($cfgKey !== '') $cfg['api_key'] = $cfgKey;
    }

    return $cfg;
}

function tiktokBufferGraphql(PDO $pdo, string $query, array $variables = []): array
{
    $cfg = tiktokBufferSyncConfig($pdo);
    $apiKey = trim((string)($cfg['api_key'] ?? ''));
    if ($apiKey === '') throw new RuntimeException('API key Buffer belum disimpan');

    $payload = ['query' => $query];
    if ($variables) $payload['variables'] = $variables;

    $ch = curl_init('https://api.buffer.com');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    $json = json_decode((string)$resp, true);
    if ($err) throw new RuntimeException('Gagal koneksi Buffer: ' . $err);
    if ($code < 200 || $code >= 300) {
        $msg = $json['errors'][0]['message'] ?? $json['error_description'] ?? $json['error'] ?? ('HTTP ' . $code);
        throw new RuntimeException('Buffer API gagal: ' . $msg);
    }
    if (!is_array($json)) throw new RuntimeException('Response Buffer tidak valid');
    if (!empty($json['errors']) && is_array($json['errors'])) {
        $messages = array_map(static fn($e) => (string)($e['message'] ?? 'GraphQL error'), $json['errors']);
        throw new RuntimeException('Buffer API: ' . implode('; ', $messages));
    }
    return (array)($json['data'] ?? []);
}

function tiktokBufferPublishIds(string $publishId): array
{
    $ids = preg_split('/[\s,;]+/', trim($publishId)) ?: [];
    $out = [];
    foreach ($ids as $id) {
        $id = trim((string)$id);
        if ($id !== '') $out[] = $id;
    }
    return array_values(array_unique($out));
}

function tiktokBufferFetchPost(PDO $pdo, string $postId): ?array
{
    $data = tiktokBufferGraphql($pdo, 'query BufferPost($id: PostId!) {
      post(input: { id: $id }) {
        id
        status
        dueAt
        sentAt
        channelId
        channelService
        shareMode
        externalLink
        error {
          message
        }
      }
    }', ['id' => $postId]);
    return is_array($data['post'] ?? null) ? (array)$data['post'] : null;
}

function tiktokBufferTrackedPost(array $posts): ?array
{
    foreach ($posts as $post) {
        if (strtolower((string)($post['channelService'] ?? '')) === 'tiktok') return (array)$post;
    }
    return $posts ? (array)$posts[0] : null;
}

function tiktokBufferIsoToSql($raw): ?string
{
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    try {
        return (new DateTimeImmutable($raw))
            ->setTimezone(new DateTimeZone('Asia/Jakarta'))
            ->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return null;
    }
}

function tiktokSyncBufferStatuses(PDO $pdo, int $limit = 200, array $onlyPublishIds = []): array
{
    tiktokEnsureTables($pdo);
    $cfg = tiktokBufferSyncConfig($pdo);
    if (trim((string)($cfg['api_key'] ?? '')) === '') {
        return ['checked' => 0, 'changed' => 0, 'skipped' => 'buffer_api_key_missing'];
    }

    $publishIds = [];
    if ($onlyPublishIds) {
        foreach ($onlyPublishIds as $publishId) {
            $publishId = trim((string)$publishId);
            if ($publishId !== '') $publishIds[] = $publishId;
        }
        $publishIds = array_values(array_unique($publishIds));
    } else {
        $limit = max(1, min(500, $limit));
        $rows = $pdo->query("SELECT publish_id
                             FROM TikTokQcQueue
                             WHERE mode='buffer'
                               AND publish_id IS NOT NULL
                               AND TRIM(publish_id) <> ''
                               AND status IN ('queued','uploaded','failed')
                             GROUP BY publish_id
                             ORDER BY MAX(updatedAt) DESC
                             LIMIT {$limit}")->fetchAll(PDO::FETCH_COLUMN);
        $publishIds = array_values(array_filter(array_map('strval', $rows)));
    }

    $checked = 0;
    $changed = 0;
    $sent = 0;
    $queued = 0;
    $failed = 0;
    $errors = [];

    foreach ($publishIds as $publishId) {
        $postIds = tiktokBufferPublishIds($publishId);
        if (!$postIds) continue;
        try {
            $posts = [];
            foreach ($postIds as $postId) {
                $post = tiktokBufferFetchPost($pdo, $postId);
                if ($post) $posts[] = $post;
            }
            $tracked = tiktokBufferTrackedPost($posts);
            if (!$tracked) continue;
            $checked++;
            $bufferStatus = strtolower(trim((string)($tracked['status'] ?? '')));
            $dueAt = tiktokBufferIsoToSql($tracked['dueAt'] ?? null);
            $sentAt = tiktokBufferIsoToSql($tracked['sentAt'] ?? null);
            $externalUrl = trim((string)($tracked['externalLink'] ?? ''));
            if ($bufferStatus === 'sent') {
                $sentAt = $sentAt ?: date('Y-m-d H:i:s');
                $stmt = $pdo->prepare("UPDATE TikTokQcQueue
                                       SET status='uploaded', mode='buffer',
                                           buffer_status='sent', buffer_due_at=?, buffer_sent_at=?,
                                           buffer_external_url=?, last_error=NULL,
                                           uploadedAt=?, skippedAt=NULL, updatedAt=NOW()
                                       WHERE publish_id=? AND mode='buffer'
                                         AND (status <> 'uploaded' OR uploadedAt IS NULL)");
                $stmt->execute([$dueAt, $sentAt, $externalUrl !== '' ? $externalUrl : null, $sentAt, $publishId]);
                $changed += $stmt->rowCount();
                $sent++;
            } elseif ($bufferStatus === 'error') {
                $err = $tracked['error'] ?? null;
                $msg = is_array($err) ? trim((string)($err['message'] ?? '')) : '';
                if ($msg === '') $msg = 'Buffer post error';
                $stmt = $pdo->prepare("UPDATE TikTokQcQueue
                                       SET status='failed', mode='buffer',
                                           buffer_status='error', buffer_due_at=?, buffer_sent_at=?,
                                           buffer_external_url=?, last_error=?, uploadedAt=NULL, updatedAt=NOW()
                                       WHERE publish_id=? AND mode='buffer' AND status <> 'failed'");
                $stmt->execute([$dueAt, $sentAt, $externalUrl !== '' ? $externalUrl : null, mb_substr('Buffer: ' . $msg, 0, 2000), $publishId]);
                $changed += $stmt->rowCount();
                $failed++;
            } else {
                if ($bufferStatus === '') $bufferStatus = 'scheduled';
                $stmt = $pdo->prepare("UPDATE TikTokQcQueue
                                       SET status='queued', mode='buffer',
                                           buffer_status=?, buffer_due_at=?, buffer_sent_at=?,
                                           buffer_external_url=?, last_error=NULL,
                                           uploadedAt=NULL, skippedAt=NULL, updatedAt=NOW()
                                       WHERE publish_id=? AND mode='buffer' AND status <> 'queued'");
                $stmt->execute([$bufferStatus, $dueAt, $sentAt, $externalUrl !== '' ? $externalUrl : null, $publishId]);
                $changed += $stmt->rowCount();
                $queued++;
            }
        } catch (Throwable $e) {
            $errors[] = mb_substr($publishId . ': ' . $e->getMessage(), 0, 300);
        }
    }

    if ($changed > 0 && function_exists('notifySSE')) {
        notifySSE('tiktok_queue_changed', ['source' => 'buffer_sync', 'changed' => $changed]);
    }

    return [
        'checked' => $checked,
        'changed' => $changed,
        'sent' => $sent,
        'queued' => $queued,
        'failed' => $failed,
        'errors' => $errors,
    ];
}

function tiktokQueueItem(PDO $pdo, int $id): ?array
{
    tiktokEnsureTables($pdo);
    $stmt = $pdo->prepare("SELECT q.*, j.order_number, j.customer_name, j.customer_address,
                                  j.material_type, j.ukuran_items, j.status AS job_status,
                                  j.desain_referensi, j.foto_approved, j.approved_submission_id,
                                  COALESCE(NULLIF(j.foto_approved, ''), ds.jpg_clean_path, ds.jpg_path) AS story_approved_path
                           FROM TikTokQcQueue q
                           LEFT JOIN JobDetails j ON j.id = q.job_id
                           LEFT JOIN DesignSubmissions ds ON ds.id = j.approved_submission_id
                           WHERE q.id = ? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) $row['total_m2'] = tiktokJobTotalM2($row);
    return $row ?: null;
}

function tiktokUploadDraft(PDO $pdo, int $queueId): array
{
    tiktokEnsureTables($pdo);
    $item = tiktokQueueItem($pdo, $queueId);
    if (!$item) throw new RuntimeException('Queue TikTok tidak ditemukan');
    if ($item['status'] === 'skipped') throw new RuntimeException('Queue ini sudah di-skip');

    $acct = tiktokActiveAccount($pdo);
    if (!$acct) throw new RuntimeException('Akun TikTok belum terhubung');
    $acct = tiktokRefreshAccount($pdo, $acct);
    $scopes = array_filter(array_map('trim', explode(',', (string)($acct['scope'] ?? ''))));
    if (!in_array('video.upload', $scopes, true)) throw new RuntimeException('Akun TikTok belum memberi izin video.upload');

    $caption = trim((string)($item['caption'] ?? ''));
    if ($caption === '') {
        throw new RuntimeException('Caption tidak boleh kosong. Isi caption atau klik Reset Caption dulu.');
    }
    $uploadPhoto = tiktokEnsureUploadablePhoto($pdo, $item);

    $payload = [
        'post_info' => tiktokPhotoPostInfo($caption),
        'source_info' => [
            'source' => 'PULL_FROM_URL',
            'photo_cover_index' => 0,
            'photo_images' => [(string)$uploadPhoto['url']],
        ],
        'post_mode' => 'MEDIA_UPLOAD',
        'media_type' => 'PHOTO',
    ];

    $res = tiktokHttpJson('https://open.tiktokapis.com/v2/post/publish/content/init/', $payload, [
        'Authorization: Bearer ' . $acct['access_token'],
    ]);
    $errCode = $res['json']['error']['code'] ?? '';
    $publishId = $res['json']['data']['publish_id'] ?? '';
    if (!$res['ok'] || $errCode !== 'ok' || !$publishId) {
        $msg = tiktokApiErrorMessage($res);
        $pdo->prepare("UPDATE TikTokQcQueue SET status='failed', attempts=attempts+1, last_error=?, updatedAt=NOW() WHERE id=?")
            ->execute([$msg, $queueId]);
        if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $queueId]);
        throw new RuntimeException($msg);
    }

    $pdo->prepare("UPDATE TikTokQcQueue
                   SET status='uploaded', mode='draft', publish_id=?, last_error=NULL, attempts=attempts+1, uploadedAt=NOW(), updatedAt=NOW()
                   WHERE id=?")
        ->execute([$publishId, $queueId]);
    if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $queueId]);
    return tiktokQueueItem($pdo, $queueId) ?: ['publish_id' => $publishId];
}

function tiktokDirectPostPhoto(PDO $pdo, int $queueId): array
{
    tiktokEnsureTables($pdo);
    $item = tiktokQueueItem($pdo, $queueId);
    if (!$item) throw new RuntimeException('Queue TikTok tidak ditemukan');
    if ($item['status'] === 'skipped') throw new RuntimeException('Queue ini sudah di-skip');

    $acct = tiktokActiveAccount($pdo);
    if (!$acct) throw new RuntimeException('Akun TikTok belum terhubung');
    $acct = tiktokRefreshAccount($pdo, $acct);
    $scopes = array_filter(array_map('trim', explode(',', (string)($acct['scope'] ?? ''))));
    if (!in_array('video.publish', $scopes, true)) {
        throw new RuntimeException('Akun TikTok belum memberi izin video.publish. Reconnect dengan scope video.publish dulu.');
    }

    $caption = trim((string)($item['caption'] ?? ''));
    if ($caption === '') {
        throw new RuntimeException('Caption tidak boleh kosong. Isi caption atau klik Reset Caption dulu.');
    }
    $uploadPhoto = tiktokEnsureUploadablePhoto($pdo, $item);

    $cfg = tiktokReadConfig();
    if (empty($cfg['direct_review_approved'])) {
        throw new RuntimeException('Direct post publik belum aktif karena app TikTok belum lolos review. Gunakan Upload lewat Buffer, atau submit app review dulu.');
    }
    $creatorInfo = tiktokCreatorInfo($pdo, $acct);
    $payload = [
        'post_info' => tiktokPhotoDirectPostInfo($caption, $creatorInfo, $cfg),
        'source_info' => [
            'source' => 'PULL_FROM_URL',
            'photo_cover_index' => 0,
            'photo_images' => [(string)$uploadPhoto['url']],
        ],
        'post_mode' => 'DIRECT_POST',
        'media_type' => 'PHOTO',
    ];

    $res = tiktokHttpJson('https://open.tiktokapis.com/v2/post/publish/content/init/', $payload, [
        'Authorization: Bearer ' . $acct['access_token'],
    ]);
    $errCode = $res['json']['error']['code'] ?? '';
    $publishId = $res['json']['data']['publish_id'] ?? '';
    if (!$res['ok'] || $errCode !== 'ok' || !$publishId) {
        $msg = tiktokApiErrorMessage($res);
        $pdo->prepare("UPDATE TikTokQcQueue SET status='failed', attempts=attempts+1, last_error=?, updatedAt=NOW() WHERE id=?")
            ->execute([$msg, $queueId]);
        if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $queueId]);
        throw new RuntimeException($msg);
    }

    $pdo->prepare("UPDATE TikTokQcQueue
                   SET status='uploaded', mode='direct', publish_id=?, last_error=NULL, attempts=attempts+1, uploadedAt=NOW(), updatedAt=NOW()
                   WHERE id=?")
        ->execute([$publishId, $queueId]);
    if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $queueId]);
    $out = tiktokQueueItem($pdo, $queueId) ?: ['publish_id' => $publishId];
    $out['creator_info'] = $creatorInfo;
    $out['privacy_level'] = $payload['post_info']['privacy_level'] ?? '';
    return $out;
}

function tiktokFetchPublishStatus(PDO $pdo, int $queueId): array
{
    tiktokEnsureTables($pdo);
    $item = tiktokQueueItem($pdo, $queueId);
    if (!$item) throw new RuntimeException('Queue TikTok tidak ditemukan');
    $publishId = trim((string)($item['publish_id'] ?? ''));
    if ($publishId === '') throw new RuntimeException('Publish ID belum tersedia');

    $acct = tiktokActiveAccount($pdo);
    if (!$acct) throw new RuntimeException('Akun TikTok belum terhubung');
    $acct = tiktokRefreshAccount($pdo, $acct);
    $res = tiktokHttpJson('https://open.tiktokapis.com/v2/post/publish/status/fetch/', [
        'publish_id' => $publishId,
    ], [
        'Authorization: Bearer ' . $acct['access_token'],
    ]);
    $errCode = $res['json']['error']['code'] ?? '';
    if (!$res['ok'] || $errCode !== 'ok') {
        throw new RuntimeException(tiktokApiErrorMessage($res));
    }
    $data = is_array($res['json']['data'] ?? null) ? $res['json']['data'] : [];
    $status = strtoupper((string)($data['status'] ?? ''));
    $failReason = trim((string)($data['fail_reason'] ?? ''));
    if ($status === 'FAILED') {
        $msg = $failReason !== '' ? $failReason : 'TikTok processing failed';
        $pdo->prepare("UPDATE TikTokQcQueue SET status='failed', last_error=?, updatedAt=NOW() WHERE id=?")
            ->execute([$msg, $queueId]);
        if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $queueId]);
    }
    return $data;
}
