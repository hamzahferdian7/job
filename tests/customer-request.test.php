<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/CustomerRequest/CustomerRequestRepository.php';

/** Caption: helper kecil menghentikan tes dengan pesan yang langsung menunjuk kontrak rusak. */
function customerRequestAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

/** Caption: payload contoh membuktikan GPS dan ukuran masuk tanpa data harga dari pelanggan. */
$normalized = CustomerRequestRepository::normalizePublicPayload([
    'customer_name' => '  Budi <b>Test</b>  ',
    'customer_phone' => '0812-3456-7890',
    'customer_address' => 'Jl. Contoh No. 1',
    'location_lat' => '-7.12345678',
    'location_lng' => '112.76543219',
    'location_accuracy_m' => '13.27',
    'delivery_method' => 'delivery',
    'material_type' => 'Stainless Steel',
    'bahan_dari' => 'perusahaan',
    'motif_type' => 'rumit',
    'notes' => 'Hubungi sore hari',
    'items' => [[
        'panjang' => '120.5',
        'tinggi' => '60',
        'tebal' => '1.2',
        'qty' => '2',
        'opsi' => 'bahan',
        'catatan' => 'Motif A',
        'harga_m2' => 999999,
        'total' => 999999,
    ]],
]);

customerRequestAssert($normalized['customer_name'] === 'Budi Test', 'HTML nama pelanggan harus dibersihkan.');
customerRequestAssert($normalized['customer_phone'] === '6281234567890', 'Nomor lokal harus dinormalisasi ke 62.');
customerRequestAssert($normalized['delivery_method'] === 'DELIVERY', 'Metode pengantaran tidak ternormalisasi.');
customerRequestAssert($normalized['qty_total'] === 2, 'Total qty tidak sesuai.');
customerRequestAssert(str_contains($normalized['location_maps_url'], '-7.1234568,112.7654322'), 'URL Maps harus berasal dari GPS server.');

$itemPayload = json_decode($normalized['ukuran_items'], true);
$firstItem = $itemPayload['items'][0] ?? [];
customerRequestAssert(($firstItem['harga_m2'] ?? null) === '', 'Harga browser wajib dibuang.');
customerRequestAssert(($firstItem['harga_pcs'] ?? null) === 0, 'Harga per pcs wajib nol sebelum ditinjau.');
customerRequestAssert(($firstItem['total'] ?? null) === 0, 'Total baris wajib nol sebelum ditinjau.');
customerRequestAssert(!array_key_exists('total_price', $normalized), 'Payload publik tidak boleh menghasilkan total harga.');

/** Caption: token hanya sah bila benar-benar 64 digit heksadesimal. */
customerRequestAssert(CustomerRequestRepository::validToken(str_repeat('a', 64)), 'Token valid ditolak.');
customerRequestAssert(!CustomerRequestRepository::validToken('123'), 'Token pendek diterima.');
customerRequestAssert(!CustomerRequestRepository::validToken(str_repeat('z', 64)), 'Token non-heksadesimal diterima.');

/** Caption: lokasi kosong wajib gagal walau pengambilannya tidak ditampilkan pada form. */
$locationFailed = false;
try {
    CustomerRequestRepository::normalizePublicPayload([
        'customer_name' => 'Budi', 'customer_phone' => '081234567890', 'customer_address' => 'Alamat',
        'items' => [['panjang' => 10, 'lebar' => 10, 'qty' => 1]],
    ]);
} catch (InvalidArgumentException $e) {
    $locationFailed = true;
}
customerRequestAssert($locationFailed, 'Payload tanpa koordinat harus ditolak.');

/** Caption: role produksi tidak boleh membuat link atau membaca inbox pelanggan. */
$roleFailed = false;
try {
    CustomerRequestRepository::dashboardIdentity(['id' => 3, 'name' => 'Produksi', 'permissions' => ['job_produksi']]);
} catch (RuntimeException $e) {
    $roleFailed = $e->getCode() === 403;
}
customerRequestAssert($roleFailed, 'Role non-admin/sales memperoleh akses formulir.');

$sales = CustomerRequestRepository::dashboardIdentity(['id' => 8, 'name' => 'Sales A', 'permissions' => ['job_finance']]);
customerRequestAssert($sales['id'] === 8 && $sales['name'] === 'Sales A', 'Identitas sales tidak terbaca.');

echo "customer-request.test.php: OK\n";
