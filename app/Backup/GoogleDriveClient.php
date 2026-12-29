<?php
declare(strict_types=1);

require_once __DIR__ . '/GoogleDriveOAuth.php';

/**
 * Caption: client Google Drive API langsung untuk backup besar, verifikasi file,
 * dan copy incremental folder fiber tanpa ketergantungan executable eksternal.
 */
final class BcmGoogleDriveClient
{
    private const API_BASE = 'https://www.googleapis.com/drive/v3';
    private const UPLOAD_BASE = 'https://www.googleapis.com/upload/drive/v3';
    private const FOLDER_MIME = 'application/vnd.google-apps.folder';
    private const CHUNK_SIZE = 8 * 1024 * 1024;

    private string $oauthConfigPath;
    private string $driveConfigPath;
    private $transport;
    private array $folderCache = [];

    public function __construct(string $oauthConfigPath, string $driveConfigPath, ?callable $transport = null)
    {
        $this->oauthConfigPath = $oauthConfigPath;
        $this->driveConfigPath = $driveConfigPath;
        $this->transport = $transport;
    }

    /** Caption: kapasitas Drive dipakai sebagai tes autentikasi tanpa membaca isi file pengguna lain. */
    public function about(): array
    {
        $data = $this->requestJson('GET', self::API_BASE . '/about?fields=storageQuota');
        $quota = is_array($data['storageQuota'] ?? null) ? $data['storageQuota'] : [];
        $total = (int)($quota['limit'] ?? 0);
        $used = (int)($quota['usage'] ?? 0);
        return [
            'total' => $total,
            'used' => $used,
            'free' => $total > 0 ? max(0, $total - $used) : 0,
        ];
    }

    /** Caption: tes koneksi juga memastikan folder tujuan dapat dibaca/dibuat, bukan hanya token valid. */
    public function testConnection(): array
    {
        $about = $this->about();
        $this->ensureFolderPath([]);
        return $about;
    }

    /** Caption: upload artefak memakai sesi resumable dan diverifikasi lagi melalui size serta MD5 cloud. */
    public function uploadFile(string $localFile, array $directoryParts, ?string $remoteName = null): array
    {
        if (!is_file($localFile) || !is_readable($localFile)) {
            throw new RuntimeException('File lokal tidak ditemukan atau tidak dapat dibaca.');
        }
        $parentId = $this->ensureFolderPath($directoryParts);
        return $this->uploadFileToParent($localFile, $parentId, $remoteName);
    }

    /** Caption: directory copy hanya menambah/memperbarui file; tidak ada operasi delete ke cloud. */
    public function uploadDirectory(string $localDirectory, array $directoryParts): array
    {
        if (!is_dir($localDirectory) || !is_readable($localDirectory)) {
            throw new RuntimeException('Direktori lokal tidak ditemukan atau tidak dapat dibaca.');
        }

        $rootId = $this->ensureFolderPath($directoryParts);
        $directories = ['' => $rootId];
        $uploaded = 0;
        $skipped = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($localDirectory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $entry) {
            $absolute = $entry->getPathname();
            $relative = ltrim(substr($absolute, strlen(rtrim($localDirectory, DIRECTORY_SEPARATOR))), DIRECTORY_SEPARATOR);
            $relative = str_replace('\\', '/', $relative);
            if ($relative === '' || $entry->isLink()) continue;
            $parentRelative = trim(str_replace('\\', '/', dirname($relative)), './');
            $parentId = $directories[$parentRelative] ?? $this->ensureRelativeFolder($rootId, $parentRelative, $directories);

            if ($entry->isDir()) {
                $directories[$relative] = $this->ensureFolder($entry->getFilename(), $parentId);
                continue;
            }
            if (!$entry->isFile() || !$entry->isReadable()) {
                throw new RuntimeException('File fiber tidak dapat dibaca: ' . $relative);
            }
            $result = $this->uploadFileToParent($absolute, $parentId);
            !empty($result['skipped']) ? $skipped++ : $uploaded++;
        }

        return ['uploaded' => $uploaded, 'skipped' => $skipped];
    }

