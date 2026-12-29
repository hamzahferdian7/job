<?php

/**
 * Caption: nilai operasional antrean dibatasi dan dibersihkan sebelum tampil
 * di browser; metadata internal serta payload mentah tetap berada di server.
 */
function waPendingDisplayText($value, int $maxLength = 20000): string
{
    if (!is_scalar($value)) return '';
    $text = str_replace("\0", '', trim((string)$value));
    return mb_substr($text, 0, $maxLength);
}

/** Caption: field tujuan lama dan baru dibaca berurutan agar antrean lama tetap dapat dijelaskan. */
function waPendingDestination(array $payload): string
{
    foreach (['number', 'to', 'recipient', 'phone', 'chatId'] as $key) {
        $value = waPendingDisplayText($payload[$key] ?? '', 160);
        if ($value !== '') return $value;
    }
    return '';
}

/** Caption: nama lampiran diturunkan tanpa mengirim URL lokal atau isi media ke browser. */
function waPendingMediaName(array $payload): string
{
    $filename = waPendingDisplayText($payload['filename'] ?? '', 240);
    if ($filename !== '') return basename(str_replace('\\', '/', $filename));

    $source = waPendingMediaSource($payload);
    if ($source !== '') {
        if (str_starts_with($source, 'data:')) return 'Lampiran media';
        $path = (string)(parse_url($source, PHP_URL_PATH) ?? '');
        $name = rawurldecode(basename($path));
        if ($name !== '' && $name !== '/') return mb_substr($name, 0, 240);
        return 'Lampiran media';
    }
    return '';
}

/** Caption: pratinjau dan nama file merujuk ke sumber yang sama dari antrean lama atau baru. */
function waPendingMediaSource(array $payload): string
{
    foreach (['mediaUrl', 'imageUrl', 'documentUrl', 'fileUrl', 'media', 'image'] as $key) {
        $value = $payload[$key] ?? null;
        if (is_string($value) && trim($value) !== '') return trim($value);
    }
    return '';
}

/** Caption: sumber hanya dibaca dari folder media lokal atau byte yang sudah berada dalam antrean. */
function waPendingMediaContent(string $source, string $root, array $trustedHosts): ?array
{
    $limit = 32 * 1024 * 1024;
    if (str_starts_with($source, 'data:')) {
        if (strlen($source) > ceil($limit / 3) * 4 + 120) return null;
        $parts = explode(',', $source, 2);
        if (count($parts) !== 2 || !str_ends_with($parts[0], ';base64')) return null;
        $bytes = base64_decode($parts[1], true);
        if (!$bytes || strlen($bytes) > $limit) return null;
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        return ['bytes' => $bytes, 'mime' => $mime, 'size' => strlen($bytes)];
    }

    $url = parse_url($source);
    if (!is_array($url)) return null;
    if (isset($url['scheme']) && !in_array($url['scheme'], ['http', 'https'], true)) return null;
    if (isset($url['host']) && !in_array(strtolower($url['host']), $trustedHosts, true)) return null;
    if (isset($url['scheme']) && !isset($url['host'])) return null;
    $path = rawurldecode($url['path'] ?? '');
    if (!preg_match('~^/(designs|audio|voice-messages|video)/~', $path, $matches) || str_contains($path, "\0")) return null;
    $mediaRoot = $root . '/' . $matches[1];
    $file = realpath($root . $path);
    if ($file === false || !str_starts_with($file, $mediaRoot . '/') || !is_file($file) || !is_readable($file)) return null;
    $size = filesize($file);
    if (!$size || $size > $limit) return null;
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file) ?: '';
    return ['file' => $file, 'mime' => $mime, 'size' => $size];
}

/** Caption: hanya gambar raster ditampilkan langsung agar dokumen aktif tetap berupa unduhan. */
function waPendingRasterPreview(string $mime): bool
{
    return in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true);
}

/**
 * Caption: presenter hanya mengembalikan data yang perlu dibaca operator.
 * API key, marker kebijakan pelanggan, dan URL media tidak pernah diekspos.
 */
function waPendingPresentRow(array $row, array $displayPayload): array
{
    $endpoint = waPendingDisplayText($row['endpoint'] ?? '', 120);
    $mediaName = waPendingMediaName($displayPayload);
    $isDocument = !empty($displayPayload['sendAsDocument']);
    $hasMedia = $mediaName !== '' || str_contains(strtolower($endpoint), 'media');
    $kind = $isDocument ? 'document' : ($hasMedia ? 'media' : 'message');
    $kindLabel = match ($kind) {
        'document' => 'Dokumen',
        'media' => 'Gambar atau media',
        default => 'Pesan teks',
    };

    return [
        'id' => (int)($row['id'] ?? 0),
        'context' => waPendingDisplayText($row['context'] ?? '', 250),
        'endpoint' => $endpoint,
        'attempts' => (int)($row['attempts'] ?? 0),
        'last_error' => waPendingDisplayText($row['last_error'] ?? '', 500),
        'created_at' => waPendingDisplayText($row['created_at'] ?? '', 40),
        'kind' => $kind,
        'kind_label' => $kindLabel,
        'destination' => waPendingDestination($displayPayload),
        'message' => waPendingDisplayText($displayPayload['message'] ?? ''),
        'caption' => waPendingDisplayText($displayPayload['caption'] ?? ''),
        'media_name' => $mediaName,
        'media_preview' => $hasMedia && (
            preg_match('/\.(?:jpe?g|png|webp|gif)$/iD', $mediaName) === 1
            || preg_match('~^data:image/(?:jpeg|png|webp|gif);base64,~i', waPendingMediaSource($displayPayload)) === 1
        ),
        'preferred_session' => waPendingDisplayText($displayPayload['_preferred_session'] ?? '', 120),
        'strict_session' => !empty($displayPayload['_strict_session']),
    ];
}
