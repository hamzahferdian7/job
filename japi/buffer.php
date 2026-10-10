<?php
declare(strict_types=1);

/**
 * Buffer Publish API integration.
 *
 * GET  /japi/buffer.php?action=status       -> config, organizations, channels
 * POST /japi/buffer.php action=config       -> save config
 * POST /japi/buffer.php action=create-post  -> create posts for selected channels
 * POST /japi/buffer.php action=upload-audio -> upload TikTok music audio
 * POST /japi/buffer.php action=delete-audio -> delete TikTok music audio
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';
require_once __DIR__ . '/tiktok-lib.php';
require_once dirname(__DIR__) . '/design-image-lib.php';
require_once dirname(__DIR__) . '/app/TikTok/StoryMedia.php';
require_once dirname(__DIR__) . '/app/TikTok/DrawingFrame.php';
require_once dirname(__DIR__) . '/app/TikTok/ReferenceFrame.php';

$__bf_direct_entry = isset($_SERVER['SCRIPT_FILENAME']) && realpath((string)$_SERVER['SCRIPT_FILENAME']) === __FILE__;
if ($__bf_direct_entry) {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
}

const BUFFER_SETTINGS_KEY = 'buffer_publish_config';
const BUFFER_CHANNEL_CACHE_KEY = 'buffer_publish_channel_cache';
const BUFFER_API_ENDPOINT = 'https://api.buffer.com';
const BUFFER_DEFAULT_PUBLIC_BASE_URL = 'https://job.barokahcncmadura.my.id';
const BUFFER_WATERMARK_DIR = '/designs/qc-photos/watermarked';
const BUFFER_TIKTOK_VIDEO_DIR = '/designs/qc-photos/tiktok-videos';
const BUFFER_TIKTOK_VIDEO_LOGO_WIDTH = 180;
const BUFFER_TIKTOK_VIDEO_LOGO_X = 55;
const BUFFER_TIKTOK_VIDEO_LOGO_Y = 40;
const BUFFER_TIKTOK_VIDEO_BADGE_WIDTH = 395;
const BUFFER_TIKTOK_VIDEO_BADGE_Y = 1535;

function bfErr(string $msg, int $code = 400): void
{
    ob_clean();
    http_response_code($code);
    echo json_encode(['error' => $msg, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function bfOk(array $data = []): void
{
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function bfVerifyJwt(string $token)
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

function bfRequireAdmin(PDO $pdo): array
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) bfErr('Token tidak ada', 401);
    $jwt = bfVerifyJwt($m[1]);
    if (!$jwt) bfErr('Token tidak valid', 401);
    enforceInternetAccess($pdo, $jwt);

    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: explode(',', $perms);
    if (($jwt['role'] ?? '') !== 'ADMIN' && !in_array('job_admin', (array)$perms, true)) {
        bfErr('Hanya admin yang bisa mengakses Buffer', 403);
    }
    return $jwt;
}

function bfCfg(string $key, string $default = ''): string
{
    $fn = $GLOBALS['jobCfg'] ?? null;
    if (is_callable($fn)) return (string)$fn($key, $default);
    $env = getenv($key);
    return ($env !== false && $env !== '') ? (string)$env : $default;
}

function bfDefaultPublicBaseUrl(): string
{
    $env = trim((string)getenv('BUFFER_PUBLIC_BASE_URL'));
    if (preg_match('#^https://#i', $env)) return rtrim($env, '/');

    if (defined('SETTINGS_FILE') && is_file(SETTINGS_FILE)) {
        $wa = json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: [];
        $base = trim((string)($wa['base_url'] ?? ''));
        if (preg_match('#^https://#i', $base)) return rtrim($base, '/');
    }
    return BUFFER_DEFAULT_PUBLIC_BASE_URL;
}

function bfNormalizeChannelIds($value): array
{
    if (is_array($value)) {
        $parts = $value;
    } else {
        $parts = preg_split('/[\s,;]+/', trim((string)$value)) ?: [];
    }
    $ids = [];
    foreach ($parts as $id) {
        $id = trim((string)$id);
        if ($id !== '') $ids[] = $id;
    }
    return array_values(array_unique($ids));
}

function bfAllowedModes(): array
{
    return ['addToQueue', 'shareNow', 'shareNext', 'customScheduled'];
}

function bfAllowedMusicModes(): array
{
    return ['addToQueue', 'shareNext', 'shareNow'];
}

function bfDefaults(): array
{
    return [
        'api_key' => '',
        'organization_id' => '',
        'channel_ids' => [],
        'default_mode' => 'shareNow',
        'public_base_url' => bfDefaultPublicBaseUrl(),
        'tiktok_music_video_enabled' => false,
        'tiktok_music_audio_mode' => 'random',
        'tiktok_music_audio_path' => '',
        'tiktok_music_duration' => 8,
        'tiktok_music_video_mode' => 'addToQueue',
    ];
}

function bfBool($value): bool
{
    if (is_bool($value)) return $value;
    if (is_int($value)) return $value !== 0;
    $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $bool ?? false;
}

function bfStoredConfig(PDO $pdo): array
{
    $cfg = bfDefaults();
    $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key` = ? LIMIT 1");
    $stmt->execute([BUFFER_SETTINGS_KEY]);
    $raw = $stmt->fetchColumn();
    $saved = $raw ? json_decode((string)$raw, true) : null;
    if (is_array($saved)) $cfg = array_merge($cfg, $saved);

    $cfg['api_key'] = trim((string)($cfg['api_key'] ?? ''));
    $cfg['organization_id'] = trim((string)($cfg['organization_id'] ?? ''));
    $cfg['channel_ids'] = bfNormalizeChannelIds($cfg['channel_ids'] ?? []);
    if (!in_array((string)($cfg['default_mode'] ?? ''), bfAllowedModes(), true)) $cfg['default_mode'] = 'shareNow';
    $cfg['tiktok_music_video_enabled'] = bfBool($cfg['tiktok_music_video_enabled'] ?? false);
    $audioMode = trim((string)($cfg['tiktok_music_audio_mode'] ?? 'random'));
    if (!in_array($audioMode, ['random', 'fixed'], true)) $audioMode = 'random';
    $cfg['tiktok_music_audio_mode'] = $audioMode;
    $cfg['tiktok_music_audio_path'] = trim((string)($cfg['tiktok_music_audio_path'] ?? ''));
    $cfg['tiktok_music_duration'] = max(4, min(30, (int)($cfg['tiktok_music_duration'] ?? 8)));
    if (!in_array((string)($cfg['tiktok_music_video_mode'] ?? ''), bfAllowedMusicModes(), true)) $cfg['tiktok_music_video_mode'] = 'addToQueue';
    $cfg['public_base_url'] = rtrim(trim((string)($cfg['public_base_url'] ?? bfDefaultPublicBaseUrl())), '/');
    if (!preg_match('#^https://#i', $cfg['public_base_url'])) $cfg['public_base_url'] = bfDefaultPublicBaseUrl();
    return $cfg;
}

function bfReadConfig(PDO $pdo): array
{
    $cfg = bfStoredConfig($pdo);

    $envKey = trim(bfCfg('BUFFER_API_KEY', ''));
    if ($envKey !== '') $cfg['api_key'] = $envKey;

    $envOrg = trim(bfCfg('BUFFER_ORGANIZATION_ID', ''));
    if ($envOrg !== '') $cfg['organization_id'] = $envOrg;

    $envChannels = trim(bfCfg('BUFFER_CHANNEL_IDS', ''));
    if ($envChannels !== '') $cfg['channel_ids'] = bfNormalizeChannelIds($envChannels);

    $envMode = trim(bfCfg('BUFFER_DEFAULT_MODE', ''));
    if (in_array($envMode, bfAllowedModes(), true)) $cfg['default_mode'] = $envMode;

    $envBase = trim(bfCfg('BUFFER_PUBLIC_BASE_URL', ''));
    if (preg_match('#^https://#i', $envBase)) $cfg['public_base_url'] = rtrim($envBase, '/');

    return $cfg;
}

/**
 * Caption: API key hanya boleh dikenali dari tiga karakter awal/akhir;
 * bagian rahasia tetap diganti bintang sebanyak panjang aslinya.
 */
function bfMaskSecret(string $secret, int $visibleEdge = 3): string
{
    $secret = trim($secret);
    $length = mb_strlen($secret);
    if ($length === 0) return '';
    if ($length <= $visibleEdge * 2) return str_repeat('*', $length);

    $hiddenLength = $length - ($visibleEdge * 2);
    return mb_substr($secret, 0, $visibleEdge)
        . str_repeat('*', $hiddenLength)
        . mb_substr($secret, -$visibleEdge);
}

