<?php
/** Caption unit: normalisasi webhook diuji tanpa menulis database produksi atau mengirim WhatsApp. */

require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentReconciliationException.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/WebhookInput.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/BrimoNotificationParser.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/BrimoListenerRepository.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentProofOcr.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentAmbiguity.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/MacroDroidTemplate.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentReconciliationService.php';

use App\PaymentReconciliation\BrimoNotificationParser;
use App\PaymentReconciliation\PaymentAmbiguity;
use App\PaymentReconciliation\PaymentProofOcr;
use App\PaymentReconciliation\MacroDroidTemplate;
use App\PaymentReconciliation\PaymentReconciliationService;
use App\PaymentReconciliation\WebhookInput;

function reconciliationAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

reconciliationAssert(WebhookInput::phone('0812-3456-7890') === '6281234567890', 'Nomor lokal harus menjadi format 62.');
reconciliationAssert(WebhookInput::phone('6281234567890@s.whatsapp.net') === '6281234567890', 'JID Evolution harus dibersihkan.');
reconciliationAssert(WebhookInput::phone('1234') === '', 'Nomor pendek harus ditolak.');
reconciliationAssert(WebhookInput::phone('199000000000001@lid') === '', 'LID harus di-resolve sebelum dipakai sebagai nomor.');
reconciliationAssert(WebhookInput::whatsapp([
    'sender' => '6280000000001', 'type' => 'image',
    'event_id' => 'main:false_120000000000000001@g.us_message_6280000000001@c.us',
])['is_group'] === true, 'Pesan grup dengan sender pribadi harus tetap dikenali dari envelope.');
reconciliationAssert(WebhookInput::whatsapp([
    'sender' => '6280000000001', 'type' => 'image',
    'data' => ['key' => ['remoteJid' => '120000000000000001@g.us']],
])['is_group'] === true, 'Payload Evolution harus mengenali grup dari remoteJid.');
reconciliationAssert(PaymentProofOcr::referenceMatchesWithOcrVariation('20260115ABCFIXS1', '20260115ABCFIX51'), 'S dan 5 di referensi panjang merupakan variasi OCR.');
reconciliationAssert(!PaymentProofOcr::referenceMatchesWithOcrVariation('20260115ABCFIX51', '20260115ABCFIX52'), 'Referensi berbeda tetap harus terpisah.');
reconciliationAssert(WebhookInput::amount('Rp 2.000.000,00') === 2000000.0, 'Format rupiah dengan sen harus dibaca benar.');
reconciliationAssert(WebhookInput::amount(['2000000']) === 0.0, 'Struktur nominal non-skalar harus ditolak tanpa warning.');
reconciliationAssert(WebhookInput::amountFromText('Sudah tf Rp2.000.000 untuk JO-1') === 2000000.0, 'Nominal pesan WA harus terbaca.');
reconciliationAssert(WebhookInput::amountFromText('Nomor saya 081234567890') === 0.0, 'Nomor telepon tidak boleh dianggap nominal.');
// Nominal dalam percakapan belum membuktikan uang sudah dikirim.
foreach (['Belum transfer Rp123.456', 'TF Rp123.456 gagal', 'Sudah transfer Rp123.456?', 'Harga Rp123.456'] as $text) {
    $result = (new PaymentProofOcr())->read(['message_type' => 'TEXT', 'message_text' => $text, 'explicit_amount' => 123456], null);
    reconciliationAssert($result['is_payment_proof'] === false, 'Teks tanpa konfirmasi tidak boleh menghasilkan pembayaran.');
}
$confirmed = (new PaymentProofOcr())->read(['message_type' => 'TEXT', 'message_text' => 'Sudah tf Rp123.456'], null);
reconciliationAssert($confirmed['amount'] === 123456.0, 'Konfirmasi transfer tetap terbaca.');
reconciliationAssert(WebhookInput::timestamp(1792287600000) === '2026-10-18 08:40:00', 'Epoch milidetik MacroDroid harus menjadi waktu WIB.');
reconciliationAssert(BrimoNotificationParser::creditClock(
    'Sobat BRI! Dana Rp4.351.000 masuk ke rekening 123456789012345 pada 15/01/2026 17:22:18',
    '2026-01-15 20:00:00'
) === '2026-01-15 17:22:18', 'Notifikasi susulan harus memakai jam asli kredit.');
reconciliationAssert(BrimoNotificationParser::creditClock('Dana masuk', '2026-01-15 20:00:00')
    === '2026-01-15 20:00:00', 'Tanggal yang absen harus memakai waktu notifikasi.');

