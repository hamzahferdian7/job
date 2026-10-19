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

    foreach (['mediaUrl', 'imageUrl', 'documentUrl', 'fileUrl', 'media', 'image'] as $key) {
        $source = waPendingDisplayText($payload[$key] ?? '', 4000);
        if ($source === '') continue;
        if (str_starts_with($source, 'data:')) return 'Lampiran media';
        $path = (string)(parse_url($source, PHP_URL_PATH) ?? '');
        $name = rawurldecode(basename($path));
        if ($name !== '' && $name !== '/') return mb_substr($name, 0, 240);
        return 'Lampiran media';
    }
    return '';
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
        'preferred_session' => waPendingDisplayText($displayPayload['_preferred_session'] ?? '', 120),
        'strict_session' => !empty($displayPayload['_strict_session']),
    ];
}
