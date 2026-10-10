<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/CustomerRequest/CustomerRequestRepository.php';

/** Caption: helper kecil menghentikan tes dengan pesan yang langsung menunjuk kontrak rusak. */
function customerRequestAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// Caption: pengujian payload non-media menonaktifkan gambar agar tidak membuat file runtime palsu.
$withoutReferenceOptions = ['gambar_referensi' => false];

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
        'opsi' => 'jasa',
        'catatan' => 'Motif A',
        'harga_m2' => 999999,
        'total' => 999999,
    ]],
], $withoutReferenceOptions);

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
customerRequestAssert(($firstItem['opsi'] ?? null) === 'bahan', 'Pilihan pengerjaan browser wajib diabaikan.');
customerRequestAssert(($itemPayload['motif_tipe'] ?? null) === 'standar', 'Jenis motif browser wajib diabaikan.');
customerRequestAssert($normalized['notes'] === null, 'Catatan tambahan global wajib dibuang.');
customerRequestAssert(!array_key_exists('total_price', $normalized), 'Payload publik tidak boleh menghasilkan total harga.');

/** Caption: bila pilihan penyerahan tampil tetapi browser tidak mengirim nilai, kebutuhan pelanggan dianggap minta diantar. */
$defaultDeliveryPayload = CustomerRequestRepository::normalizePublicPayload([
    'customer_name' => 'Pelanggan Antar',
    'customer_phone' => '081234567899',
    'customer_address' => 'Alamat antar',
    'location_lat' => -7.1,
    'location_lng' => 112.7,
    'material_type' => 'Stainless Steel',
    'items' => [['panjang' => 10, 'lebar' => 20, 'tebal' => 1.2, 'qty' => 1]],
], $withoutReferenceOptions);
customerRequestAssert($defaultDeliveryPayload['delivery_method'] === 'DELIVERY', 'Cara penyerahan normal tanpa nilai browser belum otomatis diantar.');

/** Caption: pelanggan yang memilih jemput boleh mengirim tanpa membagikan koordinat perangkat. */
$pickupWithoutGps = CustomerRequestRepository::normalizePublicPayload([
    'customer_name' => 'Pelanggan Jemput',
    'customer_phone' => '081234567898',
    'customer_address' => 'Alamat pelanggan',
    'delivery_method' => 'PICKUP',
    'material_type' => 'Stainless Steel',
    'items' => [['panjang' => 10, 'lebar' => 20, 'tebal' => 1.2, 'qty' => 1]],
], $withoutReferenceOptions);
customerRequestAssert($pickupWithoutGps['delivery_method'] === 'PICKUP', 'Pilihan jemput tidak dipertahankan.');
customerRequestAssert($pickupWithoutGps['location_lat'] === null && $pickupWithoutGps['location_lng'] === null, 'Pesanan jemput masih memaksa koordinat GPS.');
customerRequestAssert($pickupWithoutGps['location_maps_url'] === null, 'Pesanan jemput masih membuat tautan Maps palsu.');