$brimo = WebhookInput::brimo([
    'source' => 'brimo',
    'event_id' => 'brimo-test-1',
    'amount' => 2000000,
    'type' => 'CR',
    'timestamp' => '2026-10-18 08:40:00',
    'raw_text' => 'Dana masuk Rp2.000.000',
]);
reconciliationAssert($brimo['amount'] === 2000000.0 && $brimo['type'] === 'CR', 'Payload BRImo sah harus dinormalisasi.');

$rawBrimo = WebhookInput::brimo([
    'source' => 'brimo',
    'timestamp' => '2026-10-18 08:40:00',
    'raw_text' => 'Dana masuk sebesar Rp2.000.000 ke rekening Anda',
]);
reconciliationAssert($rawBrimo['amount'] === 0.0 && $rawBrimo['type'] === '', 'Payload mentah tidak boleh dipaksa memiliki nominal palsu.');

$fallbackCalls = 0;
$parser = new BrimoNotificationParser();
$parsedLocal = $parser->parse($rawBrimo, static function () use (&$fallbackCalls): array {
    $fallbackCalls++;
    return ['error' => 'Fallback tidak seharusnya dipanggil.'];
});
reconciliationAssert($parsedLocal['is_credit'] === true && $parsedLocal['amount'] === 2000000.0, 'Parser lokal harus membaca dana masuk.');
reconciliationAssert($parsedLocal['parse_method'] === 'REGEX' && $fallbackCalls === 0, 'AI tidak boleh dipanggil jika regex berhasil.');

$parsedAi = $parser->parse(WebhookInput::brimo([
    'source' => 'brimo',
    'raw_text' => 'Pemberitahuan transaksi baru dengan nilai dua juta',
]), static fn(): array => [
    'is_credit' => true,
    'amount' => 2000000,
    'confidence' => 0.94,
    'reason' => 'Dana masuk teridentifikasi.',
]);
reconciliationAssert($parsedAi['is_credit'] === true && $parsedAi['parse_method'] === 'AI', 'AI fallback harus dipakai untuk teks ambigu.');

$parsedDebit = $parser->parse(WebhookInput::brimo([
    'source' => 'brimo',
    'raw_text' => 'Pembayaran berhasil Rp250.000',
]), static function () use (&$fallbackCalls): array {
    $fallbackCalls++;
    return ['is_credit' => true, 'amount' => 250000, 'confidence' => 1, 'reason' => 'Tidak boleh dipanggil'];
});
reconciliationAssert($parsedDebit['is_credit'] === false && $parsedDebit['transaction_type'] === 'DB', 'Debit jelas harus diabaikan tanpa AI.');

// Caption setor tunai: kredit milik pemilik rekening wajib masuk Trash tanpa meminta keputusan AI.
$cashDepositFallbackCalls = 0;
$cashDeposit = $parser->parse(WebhookInput::brimo([
    'source' => 'brimo',
    'amount' => 8900000,
    'type' => 'CR',
    'raw_text' => 'Setor Tunai Tanpa Kartu ke rekening tujuan 1531 sebesar Rp8.900.000 BERHASIL.',
]), static function () use (&$cashDepositFallbackCalls): array {
    $cashDepositFallbackCalls++;
    return ['is_credit' => true, 'amount' => 8900000, 'confidence' => 1, 'reason' => 'Tidak boleh dipanggil'];
});
reconciliationAssert($cashDeposit['is_credit'] === false && $cashDeposit['soft_delete'] === true, 'Setor tunai harus ditandai untuk Trash, bukan pencocokan.');
reconciliationAssert($cashDeposit['amount'] === 8900000.0, 'Nominal setor tunai harus tetap disimpan sebagai jejak audit.');
reconciliationAssert($cashDeposit['parse_method'] === 'REGEX' && $cashDepositFallbackCalls === 0, 'Setor tunai harus diputuskan parser lokal sebelum payload kredit dan AI.');

