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
 *   6. Simpan token privat dan uji Google Drive API langsung
 *   7. Redirect ke dashboard dengan status sukses/gagal
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/Backup/GoogleDriveOAuth.php';
require_once __DIR__ . '/app/Backup/GoogleDriveClient.php';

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

// ── Handle error dari Google ─────────────────────────────────────────────────
if (isset($_GET['error'])) {
    redirectWithError('Google menolak: ' . ($_GET['error_description'] ?? $_GET['error']));
}

// ── Handle callback dengan code ──────────────────────────────────────────────
$code = $_GET['code'] ?? '';
if (!$code) {
    redirectWithError('Tidak ada authorization code dari Google.');
}

try {
    // Caption: token Dashboard disimpan di gdrive-oauth.json dan tidak pernah masuk source/GitHub.
    $tokenData = BcmGoogleDriveOAuth::exchangeAuthorizationCode($OAUTH_CONF, $code);
    BcmGoogleDriveOAuth::storeAuthorizationResponse($OAUTH_CONF, $tokenData);

    // Caption: Cashflow tetap menerima salinan token privat karena merupakan paket integrasi terpisah.
    $storedOAuth = json_decode((string)file_get_contents($OAUTH_CONF), true) ?: [];
    $cashflowTokenFile = '/home/barokah/cashflow/gdrive-token.json';
    $cashflowPayload = [
        'client_id' => $storedOAuth['client_id'] ?? '',
        'client_secret' => $storedOAuth['client_secret'] ?? '',
        'access_token' => $storedOAuth['access_token'] ?? '',
        'refresh_token' => $storedOAuth['refresh_token'] ?? '',
        'expiry' => date('c', (int)($storedOAuth['expires_at'] ?? time() + 3600)),
    ];
    if (is_file($cashflowTokenFile) && file_put_contents(
        $cashflowTokenFile,
        json_encode($cashflowPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
    ) !== false) {
        @chmod($cashflowTokenFile, 0660);
    }

    // Caption: koneksi dinyatakan sukses hanya setelah endpoint kapasitas Drive merespons valid.
    $client = new BcmGoogleDriveClient($OAUTH_CONF, $GDRIVE_CONF);
    $about = $client->about();
    $gconf = file_exists($GDRIVE_CONF) ? (json_decode(file_get_contents($GDRIVE_CONF), true) ?: []) : [];
    $gconf['enabled'] = true;
    $gconf['method'] = 'google-drive-api';
    file_put_contents($GDRIVE_CONF, json_encode($gconf, JSON_PRETTY_PRINT));
    @chmod($GDRIVE_CONF, 0660);

    $free = formatSize($about['free'] ?? 0);
    redirectWithSuccess("Google Drive terhubung! Sisa ruang: $free");
} catch (Throwable $exception) {
    redirectWithError($exception->getMessage());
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