/** Caption: Tangga dan Poligon dipertahankan untuk editor SQ, tetapi bounding Poligon dihitung ulang server. */
$shapePayload = CustomerRequestRepository::normalizePublicPayload([
    'customer_name' => 'Pelanggan Bentuk',
    'customer_phone' => '081234567891',
    'customer_address' => 'Alamat bentuk',
    'location_lat' => -7.1,
    'location_lng' => 112.7,
    'material_type' => 'Stainless Steel',
    'items' => [
        [
            'jenis' => 'tangga', 'panjang' => 300, 'lebar' => 120, 'tebal' => 1.2, 'qty' => 1,
            'stair_measurement_method' => 'dt', 'arah_tangga' => 'kiri',
            'stair_ab' => 300, 'stair_at' => 100, 'stair_bc' => 120,
            'stair_cd' => 300, 'stair_dt' => 20, 'stair_da' => 120,
            'stair_manual_fields' => ['ab','at','bc'], 'stair_custom_fields' => [],
            'harga_m2' => 500000,
        ],
        [
            'jenis' => 'polygon', 'panjang' => 999, 'lebar' => 999, 'tebal' => 1.2, 'qty' => 2,
            'polygon_confirmed' => true,
            'polygon_points' => [[10,20],[90,20],[90,50],[10,50]],
            'polygon_side_lengths' => [80,30,80,30],
            'polygon_axis_constraints' => [
                ['from' => 0, 'to' => 1, 'orientation' => 'horizontal'],
                ['from' => 1, 'to' => 2, 'orientation' => 'vertical'],
            ],
            'harga_pcs' => 999999,
        ],
    ],
], $withoutReferenceOptions);
$shapeItems = json_decode($shapePayload['ukuran_items'], true)['items'] ?? [];
customerRequestAssert(($shapeItems[0]['jenis'] ?? '') === 'tangga', 'Jenis Tangga tidak dipertahankan.');
customerRequestAssert(($shapeItems[0]['arah_tangga'] ?? '') === 'kiri', 'Arah Tangga tidak dipertahankan.');
customerRequestAssert((float)($shapeItems[0]['stair_ab'] ?? 0) === 300.0, 'Ukuran profil Tangga tidak dipertahankan.');
customerRequestAssert(($shapeItems[0]['harga_m2'] ?? null) === '', 'Harga pada Tangga wajib dibuang.');
customerRequestAssert(($shapeItems[1]['jenis'] ?? '') === 'polygon', 'Jenis Poligon tidak dipertahankan.');
customerRequestAssert((float)($shapeItems[1]['panjang'] ?? 0) === 80.0, 'Panjang Poligon wajib dihitung dari titik server.');
customerRequestAssert((float)($shapeItems[1]['lebar'] ?? 0) === 30.0, 'Tinggi Poligon wajib dihitung dari titik server.');
customerRequestAssert((float)($shapeItems[1]['polygon_area_cm2'] ?? 0) === 2400.0, 'Luas Poligon tidak dihitung benar.');
customerRequestAssert(count($shapeItems[1]['polygon_axis_constraints'] ?? []) === 2, 'Kunci horizontal/vertikal Poligon tidak dipertahankan.');
customerRequestAssert(($shapeItems[1]['harga_pcs'] ?? null) === 0, 'Harga per pcs Poligon wajib dibuang.');

/** Caption: garis Poligon yang menyilang ditolak sebelum masuk inbox admin. */
$crossedPolygonFailed = false;
try {
    CustomerRequestRepository::normalizePublicPayload([
        'customer_name' => 'Pelanggan', 'customer_phone' => '081234567892', 'customer_address' => 'Alamat',
        'location_lat' => -7.1, 'location_lng' => 112.7,
        'items' => [[
            'jenis' => 'polygon', 'qty' => 1,
            'polygon_confirmed' => true,
            'polygon_points' => [[0,0],[100,100],[0,100],[100,0]],
        ]],
    ], $withoutReferenceOptions);
} catch (InvalidArgumentException $e) {
    $crossedPolygonFailed = str_contains($e->getMessage(), 'menyilang');
}
customerRequestAssert($crossedPolygonFailed, 'Poligon menyilang harus ditolak server.');

/** Caption: segitiga contoh UI tidak boleh dianggap sebagai ukuran pelanggan sebelum disentuh atau diukur. */
$unconfirmedPolygonFailed = false;
try {
    CustomerRequestRepository::normalizePublicPayload([
        'customer_name' => 'Pelanggan', 'customer_phone' => '081234567893', 'customer_address' => 'Alamat',
        'location_lat' => -7.1, 'location_lng' => 112.7,
        'items' => [[
            'jenis' => 'polygon', 'qty' => 1,
            'polygon_points' => [[0,0],[120,0],[60,90]],
        ]],
    ], $withoutReferenceOptions);
} catch (InvalidArgumentException $e) {
    $unconfirmedPolygonFailed = str_contains($e->getMessage(), 'masih berupa contoh');
}
customerRequestAssert($unconfirmedPolygonFailed, 'Poligon contoh yang belum dikonfirmasi harus ditolak.');

/** Caption: kode link tepat enam karakter huruf kecil/angka agar ringkas tetapi tetap tervalidasi ketat. */
$generatedToken = CustomerRequestRepository::newToken();
customerRequestAssert(strlen($generatedToken) === 6 && preg_match('/^[a-z0-9]{6}$/D', $generatedToken) === 1, 'Generator kode enam karakter tidak valid.');
customerRequestAssert(CustomerRequestRepository::validToken('a9z123'), 'Kode valid ditolak.');
customerRequestAssert(!CustomerRequestRepository::validToken('123'), 'Kode terlalu pendek diterima.');
customerRequestAssert(!CustomerRequestRepository::validToken(str_repeat('a', 64)), 'Token panjang lama masih diterima.');
customerRequestAssert(!CustomerRequestRepository::validToken('ABC123'), 'Kode huruf besar diterima.');