// Caption transfer keluar: empat digit sumber yang sama dengan rekening listener wajib mengalahkan label kredit payload.
$ownAccountFallbackCalls = 0;
$ownAccountTransfer = WebhookInput::brimo([
    'source' => 'brimo',
    'amount' => 5000000,
    'type' => 'CR',
    'raw_text' => 'Transfer dari XXXXXXXXXXX1531 dengan nomor rekening tujuan XXXXXX7081 sebesar Rp5.000.000,00 BERHASIL.',
]);
$ownAccountTransfer['listener_bank_account_last4'] = '1531';
$parsedOwnAccountTransfer = $parser->parse($ownAccountTransfer, static function () use (&$ownAccountFallbackCalls): array {
    $ownAccountFallbackCalls++;
    return ['is_credit' => true, 'amount' => 5000000, 'confidence' => 1, 'reason' => 'Tidak boleh dipanggil'];
});
reconciliationAssert($parsedOwnAccountTransfer['is_credit'] === false && $parsedOwnAccountTransfer['transaction_type'] === 'DB', 'Transfer dari rekening listener sendiri harus diabaikan sebagai debit.');
reconciliationAssert($parsedOwnAccountTransfer['amount'] === 5000000.0 && $parsedOwnAccountTransfer['parse_method'] === 'REGEX', 'Nominal pengeluaran rekening sendiri harus tetap tersedia untuk audit.');
reconciliationAssert($ownAccountFallbackCalls === 0, 'Transfer keluar yang jelas tidak boleh memakai fallback AI.');

// Caption Top Up DANA: pengeluaran dompet digital wajib diabaikan sebelum parser mempercayai payload kredit.
$topUpFallbackCalls = 0;
$parsedTopUp = $parser->parse(WebhookInput::brimo([
    'source' => 'brimo',
    'amount' => 100000,
    'type' => 'CR',
    'raw_text' => 'Transaksi Top Up DANA 080000000000 sebesar Rp100.000,00 BERHASIL.',
]), static function () use (&$topUpFallbackCalls): array {
    $topUpFallbackCalls++;
    return ['is_credit' => true, 'amount' => 100000, 'confidence' => 1, 'reason' => 'Tidak boleh dipanggil'];
});
reconciliationAssert($parsedTopUp['is_credit'] === false && $parsedTopUp['transaction_type'] === 'DB', 'Top Up DANA harus diabaikan sebagai debit.');
reconciliationAssert($parsedTopUp['amount'] === 100000.0 && $topUpFallbackCalls === 0, 'Nominal Top Up DANA harus tersimpan untuk audit tanpa masuk pencocokan atau fallback AI.');

// Caption dana masuk: nomor rekening pada tujuan tidak boleh keliru dianggap sebagai rekening sumber.
$incomingToOwnAccount = WebhookInput::brimo([
    'source' => 'brimo',
    'amount' => 750000,
    'type' => 'CR',
    'raw_text' => 'Sobat BRI! Dana Rp750.000 masuk ke rekening XXXXXXXXXXX1531.',
]);
$incomingToOwnAccount['listener_bank_account_last4'] = '1531';
$parsedIncomingToOwnAccount = $parser->parse($incomingToOwnAccount);
reconciliationAssert($parsedIncomingToOwnAccount['is_credit'] === true && $parsedIncomingToOwnAccount['amount'] === 750000.0, 'Dana masuk ke rekening listener harus tetap menjadi kredit.');

// Caption snapshot: catatan lama tetap menghasilkan posisi saat cocok tanpa memakai total Nota yang sudah berubah.
$serviceReflection = new ReflectionClass(PaymentReconciliationService::class);
$serviceWithoutDatabase = $serviceReflection->newInstanceWithoutConstructor();
$snapshotMethod = $serviceReflection->getMethod('paymentSnapshotFromMatchNote');
$dpSnapshot = $snapshotMethod->invoke(
    $serviceWithoutDatabase,
    'Nominal dan waktu cocok dengan mutasi BRImo. Status: DP, sisa Rp 2.500.000',
    4000000.0
);
reconciliationAssert($dpSnapshot['net_total'] === 6500000.0 && $dpSnapshot['remaining_amount'] === 2500000.0, 'Snapshot DP harus mempertahankan total dan sisa saat pencocokan.');
$lunasSnapshot = $snapshotMethod->invoke($serviceWithoutDatabase, 'Status: Lunas', 1000000.0);
reconciliationAssert($lunasSnapshot['status'] === 'LUNAS' && $lunasSnapshot['net_total'] === 1000000.0, 'Snapshot lunas harus mempertahankan total saat pencocokan.');
$overpaymentSnapshot = $snapshotMethod->invoke($serviceWithoutDatabase, 'Status: Lebih bayar Rp 23.563', 6420713.0);
reconciliationAssert($overpaymentSnapshot['status'] === 'LEBIH_BAYAR' && $overpaymentSnapshot['net_total'] === 6397150.0, 'Snapshot lebih bayar harus mempertahankan saldo dan total saat pencocokan.');

