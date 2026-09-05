<?php
/**
 * Caption: pusat penyimpanan bukti pembayaran agar semua jalur memakai
 * validasi, penamaan file, dan folder publik yang sama.
 */

const JOB_PAYMENT_PROOF_DIR = __DIR__ . '/designs/bukti-pembayaran';
const JOB_PAYMENT_PROOF_URL = '/designs/bukti-pembayaran';
const JOB_PAYMENT_PROOF_MAX_BYTES = 8 * 1024 * 1024;

final class PaymentProofUploadException extends RuntimeException
{
    public int $httpStatus;

    /** Caption: status HTTP dibawa bersama pesan supaya endpoint tetap ringkas. */
    public function __construct(string $message, int $httpStatus = 400)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }
}

/** Caption: terjemahkan kode upload PHP menjadi pesan operasional yang mudah ditelusuri. */
function paymentProofUploadErrorMessage(int $error): string
{
    return match ($error) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Ukuran bukti pembayaran terlalu besar',
        UPLOAD_ERR_PARTIAL => 'Upload bukti pembayaran terputus sebelum selesai',
        UPLOAD_ERR_NO_FILE => 'Bukti pembayaran belum dipilih',
        UPLOAD_ERR_NO_TMP_DIR => 'Folder sementara upload tidak tersedia di server',
        UPLOAD_ERR_CANT_WRITE => 'Server tidak dapat menulis file bukti pembayaran',
        UPLOAD_ERR_EXTENSION => 'Upload bukti pembayaran dihentikan oleh ekstensi server',
        default => 'Upload bukti pembayaran gagal (kode ' . $error . ')',
    };
}

/** Caption: simpan gambar bukti ke folder pembayaran bersama dan kembalikan URL publiknya. */
function storeJobPaymentProof(array $file, int $jobId, string $orderNumber, string $source = 'payment'): string
{
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        throw new PaymentProofUploadException(paymentProofUploadErrorMessage($error));
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) throw new PaymentProofUploadException('File bukti pembayaran kosong');
    if ($size > JOB_PAYMENT_PROOF_MAX_BYTES) {
        throw new PaymentProofUploadException('Ukuran bukti pembayaran maksimal 8 MB');
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    $finfo = function_exists('finfo_open') ? @finfo_open(FILEINFO_MIME_TYPE) : false;
    $mime = $finfo
        ? (string)@finfo_file($finfo, $tmpPath)
        : (function_exists('mime_content_type') ? (string)@mime_content_type($tmpPath) : '');
    if ($finfo) @finfo_close($finfo);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) {
        throw new PaymentProofUploadException('Bukti pembayaran harus berupa JPG, PNG, atau WEBP');
    }

    if (!is_dir(JOB_PAYMENT_PROOF_DIR) && !@mkdir(JOB_PAYMENT_PROOF_DIR, 0775, true) && !is_dir(JOB_PAYMENT_PROOF_DIR)) {
        throw new PaymentProofUploadException('Folder bukti pembayaran belum tersedia di server', 500);
    }
    if (!is_writable(JOB_PAYMENT_PROOF_DIR)) {
        throw new PaymentProofUploadException('Folder bukti pembayaran tidak dapat ditulis oleh server', 500);
    }

    $sourceSlug = strtolower((string)preg_replace('/[^a-z0-9]+/i', '-', $source));
    $sourceSlug = trim($sourceSlug, '-') ?: 'payment';
    $orderSlug = (string)preg_replace('/[^A-Za-z0-9]+/', '-', $orderNumber);
    $orderSlug = trim($orderSlug, '-') ?: ('job-' . $jobId);
    $random = substr(bin2hex(random_bytes(4)), 0, 8);
    $filename = $sourceSlug . '-' . $orderSlug . '-' . date('Ymd-His') . '-' . $random . '.' . $extensions[$mime];
    $target = JOB_PAYMENT_PROOF_DIR . '/' . $filename;

    if (!move_uploaded_file($tmpPath, $target)) {
        throw new PaymentProofUploadException('Gagal menyimpan bukti pembayaran ke penyimpanan permanen', 500);
    }

    @chmod($target, 0644);
    if (function_exists('jobStampImageTimestamp')) {
        jobStampImageTimestamp($target, ($orderNumber ?: ('Job #' . $jobId)) . ' Pembayaran');
    }

    return JOB_PAYMENT_PROOF_URL . '/' . $filename;
}

/** Caption: ubah URL bukti lama menjadi path lokal tanpa mengizinkan traversal folder. */
function jobPaymentProofLocalPath(?string $proofUrl): ?string
{
    $url = trim((string)$proofUrl);
    if ($url === '') return null;
    $path = parse_url($url, PHP_URL_PATH) ?: $url;
    if (!str_starts_with($path, '/')) $path = '/' . ltrim($path, '/');
    if (str_contains($path, '..')) return null;

    $allowedPrefixes = ['/payment/', '/designs/bukti-pembayaran/', '/designs/bukti-pelunasan/', '/designs/bukti-tf/'];
    foreach ($allowedPrefixes as $prefix) {
        if (str_starts_with($path, $prefix)) return __DIR__ . $path;
    }
    return null;
}

/** Caption: tandai URL lokal yang sudah tidak memiliki file agar UI tidak menyembunyikan masalah. */
function jobPaymentProofUrlExists(?string $proofUrl): bool
{
    $url = trim((string)$proofUrl);
    if ($url === '') return false;
    $localPath = jobPaymentProofLocalPath($url);
    return $localPath === null ? filter_var($url, FILTER_VALIDATE_URL) !== false : is_file($localPath);
}

/** Caption: manifest menjadi indeks pemulihan jika relasi database pernah terputus. */
function rememberJobPaymentProof(int $jobId, ?string $proofUrl): void
{
    if ($jobId <= 0 || !$proofUrl) return;
    $manifestDir = __DIR__ . '/payment';
    if (!is_dir($manifestDir) && !@mkdir($manifestDir, 0775, true) && !is_dir($manifestDir)) return;

    $manifestPath = $manifestDir . '/manifest.json';
    $handle = @fopen($manifestPath, 'c+');
    if (!$handle) return;
    try {
        if (!flock($handle, LOCK_EX)) return;
        $raw = stream_get_contents($handle);
        $manifest = json_decode($raw ?: '{}', true);
        if (!is_array($manifest)) $manifest = [];
        if (!isset($manifest[$jobId]) || !is_array($manifest[$jobId])) $manifest[$jobId] = [];
        if (!in_array($proofUrl, $manifest[$jobId], true)) $manifest[$jobId][] = $proofUrl;
        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        fflush($handle);
        flock($handle, LOCK_UN);
    } finally {
        fclose($handle);
    }
}
