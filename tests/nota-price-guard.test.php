<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Order/NotaPriceGuard.php';

use App\Order\NotaPriceGuard;

/** Caption: kegagalan tes berhenti dengan pesan singkat agar mudah ditemukan di CI. */
function assertNotaPriceGuard(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$items = [
    ['panjang' => 100, 'lebar' => 50, 'tebal' => 2, 'qty' => 1, 'harga_m2' => 0, 'harga_pcs' => 0, 'total' => 0],
    ['panjang' => 80, 'lebar' => 40, 'tebal' => 2, 'qty' => 1, 'harga_m2' => 150000],
    ['panjang' => '', 'lebar' => '', 'tebal' => '', 'qty' => 1],
    ['jenis' => 'tangga', 'panjang' => 120, 'lebar' => 60, 'harga_pcs' => 250000],
    ['jenis' => 'polygon', 'panjang' => 90, 'lebar' => 70, 'total' => 175000],
];

assertNotaPriceGuard(NotaPriceGuard::missingPriceRows(['items' => $items]) === [1], 'hanya baris aktif tanpa harga yang ditolak');
assertNotaPriceGuard(NotaPriceGuard::missingPriceRows(json_encode(['items' => $items], JSON_THROW_ON_ERROR)) === [1], 'payload JSON menghasilkan nomor baris yang sama');
assertNotaPriceGuard(NotaPriceGuard::missingPriceRows([['jenis' => 'tangga']]) === [1], 'Tangga eksplisit tanpa harga tetap ditolak');
assertNotaPriceGuard(NotaPriceGuard::missingPriceRows('bukan-json') === [], 'format lama non-JSON tidak membuat baris palsu');

echo "nota-price-guard: semua pengujian lulus\n";
