<?php

require_once dirname(__DIR__) . '/app/WhatsApp/DesignerDeliveryFallback.php';
require_once dirname(__DIR__) . '/app/WhatsApp/GroupDeliveryFallback.php';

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
