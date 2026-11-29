<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/MaterialRemnant/MaterialRemnantService.php';

/** Caption tes: assertion ringan memvalidasi lifecycle tanpa menyentuh database produksi. */
function remnantAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

/** Caption standar: plat baru selalu berawal dari 120×240 bila ukuran tidak dikirim. */
$default = MaterialRemnantService::normalizeManual([
    'customer_name' => 'Budi',
    'job_order_number' => 'JO-001',
    'material_owner' => 'Barokah CNC Madura',
    'material_type' => 'Galvanis',
]);
remnantAssert($default['sheet_width_cm'] === 120.0, 'Lebar standar plat harus 120 cm.');
remnantAssert($default['sheet_height_cm'] === 240.0, 'Panjang standar plat harus 240 cm.');
remnantAssert($default['remaining_area_pct'] === 100.0, 'Plat utuh harus memiliki area 100%.');

/** Caption manual lama: identitas kosong sah dan tidak boleh diganti dengan data rekaan. */
$unidentified = MaterialRemnantService::normalizeManual([], false);
remnantAssert($unidentified['customer_name'] === '', 'Nama pelanggan manual boleh belum diketahui.');
remnantAssert($unidentified['job_order_number'] === '', 'No. JO manual boleh belum diketahui.');
remnantAssert($unidentified['material_owner'] === '', 'Pemilik bahan manual boleh belum diketahui.');
remnantAssert($unidentified['material_type'] === '', 'Material manual boleh belum diketahui.');
remnantAssert($unidentified['sheet_width_cm'] === 120.0 && $unidentified['sheet_height_cm'] === 240.0, 'Catatan manual tanpa identitas tetap memakai plat standar 120×240 cm.');

/** Caption pencarian JO: nama dan alamat dicocokkan sebagai kata aman, bukan regex mentah dari operator. */
$jobCandidate = [
    'order_number' => 'JO-240-PMK',
    'customer_name' => 'Budi Santoso',
    'customer_address' => 'Jalan Raya Pamekasan',
    'material_type' => 'Galvanis',
    'ukuran_items' => json_encode(['items' => [
        ['tebal' => 1.2, 'qty' => 2],
        ['tebal' => 2.0, 'qty' => 1],
    ]]),
];
remnantAssert(MaterialRemnantService::jobSearchMatches($jobCandidate, 'Budi Pamekasan'), 'Nama dan alamat yang cocok harus menemukan kandidat JO.');
remnantAssert(!MaterialRemnantService::jobSearchMatches($jobCandidate, 'Budi Sampang'), 'Alamat berbeda tidak boleh menjadi kandidat JO.');
$materialOptions = MaterialRemnantService::jobMaterialOptions($jobCandidate);
remnantAssert(count($materialOptions) === 2, 'Dua ketebalan dalam satu JO harus tetap menjadi dua pilihan.');
remnantAssert($materialOptions[0]['thickness_mm'] === 1.2 && $materialOptions[1]['thickness_mm'] === 2.0, 'Pilihan tebal JO tidak boleh mengambil satu baris saja.');

remnantAssert(MaterialRemnantService::counter('246') === 246, 'Jumlah object/piercing XC harus menjadi integer aman.');
remnantAssert(MaterialRemnantService::counter('-5') === 0, 'Counter XC tidak boleh negatif.');
$controlHistory = MaterialRemnantService::controlHistory([
    ['action' => 'START', 'at' => '2026-09-13T11:20:00+07:00'],
    ['action' => 'START', 'at' => '2026-09-13T11:20:01+07:00'],
    ['action' => 'PAUSE', 'at' => '2026-09-13T11:29:30+07:00'],
    ['action' => 'RUSAK', 'at' => '2026-09-13T11:30:00+07:00'],
]);
remnantAssert(array_column($controlHistory, 'action') === ['START', 'PAUSE'], 'Riwayat tombol harus valid dan tanpa duplikat berurutan.');

