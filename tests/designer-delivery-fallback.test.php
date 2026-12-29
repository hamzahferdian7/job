<?php

require_once dirname(__DIR__) . '/app/WhatsApp/DesignerDeliveryFallback.php';
require_once dirname(__DIR__) . '/app/WhatsApp/GroupDeliveryFallback.php';
require_once dirname(__DIR__) . '/app/WhatsApp/QcProductionDelivery.php';

/** Caption: assertion kontrak menampilkan penyebab yang spesifik saat urutan fallback berubah. */
function fallbackAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$direct = draftDesignerFallbackPlan('sales-a', '6285236812882', '628111111111', '628777777777', ['sales-a', 'main']);
fallbackAssert($direct['mode'] === 'direct', 'Sesi sales aktif harus mengirim langsung.');
fallbackAssert($direct['session'] === 'sales-a', 'Identitas sales aktif tidak boleh diganti.');
fallbackAssert($direct['target_number'] === '6285236812882', 'Tujuan langsung harus Desainer BCM.');

$toSales = draftDesignerFallbackPlan('sales-a', '6285236812882', '628111111111', '628777777777', ['main']);
fallbackAssert($toSales['mode'] === 'sales_handoff', 'WA Utama harus menitipkan ke nomor sales yang offline.');
fallbackAssert($toSales['session'] === 'main', 'Handoff tingkat satu wajib berasal dari WA Utama.');
fallbackAssert($toSales['target_number'] === '628111111111', 'Handoff tingkat satu wajib menuju nomor sales.');

$toMain = draftDesignerFallbackPlan('sales-a', '6285236812882', '628111111111', '628777777777', ['sales-b']);
fallbackAssert($toMain['mode'] === 'main_handoff', 'Sesi aktif lain harus menitipkan ke WA Utama.');
fallbackAssert($toMain['session'] === 'sales-b', 'Handoff tingkat dua harus memakai sesi lain yang aktif.');
fallbackAssert($toMain['target_number'] === '628777777777', 'Handoff tingkat dua wajib menuju nomor WA Utama.');

$adminFallback = draftDesignerFallbackPlan('main', '6285236812882', '', '628777777777', ['sales-b']);
fallbackAssert($adminFallback['mode'] === 'main_handoff', 'Admin offline harus menerima titipan di nomor WA Utama.');

$groupTarget = draftDesignerNormalizeTarget('120363999999999@g.us');
fallbackAssert($groupTarget === '120363999999999@g.us', 'ID grup Desainer BCM tidak boleh diubah menjadi nomor pribadi.');

$rifkiGroupSessions = draftGroupSessionCandidates('rifki');
fallbackAssert($rifkiGroupSessions === ['rifki', 'main'], 'Grup desain harus mencoba Rifki lalu WA Utama saja.');
fallbackAssert(draftGroupSessionCandidates('main') === ['main'], 'WA Utama tidak boleh muncul dua kali sebagai fallback grup.');
fallbackAssert(draftGroupSessionCandidates(null) === ['main'], 'Grup desain tanpa sesi sales harus memakai WA Utama.');

$original = "ORDER DESAIN\nDetail ukuran lengkap";
$handoffMessage = draftDesignerMessageForRoute($original, $toSales, 'JO-2026-001', 'Marnoto');
$firstLine = strtok($handoffMessage, "\n");
fallbackAssert(strlen($firstLine) <= 76, 'Instruksi handoff teks harus singkat.');
fallbackAssert(str_contains($handoffMessage, $original), 'Isi draft asli harus tetap utuh di bawah instruksi.');
$mediaCaption = draftDesignerReferenceCaptionForRoute($toMain, 2, 'JO-2026-001');
fallbackAssert(strlen($mediaCaption) <= 76, 'Caption media handoff harus singkat.');

try {
    draftDesignerFallbackPlan('sales-a', '6285236812882', '', '628777777777', ['main']);
    throw new RuntimeException('Nomor sales kosong seharusnya menghentikan handoff tingkat satu.');
} catch (RuntimeException $error) {
    fallbackAssert(str_contains($error->getMessage(), 'nomor WA sales'), 'Error nomor sales harus mudah ditroubleshoot.');
}

try {
    draftDesignerFallbackPlan('sales-a', '6285236812882', '628111111111', '628777777777', []);
    throw new RuntimeException('Semua sesi offline seharusnya menghentikan pengiriman.');
} catch (RuntimeException $error) {
    fallbackAssert(str_contains($error->getMessage(), 'tidak ada sesi WA lain'), 'Error seluruh sesi offline harus jelas.');
}

