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

// Pesan teks memakai sesi dan tujuan yang sama, termasuk saat gambar masuk antrean.
$calls = [];
$send = static function(array $payload) use (&$calls): array {
    $calls[] = $payload;
    return ['code'=>200,'body'=>'{"messageId":"simulasi","session":"main"}'];
};
foreach (['failed'=>'skipped','queued'=>'sent','sent'=>'sent'] as $state=>$expected) {
    if (waSqPaymentState(['state'=>$state],'tautan','tujuan','main',$send) !== $expected) throw new RuntimeException('Urutan QRIS salah');
}
waSqPaymentState(['state'=>'sent'],null,'tujuan','main',$send);
if ($calls !== array_fill(0,2,['number'=>'tujuan','message'=>'tautan','session'=>'main','fromSession'=>'main'])) {
    throw new RuntimeException('Sesi atau tujuan pesan QRIS salah');
}
if (waSqPaymentState(['state'=>'sent'],'tautan','tujuan','main',fn()=>['code'=>503,'body'=>'']) !== 'failed'
    || waSqDeliveryResult(202,['session'=>'lain'],'main')['state'] !== 'failed') throw new RuntimeException('Status QRIS salah');

// Semua jalur memakai tautan biasa agar gateway tidak membuat perintah chat.
$source = file_get_contents(dirname(__DIR__).'/send-sq.php');
$page = file_get_contents(dirname(__DIR__).'/bayar-sq.php');
if (str_contains($source, 'sqQrisCode') || str_contains($page, 'Buka pembayaran')
    || !str_contains($source, '$salesPhoneNorm, $handoff[\'session\'] ?? \'\', $sendPayment)')
    || !str_contains($source, '$phone, $usedSession, $sendPayment)')) {
    throw new RuntimeException('RAB harus langsung membuka pilihan nominal dari tautan.');
}
foreach (['Pembayaran Melalui QRIS', 'logo-original.png', 'DP 50%', 'Lunasi', 'Nominal lain', 'amountValue.value', 'toLocaleString', 'BcmQris::choose'] as $part) {
    if (!str_contains($page, $part)) throw new RuntimeException('Pilihan nominal QRIS tidak lengkap.');
}
foreach ([$source, $page] as $text) {
    if (!str_contains($text, 'wajib kirim bukti transfer ke WhatsApp sales')) {
        throw new RuntimeException('Pengingat bukti transfer wajib muncul di WhatsApp dan halaman pembayaran.');
    }
}

// Kolom bebas harus menolak nilai di luar batas sebelum permintaan dikirim.
foreach (['<button disabled>Buat QRIS', 'validateAmount()', 'Number(raw) < min', 'Number(raw) > max', 'aria-invalid'] as $part) {
    if (!str_contains($page, $part)) throw new RuntimeException('Validasi langsung nominal QRIS tidak lengkap.');
}
