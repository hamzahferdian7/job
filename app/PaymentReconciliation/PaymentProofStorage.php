<?php

namespace App\PaymentReconciliation;

use finfo;

/** Caption media: bukti WA disalin ke folder backup kanonik setelah nomor lolos whitelist. */
final class PaymentProofStorage
{
    private const MAX_BYTES = 8 * 1024 * 1024;

    public function __construct(private readonly string $rootPath)
    {
    }

    /** Caption penyimpanan: multipart, base64, dan URL provider berakhir pada validasi bitmap yang sama. */
    public function store(array $input, ?array $uploadedFile = null): ?array
    {
        if (($input['message_type'] ?? '') !== 'IMAGE') return null;

        $bytes = '';
        $claimedMime = (string)($input['media_mime'] ?? '');
        if ($uploadedFile && (int)($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $error = (int)($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($error !== UPLOAD_ERR_OK) throw new PaymentReconciliationException('Upload bukti WA gagal (kode ' . $error . ').');
            $tmp = (string)($uploadedFile['tmp_name'] ?? '');
            if ($tmp === '' || !is_uploaded_file($tmp)) throw new PaymentReconciliationException('File bukti WA tidak sah.');
            $bytes = (string)file_get_contents($tmp);
            $claimedMime = (string)($uploadedFile['type'] ?? $claimedMime);
        } elseif ((string)($input['media_base64'] ?? '') !== '') {
            $encoded = (string)$input['media_base64'];
            if (preg_match('#^data:([^;]+);base64,(.+)$#s', $encoded, $match)) {
                $claimedMime = $match[1];
                $encoded = $match[2];
            }
            $decoded = base64_decode(preg_replace('/\s+/', '', $encoded), true);
            if ($decoded === false) throw new PaymentReconciliationException('Base64 bukti WA tidak valid.');
            $bytes = $decoded;
        } elseif ((string)($input['media_url'] ?? '') !== '') {
            $bytes = $this->download((string)$input['media_url']);
        } else {
            throw new PaymentReconciliationException('Pesan gambar wajib membawa multipart, base64, atau URL media yang diizinkan.');
        }

        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new PaymentReconciliationException('Bukti WA wajib berukuran 1 byte sampai 8 MB.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: $claimedMime;
        $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($extensions[$mime])) throw new PaymentReconciliationException('Bukti WA harus berupa JPG, PNG, atau WebP.');

        $relativeDirectory = '/designs/bukti-tf/' . date('Y/m');
        $directory = rtrim($this->rootPath, '/') . $relativeDirectory;
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new PaymentReconciliationException('Folder bukti transfer tidak dapat dibuat.', 500);
        }
        if (!is_writable($directory)) throw new PaymentReconciliationException('Folder bukti transfer tidak dapat ditulis.', 500);

        $provider = preg_replace('/[^a-z0-9]+/i', '-', (string)($input['provider'] ?? 'wa')) ?: 'wa';
        $filename = strtolower(trim($provider, '-')) . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.' . $extensions[$mime];
        $absolutePath = $directory . '/' . $filename;
        if (file_put_contents($absolutePath, $bytes, LOCK_EX) === false) {
            throw new PaymentReconciliationException('Bukti transfer gagal disimpan.', 500);
        }
        @chmod($absolutePath, 0664);

        return [
            'url' => $relativeDirectory . '/' . $filename,
            'path' => $absolutePath,
            'mime' => $mime,
            'sha256' => hash('sha256', $bytes),
        ];
    }

    /** Caption pembersihan: gambar biasa yang ditolak OCR dihapus hanya dari folder bukti transfer terkelola. */
    public function discard(?array $storedMedia): void
    {
        $path = (string)($storedMedia['path'] ?? '');
        if ($path === '' || !is_file($path)) return;
        $managedRoot = realpath(rtrim($this->rootPath, '/') . '/designs/bukti-tf');
        $realPath = realpath($path);
        if ($managedRoot === false || $realPath === false) return;
        if ($realPath !== $managedRoot && !str_starts_with($realPath, $managedRoot . DIRECTORY_SEPARATOR)) return;
        @unlink($realPath);
    }

    /** Caption SSRF: URL provider hanya diunduh lewat HTTPS dari host yang diizinkan operator. */
    private function download(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '' || !$this->hostAllowed($host)) {
            throw new PaymentReconciliationException('Host media WA belum diizinkan di PAYMENT_PROOF_MEDIA_HOSTS.');
        }

        $bytes = '';
        $tooLarge = false;
        $handle = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'Dashboard-BCM-Payment-Reconciliation/1.0',
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$bytes, &$tooLarge): int {
                if (strlen($bytes) + strlen($chunk) > self::MAX_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $bytes .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        curl_setopt_array($handle, $options);
        $ok = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);

        if ($tooLarge) throw new PaymentReconciliationException('Media WA melebihi 8 MB.');
        if ($ok === false || $status < 200 || $status >= 300) {
            error_log('[payment-proof-download] HTTP ' . $status . ' ' . $curlError);
            throw new PaymentReconciliationException('Media WA gagal diunduh dari provider.', 502);
        }
        return $bytes;
    }

    /** Caption allowlist: subdomain sah hanya diterima di bawah host konfigurasi yang sama. */
    private function hostAllowed(string $host): bool
    {
        $allowed = array_values(array_filter(array_map(
            static fn(string $item): string => strtolower(trim($item)),
            explode(',', (string)PAYMENT_PROOF_MEDIA_HOSTS)
        )));
        foreach ($allowed as $candidate) {
            if ($host === $candidate || str_ends_with($host, '.' . $candidate)) return true;
        }
        return false;
    }
}
