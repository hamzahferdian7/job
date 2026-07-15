<?php
declare(strict_types=1);

require_once __DIR__ . '/japi/tiktok-lib.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function tiktokRedirect(string $type, string $message): void
{
    $param = $type === 'ok' ? 'tiktok_ok' : 'tiktok_err';
    header('Location: /?tab=tiktok&' . $param . '=' . urlencode($message));
    exit;
}

function tiktokFetchProfile(string $accessToken): array
{
    $url = 'https://open.tiktokapis.com/v2/user/info/?fields=open_id,display_name,avatar_url';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code < 200 || $code >= 300 || !$resp) return [];
    $json = json_decode($resp, true);
    return is_array($json['data']['user'] ?? null) ? $json['data']['user'] : [];
}

if (!empty($_GET['error'])) {
    tiktokRedirect('err', 'TikTok menolak otorisasi: ' . (string)($_GET['error_description'] ?? $_GET['error']));
}

$code = trim((string)($_GET['code'] ?? ''));
$state = trim((string)($_GET['state'] ?? ''));
$expected = (string)($_SESSION['tiktok_oauth_state'] ?? '');
$created = (int)($_SESSION['tiktok_oauth_created'] ?? 0);
unset($_SESSION['tiktok_oauth_state'], $_SESSION['tiktok_oauth_created']);

if ($code === '') tiktokRedirect('err', 'TikTok tidak mengirim authorization code.');
if ($state === '' || $expected === '' || !hash_equals($expected, $state)) {
    tiktokRedirect('err', 'State OAuth TikTok tidak valid. Ulangi dari tombol Hubungkan TikTok.');
}
if ($created && $created < time() - 900) {
    tiktokRedirect('err', 'Otorisasi TikTok kedaluwarsa. Ulangi dari tombol Hubungkan TikTok.');
}

$cfg = tiktokReadConfig();
if (empty($cfg['client_key']) || empty($cfg['client_secret'])) {
    tiktokRedirect('err', 'Client key/secret TikTok belum disimpan di server.');
}

$res = tiktokHttpForm('https://open.tiktokapis.com/v2/oauth/token/', [
    'client_key' => $cfg['client_key'],
    'client_secret' => $cfg['client_secret'],
    'code' => $code,
    'grant_type' => 'authorization_code',
    'redirect_uri' => $cfg['redirect_uri'] ?: TIKTOK_DEFAULT_REDIRECT_URI,
]);

if (!$res['ok'] || !is_array($res['json'])) {
    $msg = $res['json']['error_description'] ?? $res['json']['error'] ?? $res['error'] ?: ('HTTP ' . $res['code']);
    tiktokRedirect('err', 'Gagal menukar code TikTok: ' . $msg);
}

$token = $res['json'];
$profile = !empty($token['access_token']) ? tiktokFetchProfile((string)$token['access_token']) : [];
if (!empty($profile)) {
    $token['display_name'] = $profile['display_name'] ?? '';
    $token['avatar_url'] = $profile['avatar_url'] ?? '';
}

try {
    $pdo = getDB();
    tiktokUpsertToken($pdo, $token);
    tiktokRedirect('ok', 'Akun TikTok berhasil terhubung.');
} catch (Throwable $e) {
    tiktokRedirect('err', 'Token diterima tapi gagal disimpan: ' . $e->getMessage());
}