$wa = WebhookInput::whatsapp([
    'provider' => 'evolution',
    'data' => [
        'key' => ['id' => 'MSG-1', 'remoteJid' => '6281234567890@s.whatsapp.net', 'fromMe' => false],
        'messageTimestamp' => 1792287600,
        'message' => ['imageMessage' => ['caption' => 'TF Rp2.000.000', 'mimetype' => 'image/jpeg', 'url' => 'https://media.example/proof.jpg']],
    ],
]);
reconciliationAssert($wa['sender_phone'] === '6281234567890', 'Nomor Evolution harus dinormalisasi.');
reconciliationAssert($wa['message_type'] === 'IMAGE' && $wa['external_id'] === 'MSG-1', 'Media dan ID Evolution harus dipetakan.');

$outgoing = WebhookInput::whatsapp(['sender' => '081234567890', 'direction' => 'out', 'message' => 'test']);
reconciliationAssert($outgoing['direction'] === 'out', 'Pesan keluar harus tetap dikenali sebagai keluar.');

$ocrResult = PaymentProofOcr::parseModelResponse(
    '```json' . "\n" . '{"is_payment_proof":true,"amount":10123,"transaction_at":"2026-10-18 11:23:06","reference_number":"234103750766"}' . "\n" . '```',
    '2026-10-18 12:01:00'
);
reconciliationAssert($ocrResult['amount'] === 10123.0, 'OCR JSON harus membaca nominal DP.');
reconciliationAssert($ocrResult['transaction_at'] === '2026-10-18 11:23:06', 'Waktu transaksi pada bukti harus menjadi waktu pencocokan.');
reconciliationAssert($ocrResult['is_payment_proof'] === true, 'AI harus menandai bukti pembayaran secara eksplisit.');
reconciliationAssert($ocrResult['reference_number'] === '234103750766', 'AI harus meneruskan nomor referensi untuk deduplikasi.');

$localProof = PaymentProofOcr::parseLocalText(
    "Transfer berhasil\nNominal Rp10.123\n18/10/2026 11:23:06\nNomor Referensi 12345",
    '2026-10-18 12:01:00'
);
reconciliationAssert($localProof['is_payment_proof'] === true && $localProof['amount'] === 10123.0, 'Tesseract lokal harus menerima bukti yang jelas tanpa AI.');
reconciliationAssert($localProof['transaction_at'] === '2026-10-18 11:23:06', 'Tesseract lokal harus membaca waktu transaksi.');
reconciliationAssert($localProof['reference_number'] === '12345', 'Tesseract lokal harus membaca nomor referensi transfer.');

// Caption bukti BRImo: tanda koma setelah nama bulan tidak boleh membuang waktu transaksi.
$brimoProof = PaymentProofOcr::parseLocalText(
    "Transaksi Berhasil\n18 Oktober, 2026; 11:22:56 WIB\nNominal Rp10.123\nNo. Ref 234103750766",
    '2026-10-18 13:34:13'
);
reconciliationAssert($brimoProof['transaction_at'] === '2026-10-18 11:22:56', 'Waktu bukti BRImo dengan nama bulan dan koma harus terbaca.');
reconciliationAssert($brimoProof['reference_number'] === '234103750766', 'Label No. Ref pada bukti BRImo harus dinormalisasi.');

$ordinaryImage = PaymentProofOcr::parseLocalText(
    'Contoh pagar minimalis bahan galvanis warna hitam untuk halaman rumah pelanggan',
    '2026-10-18 12:01:00'
);
reconciliationAssert($ordinaryImage['is_payment_proof'] === null, 'OCR lokal tidak boleh menolak gambar sebelum AI vision memeriksanya.');