    /** Caption: folder tujuan dapat berupa ID eksplisit atau folder aplikasi di root Drive. */
    private function baseFolderId(): string
    {
        $settings = $this->readJson($this->driveConfigPath);
        $configuredId = trim((string)($settings['folderId'] ?? ''));
        if ($configuredId !== '') {
            $metadata = $this->requestJson(
                'GET',
                self::API_BASE . '/files/' . rawurlencode($configuredId) . '?fields=id,mimeType,trashed&supportsAllDrives=true'
            );
            if (($metadata['mimeType'] ?? '') !== self::FOLDER_MIME || !empty($metadata['trashed'])) {
                throw new RuntimeException('ID folder Google Drive bukan folder aktif yang dapat diakses.');
            }
            return (string)$metadata['id'];
        }
        return $this->ensureFolder('Dashboard Barokah CNC Madura', 'root');
    }

    /** Caption: seluruh folder remote dibuat deterministik agar restore mudah dipetakan. */
    private function ensureFolderPath(array $directoryParts): string
    {
        $parentId = $this->baseFolderId();
        foreach ($directoryParts as $part) {
            $name = trim((string)$part);
            if ($name === '') continue;
            $parentId = $this->ensureFolder($name, $parentId);
        }
        return $parentId;
    }

    /** Caption: helper membangun subfolder relatif fiber tanpa mengulang query folder yang sama. */
    private function ensureRelativeFolder(string $rootId, string $relative, array &$directories): string
    {
        if ($relative === '') return $rootId;
        $currentPath = '';
        $parentId = $rootId;
        foreach (explode('/', $relative) as $part) {
            if ($part === '') continue;
            $currentPath = $currentPath === '' ? $part : $currentPath . '/' . $part;
            if (!isset($directories[$currentPath])) {
                $directories[$currentPath] = $this->ensureFolder($part, $parentId);
            }
            $parentId = $directories[$currentPath];
        }
        return $parentId;
    }

    /** Caption: pencarian folder dibatasi parent dan nama agar struktur backup tidak bercampur. */
    private function ensureFolder(string $name, string $parentId): string
    {
        $cacheKey = $parentId . "\0" . $name;
        if (isset($this->folderCache[$cacheKey])) return $this->folderCache[$cacheKey];
        $existing = $this->findChild($name, $parentId, self::FOLDER_MIME);
        if ($existing) return $this->folderCache[$cacheKey] = (string)$existing['id'];

        $created = $this->requestJson('POST', self::API_BASE . '/files?fields=id&supportsAllDrives=true', [
            'name' => $name,
            'mimeType' => self::FOLDER_MIME,
            'parents' => [$parentId],
        ]);
        if (empty($created['id'])) throw new RuntimeException('Google Drive tidak mengembalikan ID folder baru.');
        return $this->folderCache[$cacheKey] = (string)$created['id'];
    }

