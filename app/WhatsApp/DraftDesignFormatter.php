<?php

/**
 * Caption: menyusun tabel ukuran draft desain dalam blok monospace WhatsApp
 * agar kolom tetap ringkas dan mudah diperiksa oleh tim desain.
 */
function draftDesignBuildSizeTable(array $items): string
{
    $headers = ['No', 'P', 'T', 'Tbl', 'Qty'];
    $rows = [];
    foreach ($items as $index => $item) {
        $rows[] = [
            (string)($index + 1),
            draftDesignFormatNumber($item['panjang'] ?? 0),
            draftDesignFormatNumber($item['lebar'] ?? 0),
            draftDesignFormatNumber($item['tebal'] ?? 0),
            (string)($item['qty'] ?? 1) . 'x',
        ];
    }

    $columnWidths = [];
    foreach ($headers as $column => $header) {
        $columnWidths[$column] = strlen($header);
        foreach ($rows as $row) {
            $columnWidths[$column] = max($columnWidths[$column], strlen($row[$column]));
        }
    }

    $makeRow = static function (array $cells) use ($headers, $columnWidths): string {
        $output = '|';
        foreach ($headers as $column => $_header) {
            $output .= str_pad($cells[$column], $columnWidths[$column]) . '|';
        }
        return $output;
    };

    $totalWidth = array_sum($columnWidths) + count($headers) + 1;
    $lines = ['```', $makeRow($headers), str_repeat('-', $totalWidth)];
    foreach ($rows as $row) {
        $lines[] = $makeRow($row);
    }
    $lines[] = '```';

    return implode("\n", $lines);
}

/**
 * Caption: angka ukuran dibersihkan dari nol desimal yang tidak diperlukan
 * supaya tabel WhatsApp tidak melebar tanpa memberi informasi tambahan.
 */
function draftDesignFormatNumber($number): string
{
    return rtrim(rtrim(number_format((float)$number, 2, '.', ''), '0'), '.');
}

/**
 * Caption: catatan milik item ditempatkan di bawah Catatan umum dan diberi
 * awalan NO agar nomor tersebut jelas merujuk ke baris tabel ukuran.
 */
function draftDesignBuildNotes(array $job, array $items): string
{
    $lines = [];
    $generalNote = trim((string)($job['notes'] ?? ''));
    $designerNote = trim((string)($job['catatan_desainer'] ?? ''));

    if ($generalNote !== '') {
        $lines[] = $generalNote;
    }
    if ($designerNote !== '') {
        $lines[] = '📌 _Catatan untuk Desainer:_ ' . $designerNote;
    }

    foreach ($items as $index => $item) {
        $itemNote = trim((string)($item['catatan'] ?? $item['notes'] ?? ''));
        if ($itemNote !== '') {
            $lines[] = 'NO ' . ($index + 1) . '. ' . $itemNote;
        }
    }

    return $lines ? implode("\n", $lines) : '-';
}

/**
 * Caption: template lama dibersihkan saat runtime agar data yang sudah diminta
 * untuk dihapus tidak muncul kembali dari pengaturan pesan tersimpan.
 */
function draftDesignSanitizeTemplate(string $template): string
{
    $lines = preg_split('/\R/u', $template) ?: [];
    $cleanLines = [];
    foreach ($lines as $line) {
        if (preg_match('/\{(?:telepon|material|status_bahan|deadline)\}/iu', $line)) {
            continue;
        }
        if (preg_match('/\b(?:Telepon|Material|Status\s+Bahan|Deadline)\s*:/iu', $line)) {
            continue;
        }
        if (preg_match('/PDF\s+Draft\s+terlampir/iu', $line)) {
            continue;
        }
        $line = (string)preg_replace(
            '/(\*?Catatan\s*:\*?)\s*\{catatan\}/iu',
            "$1\n{catatan}",
            $line
        );
        $cleanLines[] = $line;
    }

    return trim((string)preg_replace('/\n{3,}/', "\n\n", implode("\n", $cleanLines)));
}

/**
 * Caption: placeholder template diganti secara eksplisit dengan data yang
 * masih diizinkan tampil pada draft ringkas untuk grup desain.
 */
function draftDesignRenderTemplate(string $template, array $values): string
{
    $message = draftDesignSanitizeTemplate($template);
    foreach ($values as $placeholder => $value) {
        $message = str_replace('{' . $placeholder . '}', (string)$value, $message);
    }
    return $message;
}

/**
 * Caption: link ukuran memakai capability acak tanpa ID internal; data ukuran
 * tetap baru diambil sesudah pengguna lolos login dan pemeriksaan akses.
 */
function draftDesignSizeDownloadUrl(string $baseUrl, string $accessCode): string
{
    return rtrim($baseUrl, '/') . '/d/' . rawurlencode($accessCode);
}

/**
 * Caption: template lama yang belum memiliki placeholder link tetap mendapat
 * tautan unduh tepat sebelum garis pemisah Sales.
 */
function draftDesignEnsureDownloadLink(string $message, string $downloadUrl): string
{
    if ($downloadUrl === '' || str_contains($message, $downloadUrl)) {
        return $message;
    }

    $lines = preg_split('/\R/u', $message) ?: [];
    $salesAt = null;
    for ($index = count($lines) - 1; $index >= 0; $index--) {
        if (preg_match('/^_?Sales\s*:/iu', trim($lines[$index]))) {
            $salesAt = $index;
            break;
        }
    }

    $insertAt = $salesAt ?? count($lines);
    if ($salesAt !== null) {
        for ($index = $salesAt - 1; $index >= 0; $index--) {
            if (trim($lines[$index]) === '') continue;
            if (preg_match('/^[━─—_-]{3,}$/u', trim($lines[$index]))) {
                $insertAt = $index;
            }
            break;
        }
    }

    array_splice($lines, $insertAt, 0, ['Download ukuran ' . $downloadUrl, '']);
    return trim(implode("\n", $lines));
}

/**
 * Caption: caption gambar referensi hanya menampilkan nomor referensi dan JO;
 * kata "Gambar" serta identitas sales sengaja tidak disertakan.
 */
function draftDesignReferenceCaption(int $index, string $orderNumber): string
{
    return "Referensi {$index} —\n{$orderNumber}";
}