// Caption foto layar: nominal yang terbaca tanpa penanda berhasil wajib diteruskan ke AI, bukan dibuang.
$phonePhoto = PaymentProofOcr::parseLocalText(
    "Rp1.000.000\nNo. Ref 231327563510\nSumber Dana IKRIMATUS SHOLIHAH\nTujuan M. HAMZAH FERDIAN NU\nTransfer Bank BRI",
    '2026-10-14 14:11:04'
);
reconciliationAssert($phonePhoto['is_payment_proof'] === null, 'Foto layar yang OCR-nya tidak lengkap harus masuk fallback AI.');
reconciliationAssert($phonePhoto['reference_number'] === '231327563510', 'Nomor referensi lokal tetap dibawa saat AI diperlukan.');

$aiRejected = PaymentProofOcr::parseModelResponse(
    '{"is_payment_proof":false,"amount":0,"transaction_at":null}',
    '2026-10-18 12:01:00'
);
reconciliationAssert($aiRejected['is_payment_proof'] === false && $aiRejected['amount'] === 0.0, 'AI harus dapat menolak gambar biasa tanpa membentuk pembayaran.');

$staleOcr = PaymentProofOcr::parseModelResponse(
    '{"is_payment_proof":true,"amount":10123,"transaction_at":"2026-09-01 11:23:06"}',
    '2026-10-18 12:01:00'
);
reconciliationAssert($staleOcr['transaction_at'] === null, 'Waktu OCR di luar tujuh hari harus ditolak.');

// Caption pilihan ambigu: heuristik mengurutkan kandidat, sedangkan pelanggan tetap mengesahkan dengan angka.
$ambiguityTargets = [
    ['reference' => 'JO-001', 'customer_name' => 'Pak Bos', 'status' => 'PROSES_CUTTING', 'net_total' => 30000, 'paid_amount' => 0, 'remaining_amount' => 30000],
    ['reference' => 'SQ-003', 'customer_name' => 'Pak Bos', 'status' => 'PENAWARAN', 'net_total' => 20000, 'paid_amount' => 0, 'remaining_amount' => 20000],
    ['reference' => 'JO-002', 'customer_name' => 'Pak Bos', 'status' => 'SIAP_JEMPUT', 'net_total' => 50000, 'paid_amount' => 10123, 'remaining_amount' => 39877],
];
$rankedTargets = PaymentAmbiguity::visibleCandidates($ambiguityTargets, 10123);
reconciliationAssert($rankedTargets[0]['reference'] === 'SQ-003', 'DP mendekati 50% pada Penawaran harus tampil lebih dahulu.');
reconciliationAssert(PaymentAmbiguity::choiceNumber('2') === 2, 'Angka tunggal harus diterima sebagai pilihan.');
reconciliationAssert(PaymentAmbiguity::choiceNumber('pilih 2') === 2, 'Kata pilih boleh mendahului angka.');
reconciliationAssert(PaymentAmbiguity::choiceNumber('No 1') === 1, 'Balasan No 1 harus diterima sebagai pilihan.');
reconciliationAssert(PaymentAmbiguity::choiceNumber('Nomor 3 aja') === 3, 'Balasan nomor yang singkat harus diterima.');
reconciliationAssert(PaymentAmbiguity::choiceNumber('No 4 tidak ada, No 1 aja') === null, 'Dua angka berbeda tidak boleh dipilih secara otomatis.');
reconciliationAssert(PaymentAmbiguity::choiceNumber('081234567890') === null, 'Nomor telepon tidak boleh dianggap pilihan.');
$ambiguityPrompt = PaymentAmbiguity::prompt(10123, $rankedTargets);
reconciliationAssert(str_contains($ambiguityPrompt, "*Balas angka saja:*\n\n1. "), 'Instruksi tebal harus berjarak satu baris dari daftar.');
reconciliationAssert(str_contains($ambiguityPrompt, 'SQ-003'), 'Daftar pilihan harus membawa nomor SQ atau JO.');
reconciliationAssert(!str_contains($ambiguityPrompt, 'Pak Bos'), 'Daftar pilihan tidak perlu mengulang nama pelanggan.');
reconciliationAssert(str_contains($ambiguityPrompt, 'SQ-003 | Penawaran | Rp20.000'), 'Daftar harus berisi nomor order, status, dan nominal.');
$invalidAmbiguityPrompt = PaymentAmbiguity::prompt(10123, $rankedTargets, true);
reconciliationAssert(str_starts_with($invalidAmbiguityPrompt, 'Pilihan tidak tersedia.'), 'Jawaban nonangka harus ditolak tanpa mengalokasikan pembayaran.');
$matchedReply = PaymentAmbiguity::matchedReply(10123, ['reference' => 'JO-003', 'customer_name' => 'Pak Bos'], [
    'status' => 'DP',
    'remaining_amount' => 15477,
]);
reconciliationAssert(str_starts_with($matchedReply, 'Pembayaran Rp10.123 sudah tercatat untuk JO-003.'), 'Pilihan sah harus langsung mengonfirmasi pembayaran tercatat.');
reconciliationAssert(str_contains($matchedReply, 'Sisa Rp15.477'), 'Konfirmasi DP harus menyebut sisa tagihan.');

