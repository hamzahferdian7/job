<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Order/QuotationMalReference.php';

use App\Order\QuotationMalReference;

/** Caption: kegagalan tes berhenti pada kontrak yang rusak agar mudah dilacak di CI. */
function assertQuotationMalReference(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$shapeA = [[0, 0], [1, 0], [1, 1], [0, 1]];
$shapeB = [[0.1, 0], [0.9, 0], [1, 1], [0, 1]];
$quotation = json_encode(['items' => [
    [
        'jenis' => 'polygon',
        'panjang' => 80,
        'lebar' => 256,
        'polygon_photo_reference_points' => $shapeA,
        'perspective_reference_url' => '/designs/sq-reference/a.jpg',
        'reference_transform' => 'photo-polygon-v5-clean-full-frame',
    ],
    [
        'jenis' => 'polygon',
        'panjang' => 90,
        'lebar' => 256,
        'polygon_photo_reference_points' => $shapeB,
        'perspective_reference_url' => '/designs/sq-reference/b.jpg',
        'reference_transform' => 'photo-polygon-v5-clean-full-frame',
    ],
]], JSON_THROW_ON_ERROR);

$job = json_encode(['items' => [
    [
        'jenis' => 'polygon',
        'panjang' => 90,
        'lebar' => 256,
        'harga_m2' => 310000,
        'polygon_photo_reference_points' => $shapeB,
    ],
    [
        'jenis' => 'polygon',
        'panjang' => 80,
        'lebar' => 256,
        'harga_m2' => 320000,
        'polygon_photo_reference_points' => $shapeA,
        'perspective_reference_url' => '/designs/nota/pilihan-operator.jpg',
        'reference_transform' => 'photo-polygon-v4-full-frame',
    ],
]], JSON_THROW_ON_ERROR);

$merged = json_decode((string)QuotationMalReference::mergeItemPayload($job, $quotation), true, 512, JSON_THROW_ON_ERROR);
$items = $merged['items'];
assertQuotationMalReference($items[0]['perspective_reference_url'] === '/designs/sq-reference/b.jpg', 'foto mengikuti geometri setelah baris diurutkan ulang');
assertQuotationMalReference($items[0]['reference_transform'] === 'photo-polygon-v5-clean-full-frame', 'jenis transformasi ikut dipulihkan');
assertQuotationMalReference((int)$items[0]['harga_m2'] === 310000, 'harga Nota tidak ditimpa oleh Penawaran');
assertQuotationMalReference($items[1]['perspective_reference_url'] === '/designs/nota/pilihan-operator.jpg', 'foto yang sudah dipilih operator tidak ditimpa');
assertQuotationMalReference($items[1]['reference_transform'] === 'photo-polygon-v4-full-frame', 'transformasi yang sudah ada tidak ditimpa');

$mixedGallery = '["/designs/sq-reference/a.jpg","/designs/motif/asli.jpg","/designs/sq-reference/b.jpg"]';
$filteredGallery = QuotationMalReference::filterReferenceGallery($mixedGallery, $quotation);
assertQuotationMalReference(
    json_decode((string)$filteredGallery, true, 512, JSON_THROW_ON_ERROR) === ['/designs/motif/asli.jpg'],
    'foto +Mal dibuang dari galeri tanpa membuang motif asli'
);

$refs = QuotationMalReference::transferReferenceGallery('', $mixedGallery, $quotation);
assertQuotationMalReference(
    json_decode((string)$refs, true, 512, JSON_THROW_ON_ERROR) === ['/designs/motif/asli.jpg'],
    'konversi SQ hanya membawa motif asli ke galeri Nota'
);
$manualRefs = QuotationMalReference::transferReferenceGallery(
    '["/designs/nota/manual.jpg"]',
    $mixedGallery,
    $quotation
);
assertQuotationMalReference($manualRefs === '["/designs/nota/manual.jpg"]', 'galeri motif Nota yang ada tetap dipertahankan');
assertQuotationMalReference(QuotationMalReference::mergeItemPayload('bukan-json', $quotation) === 'bukan-json', 'payload lama yang tidak valid tidak diubah');

$jobsEndpoint = file_get_contents(dirname(__DIR__) . '/japi/jobs.php') ?: '';
assertQuotationMalReference(str_contains($jobsEndpoint, 'QuotationMalReference::mergeItemPayload'), 'endpoint pembuatan Nota wajib memulihkan metadata +Mal dari SQ');
assertQuotationMalReference(str_contains($jobsEndpoint, 'QuotationMalReference::transferReferenceGallery'), 'endpoint pembuatan Nota wajib memisahkan foto +Mal dari galeri SQ');

$sqEndpoint = file_get_contents(dirname(__DIR__) . '/japi/sq.php') ?: '';
assertQuotationMalReference(str_contains($sqEndpoint, 'QuotationMalReference::filterReferenceGallery'), 'endpoint SQ wajib menolak foto +Mal di galeri motif');

echo "quotation-mal-reference: semua pengujian lulus\n";
