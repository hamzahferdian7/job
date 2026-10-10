<?php
declare(strict_types=1);

/**
 * Caption: sumber tunggal konfigurasi OAuth Google Drive untuk backup Job.
 * Scope drive.file membatasi akses hanya pada file yang dibuat/dibuka oleh aplikasi.
 */
final class BcmGoogleDriveOAuth
{
    public const REDIRECT_URI = 'https://job.barokahcncmadura.my.id/gdrive-callback.php';
    public const GOOGLE_SCOPE = 'https://www.googleapis.com/auth/drive.file';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /** Caption: authorization code ditukar langsung tanpa perantara executable eksternal. */
    public static function exchangeAuthorizationCode(string $configPath, string $code): array
    {
        $config = self::readConfig($configPath);
        self::requireClientCredentials($config);

        return self::requestToken([
            'code' => $code,
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'redirect_uri' => self::REDIRECT_URI,
            'grant_type' => 'authorization_code',
        ]);
    }

    /** Caption: token OAuth disimpan bersama credential Google dengan permission privat 0660. */
    public static function storeAuthorizationResponse(string $configPath, array $tokenResponse): void
    {
        self::withLockedConfig($configPath, static function (array $config) use ($tokenResponse): array {
            if (empty($tokenResponse['access_token'])) {
                throw new RuntimeException('Google tidak mengembalikan access token.');
            }
            $config['access_token'] = (string)$tokenResponse['access_token'];
            if (!empty($tokenResponse['refresh_token'])) {
                $config['refresh_token'] = (string)$tokenResponse['refresh_token'];
            }
            $config['token_type'] = (string)($tokenResponse['token_type'] ?? 'Bearer');
            $config['scope'] = (string)($tokenResponse['scope'] ?? self::GOOGLE_SCOPE);
            $config['expires_at'] = time() + max(60, (int)($tokenResponse['expires_in'] ?? 3600));
            return $config;
        });
    }

    /** Caption: access token direfresh otomatis dan perubahan disimpan dengan file lock. */
    public static function accessToken(string $configPath, bool $forceRefresh = false): string
    {
        $token = '';
        self::withLockedConfig($configPath, static function (array $config) use ($forceRefresh, &$token): array {
            self::requireClientCredentials($config);
            $expiresAt = (int)($config['expires_at'] ?? 0);
            $accessToken = trim((string)($config['access_token'] ?? ''));
            if (!$forceRefresh && $accessToken !== '' && $expiresAt > time() + 120) {
                $token = $accessToken;
                return $config;
            }

            $refreshToken = trim((string)($config['refresh_token'] ?? ''));
            if ($refreshToken === '') {
                throw new RuntimeException('Token Google Drive belum tersedia. Login Google ulang dari tab Backup & Cloud.');
            }
            $response = self::requestToken([
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ]);
            if (empty($response['access_token'])) {
                throw new RuntimeException('Google tidak mengembalikan access token baru.');
            }
            $config['access_token'] = (string)$response['access_token'];
            $config['token_type'] = (string)($response['token_type'] ?? 'Bearer');
            $config['expires_at'] = time() + max(60, (int)($response['expires_in'] ?? 3600));
            $token = $config['access_token'];
            return $config;
        });

        return $token;
    }

    /** Caption: status koneksi hanya melihat keberadaan token, tanpa pernah mengembalikan nilainya. */
    public static function hasToken(string $configPath): bool
    {
        $config = self::readConfig($configPath);
        return trim((string)($config['refresh_token'] ?? '')) !== ''
            || (trim((string)($config['access_token'] ?? '')) !== '' && (int)($config['expires_at'] ?? 0) > time());
    }

    /** Caption: disconnect menghapus token aktif tetapi mempertahankan Client ID/Secret untuk login ulang. */
    public static function clearTokens(string $configPath): void
    {
        self::withLockedConfig($configPath, static function (array $config): array {
            foreach (['access_token', 'refresh_token', 'token_type', 'scope', 'expires_at'] as $key) {
                unset($config[$key]);
            }
            return $config;
        });
    }

    /** Caption: penyimpanan ber-lock mencegah refresh token rusak akibat dua proses backup bersamaan. */
    private static function withLockedConfig(string $configPath, callable $mutator): void
    {
        $handle = fopen($configPath, 'c+');
        if (!is_resource($handle)) throw new RuntimeException('File OAuth Google Drive tidak dapat dibuka.');

        try {
            if (!flock($handle, LOCK_EX)) throw new RuntimeException('File OAuth Google Drive tidak dapat dikunci.');
            rewind($handle);
            $config = json_decode(stream_get_contents($handle) ?: '{}', true);
            if (!is_array($config)) $config = [];
            $updated = $mutator($config);
            if ($updated !== $config) {
                rewind($handle);
                if (!ftruncate($handle, 0)) throw new RuntimeException('File OAuth Google Drive tidak dapat diperbarui.');
                $json = json_encode($updated, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                if ($json === false || fwrite($handle, $json . PHP_EOL) === false) {
                    throw new RuntimeException('Token Google Drive gagal disimpan.');
                }
                fflush($handle);
            }
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        @chmod($configPath, 0660);
    }

    /** Caption: credential OAuth wajib lengkap sebelum login atau refresh dijalankan. */
    private static function requireClientCredentials(array $config): void
    {
        if (empty($config['client_id']) || empty($config['client_secret'])) {
            throw new RuntimeException('Client ID/Secret Google Drive belum dikonfigurasi.');
        }
    }

    /** Caption: request token menyaring respons Google dan tidak pernah memasukkan secret ke pesan error. */
    private static function requestToken(array $fields): array
    {
        $curl = curl_init(self::TOKEN_URL);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $response = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        $decoded = is_string($response) ? json_decode($response, true) : null;
        if ($response === false || $error !== '' || $status < 200 || $status >= 300 || !is_array($decoded)) {
            $detail = is_array($decoded)
                ? (string)($decoded['error_description'] ?? $decoded['error'] ?? 'respons token tidak valid')
                : ($error !== '' ? $error : 'respons token tidak valid');
            throw new RuntimeException('OAuth Google Drive gagal: ' . substr($detail, 0, 240));
        }
        return $decoded;
    }

    /** Caption: pembacaan config tidak mengubah file dan mengembalikan array kosong saat belum tersedia. */
    private static function readConfig(string $configPath): array
    {
        if (!is_file($configPath)) return [];
        $decoded = json_decode((string)file_get_contents($configPath), true);
        return is_array($decoded) ? $decoded : [];
    }
}