echo "designer-delivery-fallback: urutan sales, Utama, sesi aktif dan caption ringkas terkunci\n";

// Caption: kiriman QC lama memakai kontrak yang sama, sedangkan notifikasi pelanggan tetap terpisah.
$group = '120363999999999@g.us';
$order = 'JO-20261215-003';
$photo = ['number' => $group, 'caption' => "✅ *QC SELESAI*\n\n*{$order}*\nBarang siap dijemput. ", 'mediaUrl' => '/designs/qc-photos/foto.jpg'];
fallbackAssert(waQcProductionOrder('/send-media', "Foto QC $order", $photo) === $order, 'Antrean QC lama harus dikenali.');
fallbackAssert(waQcProductionOrder('/send-media', "Foto QC pelanggan siap jemput $order", $photo) === null, 'Notifikasi pelanggan tidak boleh masuk rute grup.');
fallbackAssert(waQcProductionOrder('/send-media', 'Foto QC lain', $photo + ['_qc_production_order' => 'BCM-1']) === 'BCM-1', 'Kiriman baru harus membawa identitas QC yang eksplisit.');
foreach ([
    [['sales-a', 'main'], 'sales-a', $group],
    [['main', 'sales-b'], 'main', '628111111111'],
    [['sales-b'], 'sales-b', '628777777777'],
] as [$ready, $sender, $destination]) {
    $route = draftDesignerFallbackPlan('sales-a', $group, '628111111111', '628777777777', $ready);
    $packet = waQcProductionPacket($photo, $route);
    $text = waQcProductionInstruction($route, $order, ['messageId' => 'foto-simulasi']);
    fallbackAssert($route['session'] === $sender && $packet['number'] === $destination, 'Identitas pengirim atau penerima foto QC keliru.');
    fallbackAssert($packet['mediaUrl'] === $photo['mediaUrl'], 'Foto asli harus ikut setiap rute.');
    if ($route['manual_forward']) {
        fallbackAssert($packet['caption'] === $photo['caption'], 'Foto titipan harus membawa caption asli tanpa instruksi.');
        fallbackAssert($text === [
            'number' => $destination, 'message' => "Teruskan ke grup produksi • {$order}", '_session_candidates' => [$sender],
        ], 'Instruksi terpisah harus mengikuti sesi dan penerima foto.');
        fallbackAssert(mb_strlen($text['message']) <= 72, 'Baris instruksi harus singkat.');
        fallbackAssert(waQcProductionInstruction($route, $order, ['queueId' => 123]) === null, 'Status masuk antrean belum mengonfirmasi foto.');
        fallbackAssert(waQcProductionInstruction($route, $order, ['success' => false]) === null, 'Foto yang gagal tidak boleh diikuti instruksi.');
    } else {
        fallbackAssert($packet === $photo, 'Paket langsung harus tetap utuh.');
        fallbackAssert($text === null, 'Kiriman langsung tidak perlu instruksi penerusan.');
    }
}
fallbackAssert(
    waQcHandoffCaption("Halo!\nPesanan siap dijemput.", "Teruskan ke pelanggan\n6281000000000")
        === "Halo!\nPesanan siap dijemput.\n\nTeruskan ke pelanggan\n6281000000000",
    'Titipan pelanggan harus diawali caption langsung sebelum petunjuk penerusan.'
);
fallbackAssert(waQcHandoffCaption('', 'Teruskan ke grup produksi') === 'Teruskan ke grup produksi', 'Caption kosong tidak perlu baris pemisah.');
fallbackAssert(waSalesContactPhone('0812 3456-7890') === '6281234567890', 'Nomor lokal sales harus dinormalisasi.');
fallbackAssert(waSalesContactPhone('120363000000000@g.us') === '', 'ID grup bukan nomor sales.');
fallbackAssert(waSalesContactPhone('123') === '', 'Nomor terlalu pendek harus ditolak.');
try {
    draftDesignerFallbackPlan('sales-a', $group, '628777777777', '628777777777', ['main', 'sales-b']);
    throw new LogicException('WA Utama tidak boleh memakai nomornya sendiri sebagai nomor sales.');
} catch (RuntimeException $error) {
    fallbackAssert(str_contains($error->getMessage(), 'nomor WA sales'), 'Nomor yang sama harus menahan kiriman.');
}
echo "qc-production-delivery: pengirim, penerima, foto dan caption tervalidasi\n";