$debit = $parser->parse(WebhookInput::brimo([
    'source' => 'brimo',
    'amount' => 1000,
    'type' => 'DB',
    'raw_text' => 'debit',
]));
reconciliationAssert($debit['is_credit'] === false, 'Mutasi debit disimpan sebagai diabaikan, bukan masuk rekonsiliasi.');

// Caption templat perangkat: file hasil unduh membawa token tujuan tanpa menyisakan data perangkat contoh.
$macroTemplate = new MacroDroidTemplate(dirname(__DIR__) . '/templates/macrodroid-brimo-listener.mdr');
$testDeviceToken = 'brimo_' . str_repeat('a', 64);
$macroDownload = $macroTemplate->render($testDeviceToken, [
    'id' => 2,
    'sales_name' => 'Marnoto',
    'owner_name' => 'Marnoto',
    'device_label' => 'HP BRImo Marnoto •••678',
    'bank_account_last4' => '1504',
]);
$macroData = json_decode($macroDownload['content'], true, 512, JSON_THROW_ON_ERROR);
$macroJson = (string)$macroDownload['content'];
reconciliationAssert($macroDownload['filename'] === 'MacroDroid_BRImo_Marnoto_1504.mdr', 'Nama file harus menunjukkan pemilik dan rekening tujuan.');
reconciliationAssert(str_contains($macroData['macroList'][0]['m_name'], 'Marnoto'), 'Nama macro harus menunjukkan rekening tujuan.');
reconciliationAssert(substr_count($macroJson, $testDeviceToken) === 1, 'Token perangkat hanya boleh muncul pada satu header webhook.');
reconciliationAssert(!str_contains($macroJson, '__BRIMO_WEBHOOK_TOKEN__'), 'Placeholder tidak boleh tersisa pada file unduhan.');
reconciliationAssert(!str_contains($macroJson, 'dry_run'), 'File siap pakai tidak boleh berhenti pada mode uji.');

echo "payment-reconciliation unit: normalisasi BRImo dan WhatsApp lulus\n";

// Suara HP mengikuti snapshot valid dan tidak membacakan jawaban autentikasi.
$fixture = ['customer_name' => 'Rina', 'customer_address' => 'Kota', 'amount' => 123000];
$voice = \App\PaymentReconciliation\BrimoVoice::class;
reconciliationAssert($voice::sentence($fixture + ['match_note' => 'Status: DP, sisa Rp77.000']) === 'DP masuk, Rina, Kota, sejumlah 123000 rupiah.', 'Bacakan nominal transfer, bukan sisa tagihan.');
reconciliationAssert($voice::sentence($fixture + ['match_note' => 'Status: Lunas']) === 'Rina, Kota, lunas.', 'Lunas harus memakai posisi saat cocok.');
reconciliationAssert($voice::sentence($fixture + ['match_note' => 'Belum cocok']) === null, 'Status tidak pasti harus senyap.');
$withVoice = $voice::addMacro($macroDownload, 'fixture');
$macros = json_decode($withVoice['content'], true, 512, JSON_THROW_ON_ERROR)['macroList'];
reconciliationAssert(count($macros) === 2 && $macros[1]['m_triggerList'][0]['m_seconds'] === 60, 'Pemicu suara perlu menunggu bukti WA yang datang belakangan.');
$actions = $macros[1]['m_actionList'];
reconciliationAssert($actions[1]['requestConfig']['headerParams'][0]['paramName'] === 'X-Brimo-Voice' && $actions[1]['requestConfig']['queryParams'] === [], 'Izin suara terpisah dari token pengirim.');
reconciliationAssert($actions[2]['m_classType'] === 'SpeakTextAction' && $actions[2]['m_constraintList'][0]['m_intValue'] === 200, 'Hanya HTTP 200 boleh dibacakan.');
