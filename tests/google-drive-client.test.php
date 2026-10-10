<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Backup/GoogleDriveClient.php';

/**
 * Caption: fixture transport membuktikan alur folder, resumable upload, dan
 * verifikasi checksum berjalan tanpa network serta tanpa executable eksternal.
 */
$fixtureRoot = sys_get_temp_dir() . '/bcm-google-drive-client-' . bin2hex(random_bytes(5));
if (!mkdir($fixtureRoot, 0700, true)) throw new RuntimeException('Fixture Google Drive gagal dibuat.');
$oauthPath = $fixtureRoot . '/gdrive-oauth.json';
$settingsPath = $fixtureRoot . '/gdrive-config.json';
$uploadPath = $fixtureRoot . '/config_test.tar.gz';
$payload = "backup-fixture-aman\n";
file_put_contents($oauthPath, json_encode([
    'client_id' => 'client-test',
    'client_secret' => 'secret-test',
    'access_token' => 'access-test',
    'refresh_token' => 'refresh-test',
    'expires_at' => time() + 3600,
], JSON_PRETTY_PRINT));
file_put_contents($settingsPath, json_encode(['enabled' => true, 'folderId' => ''], JSON_PRETTY_PRINT));
file_put_contents($uploadPath, $payload);

$calls = [];
$transport = static function (string $method, string $url, array $headers, ?string $body) use (&$calls, $payload): array {
    $calls[] = [$method, $url];
    if (str_contains($url, '/about?')) {
        return ['status' => 200, 'headers' => [], 'body' => json_encode([
            'storageQuota' => ['limit' => '1000000', 'usage' => '250000'],
        ])];
    }
    if ($method === 'GET' && str_contains($url, '/files?')) {
        return ['status' => 200, 'headers' => [], 'body' => '{"files":[]}'];
    }
    if ($method === 'POST' && str_contains($url, '/upload/drive/v3/files?')) {
        return ['status' => 200, 'headers' => ['Location' => 'https://upload.example/session-1'], 'body' => ''];
    }
    if ($method === 'POST' && str_contains($url, '/drive/v3/files?')) {
        $metadata = json_decode((string)$body, true) ?: [];
        $id = ($metadata['name'] ?? '') === 'Dashboard Barokah CNC Madura' ? 'folder-root' : 'folder-config';
        return ['status' => 200, 'headers' => [], 'body' => json_encode(['id' => $id])];
    }
    if ($method === 'PUT' && str_starts_with($url, 'https://upload.example/')) {
        return ['status' => 200, 'headers' => [], 'body' => json_encode(['id' => 'file-config'])];
    }
    if ($method === 'GET' && str_contains($url, '/files/file-config?')) {
        return ['status' => 200, 'headers' => [], 'body' => json_encode([
            'id' => 'file-config',
            'name' => 'config_test.tar.gz',
            'size' => (string)strlen($payload),
            'md5Checksum' => md5($payload),
        ])];
    }
    return ['status' => 500, 'headers' => [], 'body' => '{"error":{"message":"fixture route tidak dikenal"}}'];
};

try {
    $client = new BcmGoogleDriveClient($oauthPath, $settingsPath, $transport);
    $about = $client->testConnection();
    if (($about['free'] ?? 0) !== 750000) throw new RuntimeException('Perhitungan kapasitas Drive salah.');
    $result = $client->uploadFile($uploadPath, ['Config']);
    if (($result['id'] ?? '') !== 'file-config' || !empty($result['skipped'])) {
        throw new RuntimeException('Upload resumable fixture tidak terverifikasi.');
    }
    $source = (string)file_get_contents(dirname(__DIR__) . '/app/Backup/GoogleDriveClient.php');
    if (stripos($source, 'rclone') !== false) throw new RuntimeException('Client native masih memuat referensi executable lama.');
    echo "google-drive-client: OAuth native, upload resumable, dan verifikasi checksum lulus\n";
} finally {
    foreach (glob($fixtureRoot . '/*') ?: [] as $file) @unlink($file);
    @rmdir($fixtureRoot);
}