    /** Caption: file dengan nama sama diperbarui agar sync ulang tidak membuat duplikat tanpa batas. */
    private function uploadFileToParent(string $localFile, string $parentId, ?string $remoteName = null): array
    {
        $name = $remoteName ?? basename($localFile);
        $localSize = (int)filesize($localFile);
        $localMd5 = (string)hash_file('md5', $localFile);
        $existing = $this->findChild($name, $parentId, null);
        if ($existing && (int)($existing['size'] ?? -1) === $localSize
            && !empty($existing['md5Checksum']) && hash_equals(strtolower((string)$existing['md5Checksum']), strtolower($localMd5))) {
            return ['id' => (string)$existing['id'], 'size' => $localSize, 'md5Checksum' => $localMd5, 'skipped' => true];
        }

        $metadata = ['name' => $name];
        $method = $existing ? 'PATCH' : 'POST';
        if (!$existing) $metadata['parents'] = [$parentId];
        $endpoint = self::UPLOAD_BASE . '/files' . ($existing ? '/' . rawurlencode((string)$existing['id']) : '')
            . '?uploadType=resumable&fields=id,name,size,md5Checksum&supportsAllDrives=true';
        $session = $this->request($method, $endpoint, [
            'Content-Type: application/json; charset=UTF-8',
            'X-Upload-Content-Type: application/octet-stream',
            'X-Upload-Content-Length: ' . $localSize,
        ], json_encode($metadata, JSON_UNESCAPED_SLASHES) ?: '{}');
        if ($session['status'] < 200 || $session['status'] >= 300 || empty($session['headers']['location'])) {
            throw new RuntimeException('Google Drive gagal membuat sesi upload resumable.');
        }

        $fileId = $this->uploadChunks($localFile, (string)$session['headers']['location'], $localSize);
        if ($fileId === '' && $existing) $fileId = (string)$existing['id'];
        if ($fileId === '') throw new RuntimeException('Google Drive tidak mengembalikan ID file hasil upload.');

        $verified = $this->requestJson(
            'GET',
            self::API_BASE . '/files/' . rawurlencode($fileId) . '?fields=id,name,size,md5Checksum&supportsAllDrives=true'
        );
        if ((int)($verified['size'] ?? -1) !== $localSize
            || empty($verified['md5Checksum'])
            || !hash_equals(strtolower((string)$verified['md5Checksum']), strtolower($localMd5))) {
            throw new RuntimeException('Checksum/ukuran file Google Drive tidak sama dengan file lokal.');
        }
        $verified['skipped'] = false;
        return $verified;
    }

    /** Caption: file besar dikirim per 8 MiB agar backup media tidak memenuhi memory PHP. */
    private function uploadChunks(string $localFile, string $sessionUrl, int $totalSize): string
    {
        if ($totalSize === 0) {
            $response = $this->request('PUT', $sessionUrl, [
                'Content-Length: 0',
                'Content-Range: bytes */0',
            ], '');
            $decoded = json_decode($response['body'], true);
            if (!in_array($response['status'], [200, 201], true) || !is_array($decoded)) {
                throw new RuntimeException('Upload file kosong ke Google Drive gagal.');
            }
            return (string)($decoded['id'] ?? '');
        }

        $handle = fopen($localFile, 'rb');
        if (!is_resource($handle)) throw new RuntimeException('File lokal tidak dapat dibuka untuk upload.');
        $offset = 0;
        $fileId = '';
        try {
            while ($offset < $totalSize) {
                if (fseek($handle, $offset) !== 0) throw new RuntimeException('Posisi file upload tidak dapat dipindahkan.');
                $length = min(self::CHUNK_SIZE, $totalSize - $offset);
                $chunk = fread($handle, $length);
                if ($chunk === false || strlen($chunk) !== $length) throw new RuntimeException('Chunk file backup gagal dibaca.');
                $end = $offset + $length - 1;
                $response = $this->request('PUT', $sessionUrl, [
                    'Content-Type: application/octet-stream',
                    'Content-Length: ' . $length,
                    'Content-Range: bytes ' . $offset . '-' . $end . '/' . $totalSize,
                ], $chunk);
                unset($chunk);

                if (in_array($response['status'], [200, 201], true)) {
                    $decoded = json_decode($response['body'], true);
                    $fileId = is_array($decoded) ? (string)($decoded['id'] ?? '') : '';
                    $offset = $totalSize;
                    continue;
                }
                if ($response['status'] === 308) {
                    $range = (string)($response['headers']['range'] ?? '');
                    $offset = preg_match('/bytes=0-(\d+)/', $range, $match) ? ((int)$match[1] + 1) : ($end + 1);
                    continue;
                }
                throw new RuntimeException('Upload Google Drive berhenti pada HTTP ' . $response['status'] . '.');
            }
        } finally {
            fclose($handle);
        }
        return $fileId;
    }

