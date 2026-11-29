<?php

require_once dirname(__DIR__) . '/app/WhatsApp/ProductionInstructionFormatter.php';

/** Caption: assertion ringan menjaga kontrak format WA produksi tanpa mengakses data produksi. */
function assertProductionInstruction(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$legacyTemplate = "🏭 *INSTRUKSI PRODUKSI*\n👤 *Pelanggan:* {nama_pelanggan}\n🏠 *Alamat:* {alamat}\n{detail_ukuran}\n📎 _File SVG tidak dikirim via WhatsApp._\n_Lokasi: FiberData:/contoh/job.svg_";
$rendered = productionInstructionRender($legacyTemplate, [
    'nama_pelanggan' => 'Pak Jamali',
    'alamat' => 'Ponteh',
    'detail_ukuran' => '10 x 20',
]);

assertProductionInstruction(str_contains($rendered, '*Pelanggan:* Pak Jamali - Ponteh'), 'Nama dan alamat harus satu baris.');
assertProductionInstruction(!str_contains($rendered, '*Alamat:*'), 'Baris alamat terpisah harus dihapus.');
assertProductionInstruction(!str_contains($rendered, 'File SVG'), 'Keterangan File SVG harus dihapus.');
assertProductionInstruction(str_contains($rendered, 'Lokasi file: FiberData:/contoh/job.svg'), 'Label lokasi harus menjadi Lokasi file.');

$location = productionInstructionLocationLine('FiberData:/2026/Pak Jamali/job.svg');
$withLocation = productionInstructionEnsureLocation('Instruksi', $location);
assertProductionInstruction(substr_count($withLocation, 'Lokasi file:') === 1, 'Lokasi file harus ditambahkan tepat satu kali.');
assertProductionInstruction(productionInstructionEnsureLocation($withLocation, $location) === $withLocation, 'Lokasi tidak boleh diduplikasi.');

$notes = productionInstructionBuildNotes([
    'order_notes' => 'Catatan umum',
    'catatan_produksi' => 'Jaga sisi depan',
]);
assertProductionInstruction(str_contains($notes, 'Catatan umum'), 'Catatan umum harus tetap tampil.');
assertProductionInstruction(str_contains($notes, 'Jaga sisi depan'), 'Catatan khusus produksi harus tetap tampil.');
assertProductionInstruction(!str_contains($notes, 'NO '), 'Catatan per nomor tidak boleh masuk ke grup produksi.');
assertProductionInstruction(!str_contains($notes, 'Catatan per item'), 'Caption Catatan per item tidak boleh digunakan.');

$source = file_get_contents(dirname(__DIR__) . '/app/Design/ProductionDeliveryService.php');
assertProductionInstruction(str_contains($source, "'caption' => \$text"), 'Instruksi harus menjadi caption gambar approved.');
assertProductionInstruction(!str_contains($source, "'caption' => 'Preview desain"), 'Pesan preview terpisah harus dihapus.');
assertProductionInstruction(!str_contains($source, 'Catatan per item'), 'Source produksi tidak boleh membuat caption Catatan per item.');
assertProductionInstruction(str_contains($source, "(string)(\$item['qty'] ?? 1) . 'x'"), 'Qty produksi harus memakai akhiran x.');

echo "OK: instruksi produksi menjadi satu caption gambar yang ringkas.\n";
