<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/ExternalJob/DxfLengthCalculator.php';

use App\ExternalJob\DxfLengthCalculator;

function assertExternalDxf(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

/** Caption: fixture mencakup entitas yang didukung parser lama agar hasil harga tidak berubah. */
$fixture = tempnam(sys_get_temp_dir(), 'bcm-dxf-basic-');
$large = tempnam(sys_get_temp_dir(), 'bcm-dxf-large-');
if ($fixture === false || $large === false) {
    throw new RuntimeException('Gagal membuat fixture DXF');
}

try {
    file_put_contents($fixture, implode("\n", [
        '0', 'SECTION', '2', 'ENTITIES',
        '0', 'LINE', '10', '0', '20', '0', '11', '30', '21', '40',
        '0', 'CIRCLE', '40', '10',
        '0', 'ARC', '40', '10', '50', '0', '51', '90',
        '0', 'LWPOLYLINE', '70', '1', '10', '0', '20', '0', '10', '30', '20', '40',
        '0', 'POLYLINE', '70', '1',
        '0', 'VERTEX', '10', '0', '20', '0',
        '0', 'VERTEX', '10', '30', '20', '40',
        '0', 'SEQEND', '0', 'ENDSEC', '0', 'EOF',
    ]) . "\n");
    assertExternalDxf(DxfLengthCalculator::calculateCm($fixture) === 32.85, 'panjang gabungan harus kompatibel dengan parser lama');

    assertExternalDxf(DxfLengthCalculator::measure($fixture)['billable_cm'] === 33.85, 'lima piercing menambah satu cm');
    file_put_contents($fixture, "0\nSECTION\n2\nENTITIES\n0\nLINE\n10\n0\n20\n0\n11\n10\n21\n0\n0\nLINE\n10\n10\n20\n0\n11\n20\n21\n0\n0\nLINE\n10\n40\n20\n0\n11\n50\n21\n0\n0\nENDSEC\n0\nEOF\n");
    $m = DxfLengthCalculator::measure($fixture);
    assertExternalDxf($m['pierces'] === 2 && round($m['billable_cm'] * 80) === 272.0, 'garis sambung dan terpisah');

    // Caption: fixture seukuran file produksi membuktikan penggunaan memori tetap konstan.
    $handle = fopen($large, 'wb');
    if ($handle === false) throw new RuntimeException('Gagal membuka fixture besar');
    fwrite($handle, "0\nSECTION\n2\nENTITIES\n");
    for ($i = 0; $i < 200000; $i++) {
        fwrite($handle, "0\nLINE\n10\n0\n20\n0\n11\n10\n21\n0\n");
    }
    fwrite($handle, "0\nENDSEC\n0\nEOF\n");
    fclose($handle);

    $peakBefore = memory_get_peak_usage(true);
    $largeLength = DxfLengthCalculator::calculateCm($large);
    $extraPeak = memory_get_peak_usage(true) - $peakBefore;
    assertExternalDxf($largeLength === 200000.0, 'fixture besar harus dihitung lengkap');
    assertExternalDxf($extraPeak < 32 * 1024 * 1024, 'parser streaming tidak boleh menyalin seluruh file ke memori');
} finally {
    @unlink($fixture);
    @unlink($large);
}

echo "external-job-dxf: parser streaming dan batas memori lulus\n";
