<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Gallery/GalleryOrderSearch.php';

use App\Gallery\GalleryOrderSearch;

/** Caption pengujian: kegagalan kontrak dihentikan dengan pesan yang langsung dapat ditelusuri. */
function gallerySearchAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

gallerySearchAssert(
    GalleryOrderSearch::normalize('jo-20260417-003') === 'JO-20260417-003',
    'Nomor order huruf kecil tidak dinormalisasi.'
);
gallerySearchAssert(
    GalleryOrderSearch::normalize('JO20260417003') === 'JO-20260417-003',
    'Nomor order tanpa pemisah tidak dinormalisasi.'
);
gallerySearchAssert(
    GalleryOrderSearch::normalize('JO-20260231-003') === null,
    'Tanggal nomor order yang tidak valid masih diterima.'
);
gallerySearchAssert(
    GalleryOrderSearch::normalize('Rudi') === null,
    'Nama pelanggan keliru dianggap sebagai nomor order.'
);

$lookup = GalleryOrderSearch::buildLookup('JO-20260417-003', [[
    'order_number' => 'JO-20260417-003',
    'customer_name' => 'Rudi',
    'customer_address' => 'Madura',
    'job_name' => 'Pagar',
]]);
gallerySearchAssert(($lookup['found'] ?? false) === true, 'Kecocokan nomor order tidak ditemukan.');
gallerySearchAssert(($lookup['customer_name'] ?? '') === 'Rudi', 'Nama pemilik tidak diteruskan.');

$missing = GalleryOrderSearch::buildLookup('JO-20260417-999', []);
gallerySearchAssert(($missing['found'] ?? true) === false, 'Hasil kosong tidak ditandai sebagai tidak ditemukan.');

echo "Gallery order search PHP tests passed.\n";