/** Caption: centang link menghapus data opsional di server, bukan hanya menyembunyikannya di browser. */
$minimalOptions = CustomerRequestRepository::normalizeFormOptions([
    'data_pelanggan' => false,
    'cara_penyerahan' => false,
    'bahan_dari' => false,
    'catatan' => false,
    'gambar_referensi' => false,
    'kamera' => false,
]);
$minimalPayload = CustomerRequestRepository::normalizePublicPayload([
    'customer_name' => 'Harus dibuang',
    'customer_phone' => '081111111111',
    'customer_address' => 'Harus dibuang',
    'delivery_method' => 'DELIVERY',
    'location_lat' => -7.1,
    'location_lng' => 112.7,
    'material_type' => 'Stainless Steel',
    'bahan_dari' => 'pelanggan',
    'camera_visit_id' => str_repeat('a', 24),
    'items' => [['panjang' => 10, 'lebar' => 20, 'tebal' => 1.2, 'qty' => 1, 'catatan' => 'Rahasia']],
], $minimalOptions);
$minimalItem = json_decode($minimalPayload['ukuran_items'], true)['items'][0] ?? [];
customerRequestAssert($minimalPayload['customer_name'] === '' && $minimalPayload['customer_phone'] === '' && $minimalPayload['customer_address'] === '', 'Data pelanggan nonaktif masih disimpan.');
customerRequestAssert($minimalPayload['delivery_method'] === 'PICKUP', 'Cara penyerahan nonaktif tidak memakai default dijemput.');
customerRequestAssert($minimalPayload['location_lat'] === null && $minimalPayload['location_lng'] === null, 'Cara penyerahan nonaktif masih menyimpan GPS yang tidak diperlukan.');
customerRequestAssert($minimalPayload['bahan_dari'] === 'perusahaan', 'Bahan dari nonaktif tidak memakai default perusahaan.');
customerRequestAssert(($minimalItem['catatan'] ?? null) === '', 'Catatan nonaktif masih menerima input browser.');
customerRequestAssert($minimalPayload['camera_visit_id'] === null, 'ID kamera nonaktif masih disimpan.');

/** Caption: server mewajibkan material/tebal dan menolak tebal standar yang dimanipulasi. */
$materialFailed = false;
try {
    CustomerRequestRepository::normalizePublicPayload([
        'customer_name' => 'Budi', 'customer_phone' => '081234567890', 'customer_address' => 'Alamat',
        'location_lat' => -7.1, 'location_lng' => 112.7,
        'items' => [['panjang' => 10, 'lebar' => 10, 'tebal' => 1.2, 'qty' => 1]],
    ], $withoutReferenceOptions);
} catch (InvalidArgumentException $e) {
    $materialFailed = str_contains($e->getMessage(), 'Material wajib');
}
customerRequestAssert($materialFailed, 'Payload tanpa material masih diterima server.');

$galvanisThicknessFailed = false;
try {
    CustomerRequestRepository::normalizePublicPayload([
        'customer_name' => 'Budi', 'customer_phone' => '081234567890', 'customer_address' => 'Alamat',
        'location_lat' => -7.1, 'location_lng' => 112.7, 'material_type' => 'Galvanis',
        'items' => [['panjang' => 10, 'lebar' => 10, 'tebal' => 1.5, 'qty' => 1]],
    ], $withoutReferenceOptions);
} catch (InvalidArgumentException $e) {
    $galvanisThicknessFailed = str_contains($e->getMessage(), 'tidak sesuai pilihan standar');
}
customerRequestAssert($galvanisThicknessFailed, 'Galvanis dengan tebal di luar 1,2/2 mm masih diterima server.');

$referenceFailed = false;
try {
    CustomerRequestRepository::normalizePublicPayload([
        'customer_name' => 'Budi', 'customer_phone' => '081234567890', 'customer_address' => 'Alamat',
        'location_lat' => -7.1, 'location_lng' => 112.7, 'material_type' => 'Galvanis',
        'items' => [['panjang' => 10, 'lebar' => 10, 'tebal' => 1.2, 'qty' => 1]],
        'reference_images' => [],
    ]);
} catch (InvalidArgumentException $e) {
    $referenceFailed = str_contains($e->getMessage(), 'gambar motif wajib');
}
customerRequestAssert($referenceFailed, 'Link dengan Gambar Referensi aktif masih menerima request tanpa motif.');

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
