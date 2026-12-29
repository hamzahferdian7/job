<?php

require_once dirname(__DIR__) . '/app/WhatsApp/SqDeliveryResult.php';

// Caption: transport tiruan menguji status SQ tanpa mengirim pesan WhatsApp.
foreach ([
    [200, ['success' => true, 'messageId' => 'simulasi', 'session' => 'main'], 'sent', null],
    [202, ['status' => 'queued'], 'queued', null],
    [200, ['success' => true, 'status' => 'queued'], 'queued', null],
    [200, ['success' => true], 'failed', 424],
    [200, ['messageId' => 'simulasi', 'session' => 'sales1'], 'failed', 424],
    [502, ['status' => 'queued'], 'failed', 424],
    [502, ['error' => 'WhatsApp belum dapat memproses permintaan.'], 'failed', 424],
    [404, ['error' => 'Nomor tujuan tidak terdaftar di WhatsApp.'], 'failed', 422],
    [401, ['error' => 'API key salah'], 'failed', 424],
] as [$status, $reply, $expectedState, $expectedStatus]) {
    $result = waSqDeliveryResult($status, $reply, 'main');
    if ($result['state'] !== $expectedState || ($result['status'] ?? null) !== $expectedStatus) {
        throw new RuntimeException("Hasil kirim SQ tidak sesuai untuk HTTP $status.");
    }
}

$result = waSqDeliveryResult(502, ['error' => 'Lampiran belum bisa diambil dari Job.'], 'main');
if (!str_contains($result['message'], 'mengambil gambar surat penawaran')) {
    throw new RuntimeException('Kegagalan mengambil gambar harus dapat dibedakan dari hasil kirim yang belum pasti.');
}
echo "wa-sq-delivery: ID pesan, antrean, dan kegagalan gateway tervalidasi.\n";
