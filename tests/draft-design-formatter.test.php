<?php

require_once dirname(__DIR__) . '/app/WhatsApp/DraftDesignFormatter.php';

/**
 * Caption: assertion ringan menjaga format draft WA tanpa membutuhkan database
 * atau mengirim pesan sungguhan saat rangkaian tes aplikasi dijalankan.
 */
function assertDraftFormat(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$items = [
    ['panjang' => 266, 'lebar' => 60, 'tebal' => 1.5, 'qty' => 8],
    ['panjang' => 258, 'lebar' => 60, 'tebal' => 1.5, 'qty' => 1],
    ['panjang' => 260, 'lebar' => 60, 'tebal' => 1.5, 'qty' => 7, 'catatan' => 'Motif utama'],
    ['panjang' => 262, 'lebar' => 60, 'tebal' => 1.5, 'qty' => 1],
    ['panjang' => 195, 'lebar' => 60, 'tebal' => 1.5, 'qty' => 2],
    ['panjang' => 110, 'lebar' => 60, 'tebal' => 1.5, 'qty' => 1],
    ['panjang' => 272, 'lebar' => 240, 'tebal' => 2, 'qty' => 2, 'notes' => 'Pintu tarung'],
];

$table = draftDesignBuildSizeTable($items);
assertDraftFormat(str_contains($table, '|3 |260|60 |1.5|7x |'), 'Qty pada baris ukuran nomor 3 harus memakai akhiran x.');
assertDraftFormat(!str_contains($table, 'Catatan per item'), 'Label Catatan per item harus dihapus.');

$notes = draftDesignBuildNotes(['notes' => 'Catatan umum'], $items);
assertDraftFormat(str_starts_with($notes, 'Catatan umum'), 'Catatan umum harus tampil lebih dahulu.');
assertDraftFormat(str_contains($notes, 'NO 3. Motif utama'), 'Catatan item 3 harus memakai awalan NO.');
assertDraftFormat(str_contains($notes, 'NO 7. Pintu tarung'), 'Catatan item 7 harus berada di bagian Catatan.');

$legacyTemplate = "Telepon: {telepon}\nMaterial: {material}\nStatus Bahan: {status_bahan}\nDeadline: {deadline}\n{detail_ukuran}\nCatatan: {catatan}\nPDF Draft terlampir.\nSales: {nama_sales}";
$message = draftDesignRenderTemplate($legacyTemplate, [
    'detail_ukuran' => $table,
    'catatan' => $notes,
    'nama_sales' => 'Marnoto',
]);
foreach (['Telepon:', 'Material:', 'Status Bahan:', 'Deadline:', 'PDF Draft terlampir'] as $removedText) {
    assertDraftFormat(!str_contains($message, $removedText), "{$removedText} harus hilang dari draft.");
}
assertDraftFormat(str_contains($message, 'Sales: Marnoto'), 'Sales harus tetap tampil di pesan utama.');
assertDraftFormat(str_contains($message, "Catatan:\nCatatan umum"), 'Isi catatan harus dimulai pada baris di bawah label Catatan.');

$caption = draftDesignReferenceCaption(2, 'JO-20260901-003');
assertDraftFormat($caption === "Referensi 2 —\nJO-20260901-003", 'Caption referensi harus ringkas.');
assertDraftFormat(!str_contains($caption, 'Gambar'), 'Kata Gambar harus dihapus dari caption referensi.');
assertDraftFormat(!str_contains($caption, 'Sales:'), 'Sales harus dihapus dari caption referensi.');

$downloadUrl = draftDesignSizeDownloadUrl('https://job.barokahcncmadura.my.id/', 'B7K');
assertDraftFormat($downloadUrl === 'https://job.barokahcncmadura.my.id/d/B7K', 'Link DXF harus memakai kode tiga karakter yang aman untuk URL.');
$messageWithLink = draftDesignEnsureDownloadLink("Catatan:\nNO 3. Motif utama\n\n━━━━━━━━\n_Sales: Marnoto_", $downloadUrl);
assertDraftFormat(str_contains($messageWithLink, "Download ukuran {$downloadUrl}\n\n━━━━━━━━"), 'Link harus berada tepat sebelum garis Sales.');

echo "OK: format draft desain WhatsApp ringkas dan sesuai kontrak.\n";