    /** Caption: pencarian file memakai query ter-escape dan tidak pernah menghapus hasil lama. */
    private function findChild(string $name, string $parentId, ?string $mimeType): ?array
    {
        $query = "name = '" . $this->escapeQueryValue($name) . "' and '"
            . $this->escapeQueryValue($parentId) . "' in parents and trashed = false";
        if ($mimeType !== null) $query .= " and mimeType = '" . $this->escapeQueryValue($mimeType) . "'";
        $url = self::API_BASE . '/files?' . http_build_query([
            'q' => $query,
            'spaces' => 'drive',
            'pageSize' => 20,
            'fields' => 'files(id,name,mimeType,size,md5Checksum)',
            'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true',
        ]);
        $data = $this->requestJson('GET', $url);
        $files = is_array($data['files'] ?? null) ? $data['files'] : [];
        return $files[0] ?? null;
    }

    /** Caption: JSON helper mewajibkan status 2xx dan respons object yang valid. */
    private function requestJson(string $method, string $url, ?array $jsonBody = null): array
    {
        $headers = ['Accept: application/json'];
        $body = null;
        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json; charset=UTF-8';
            $body = json_encode($jsonBody, JSON_UNESCAPED_SLASHES);
        }
        $response = $this->request($method, $url, $headers, $body === false ? '{}' : $body);
        $decoded = json_decode($response['body'], true);
        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($decoded)) {
            $message = is_array($decoded) ? (string)($decoded['error']['message'] ?? 'respons JSON tidak valid') : 'respons JSON tidak valid';
            throw new RuntimeException('Google Drive API gagal (HTTP ' . $response['status'] . '): ' . substr($message, 0, 240));
        }
        return $decoded;
    }

    /** Caption: transport dapat diinjeksi pada test; produksi memakai cURL dengan refresh saat 401. */
    private function request(string $method, string $url, array $headers = [], ?string $body = null, bool $retryAuth = true): array
    {
        $token = BcmGoogleDriveOAuth::accessToken($this->oauthConfigPath);
        $headers[] = 'Authorization: Bearer ' . $token;
        if (is_callable($this->transport)) {
            $response = ($this->transport)($method, $url, $headers, $body);
        } else {
            $responseBody = false;
            $status = 0;
            $error = '';
            $responseHeaders = [];
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $responseHeaders = [];
                $curl = curl_init($url);
                curl_setopt_array($curl, [
                    CURLOPT_CUSTOMREQUEST => $method,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_TIMEOUT => 180,
                    CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                        $length = strlen($line);
                        $position = strpos($line, ':');
                        if ($position !== false) {
                            $key = strtolower(trim(substr($line, 0, $position)));
                            $responseHeaders[$key] = trim(substr($line, $position + 1));
                        }
                        return $length;
                    },
                ]);
                if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
                $responseBody = curl_exec($curl);
                $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
                $error = curl_error($curl);
                curl_close($curl);
                $retryable = $responseBody === false || $error !== '' || in_array($status, [429, 500, 502, 503, 504], true);
                if (!$retryable || $attempt === 3) break;
                usleep($attempt * 500000);
            }
            if ($responseBody === false || $error !== '') {
                throw new RuntimeException('Google Drive tidak dapat dihubungi: ' . substr($error, 0, 200));
            }
            $response = ['status' => $status, 'headers' => $responseHeaders, 'body' => (string)$responseBody];
        }

        if (!is_array($response) || !isset($response['status'])) throw new RuntimeException('Transport Google Drive mengembalikan respons tidak valid.');
        $response['headers'] = is_array($response['headers'] ?? null) ? array_change_key_case($response['headers'], CASE_LOWER) : [];
        $response['body'] = (string)($response['body'] ?? '');
        if ((int)$response['status'] === 401 && $retryAuth) {
            BcmGoogleDriveOAuth::accessToken($this->oauthConfigPath, true);
            return $this->request($method, $url, array_values(array_filter(
                $headers,
                static fn(string $header): bool => !str_starts_with(strtolower($header), 'authorization:')
            )), $body, false);
        }
        return $response;
    }

    /** Caption: karakter query Drive di-escape agar nama file pelanggan tidak mengubah filter. */
    private function escapeQueryValue(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    /** Caption: pembacaan setting cloud tidak pernah mengeluarkan token ke log. */
    private function readJson(string $path): array
    {
        if (!is_file($path)) return [];
        $decoded = json_decode((string)file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }
}
