<?php

/**
 * Caption: berat acuan adalah berat plat utuh 120×240 cm sebelum diukir,
 * sesuai patokan operasional pemilik bengkel.
 */
function deliveryReferenceSheetWeights(): array
{
    return [
        '1.2' => 22.0,
        '1.5' => 28.0,
        '2.0' => 37.0,
        '2.6' => 49.0,
        '5.0' => 95.0,
    ];
}

/**
 * Caption: ketebalan di luar daftar acuan dihitung dengan interpolasi linier;
 * nilai di luar rentang memakai rasio acuan terdekat agar tetap transparan.
 */
function deliveryReferenceWeightForThickness(float $thicknessMm): ?float
{
    if ($thicknessMm <= 0) return null;
    $references = deliveryReferenceSheetWeights();
    foreach ($references as $thickness => $weight) {
        if (abs($thicknessMm - (float)$thickness) < 0.0001) return (float)$weight;
    }

    $points = [];
    foreach ($references as $thickness => $weight) {
        $points[] = [(float)$thickness, (float)$weight];
    }
    if ($thicknessMm < $points[0][0]) {
        return $points[0][1] * ($thicknessMm / $points[0][0]);
    }
    $last = $points[count($points) - 1];
    if ($thicknessMm > $last[0]) {
        return $last[1] * ($thicknessMm / $last[0]);
    }

    for ($i = 0; $i < count($points) - 1; $i++) {
        [$leftThickness, $leftWeight] = $points[$i];
        [$rightThickness, $rightWeight] = $points[$i + 1];
        if ($thicknessMm < $leftThickness || $thicknessMm > $rightThickness) continue;
        $ratio = ($thicknessMm - $leftThickness) / ($rightThickness - $leftThickness);
        return $leftWeight + (($rightWeight - $leftWeight) * $ratio);
    }
    return null;
}

/** Caption: JSON ukuran lama maupun baru disamakan menjadi daftar item tanpa data harga. */
function deliveryLoadItems($raw): array
{
    if (is_string($raw)) $raw = json_decode($raw, true);
    if (!is_array($raw)) return [];
    $items = isset($raw['items']) && is_array($raw['items']) ? $raw['items'] : $raw;
    $safe = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $safe[] = [
            'panjang' => max(0.0, (float)($item['panjang'] ?? 0)),
            'lebar' => max(0.0, (float)($item['lebar'] ?? 0)),
            'tebal' => max(0.0, (float)($item['tebal'] ?? 0)),
            'qty' => max(1, (int)($item['qty'] ?? 1)),
            'jenis' => trim((string)($item['jenis'] ?? 'kotak')) ?: 'kotak',
            'opsi' => trim((string)($item['opsi'] ?? 'bahan')) ?: 'bahan',
            'catatan' => trim((string)($item['catatan'] ?? '')),
        ];
    }
    return $safe;
}

/**
 * Caption: estimasi memakai luas persegi pembungkus setiap item. Muatan jadi
 * diasumsikan 75% dari berat proporsional sebelum ukir dan sengaja diberi label perkiraan.
 */
function deliveryEstimateLoad(array $items, float $finishedRatio = 0.75): array
{
    $sheetAreaCm2 = 120.0 * 240.0;
    $uncutKg = 0.0;
    $calculableItems = 0;
    foreach ($items as $item) {
        $length = (float)($item['panjang'] ?? 0);
        $width = (float)($item['lebar'] ?? 0);
        $thickness = (float)($item['tebal'] ?? 0);
        $qty = max(1, (int)($item['qty'] ?? 1));
        $sheetWeight = deliveryReferenceWeightForThickness($thickness);
        if ($length <= 0 || $width <= 0 || $sheetWeight === null) continue;
        $uncutKg += $sheetWeight * (($length * $width) / $sheetAreaCm2) * $qty;
        $calculableItems++;
    }
    $finishedRatio = max(0.0, min(1.0, $finishedRatio));
    return [
        'uncut_kg' => round($uncutKg, 2),
        'estimated_finished_kg' => round($uncutKg * $finishedRatio, 2),
        'finished_ratio_pct' => (int)round($finishedRatio * 100),
        'calculable_items' => $calculableItems,
        'is_estimate' => true,
    ];
}

