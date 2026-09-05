<?php
require_once dirname(__DIR__) . '/app/Delivery/DeliveryLoadEstimator.php';

/** Caption: helper assertion ringan menjaga rumus berat tetap sesuai patokan pemilik. */
function deliveryWeightAssert(float $actual, float $expected, string $case): void
{
    if (abs($actual - $expected) > 0.01) {
        fwrite(STDERR, "FAIL {$case}: {$actual} != {$expected}\n");
        exit(1);
    }
}

foreach ([[1.2, 22], [1.5, 28], [2.0, 37], [2.6, 49], [5.0, 95]] as [$thickness, $weight]) {
    deliveryWeightAssert((float)deliveryReferenceWeightForThickness($thickness), (float)$weight, "acuan {$thickness} mm");
}

$full = deliveryLoadSummary(['items' => [[
    'panjang' => 120, 'lebar' => 240, 'tebal' => 1.2, 'qty' => 1,
    'harga_m2' => 999999, 'harga_pcs' => 999999, 'total' => 999999,
]]]);
deliveryWeightAssert($full['weight']['uncut_kg'], 22.0, 'plat utuh sebelum ukir');
deliveryWeightAssert($full['weight']['estimated_finished_kg'], 16.5, 'plat utuh setelah faktor 75%');
if (array_intersect(['harga_m2', 'harga_pcs', 'total'], array_keys($full['items'][0]))) {
    fwrite(STDERR, "FAIL: payload driver membocorkan harga\n");
    exit(1);
}

$partial = deliveryLoadSummary(['items' => [[
    'panjang' => 60, 'lebar' => 120, 'tebal' => 1.2, 'qty' => 2,
]]]);
deliveryWeightAssert($partial['weight']['uncut_kg'], 11.0, 'dua potong seperempat lembar');
deliveryWeightAssert($partial['weight']['estimated_finished_kg'], 8.25, 'dua potong setelah faktor 75%');

$interpolated = deliveryReferenceWeightForThickness(1.75);
deliveryWeightAssert((float)$interpolated, 32.5, 'interpolasi ketebalan');

$loadProgress = deliveryLoadChecklistProgress(
    [['qty' => 3], ['qty' => 2]],
    [0 => 4, 1 => -1]
);
deliveryWeightAssert((float)$loadProgress['loaded'], 3.0, 'counter muatan dibatasi qty Nota');
deliveryWeightAssert((float)$loadProgress['target'], 5.0, 'target muatan menjumlahkan semua ukuran');
if ($loadProgress['complete']) {
    fwrite(STDERR, "FAIL: muatan parsial tidak boleh dianggap lengkap\n");
    exit(1);
}
$completeLoad = deliveryLoadChecklistProgress([['qty' => 3], ['qty' => 2]], [3, true]);
if (!$completeLoad['complete']) {
    fwrite(STDERR, "FAIL: semua qty penuh harus mengunci muatan\n");
    exit(1);
}

// Caption: QC satu lembar hanya melepas satu muatan pada nomor ukuran terkait.
$qcItems = [['qty' => 3], ['qty' => 2]];
$partialQc = deliveryQcApprovedQuantities($qcItems, [
    ['ukuran' => true, 'bersih' => true, 'qty' => 1],
    ['ukuran' => true, 'bersih' => false, 'qty' => 2],
], 'QC');
if ($partialQc !== [1, 0]) {
    fwrite(STDERR, 'FAIL: izin muatan harus mengikuti qty QC per nomor ukuran' . PHP_EOL);
    exit(1);
}

// Caption: checklist lama tidak boleh melepas barang bila job kembali ke tahap sebelum finishing.
$tooEarlyQc = deliveryQcApprovedQuantities($qcItems, [
    ['ukuran' => true, 'bersih' => true, 'qty' => 3],
    ['ukuran' => true, 'bersih' => true, 'qty' => 2],
], 'PROSES_CUTTING');
if ($tooEarlyQc !== [0, 0]) {
    fwrite(STDERR, 'FAIL: muatan sebelum tahap finishing harus tetap terkunci' . PHP_EOL);
    exit(1);
}

// Caption: status Siap Diantar menjadi fallback aman untuk nota lama tanpa checklist QC rinci.
$releasedQc = deliveryQcApprovedQuantities($qcItems, null, 'SIAP_JEMPUT');
if ($releasedQc !== [3, 2]) {
    fwrite(STDERR, 'FAIL: status Siap Diantar harus melepas seluruh qty' . PHP_EOL);
    exit(1);
}

// Caption: penambahan melewati QC ditolak, sedangkan menurunkan muatan tetap diperbolehkan.
$blockedIncrease = deliveryGuardLoadChecklist($qcItems, [1, 0], [2, 0], $partialQc);
if (count($blockedIncrease['violations']) !== 1 || $blockedIncrease['violations'][0]['index'] !== 0) {
    fwrite(STDERR, 'FAIL: penambahan di atas batas QC harus ditolak' . PHP_EOL);
    exit(1);
}
$allowedDecrease = deliveryGuardLoadChecklist($qcItems, [2, 0], [1, 0], $partialQc);
if ($allowedDecrease['violations']) {
    fwrite(STDERR, 'FAIL: pengurangan muatan harus tetap diizinkan' . PHP_EOL);
    exit(1);
}

echo "Delivery load estimator tests passed\n";
