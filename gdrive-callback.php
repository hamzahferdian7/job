<?php
/**
 * Google OAuth2 Callback Handler
 *
 * Alur:
 *   1. Admin klik "Login Google Drive" di dashboard
 *   2. Redirect ke Google OAuth consent screen
 *   3. User login + izinkan akses Drive
 *   4. Google redirect ke URL ini dengan ?code=XXX
 *   5. PHP exchange code → access_token + refresh_token
 *   6. Simpan token ke rclone.conf
 *   7. Redirect ke dashboard dengan status sukses/gagal
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/Backup/GoogleDriveOAuth.php';

$RCLONE_CONF = __DIR__ . '/rclone.conf';
$GDRIVE_CONF = __DIR__ . '/gdrive-config.json';
$OAUTH_CONF  = __DIR__ . '/gdrive-oauth.json';

// Load OAuth config (client_id, client_secret)
if (!file_exists($OAUTH_CONF)) {
    redirectWithError('OAuth belum dikonfigurasi. Set Client ID & Secret di Pengaturan.');
}
$oauth = json_decode(file_get_contents($OAUTH_CONF), true);
if (empty($oauth['client_id']) || empty($oauth['client_secret'])) {
    redirectWithError('Client ID atau Secret belum diisi.');
}

$clientId     = $oauth['client_id'];
$clientSecret = $oauth['client_secret'];
$redirectUri  = BcmGoogleDriveOAuth::REDIRECT_URI;

// ── Handle error dari Google ─────────────────────────────────────────────────
if (isset($_GET['error'])) {
    redirectWithError('Google menolak: ' . ($_GET['error_description'] ?? $_GET['error']));
}

// ── Handle callback dengan code ──────────────────────────────────────────────
$code = $_GET['code'] ?? '';
if (!$code) {
    redirectWithError('Tidak ada authorization code dari Google.');
}

// Exchange code for tokens
$tokenUrl = 'https://oauth2.googleapis.com/token';
$postData = http_build_query([
    'code'          => $code,
    'client_id'     => $clientId,
    'client_secret' => $clientSecret,
    'redirect_uri'  => $redirectUri,
    'grant_type'    => 'authorization_code',
]);

$ch = curl_init($tokenUrl);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $postData,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if (!$response || $httpCode !== 200) {
    $err = json_decode($response, true);
    redirectWithError('Gagal tukar code: ' . ($err['error_description'] ?? $response ?? 'HTTP ' . $httpCode));
}

$tokenData = json_decode($response, true);
if (empty($tokenData['access_token'])) {
    redirectWithError('Response token tidak valid: ' . substr($response, 0, 200));
}

// Format token untuk rclone: JSON string dalam 1 baris
$rcloneToken = json_encode([
    'access_token'  => $tokenData['access_token'],
    'token_type'    => $tokenData['token_type'] ?? 'Bearer',
    'refresh_token' => $tokenData['refresh_token'] ?? '',
    'expiry'        => date('c', time() + ($tokenData['expires_in'] ?? 3600)),
]);

// Simpan ke rclone.conf
$confContent = file_exists($RCLONE_CONF) ? file_get_contents($RCLONE_CONF) : '';
if (str_contains($confContent, '[gdrive]')) {
    $confContent = preg_replace(
        '/\[gdrive\].*?(?=\[|$)/s',
        "[gdrive]\ntype = drive\nscope = " . BcmGoogleDriveOAuth::RCLONE_SCOPE . "\nclient_id = $clientId\nclient_secret = $clientSecret\ntoken = $rcloneToken\n\n",
        $confContent
    );
} else {
    $confContent .= "\n[gdrive]\ntype = drive\nscope = " . BcmGoogleDriveOAuth::RCLONE_SCOPE . "\nclient_id = $clientId\nclient_secret = $clientSecret\ntoken = $rcloneToken\n";
}
file_put_contents($RCLONE_CONF, $confContent);
@chmod($RCLONE_CONF, 0660);

// Also save token for Cashflow BCM app
$cashflowTokenFile = '/home/barokah/cashflow/gdrive-token.json';
@file_put_contents($cashflowTokenFile, json_encode([
    'client_id' => $clientId,
    'client_secret' => $clientSecret,
    'access_token' => $tokenData['access_token'],
    'refresh_token' => $tokenData['refresh_token'] ?? '',
    'expiry' => date('c', time() + ($tokenData['expires_in'] ?? 3600)),
], JSON_PRETTY_PRINT));
@chmod($cashflowTokenFile, 0660);

// Test koneksi
$output = shell_exec("rclone about gdrive: --config " . escapeshellarg($RCLONE_CONF) . " --json 2>&1") ?: '';
$about  = json_decode($output, true);

if ($about && isset($about['total'])) {
    // Sukses! Enable auto upload
    $gconf = file_exists($GDRIVE_CONF) ? (json_decode(file_get_contents($GDRIVE_CONF), true) ?: []) : [];
    $gconf['enabled'] = true;
    $gconf['method'] = 'oauth';
    file_put_contents($GDRIVE_CONF, json_encode($gconf, JSON_PRETTY_PRINT));
    @chmod($GDRIVE_CONF, 0660);

    $free = formatSize($about['free'] ?? 0);
    redirectWithSuccess("Google Drive terhubung! Sisa ruang: $free");
} else {
    redirectWithError('Token tersimpan tapi koneksi gagal: ' . substr($output, 0, 200));
}

// ── Helpers ──────────────────────────────────────────────────────────────────
function formatSize($bytes) {
    if ($bytes >= 1073741824) return round($bytes / 1073741824, 1) . ' GB';
    if ($bytes >= 1048576) return round($bytes / 1048576, 1) . ' MB';
    return round($bytes / 1024, 1) . ' KB';
}

function redirectWithSuccess($msg) {
    $url = '/?tab=backup&gdrive_ok=' . urlencode($msg);
    header('Location: ' . $url);
    exit;
}

function redirectWithError($msg) {
    $url = '/?tab=backup&gdrive_err=' . urlencode($msg);
    header('Location: ' . $url);
    exit;
}