/** Caption: payload driver hanya membawa ukuran operasional dan hasil estimasi, tanpa harga. */
function deliveryLoadSummary($raw): array
{
    $items = deliveryLoadItems($raw);
    return [
        'items' => $items,
        'weight' => deliveryEstimateLoad($items),
        'total_qty' => array_sum(array_column($items, 'qty')),
    ];
}

/**
 * Caption: hitungan barang naik dinormalisasi per ukuran dan dikunci pada qty
 * Nota supaya driver tidak dapat menghitung kurang dari nol atau melebihi pesanan.
 */
function deliveryNormalizeLoadChecklist(array $items, $raw): array
{
    if (is_string($raw)) $raw = json_decode($raw, true);
    if (!is_array($raw)) $raw = [];
    $checklist = [];
    foreach ($items as $index => $item) {
        $maximum = max(1, (int)($item['qty'] ?? 1));
        $value = $raw[$index] ?? $raw[(string)$index] ?? 0;
        if ($value === true) $value = $maximum;
        $checklist[$index] = max(0, min($maximum, (int)$value));
    }
    return $checklist;
}

/**
 * Caption: jumlah yang boleh dinaikkan dihitung per nomor ukuran dari hasil QC;
 * ukuran dan kebersihan harus lolos, sedangkan qty boleh dilepas bertahap.
 */
function deliveryQcApprovedQuantities(array $items, $raw, string $status = ''): array
{
    if (is_string($raw)) $raw = json_decode($raw, true);
    if (!is_array($raw)) $raw = [];
    $jobFullyReleased = in_array($status, ['SIAP_JEMPUT', 'DALAM_PENGANTARAN', 'SELESAI'], true);
    $partialReleaseAllowed = in_array($status, ['FINISHING', 'QC'], true);
    $approved = [];
    foreach ($items as $index => $item) {
        $maximum = max(1, (int)($item['qty'] ?? 1));
        if ($jobFullyReleased) {
            $approved[$index] = $maximum;
            continue;
        }
        if (!$partialReleaseAllowed) {
            $approved[$index] = 0;
            continue;
        }
        $row = $raw[$index] ?? $raw[(string)$index] ?? [];
        if (!is_array($row) || empty($row['ukuran']) || empty($row['bersih'])) {
            $approved[$index] = 0;
            continue;
        }
        $qty = $row['qty'] ?? 0;
        if ($qty === true) $qty = $maximum;
        $approved[$index] = max(0, min($maximum, (int)$qty));
    }
    return $approved;
}

/**
 * Caption: validasi backend menolak penambahan di atas jatah QC, namun tetap
 * mengizinkan pengurangan bila plat yang sudah telanjur dimuat perlu diturunkan.
 */
function deliveryGuardLoadChecklist(array $items, $currentRaw, $requestedRaw, array $approved): array
{
    $current = deliveryNormalizeLoadChecklist($items, $currentRaw);
    $requested = deliveryNormalizeLoadChecklist($items, $requestedRaw);
    $violations = [];
    foreach ($items as $index => $item) {
        $maximum = max(1, (int)($item['qty'] ?? 1));
        $limit = max(0, min($maximum, (int)($approved[$index] ?? 0)));
        if ($requested[$index] > $current[$index] && $requested[$index] > $limit) {
            $violations[] = [
                'index' => $index,
                'requested' => $requested[$index],
                'approved' => $limit,
                'maximum' => $maximum,
            ];
        }
    }
    return ['checklist' => $requested, 'violations' => $violations];
}

/** Caption: ringkasan muatan menjadi satu sumber untuk UI dan validasi mulai perjalanan. */
function deliveryLoadChecklistProgress(array $items, $raw): array
{
    $checklist = deliveryNormalizeLoadChecklist($items, $raw);
    $target = array_sum(array_map(static fn(array $item): int => max(1, (int)($item['qty'] ?? 1)), $items));
    $loaded = array_sum($checklist);
    return [
        'checklist' => $checklist,
        'loaded' => $loaded,
        'target' => $target,
        'complete' => $target === 0 || $loaded >= $target,
    ];
}