function bfPublicConfig(PDO $pdo): array
{
    $stored = bfStoredConfig($pdo);
    $cfg = bfReadConfig($pdo);
    $out = $cfg;
    $out['api_key'] = '';
    $out['api_key_configured'] = trim((string)$cfg['api_key']) !== '';
    $out['api_key_masked'] = bfMaskSecret((string)$cfg['api_key']);
    $out['api_key_source'] = trim(bfCfg('BUFFER_API_KEY', '')) !== ''
        ? 'env'
        : (trim((string)$stored['api_key']) !== '' ? 'settings' : 'none');
    return $out;
}

function bfWriteConfig(PDO $pdo, array $input): array
{
    $cfg = bfStoredConfig($pdo);

    if (array_key_exists('api_key', $input)) {
        $key = trim((string)$input['api_key']);
        if ($key !== '') $cfg['api_key'] = $key;
    }
    if (!empty($input['clear_api_key'])) $cfg['api_key'] = '';

    if (array_key_exists('organization_id', $input)) {
        $cfg['organization_id'] = trim((string)$input['organization_id']);
    }
    if (array_key_exists('channel_ids', $input)) {
        $cfg['channel_ids'] = bfNormalizeChannelIds($input['channel_ids']);
    }
    if (array_key_exists('default_mode', $input)) {
        $mode = trim((string)$input['default_mode']);
        if (!in_array($mode, bfAllowedModes(), true)) bfErr('Mode Buffer tidak valid');
        $cfg['default_mode'] = $mode;
    }
    if (array_key_exists('public_base_url', $input)) {
        $base = rtrim(trim((string)$input['public_base_url']), '/');
        if ($base !== '' && !preg_match('#^https://#i', $base)) bfErr('Public base URL harus HTTPS');
        $cfg['public_base_url'] = $base ?: bfDefaultPublicBaseUrl();
    }
    if (array_key_exists('tiktok_music_video_enabled', $input)) {
        $cfg['tiktok_music_video_enabled'] = bfBool($input['tiktok_music_video_enabled']);
    }
    if (array_key_exists('tiktok_music_audio_mode', $input)) {
        $audioMode = trim((string)$input['tiktok_music_audio_mode']);
        if (!in_array($audioMode, ['random', 'fixed'], true)) bfErr('Mode audio TikTok tidak valid');
        $cfg['tiktok_music_audio_mode'] = $audioMode;
    }
    if (array_key_exists('tiktok_music_audio_path', $input)) {
        $audioPath = trim((string)$input['tiktok_music_audio_path']);
        $cfg['tiktok_music_audio_path'] = $audioPath !== '' ? bfNormalizeAudioPublicPath($audioPath) : '';
    }
    if (array_key_exists('tiktok_music_duration', $input)) {
        $cfg['tiktok_music_duration'] = max(4, min(30, (int)$input['tiktok_music_duration']));
    }
    if (array_key_exists('tiktok_music_video_mode', $input)) {
        $musicMode = trim((string)$input['tiktok_music_video_mode']);
        if (!in_array($musicMode, bfAllowedMusicModes(), true)) bfErr('Mode TikTok musik tidak valid');
        $cfg['tiktok_music_video_mode'] = $musicMode;
    }

    $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt)
                   VALUES (?, ?, NOW(), NOW())
                   ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()")
        ->execute([BUFFER_SETTINGS_KEY, $json]);
    return bfReadConfig($pdo);
}