/** Caption area: bounding box 60×120 pada plat standar menghasilkan perkiraan 25%. */
$partial = MaterialRemnantService::normalizeManual([
    'customer_name' => 'Siti',
    'job_order_number' => 'JO-002',
    'material_owner' => 'Pelanggan',
    'material_type' => 'Stainless Steel',
    'usable_width_cm' => '60',
    'usable_height_cm' => '120',
    'waste_edge_cm' => '5',
    'stock_status' => 'PARTIAL',
]);
remnantAssert($partial['remaining_area_pct'] === 25.0, 'Perhitungan area sisa tidak sesuai.');
remnantAssert($partial['waste_edge_cm'] === 5.0, 'Tepian 5 cm harus tetap tersimpan.');
remnantAssert($partial['stock_status'] === 'PARTIAL', 'Tepian 5 cm tidak boleh otomatis menjadi waste.');

/** Caption event: hanya FINISH yang menyatakan cutting benar-benar selesai. */
remnantAssert(MaterialRemnantService::cuttingStateForEvent('FILE_LOADED') === 'NOT_CUT', 'FILE_LOADED harus belum cutting.');
remnantAssert(MaterialRemnantService::cuttingStateForEvent('ESTIMATE') === 'NOT_CUT', 'ESTIMATE tidak boleh dianggap selesai.');
remnantAssert(MaterialRemnantService::cuttingStateForEvent('START') === 'CUTTING', 'START harus menjadi sedang cutting.');
remnantAssert(MaterialRemnantService::cuttingStateForEvent('CONTINUE') === 'CUTTING', 'CONTINUE harus menjadi sedang cutting.');
remnantAssert(MaterialRemnantService::cuttingStateForEvent('PAUSE') === 'CUTTING', 'PAUSE tetap perlu dianggap sesi cutting.');
remnantAssert(MaterialRemnantService::cuttingStateForEvent('FINISH') === 'CUT', 'FINISH harus menjadi sudah cutting.');

/** Caption indikator mesin: warna Dashboard harus mengikuti cutting, pause, alarm, idle, dan bukan teks bebas. */
remnantAssert(MaterialRemnantService::machineStatusForPayload(['machine_state' => 'SEDANG CUTTING']) === 'CUTTING', 'Status cutting harus hijau.');
remnantAssert(MaterialRemnantService::machineStatusForPayload([], 'CONTINUE') === 'CUTTING', 'Tombol CONTINUE harus mengaktifkan status cutting.');
remnantAssert(MaterialRemnantService::machineStatusForPayload(['machine_state' => 'PAUSE']) === 'PAUSED', 'Status pause harus kuning.');
remnantAssert(MaterialRemnantService::machineStatusForPayload(['machine_state' => 'ALARM']) === 'ALARM', 'Status alarm harus merah.');
remnantAssert(MaterialRemnantService::machineStatusForPayload(['machine_state' => 'AUTO_IDLE']) === 'IDLE', 'Status idle harus netral.');
remnantAssert(MaterialRemnantService::machineStatusForPayload(['machine_state' => 'SELESAI CUTTING'], 'FINISH') === 'IDLE', 'FINISH tidak boleh tetap hijau seperti sedang cutting.');

/** Caption retry: payload sama menghasilkan event ID sama dan tidak menduplikasi histori. */
$event = [
    'machine_name' => 'FIBER-1',
    'cut_session_id' => 'session-1',
    'event' => 'FINISH',
    'timestamp' => '2026-09-12T10:00:00Z',
    'value' => 'Completed in 10min',
];
remnantAssert(MaterialRemnantService::eventId($event) === MaterialRemnantService::eventId($event), 'Event ID harus deterministik.');

/** Caption nesting: kontur sah disimpan sebagai JSON, sedangkan data rusak wajib ditolak. */
$geometry = MaterialRemnantService::geometryJson([
    'coordinate_unit' => 'cm',
    'available_regions' => [['points' => [[0, 0], [120, 0], [120, 97], [0, 97]]]],
]);
remnantAssert(str_contains((string)$geometry, 'available_regions'), 'Kontur nesting tidak tersimpan.');
$invalidGeometryRejected = false;
try {
    MaterialRemnantService::geometryJson('{rusak');
} catch (InvalidArgumentException $e) {
    $invalidGeometryRejected = true;
}
remnantAssert($invalidGeometryRejected, 'Kontur JSON rusak harus ditolak.');

echo "material-remnant.test.php: OK\n";
