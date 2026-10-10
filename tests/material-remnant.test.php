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