function bfGraphql(PDO $pdo, string $query, array $variables = []): array
{
    $apiKey = trim((string)(bfReadConfig($pdo)['api_key'] ?? ''));
    if ($apiKey === '') throw new RuntimeException('API key Buffer belum disimpan');

    $payload = ['query' => $query];
    if ($variables) $payload['variables'] = $variables;

    $ch = curl_init(BUFFER_API_ENDPOINT);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_TIMEOUT => 35,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    $json = json_decode((string)$resp, true);
    if ($err) throw new RuntimeException('Gagal koneksi Buffer: ' . $err);
    if ($code === 401) throw new RuntimeException('API key Buffer tidak valid atau sudah dicabut');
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

function bfFetchOrganizations(PDO $pdo): array
{
    $data = bfGraphql($pdo, 'query BufferOrganizations {
      account {
        id
        email
        name
        timezone
        organizations {
          id
          name
          ownerEmail
        }
      }
    }');
    return (array)($data['account'] ?? []);
}

function bfFetchChannels(PDO $pdo, string $organizationId): array
{
    if ($organizationId === '') return [];
    $data = bfGraphql($pdo, 'query BufferChannels($organizationId: OrganizationId!) {
      channels(input: { organizationId: $organizationId }) {
        id
        name
        displayName
        service
        avatar
        isQueuePaused
        isDisconnected
        isLocked
        externalLink
      }
    }', ['organizationId' => $organizationId]);
    $channels = array_values((array)($data['channels'] ?? []));
    bfWriteChannelCache($pdo, $organizationId, $channels);
    return $channels;
}

function bfReadChannelCache(PDO $pdo, string $organizationId, int $maxAgeSeconds = 86400): array
{
    if ($organizationId === '') return [];
    try {
        $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key` = ? LIMIT 1");
        $stmt->execute([BUFFER_CHANNEL_CACHE_KEY]);
        $raw = $stmt->fetchColumn();
        $cache = $raw ? json_decode((string)$raw, true) : null;
        if (!is_array($cache)) return [];
        if ((string)($cache['organization_id'] ?? '') !== $organizationId) return [];
        $createdAt = (int)($cache['created_at'] ?? 0);
        if ($createdAt <= 0 || time() - $createdAt > $maxAgeSeconds) return [];
        return array_values((array)($cache['channels'] ?? []));
    } catch (Throwable $e) {
        return [];
    }
}

function bfWriteChannelCache(PDO $pdo, string $organizationId, array $channels): void
{
    if ($organizationId === '') return;
    try {
        $json = json_encode([
            'organization_id' => $organizationId,
            'created_at' => time(),
            'channels' => array_values($channels),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt)
                       VALUES (?, ?, NOW(), NOW())
                       ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()")
            ->execute([BUFFER_CHANNEL_CACHE_KEY, $json]);
    } catch (Throwable $e) {
        // Cache is only an API-saving optimization.
    }
}

function bfAudioTracks(): array
{
    $audioDir = dirname(__DIR__) . '/audio';
    $allowedExt = ['mp3', 'ogg', 'wav', 'm4a', 'aac', 'webm'];
    $tracks = [];
    foreach (glob($audioDir . '/*') ?: [] as $file) {
        if (!is_file($file)) continue;
        $name = basename($file);
        if ($name === '' || $name[0] === '.') continue;
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) continue;
        $tracks[] = [
            'url' => '/audio/' . rawurlencode($name),
            'title' => pathinfo($name, PATHINFO_FILENAME),
            'size' => (int)filesize($file),
            'mtime' => (int)filemtime($file),
        ];
    }
    usort($tracks, fn($a, $b) => strnatcasecmp((string)$a['title'], (string)$b['title']));
    return $tracks;
}

/**
 * Caption: folder musik adalah media privat aplikasi yang harus dapat ditulis PHP-FPM.
 * Pesan mode/owner membantu admin membedakan masalah folder dari masalah file upload.
 */
function bfAudioDir(): string
{
    $audioDir = dirname(__DIR__) . '/audio';
    if (!is_dir($audioDir) && !mkdir($audioDir, 02770, true) && !is_dir($audioDir)) {
        throw new RuntimeException('Gagal membuat folder audio');
    }
    clearstatcache(true, $audioDir);
    if (!is_writable($audioDir)) {
        $mode = @fileperms($audioDir);
        $modeText = $mode === false ? 'tidak diketahui' : substr(sprintf('%o', $mode), -4);
        $owner = @fileowner($audioDir);
        $group = @filegroup($audioDir);
        throw new RuntimeException(
            "Folder audio tidak dapat ditulis PHP (mode {$modeText}, uid {$owner}, gid {$group}). "
            . 'Atur group folder ke www-data dan beri izin tulis group.'
        );
    }
    return $audioDir;
}

function bfAllowedAudioExtensions(): array
{
    return ['mp3', 'ogg', 'wav', 'm4a', 'aac', 'webm'];
}

/**
 * Caption: terjemahkan kode upload PHP agar admin tahu apakah file terlalu besar,
 * tidak lengkap, atau gagal di folder sementara sebelum file dipindahkan ke audio/.
 */
function bfUploadErrorMessage(int $error): string
{
    return match ($error) {
        UPLOAD_ERR_INI_SIZE => 'Ukuran audio melewati batas server ' . ini_get('upload_max_filesize'),
        UPLOAD_ERR_FORM_SIZE => 'Ukuran audio melewati batas formulir',
        UPLOAD_ERR_PARTIAL => 'Upload audio terputus sebelum selesai',
        UPLOAD_ERR_NO_FILE => 'File audio wajib dipilih',
        UPLOAD_ERR_NO_TMP_DIR => 'Folder sementara upload belum tersedia di server',
        UPLOAD_ERR_CANT_WRITE => 'Server gagal menulis audio ke folder sementara',
        UPLOAD_ERR_EXTENSION => 'Upload audio dihentikan ekstensi PHP',
        default => 'Upload audio gagal (kode ' . $error . ')',
    };
}

function bfSafeAudioFilename(string $name): string
{
    $name = rawurldecode(basename($name));
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, bfAllowedAudioExtensions(), true)) {
        throw new RuntimeException('Format audio tidak didukung');
    }

    $base = pathinfo($name, PATHINFO_FILENAME);
    $base = preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) ?: 'audio';
    $base = trim($base, '.-_');
    if ($base === '') $base = 'audio';
    return mb_substr($base, 0, 90) . '.' . $ext;
}

function bfNormalizeAudioPublicPath(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    $path = parse_url($raw, PHP_URL_PATH) ?: $raw;
    $name = basename(rawurldecode($path));
    if ($name === '' || $name[0] === '.') throw new RuntimeException('File musik tidak valid');

    $audioDir = realpath(bfAudioDir());
    $local = realpath(bfAudioDir() . '/' . $name);
    if (!$audioDir || !$local || !str_starts_with($local, $audioDir . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('File musik harus berada di folder /audio');
    }
    $ext = strtolower(pathinfo($local, PATHINFO_EXTENSION));
    if (!in_array($ext, bfAllowedAudioExtensions(), true)) {
        throw new RuntimeException('Format musik tidak didukung');
    }
    return '/audio/' . rawurlencode($name);
}

function bfPickAudioPublicPath(array $cfg): string
{
    $tracks = bfAudioTracks();
    if (!$tracks) return '';

    $mode = trim((string)($cfg['tiktok_music_audio_mode'] ?? 'random'));
    $path = trim((string)($cfg['tiktok_music_audio_path'] ?? ''));
    if ($mode === 'fixed' && $path !== '') {
        try {
            return bfNormalizeAudioPublicPath($path);
        } catch (Throwable $e) {
            // Fall back to random when a previously selected file was deleted.
        }
    }

    $idx = random_int(0, count($tracks) - 1);
    return (string)($tracks[$idx]['url'] ?? '');
}

function bfUploadAudio(PDO $pdo): array
{
    if (empty($_FILES['audio'])) bfErr('File audio wajib dipilih');
    $file = $_FILES['audio'];
    if (is_array($file['name'] ?? null)) {
        $file = [
            'name' => $file['name'][0] ?? '',
            'type' => $file['type'][0] ?? '',
            'tmp_name' => $file['tmp_name'][0] ?? '',
            'error' => $file['error'][0] ?? UPLOAD_ERR_NO_FILE,
            'size' => $file['size'][0] ?? 0,
        ];
    }

    $uploadError = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError !== UPLOAD_ERR_OK) bfErr(bfUploadErrorMessage($uploadError));
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) bfErr('File audio kosong');
    if ($size > 50 * 1024 * 1024) bfErr('File audio maksimal 50MB');

    $safeName = bfSafeAudioFilename((string)($file['name'] ?? 'audio.mp3'));
    $audioDir = bfAudioDir();
    $dest = $audioDir . '/' . $safeName;
    if (is_file($dest)) {
        $ext = pathinfo($safeName, PATHINFO_EXTENSION);
        $base = pathinfo($safeName, PATHINFO_FILENAME);
        $dest = $audioDir . '/' . $base . '-' . date('Ymd-His') . '.' . $ext;
    }

    if (!is_uploaded_file((string)$file['tmp_name'])) bfErr('Upload audio tidak valid');
    if (!move_uploaded_file((string)$file['tmp_name'], $dest)) {
        bfErr('Gagal menyimpan audio', 500);
    }
    @chmod($dest, 0664);

    $url = '/audio/' . rawurlencode(basename($dest));
    $cfg = bfStoredConfig($pdo);
    if (empty($cfg['tiktok_music_audio_mode'])) {
        $cfg['tiktok_music_audio_mode'] = 'random';
        $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt)
                       VALUES (?, ?, NOW(), NOW())
                       ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()")
            ->execute([BUFFER_SETTINGS_KEY, $json]);
    }

    return ['uploaded' => ['url' => $url, 'title' => pathinfo(basename($dest), PATHINFO_FILENAME), 'size' => filesize($dest)], 'music_tracks' => bfAudioTracks()];
}

function bfDeleteAudio(PDO $pdo, array $body): array
{
    $raw = trim((string)($body['audio_path'] ?? $body['path'] ?? $body['url'] ?? ''));
    if ($raw === '') bfErr('Audio yang dihapus belum dipilih');
    $publicPath = bfNormalizeAudioPublicPath($raw);
    $name = basename(rawurldecode(parse_url($publicPath, PHP_URL_PATH) ?: $publicPath));
    $audioDir = realpath(bfAudioDir());
    $local = realpath(bfAudioDir() . '/' . $name);
    if (!$audioDir || !$local || !str_starts_with($local, $audioDir . DIRECTORY_SEPARATOR)) {
        bfErr('Path audio tidak valid');
    }
    if (!is_file($local)) bfErr('File audio tidak ditemukan', 404);
    if (!unlink($local)) bfErr('Gagal menghapus audio', 500);

    $cfg = bfStoredConfig($pdo);
    if (trim((string)($cfg['tiktok_music_audio_path'] ?? '')) === $publicPath) {
        $cfg['tiktok_music_audio_path'] = '';
        $cfg['tiktok_music_audio_mode'] = 'random';
        $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt)
                       VALUES (?, ?, NOW(), NOW())
                       ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()")
            ->execute([BUFFER_SETTINGS_KEY, $json]);
    }

    return ['deleted' => $publicPath, 'music_tracks' => bfAudioTracks()];
}

function bfFfmpegPath(): string
{
    foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/bin/ffmpeg'] as $path) {
        if (is_executable($path)) return $path;
    }
    if (function_exists('shell_exec')) {
        $cmd = trim((string)@shell_exec('command -v ffmpeg 2>/dev/null'));
        if ($cmd !== '' && is_executable($cmd)) return $cmd;
    }
    return '';
}

function bfPublicUrlToLocalPath(string $url): string
{
    $path = parse_url($url, PHP_URL_PATH) ?: '';
    if ($path === '' || !str_starts_with($path, '/designs/')) {
        throw new RuntimeException('URL gambar tidak bisa dirender menjadi video');
    }
    $root = realpath(dirname(__DIR__));
    $local = realpath($root . $path);
    if (!$root || !$local || !str_starts_with($local, $root . DIRECTORY_SEPARATOR . 'designs' . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('File gambar tidak ditemukan untuk render video');
    }
    return $local;
}

function bfAudioPublicPathToLocalPath(string $publicPath): string
{
    $publicPath = bfNormalizeAudioPublicPath($publicPath);
    $name = basename(rawurldecode(parse_url($publicPath, PHP_URL_PATH) ?: $publicPath));
    $local = realpath(dirname(__DIR__) . '/audio/' . $name);
    if (!$local || !is_file($local)) throw new RuntimeException('File musik tidak ditemukan');
    return $local;
}

/**
 * Caption visual: badge PNG transparan dibuat lokal agar tulisan dan logo petir
 * konsisten di semua server tanpa bergantung pada dukungan emoji milik FFmpeg.
 */
function bfTikTokSpeedBadgeLocal(array $speedMetadata, string $outDir): string
{
    if (!function_exists('imagecreatetruecolor')) {
        throw new RuntimeException('Ekstensi GD belum tersedia untuk membuat badge video TikTok');
    }

    $durationLabel = trim((string)($speedMetadata['duration_label'] ?? ''));
    $showDays = !empty($speedMetadata['show_days']) && $durationLabel !== '';
    $detail = $showDays ? 'Hanya ' . $durationLabel : '';
    $hash = substr(sha1('speed-badge-v3|' . $detail), 0, 16);
    $badgeFile = $outDir . '/speed-badge-' . $hash . '.png';
    if (is_file($badgeFile) && filesize($badgeFile) > 1024) return $badgeFile;

    $width = 790;
    $height = $showDays ? 210 : 150;
    $image = imagecreatetruecolor($width, $height);
    if (!$image) throw new RuntimeException('Gagal membuat canvas badge video TikTok');
    imagealphablending($image, true);
    imagesavealpha($image, true);
    $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
    imagefill($image, 0, 0, $transparent);

    $navy = imagecolorallocatealpha($image, 15, 23, 42, 8);
    $yellow = imagecolorallocate($image, 250, 204, 21);
    $white = imagecolorallocate($image, 255, 255, 255);
    $muted = imagecolorallocate($image, 226, 232, 240);
    imagefilledrectangle($image, 42, 0, $width - 26, $height - 1, $navy);
    imagefilledellipse($image, 42, (int)($height / 2), 84, $height, $navy);
    imagefilledellipse($image, $width - 26, (int)($height / 2), 52, $height, $navy);
    imagefilledrectangle($image, 42, $height - 13, $width - 26, $height - 1, $yellow);

    // Caption ikon: petir digambar sebagai poligon supaya tetap tajam tanpa font emoji.
    imagefilledellipse($image, 91, (int)($height / 2) - 1, 112, 112, $yellow);
    $bolt = [99, 34, 70, 92, 92, 92, 78, 142, 121, 76, 98, 76];
    imagefilledpolygon($image, $bolt, 6, $navy);

    $font = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
    if (is_file($font) && function_exists('imagettftext')) {
        // Caption visual: ukuran 44 menjaga huruf terakhir tetap punya margin aman di badge.
        imagettftext($image, 44, 0, 170, $showDays ? 82 : 94, $white, $font, 'Pengerjaan cepat');
        if ($showDays) imagettftext($image, 42, 0, 170, 150, $yellow, $font, $detail);
    } else {
        imagestring($image, 5, 170, $showDays ? 56 : 68, 'Pengerjaan cepat', $white);
        if ($showDays) imagestring($image, 5, 170, 125, $detail, $muted);
    }

    $ok = imagepng($image, $badgeFile, 6);
    imagedestroy($image);
    if (!$ok) throw new RuntimeException('Gagal menyimpan badge video TikTok');
    @chmod($badgeFile, 0664);
    return $badgeFile;
}

/** Caption: metadata dihitung dari approval produksi sampai foto QC masuk antrean. */
function bfTikTokProductionSpeed(PDO $pdo, array $item): array
{
    $jobId = (int)($item['job_id'] ?? 0);
    $finishedAt = trim((string)($item['queuedAt'] ?? $item['updatedAt'] ?? ''));
    return TikTokProductionSpeed::resolve(
        $pdo,
        $jobId,
        isset($item['total_m2']) ? (float)$item['total_m2'] : tiktokJobTotalM2($item),
        $finishedAt !== '' ? $finishedAt : date('Y-m-d H:i:s')
    );
}

/** Caption: URL tahap cerita diselesaikan ke file lokal tanpa menerima path di luar designs/. */
function bfTikTokStoryStages(array $item, string $qcImageUrl, array $cfg): array
{
    $stages = [];
    foreach (TikTokStoryMedia::stages($item, $qcImageUrl) as $stage) {
        $sourceUrls = is_array($stage['urls'] ?? null) ? $stage['urls'] : [(string)($stage['url'] ?? '')];
        $urls = [];
        $locals = [];
        foreach ($sourceUrls as $sourceUrl) {
            $url = bfNormalizePublicUrl((string)$sourceUrl, (string)$cfg['public_base_url']);
            $info = bfPublicDesignUrlToLocal($url, (string)$cfg['public_base_url']);
            if (!$info) continue;
            $urls[] = $url;
            $locals[] = (string)$info['local'];
        }
        if (!$locals) continue;
        $stages[] = [
            'label' => (string)$stage['label'],
            'url' => $urls[0],
            'urls' => $urls,
            'local' => $locals[0],
            'locals' => $locals,
        ];
    }
    return $stages;
}

/** Caption: karakter label dibatasi agar aman dimasukkan ke filter drawtext FFmpeg. */
function bfFfmpegDrawtextEscape(string $text): string
{
    return str_replace(['\\', ':', "'"], ['\\\\', '\\:', "\\'"], $text);
}

/** Caption judul: lebar latar mengikuti lebar tulisan dengan padding yang konsisten. */
function bfTikTokStageTitleLayout(string $text, string $font, int $fontSize = 38): array
{
    $textWidth = max(1, (int)round(mb_strlen($text) * $fontSize * 0.67));
    if (is_file($font) && function_exists('imagettfbbox')) {
        $bounds = imagettfbbox($fontSize, 0, $font, $text);
        if (is_array($bounds)) {
            $textWidth = max(1, abs((int)$bounds[2] - (int)$bounds[0]));
        }
    }

    $boxWidth = min(780, max(170, $textWidth + 56));
    $boxX = 1080 - 55 - $boxWidth;
    return ['box_x' => $boxX, 'box_width' => $boxWidth, 'text_x' => $boxX + 28];
}

/**
 * Caption video: setiap gambar memperoleh gerak Ken Burns dan label tahap, lalu
 * disambung transisi halus agar hasilnya menyerupai template montage CapCut.
 */
function bfTikTokMusicVideoUrl(
    PDO $pdo,
    string $imageUrl,
    array $cfg,
    array $speedMetadata = [],
    array $storyStages = []
): string
{
    $ffmpeg = bfFfmpegPath();
    if ($ffmpeg === '') {
        throw new RuntimeException('FFmpeg belum terpasang di server, video musik TikTok belum bisa dibuat');
    }

    $audioPath = bfPickAudioPublicPath($cfg);
    if ($audioPath === '') throw new RuntimeException('File musik belum ada di folder /audio');

    $imageLocal = bfPublicUrlToLocalPath($imageUrl);
    $audioLocal = bfAudioPublicPathToLocalPath($audioPath);
    $duration = max(4, min(30, (int)($cfg['tiktok_music_duration'] ?? 8)));

    $outDir = dirname(__DIR__) . BUFFER_TIKTOK_VIDEO_DIR;
    if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
        throw new RuntimeException('Gagal membuat folder video TikTok');
    }
    @chmod($outDir, 0777);
    $badgeLocal = bfTikTokSpeedBadgeLocal($speedMetadata, $outDir);

    if (!$storyStages) {
        $storyStages = [['label' => 'Hasil Produksi', 'url' => $imageUrl, 'local' => $imageLocal]];
    }

    // Caption pipeline: Drawing diberi perspektif/watermark tengah dan seluruh referensi diringkas menjadi satu slot kolase.
    foreach ($storyStages as &$stage) {
        $stageLabel = trim((string)($stage['label'] ?? ''));
        if (strcasecmp($stageLabel, 'Drawing') === 0) {
            $logoSignature = is_file(DESIGN_WM_LOGO)
                ? (DESIGN_WM_LOGO . '|' . filemtime(DESIGN_WM_LOGO) . '|' . DESIGN_WM_OPACITY)
                : 'logo-bcm-tidak-tersedia';
            $stage['local'] = TikTokDrawingFrame::prepare(
                (string)$stage['local'],
                $outDir,
                static function ($image): void {
                    designImageApplyLogoWatermark($image, []);
                },
                $logoSignature
            );
        } elseif (strcasecmp($stageLabel, 'Desain Referensi') === 0) {
            $referenceLocals = is_array($stage['locals'] ?? null)
                ? $stage['locals']
                : [(string)$stage['local']];
            $stage['local'] = TikTokReferenceFrame::prepare($referenceLocals, $outDir);
        }
    }
    unset($stage);
    $storyStages = array_values(array_filter($storyStages, static function (array $stage): bool {
        return !empty($stage['local']) && is_file((string)$stage['local']);
    }));
    if (!$storyStages) {
        $storyStages = [['label' => 'Hasil Produksi', 'url' => $imageUrl, 'local' => $imageLocal]];
    }

    $logoLocal = is_file(DESIGN_WM_LOGO) ? DESIGN_WM_LOGO : '';
    $logoHash = $logoLocal !== ''
        ? ('|' . $logoLocal . '|' . filemtime($logoLocal) . '|' . BUFFER_TIKTOK_VIDEO_LOGO_WIDTH . '|' . BUFFER_TIKTOK_VIDEO_LOGO_X . '|' . BUFFER_TIKTOK_VIDEO_LOGO_Y)
        : '';
    $badgeHash = '|' . $badgeLocal . '|' . filemtime($badgeLocal) . '|' . filesize($badgeLocal);
    $storyHash = '';
    foreach ($storyStages as $stage) {
        $storyHash .= '|' . (string)$stage['label'] . '|' . (string)$stage['local']
            . '|' . filemtime((string)$stage['local']) . '|' . filesize((string)$stage['local']);
    }
    $hash = substr(sha1('story-v4|' . $storyHash . '|' . $audioLocal . '|' . filemtime($audioLocal) . '|' . $duration . $logoHash . $badgeHash), 0, 24);
    $outFile = $outDir . '/qc-music-' . $hash . '.mp4';
    if (is_file($outFile) && filesize($outFile) > 1024) {
        return rtrim((string)$cfg['public_base_url'], '/') . BUFFER_TIKTOK_VIDEO_DIR . '/' . basename($outFile);
    }

    $stageCount = count($storyStages);
    $transitionDuration = $stageCount > 1 ? min(0.38, max(0.25, $duration / 40)) : 0.0;
    $segmentDuration = ($duration + (($stageCount - 1) * $transitionDuration)) / $stageCount;
    $segmentFrames = max(1, (int)ceil($segmentDuration * 30));

    $cmd = escapeshellarg($ffmpeg) . ' -hide_banner -loglevel error -y';
    foreach ($storyStages as $stage) {
        $cmd .= ' -loop 1 -framerate 30 -t ' . escapeshellarg(number_format($segmentDuration, 4, '.', ''))
            . ' -i ' . escapeshellarg((string)$stage['local']);
    }
    $audioInput = $stageCount;
    $cmd .= ' -stream_loop -1 -t ' . escapeshellarg((string)$duration)
        . ' -i ' . escapeshellarg($audioLocal);

    $font = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
    $filters = [];
    foreach ($storyStages as $index => $stage) {
        $stageLabel = trim((string)$stage['label']);
        $isReference = strcasecmp($stageLabel, 'Desain Referensi') === 0;
        $isDrawing = strcasecmp($stageLabel, 'Drawing') === 0;
        $phase = number_format($index * 1.17, 2, '.', '');
        $phaseTwo = number_format(($index + 1) * 0.83, 2, '.', '');
        $postMotion = '';
        if ($isDrawing) {
            // Caption animasi Drawing: gelombang tetap aktif tetapi amplitudonya menjaga seluruh tepi motif aman.
            $zoom = "z='1.022+0.012*sin(on*0.21+" . $phase . ")+0.006*sin(on*0.073+" . $phaseTwo . ")'"
                . ":x='(iw-iw/zoom)/2*(1+0.45*sin(on*0.17+" . $phaseTwo . "))'"
                . ":y='(ih-ih/zoom)/2*(1+0.35*sin(on*0.11+" . $phase . "))'";
            $postMotion = "rotate='0.003*sin(t*5.1+" . $phase . ")+0.0015*sin(t*11.7+" . $phaseTwo . ")':ow=iw:oh=ih:c=0x101827,"
                . 'scale=1100:1956,crop=1080:1920,';
        } elseif ($isReference) {
            // Caption animasi referensi: ritme medium menjaga gambar hidup tanpa menyaingi Drawing.
            $zoom = "z='1.065+0.016*sin(on*0.055+" . $phase . ")+0.008*sin(on*0.023+" . $phaseTwo . ")'"
                . ":x='(iw-iw/zoom)/2*(1+sin(on*0.040+" . $phaseTwo . "))'"
                . ":y='(ih-ih/zoom)/2*(1+sin(on*0.029+" . $phase . "))'";
        } else {
            // Caption animasi hasil: zoom dan geser dibuat lambat agar hasil produksi mudah diamati.
            $zoom = "z='if(eq(on,0),1.025,min(zoom+0.00010,1.055))'"
                . ":x='(iw-iw/zoom)/2'"
                . ":y='(ih-ih/zoom)/2*(1+0.15*sin(on*0.012+" . $phase . "))'";
        }
        $label = bfFfmpegDrawtextEscape($stageLabel);
        $title = bfTikTokStageTitleLayout($stageLabel, $font);

        $stageInput = '[' . $index . ':v]';

        $filters[] = $stageInput . 'split=2[bg' . $index . 'src][fg' . $index . 'src]'
            . ';[bg' . $index . 'src]scale=1080:1920:force_original_aspect_ratio=increase,crop=1080:1920,boxblur=20:2[bg' . $index . ']'
            . ';[fg' . $index . 'src]scale=1000:1740:force_original_aspect_ratio=decrease[fg' . $index . ']'
            . ';[bg' . $index . '][fg' . $index . ']overlay=(W-w)/2:(H-h)/2:format=auto,'
            . 'eq=contrast=1.03:saturation=1.06,setsar=1,'
            . 'zoompan=' . $zoom . ':d=' . $segmentFrames . ':s=1080x1920:fps=30,'
            . $postMotion
            . 'drawbox=x=' . $title['box_x'] . ':y=44:w=' . $title['box_width'] . ':h=96:color=0x0f172a@0.90:t=fill,'
            . 'drawtext=fontfile=' . $font . ":text='" . $label . "':fontcolor=0xfacc15:fontsize=38:x=" . $title['text_x'] . ':y=68,'
            . 'format=yuv420p,settb=AVTB,setpts=PTS-STARTPTS[v' . $index . ']';
    }

    $storyLayer = 'v0';
    if ($stageCount > 1) {
        $transitions = ['smoothleft', 'circleopen', 'dissolve'];
        for ($index = 1; $index < $stageCount; $index++) {
            $out = 'mix' . $index;
            $offset = ($index * $segmentDuration) - ($index * $transitionDuration);
            $filters[] = '[' . $storyLayer . '][v' . $index . ']xfade=transition=' . $transitions[($index - 1) % count($transitions)]
                . ':duration=' . number_format($transitionDuration, 3, '.', '')
                . ':offset=' . number_format($offset, 3, '.', '') . '[' . $out . ']';
            $storyLayer = $out;
        }
    }

    $filter = implode(';', $filters);
    $currentLayer = $storyLayer;
    $nextInput = $audioInput + 1;
    if ($logoLocal !== '') {
        $cmd .= ' -i ' . escapeshellarg($logoLocal);
        $filter .= ';[' . $nextInput . ':v]scale=' . BUFFER_TIKTOK_VIDEO_LOGO_WIDTH . ':-1,format=rgba[logo]'
            . ';[' . $currentLayer . '][logo]overlay=' . BUFFER_TIKTOK_VIDEO_LOGO_X . ':' . BUFFER_TIKTOK_VIDEO_LOGO_Y . ':format=auto[withlogo]';
        $currentLayer = 'withlogo';
        $nextInput++;
    }
    $cmd .= ' -i ' . escapeshellarg($badgeLocal);
    $filter .= ';[' . $nextInput . ':v]scale=' . BUFFER_TIKTOK_VIDEO_BADGE_WIDTH . ':-1,format=rgba[badge]'
        . ';[' . $currentLayer . '][badge]overlay=(W-w)/2:' . BUFFER_TIKTOK_VIDEO_BADGE_Y . ':format=auto,format=yuv420p[v]';
    $cmd .= ' -filter_complex ' . escapeshellarg($filter)
        . ' -map ' . escapeshellarg('[v]')
        . ' -map ' . $audioInput . ':a:0';
    $cmd .= ' -r 30 -c:v libx264 -preset veryfast -profile:v main -pix_fmt yuv420p'
        . ' -c:a aac -b:a 128k -ar 44100 -t ' . escapeshellarg((string)$duration)
        . ' -shortest -movflags +faststart '
        . escapeshellarg($outFile) . ' 2>&1';

    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    if ($code !== 0 || !is_file($outFile) || filesize($outFile) <= 1024) {
        @unlink($outFile);
        $msg = trim(implode(' ', array_slice($output, 0, 4)));
        throw new RuntimeException('Gagal membuat video musik TikTok' . ($msg !== '' ? ': ' . mb_substr($msg, 0, 240) : ''));
    }

    @chmod($outFile, 0664);
    return rtrim((string)$cfg['public_base_url'], '/') . BUFFER_TIKTOK_VIDEO_DIR . '/' . basename($outFile);
}

function bfChannelLookup(PDO $pdo, array $cfg): array
{
    $orgId = trim((string)($cfg['organization_id'] ?? ''));
    if ($orgId === '') return [];

    try {
        $rows = bfReadChannelCache($pdo, $orgId);
        if (!$rows) $rows = bfFetchChannels($pdo, $orgId);
    } catch (Throwable $e) {
        return [];
    }

    $lookup = [];
    foreach ($rows as $row) {
        $id = trim((string)($row['id'] ?? ''));
        if ($id !== '') $lookup[$id] = (array)$row;
    }
    return $lookup;
}

function bfServiceLabel(string $service): string
{
    return match (strtolower($service)) {
        'googlebusiness' => 'Google Business',
        'tiktok' => 'TikTok',
        'youtube' => 'YouTube',
        'instagram' => 'Instagram',
        'facebook' => 'Facebook',
        default => $service !== '' ? ucfirst($service) : 'Buffer',
    };
}

function bfChannelResult(string $channelId, array $channel): array
{
    $service = strtolower(trim((string)($channel['service'] ?? '')));
    $name = trim((string)($channel['displayName'] ?? $channel['name'] ?? ''));
    return [
        'channel_id' => $channelId,
        'channel_name' => $name !== '' ? $name : $channelId,
        'channel_service' => $service,
        'channel_label' => bfServiceLabel($service),
    ];
}

function bfInputForChannel(array $inputBase, string $channelId, array $channel, array $media, array $cfg): array
{
    if (!empty($channel['isDisconnected'])) {
        throw new RuntimeException('Channel Buffer terputus, reconnect dulu di Buffer');
    }
    if (!empty($channel['isLocked'])) {
        throw new RuntimeException('Channel Buffer terkunci di Buffer');
    }

    $service = strtolower(trim((string)($channel['service'] ?? '')));
    $input = $inputBase;
    $input['channelId'] = $channelId;

    if ($service === 'googlebusiness') {
        if (mb_strlen((string)($input['text'] ?? '')) > 1500) {
            throw new RuntimeException('Caption Google Business maksimal 1500 karakter');
        }
        $input['metadata']['google'] = [
            'type' => 'whats_new',
            'detailsWhatsNew' => ['button' => 'none'],
        ];
    } elseif ($service === 'tiktok') {
        if (($input['mode'] ?? '') === 'addToQueue' && !empty($media['qc_queue_id'])) {
            $input['mode'] = 'customScheduled';
            $input['dueAt'] = bfNearestMinuteDueAtUtc();
        }
        if (!empty($media['tiktok_music_enabled'])) {
            if (!empty($media['tiktok_video_error'])) {
                throw new RuntimeException((string)$media['tiktok_video_error']);
            }
            $videoUrl = trim((string)($media['tiktok_video_url'] ?? ''));
            if ($videoUrl !== '') {
                $input['assets'] = [[
                    'video' => [
                        'url' => $videoUrl,
                        'metadata' => ['thumbnailOffset' => 0],
                    ],
                ]];
                if (!empty($media['qc_queue_id']) && in_array((string)($inputBase['mode'] ?? ''), ['addToQueue', 'customScheduled'], true)) {
                    $input['mode'] = 'customScheduled';
                    if (empty($input['dueAt'])) $input['dueAt'] = bfNearestMinuteDueAtUtc();
                } else {
                    $input['mode'] = (string)($cfg['tiktok_music_video_mode'] ?? 'addToQueue');
                    if ($input['mode'] !== 'customScheduled') unset($input['dueAt']);
                }
            }
        }
        $input['metadata']['tiktok'] = [
            'title' => 'Hasil Laser Cutting Barokah CNC',
        ];
    }

    return $input;
}

function bfFailureSummary(array $failed): string
{
    $parts = [];
    foreach ($failed as $fail) {
        $label = trim((string)($fail['channel_label'] ?? $fail['channel_name'] ?? $fail['channel_id'] ?? 'Buffer'));
        $err = trim((string)($fail['error'] ?? 'Gagal membuat post'));
        $parts[] = $label . ': ' . $err;
    }
    return implode(' | ', $parts);
}

function bfBufferTrackedPost(array $created): ?array
{
    foreach ($created as $row) {
        if (strtolower((string)($row['channel_service'] ?? '')) === 'tiktok') return $row;
    }
    return $created[0] ?? null;
}

function bfBufferPostStatus(array $post): string
{
    return strtolower(trim((string)($post['status'] ?? '')));
}

function bfBufferPostError(array $post): string
{
    $err = $post['error'] ?? null;
    if (is_array($err)) {
        $msg = trim((string)($err['message'] ?? $err['code'] ?? ''));
        if ($msg !== '') return $msg;
    }
    return 'Buffer post error';
}

function bfMarkQcQueueBufferResult(PDO $pdo, int $queueId, array $created, array $failed, int $targetCount): void
{
    if ($queueId <= 0) return;

    tiktokEnsureTables($pdo);
    foreach ($failed as $row) {
        if (strtolower((string)($row['channel_service'] ?? '')) === 'tiktok') {
            $msg = mb_substr('Buffer: ' . ((string)($row['error'] ?? '') ?: 'TikTok Buffer gagal'), 0, 2000);
            $pdo->prepare("UPDATE TikTokQcQueue
                           SET status='failed', mode='buffer', last_error=?,
                               attempts=attempts+1, updatedAt=NOW()
                           WHERE id=? AND status <> 'uploaded'")
                ->execute([$msg, $queueId]);
            if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $queueId]);
            return;
        }
    }

    $tracked = bfBufferTrackedPost($created);
    $trackedPost = (array)($tracked['post'] ?? []);
    $publishId = trim((string)($trackedPost['id'] ?? ''));
    $postStatus = bfBufferPostStatus($trackedPost);
    $dueAt = tiktokBufferIsoToSql($trackedPost['dueAt'] ?? null);
    $sentAt = tiktokBufferIsoToSql($trackedPost['sentAt'] ?? null);
    $externalUrl = trim((string)($trackedPost['externalLink'] ?? ''));

    if ($tracked && $publishId !== '') {
        if ($postStatus === 'sent') {
            $pdo->prepare("UPDATE TikTokQcQueue
                           SET status='uploaded', mode='buffer', publish_id=?,
                               buffer_status='sent', buffer_due_at=?, buffer_sent_at=?, buffer_external_url=?,
                               last_error=NULL, attempts=attempts+1,
                               uploadedAt=COALESCE(?, NOW()), skippedAt=NULL, updatedAt=NOW()
                           WHERE id=?")
                ->execute([$publishId, $dueAt, $sentAt, $externalUrl !== '' ? $externalUrl : null, $sentAt, $queueId]);
        } elseif ($postStatus === 'error') {
            $msg = mb_substr('Buffer: ' . bfBufferPostError($trackedPost), 0, 2000);
            $pdo->prepare("UPDATE TikTokQcQueue
                           SET status='failed', mode='buffer', publish_id=?,
                               buffer_status='error', buffer_due_at=?, buffer_sent_at=?, buffer_external_url=?,
                               last_error=?,
                               attempts=attempts+1, updatedAt=NOW()
                           WHERE id=? AND status <> 'uploaded'")
                ->execute([$publishId, $dueAt, $sentAt, $externalUrl !== '' ? $externalUrl : null, $msg, $queueId]);
        } else {
            if ($postStatus === '') $postStatus = 'scheduled';
            $pdo->prepare("UPDATE TikTokQcQueue
                           SET status='queued', mode='buffer', publish_id=?,
                               buffer_status=?, buffer_due_at=?, buffer_sent_at=?, buffer_external_url=?,
                               last_error=NULL, attempts=attempts+1,
                               uploadedAt=NULL, skippedAt=NULL, updatedAt=NOW()
                           WHERE id=?")
                ->execute([$publishId, $postStatus, $dueAt, $sentAt, $externalUrl !== '' ? $externalUrl : null, $queueId]);
        }
    } elseif (!$created && $failed) {
        $msg = mb_substr('Buffer: ' . bfFailureSummary($failed), 0, 2000);
        $pdo->prepare("UPDATE TikTokQcQueue
                       SET status='failed', last_error=?, attempts=attempts+1, updatedAt=NOW()
                       WHERE id=? AND status <> 'uploaded'")
            ->execute([$msg, $queueId]);
    } elseif ($failed) {
        $msg = mb_substr('Buffer: ' . bfFailureSummary($failed), 0, 2000);
        $pdo->prepare("UPDATE TikTokQcQueue
                       SET last_error=?, attempts=attempts+1, updatedAt=NOW()
                       WHERE id=? AND status <> 'uploaded'")
            ->execute([$msg, $queueId]);
    }

    if (function_exists('notifySSE')) notifySSE('tiktok_queue_changed', ['id' => $queueId]);
}

function bfNearestMinuteDueAtUtc(int $plusSeconds = 60): string
{
    $ts = time() + max(15, $plusSeconds);
    $next = $ts - ($ts % 60) + 60;
    return gmdate('Y-m-d\TH:i:s.000\Z', $next);
}

function bfAutoQueueTikTokQcItem(PDO $pdo, int $queueId): array
{
    $item = tiktokQueueItem($pdo, $queueId);
    if (!$item) throw new RuntimeException('Queue TikTok tidak ditemukan');
    if ((string)($item['status'] ?? '') === 'skipped') throw new RuntimeException('Queue TikTok sudah di-skip');

    $cfg = bfReadConfig($pdo);
    if (trim((string)($cfg['api_key'] ?? '')) === '') throw new RuntimeException('API key Buffer belum disimpan');

    $channelLookup = bfChannelLookup($pdo, $cfg);
    $targetChannels = [];
    foreach (bfNormalizeChannelIds($cfg['channel_ids'] ?? []) as $channelId) {
        $channel = (array)($channelLookup[$channelId] ?? []);
        $service = strtolower((string)($channel['service'] ?? ''));
        if (in_array($service, ['tiktok', 'googlebusiness'], true)) {
            $targetChannels[] = [$channelId, $channel, $service];
        }
    }
    if (!$targetChannels) throw new RuntimeException('Channel TikTok/Google Business Buffer belum dipilih');
    $hasTikTok = false;
    foreach ($targetChannels as $row) {
        if ($row[2] === 'tiktok') $hasTikTok = true;
    }
    if (!$hasTikTok) throw new RuntimeException('Channel TikTok Buffer belum dipilih');

    $caption = trim((string)($item['caption'] ?? ''));
    if ($caption === '') throw new RuntimeException('Caption TikTok QC kosong');

    $imageUrl = bfNormalizePublicUrl((string)($item['photo_url'] ?? $item['photo_path'] ?? ''), (string)$cfg['public_base_url']);
    if ($imageUrl === '' || !preg_match('#^https://#i', $imageUrl)) {
        throw new RuntimeException('URL foto QC untuk Buffer tidak valid');
    }
    $imageUrl = bfPrepareImageUrl($pdo, $imageUrl, (string)$cfg['public_base_url']);
    $imageUrl = bfWatermarkImageUrl($imageUrl, $cfg);

    $assets = [['image' => ['url' => $imageUrl]]];
    $videoUrl = '';
    $speedMetadata = bfTikTokProductionSpeed($pdo, $item);
    if (bfBool($cfg['tiktok_music_video_enabled'] ?? false)) {
        $storyStages = bfTikTokStoryStages($item, $imageUrl, $cfg);
        $videoUrl = bfTikTokMusicVideoUrl($pdo, $imageUrl, $cfg, $speedMetadata, $storyStages);
        $assets = [[
            'video' => [
                'url' => $videoUrl,
                'metadata' => ['thumbnailOffset' => 0],
            ],
        ]];
    }

    $dueAt = bfNearestMinuteDueAtUtc();
    $inputBase = [
        'text' => $caption,
        'schedulingType' => 'automatic',
        'mode' => 'customScheduled',
        'dueAt' => $dueAt,
        'assets' => [['image' => ['url' => $imageUrl]]],
        'source' => 'barokah-job-dashboard',
        'metadata' => [],
    ];
    $media = [
        'tiktok_music_enabled' => $videoUrl !== '',
        'tiktok_video_url' => $videoUrl,
        'tiktok_video_error' => '',
        'qc_queue_id' => $queueId,
    ];

    $created = [];
    $failed = [];
    foreach ($targetChannels as [$channelId, $channel, $service]) {
        $resultBase = bfChannelResult($channelId, $channel);
        try {
            $input = bfInputForChannel($inputBase, $channelId, $channel, $media, $cfg);
            if ($service === 'tiktok' && $videoUrl !== '') {
                $input['assets'] = $assets;
            }
            $data = bfGraphql($pdo, bfPostMutation(), ['input' => $input]);
            $payload = (array)($data['createPost'] ?? []);
            if (($payload['__typename'] ?? '') !== 'PostActionSuccess') {
                $type = (string)($payload['__typename'] ?? '');
                $msg = (string)($payload['message'] ?? 'Gagal membuat post Buffer');
                throw new RuntimeException(trim(($type ? "{$type}: " : '') . $msg));
            }
            $post = (array)($payload['post'] ?? []);
            if (empty($post['id'])) throw new RuntimeException('Buffer tidak mengembalikan post id');
            $created[] = array_merge($resultBase, ['post' => $post]);
        } catch (Throwable $e) {
            $failed[] = array_merge($resultBase, ['error' => $e->getMessage()]);
        }
    }

    bfMarkQcQueueBufferResult($pdo, $queueId, $created, $failed, count($targetChannels));
    if (!$created) {
        throw new RuntimeException(bfFailureSummary($failed) ?: 'Gagal membuat post Buffer');
    }

    return [
        'created' => $created,
        'failed' => $failed,
        'post' => (array)((bfBufferTrackedPost($created)['post'] ?? []) ?: ($created[0]['post'] ?? [])),
        'image_url' => $imageUrl,
        'video_url' => $videoUrl,
        'due_at' => $dueAt,
        'queue_item' => tiktokQueueItem($pdo, $queueId),
    ];
}

function bfStatus(PDO $pdo): array
{
    $cfg = bfPublicConfig($pdo);
    $account = null;
    $organizations = [];
    $channels = [];
    $connectError = null;
    $effectiveOrg = trim((string)($cfg['organization_id'] ?? ''));

    if (!empty($cfg['api_key_configured'])) {
        try {
            $account = bfFetchOrganizations($pdo);
            $organizations = array_values((array)($account['organizations'] ?? []));
            if ($effectiveOrg === '' && count($organizations) === 1) {
                $effectiveOrg = (string)($organizations[0]['id'] ?? '');
            }
            if ($effectiveOrg !== '') $channels = bfFetchChannels($pdo, $effectiveOrg);
        } catch (Throwable $e) {
            $connectError = $e->getMessage();
        }
    }

    $cfg['effective_organization_id'] = $effectiveOrg;
    return [
        'config' => $cfg,
        'account' => $account,
        'organizations' => $organizations,
        'channels' => $channels,
        'music_tracks' => bfAudioTracks(),
        'ffmpeg_available' => bfFfmpegPath() !== '',
        'connect_error' => $connectError,
    ];
}

function bfNormalizePublicUrl(string $raw, string $publicBaseUrl): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    if (preg_match('#^https?://#i', $raw)) return $raw;
    $path = '/' . ltrim($raw, '/');
    return rtrim($publicBaseUrl, '/') . $path;
}

function bfPrepareImageUrl(PDO $pdo, string $imageUrl, string $publicBaseUrl): string
{
    $imageUrl = trim($imageUrl);
    if ($imageUrl === '') return '';

    $path = parse_url($imageUrl, PHP_URL_PATH) ?: '';
    if ($path === '') return $imageUrl;
    if (!str_starts_with($path, '/designs/')) return $imageUrl;

    $baseHost = parse_url(rtrim($publicBaseUrl, '/'), PHP_URL_HOST);
    $urlHost = parse_url($imageUrl, PHP_URL_HOST);
    if ($urlHost && $baseHost && strcasecmp($urlHost, $baseHost) !== 0) return $imageUrl;

    $prepared = tiktokEnsureUploadablePhoto($pdo, [
        'id' => 0,
        'photo_path' => $path,
        'photo_url' => rtrim($publicBaseUrl, '/') . $path,
    ]);
    return (string)($prepared['url'] ?? $imageUrl);
}

function bfPublicDesignUrlToLocal(string $url, string $publicBaseUrl): ?array
{
    $path = parse_url($url, PHP_URL_PATH) ?: '';
    if ($path === '' || !str_starts_with($path, '/designs/')) return null;

    $baseHost = parse_url(rtrim($publicBaseUrl, '/'), PHP_URL_HOST);
    $urlHost = parse_url($url, PHP_URL_HOST);
    if ($urlHost && $baseHost && strcasecmp($urlHost, $baseHost) !== 0) return null;

    $root = realpath(dirname(__DIR__));
    $local = $root ? realpath($root . $path) : false;
    if (!$root || !$local || !str_starts_with($local, $root . DIRECTORY_SEPARATOR . 'designs' . DIRECTORY_SEPARATOR)) {
        return null;
    }
    if (!is_file($local)) return null;
    return ['path' => $path, 'local' => $local];
}

function bfWatermarkImageUrl(string $imageUrl, array $cfg): string
{
    $info = bfPublicDesignUrlToLocal($imageUrl, (string)$cfg['public_base_url']);
    if (!$info) return $imageUrl;

    $src = designImageLoadGd((string)$info['local']);
    if (!$src) return $imageUrl;

    $outDir = dirname(__DIR__) . BUFFER_WATERMARK_DIR;
    if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
        imagedestroy($src);
        throw new RuntimeException('Gagal membuat folder watermark QC');
    }
    @chmod($outDir, 0777);

    $logoMtime = is_file(DESIGN_WM_LOGO) ? (int)filemtime(DESIGN_WM_LOGO) : 0;
    $hash = substr(sha1((string)$info['local'] . '|' . filemtime((string)$info['local']) . '|' . filesize((string)$info['local']) . '|' . $logoMtime), 0, 24);
    $outFile = $outDir . '/qc-watermark-' . $hash . '.jpg';
    if (is_file($outFile) && filesize($outFile) > 1024) {
        imagedestroy($src);
        return rtrim((string)$cfg['public_base_url'], '/') . BUFFER_WATERMARK_DIR . '/' . basename($outFile);
    }

    $w = imagesx($src);
    $h = imagesy($src);
    $canvas = imagecreatetruecolor($w, $h);
    if (!$canvas) {
        imagedestroy($src);
        throw new RuntimeException('Gagal membuat canvas watermark QC');
    }
    $white = imagecolorallocate($canvas, 255, 255, 255);
    imagefilledrectangle($canvas, 0, 0, $w, $h, $white);
    imagecopy($canvas, $src, 0, 0, 0, 0, $w, $h);
    imagedestroy($src);

    designImageApplyLogoWatermark($canvas, []);
    if (function_exists('imageinterlace')) imageinterlace($canvas, true);
    $ok = imagejpeg($canvas, $outFile, 88);
    imagedestroy($canvas);
    if (!$ok) throw new RuntimeException('Gagal menyimpan watermark QC');
    @chmod($outFile, 0664);

    return rtrim((string)$cfg['public_base_url'], '/') . BUFFER_WATERMARK_DIR . '/' . basename($outFile);
}

function bfIsoUtc(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') throw new RuntimeException('Jadwal wajib diisi untuk customScheduled');
    $tz = new DateTimeZone('Asia/Jakarta');
    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $raw)) {
        $dt = new DateTimeImmutable($raw, $tz);
    } else {
        $dt = new DateTimeImmutable($raw);
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z');
}

function bfPostMutation(): string
{
    return 'mutation CreateBufferPost($input: CreatePostInput!) {
      createPost(input: $input) {
        __typename
        ... on PostActionSuccess {
          post {
            id
            text
            status
            dueAt
            sentAt
            externalLink
            channelId
            channelService
            shareMode
            error {
              message
            }
            assets {
              id
              mimeType
            }
          }
        }
        ... on NotFoundError {
          message
        }
        ... on UnauthorizedError {
          message
        }
        ... on UnexpectedError {
          message
        }
        ... on RestProxyError {
          message
          link
          code
        }
        ... on LimitReachedError {
          message
        }
        ... on InvalidInputError {
          message
        }
      }
    }';
}

function bfCreatePosts(PDO $pdo, array $body): array
{
    $cfg = bfReadConfig($pdo);
    if (trim((string)$cfg['api_key']) === '') bfErr('API key Buffer belum disimpan');

    $text = trim((string)($body['text'] ?? ''));
    if ($text === '') bfErr('Teks post wajib diisi');
    if (mb_strlen($text) > 5000) bfErr('Teks post terlalu panjang');

    $channelIds = bfNormalizeChannelIds($body['channel_ids'] ?? $cfg['channel_ids']);
    if (!$channelIds) bfErr('Pilih minimal satu channel Buffer');
    $queueId = (int)($body['queue_id'] ?? $body['queueId'] ?? 0);

    $mode = trim((string)($body['mode'] ?? $cfg['default_mode'] ?? 'shareNow'));
    if (!in_array($mode, bfAllowedModes(), true)) bfErr('Mode Buffer tidak valid');

    $inputBase = [
        'text' => $text,
        'schedulingType' => 'automatic',
        'mode' => $mode,
        'assets' => [],
        'source' => 'barokah-job-dashboard',
    ];
    if ($mode === 'customScheduled') {
        $inputBase['dueAt'] = bfIsoUtc((string)($body['due_at'] ?? $body['dueAt'] ?? ''));
    }

    $channelLookup = bfChannelLookup($pdo, $cfg);
    $hasTikTokChannel = false;
    foreach ($channelIds as $channelId) {
        if (strtolower((string)($channelLookup[$channelId]['service'] ?? '')) === 'tiktok') {
            $hasTikTokChannel = true;
            break;
        }
    }

    $imageUrl = bfNormalizePublicUrl((string)($body['image_url'] ?? ''), (string)$cfg['public_base_url']);
    if ($imageUrl !== '') {
        if (!preg_match('#^https://#i', $imageUrl)) bfErr('URL gambar Buffer harus HTTPS');
        $imageUrl = bfPrepareImageUrl($pdo, $imageUrl, (string)$cfg['public_base_url']);
        $imageUrl = bfWatermarkImageUrl($imageUrl, $cfg);
        $inputBase['assets'][] = ['image' => ['url' => $imageUrl]];
    }

    $media = [
        'tiktok_music_enabled' => bfBool($body['use_music_video'] ?? ($cfg['tiktok_music_video_enabled'] ?? false)) && $hasTikTokChannel,
        'tiktok_video_url' => '',
        'tiktok_video_error' => '',
        'qc_queue_id' => $queueId,
    ];
    if ($media['tiktok_music_enabled']) {
        if ($imageUrl === '') {
            $media['tiktok_video_error'] = 'Foto wajib ada untuk membuat video musik TikTok';
        } else {
            try {
                $speedMetadata = [];
                if ($queueId > 0) {
                    $queueItem = tiktokQueueItem($pdo, $queueId);
                    if ($queueItem) $speedMetadata = bfTikTokProductionSpeed($pdo, $queueItem);
                }
                $storyStages = !empty($queueItem) ? bfTikTokStoryStages($queueItem, $imageUrl, $cfg) : [];
                $media['tiktok_video_url'] = bfTikTokMusicVideoUrl($pdo, $imageUrl, $cfg, $speedMetadata, $storyStages);
            } catch (Throwable $e) {
                $media['tiktok_video_error'] = $e->getMessage();
            }
        }
    }

    $created = [];
    $failed = [];
    foreach ($channelIds as $channelId) {
        $channel = (array)($channelLookup[$channelId] ?? []);
        $resultBase = bfChannelResult($channelId, $channel);
        try {
            $input = bfInputForChannel($inputBase, $channelId, $channel, $media, $cfg);
            $data = bfGraphql($pdo, bfPostMutation(), ['input' => $input]);
            $payload = (array)($data['createPost'] ?? []);
            if (($payload['__typename'] ?? '') !== 'PostActionSuccess') {
                $msg = (string)($payload['message'] ?? 'Gagal membuat post');
                $type = (string)($payload['__typename'] ?? '');
                $code = isset($payload['code']) ? ' #' . (string)$payload['code'] : '';
                throw new RuntimeException(trim(($type ? "{$type}: " : '') . $msg . $code));
            }
            $post = (array)($payload['post'] ?? []);
            if (empty($post['id'])) throw new RuntimeException('Buffer tidak mengembalikan post id');
            $created[] = array_merge($resultBase, ['post' => $post]);
        } catch (Throwable $e) {
            $failed[] = array_merge($resultBase, ['error' => $e->getMessage()]);
        }
    }

    bfMarkQcQueueBufferResult($pdo, $queueId, $created, $failed, count($channelIds));

    if (!$created) {
        $msg = bfFailureSummary($failed) ?: 'Gagal membuat post Buffer';
        bfErr($msg, 502);
    }

    $out = ['created' => $created, 'failed' => $failed];
    if (!empty($media['tiktok_video_url'])) $out['tiktok_video_url'] = $media['tiktok_video_url'];
    if ($queueId > 0) $out['queue_item'] = tiktokQueueItem($pdo, $queueId);
    return $out;
}

if ($__bf_direct_entry) {
    $pdo = getDB();
    $jwt = bfRequireAdmin($pdo);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
    $action = strtolower(trim((string)($_GET['action'] ?? $_POST['action'] ?? $body['action'] ?? 'status')));

    try {
        if ($method === 'GET') {
            if ($action === 'status') bfOk(bfStatus($pdo));
            bfErr('Action GET tidak dikenal', 404);
        }

        if ($method === 'POST') {
            if ($action === 'config') {
                bfWriteConfig($pdo, $body);
                bfOk(bfStatus($pdo));
            }
            if ($action === 'upload-audio') {
                bfOk(bfUploadAudio($pdo));
            }
            if ($action === 'delete-audio') {
                bfOk(bfDeleteAudio($pdo, $body));
            }
            if ($action === 'create-post') {
                $result = bfCreatePosts($pdo, $body);
                if (function_exists('notifySSE')) {
                    notifySSE('buffer_post_created', [
                        'count' => count($result['created']),
                        'author' => $jwt['name'] ?? $jwt['username'] ?? 'Admin',
                    ]);
                }
                bfOk($result);
            }
            bfErr('Action POST tidak dikenal', 404);
        }

        bfErr('Method not allowed', 405);
    } catch (Throwable $e) {
        bfErr($e->getMessage(), 500);
    }
}
