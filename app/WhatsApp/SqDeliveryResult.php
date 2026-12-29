<?php

/** Caption: status 424 menjaga rincian kegagalan dari gateway agar tetap tampil sebagai JSON di Dashboard. */
function waSqDeliveryResult(int $status, array $reply, string $session): array
{
    $accepted = in_array($status, [200, 202], true) && ($reply['success'] ?? true) !== false;
    if ($accepted && ($status === 202 || ($reply['status'] ?? '') === 'queued')) {
        return ['state' => 'queued'];
    }
    if ($accepted && is_string($reply['messageId'] ?? null) && trim($reply['messageId']) !== ''
        && ($reply['session'] ?? $reply['sessionId'] ?? $session) === $session) {
        return ['state' => 'sent'];
    }

    $reason = (string)($reply['error'] ?? $reply['message'] ?? '');
    if (in_array($status, [400, 404, 422], true)
        && preg_match('/Nomor (?:tujuan|WhatsApp).*(?:tidak (?:terdaftar|ditemukan|valid)|wajib diisi)/i', $reason)) {
        return ['state' => 'failed', 'status' => 422, 'message' => 'Periksa nomor WhatsApp pelanggan pada surat penawaran.'];
    }

    $message = match (true) {
        in_array($status, [401, 403], true) => 'Gateway WhatsApp menolak akses untuk sesi pengirim surat penawaran.',
        $status === 503 && str_contains($reason, 'Sesi belum terhubung') => 'Sesi WhatsApp pengirim belum terhubung.',
        str_contains($reason, 'Lampiran belum bisa diambil dari Job') => 'Gateway WhatsApp belum bisa mengambil gambar surat penawaran dari Dashboard.',
        str_contains($reason, 'Jenis atau ukuran lampiran tidak didukung') => 'WhatsApp tidak mendukung jenis atau ukuran gambar surat penawaran.',
        default => 'Pengiriman surat penawaran belum terkonfirmasi. Periksa chat di sesi pengirim sebelum mencoba lagi.',
    };
    return ['state' => 'failed', 'status' => 424, 'message' => $message];
}
