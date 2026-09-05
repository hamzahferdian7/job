<?php

/**
 * Caption: template produksi lama dinormalisasi agar identitas pelanggan ringkas,
 * alamat tidak berulang, dan keterangan pengiriman SVG tidak muncul lagi.
 */
function productionInstructionSanitizeTemplate(string $template): string
{
    $lines = preg_split('/\R/u', $template) ?: [];
    $hasCustomerLine = false;

    foreach ($lines as $index => $line) {
        if (str_contains($line, '{nama_pelanggan}') && preg_match('/Pelanggan\s*:/iu', $line)) {
            $lines[$index] = '👤 *Pelanggan:* {nama_pelanggan} - {alamat}';
            $hasCustomerLine = true;
        }
    }

    $cleanLines = [];
    foreach ($lines as $line) {
        if ($hasCustomerLine && str_contains($line, '{alamat}') && !str_contains($line, '{nama_pelanggan}')) {
            continue;
        }
        if (preg_match('/File\s+SVG/iu', $line)) {
            continue;
        }
        $cleanLines[] = (string)preg_replace('/(?<![A-Za-z0-9])Lokasi(?!\s+file)\s*:/iu', 'Lokasi file:', $line);
    }

    return trim((string)preg_replace('/\n{3,}/', "\n\n", implode("\n", $cleanLines)));
}

/** Caption: placeholder produksi diganti setelah template lama selesai dibersihkan. */
function productionInstructionRender(string $template, array $values): string
{
    $message = productionInstructionSanitizeTemplate($template);
    foreach ($values as $placeholder => $value) {
        $message = str_replace('{' . $placeholder . '}', (string)$value, $message);
    }
    return $message;
}

/** Caption: lokasi file ditampilkan singkat tanpa kalimat status pengiriman SVG. */
function productionInstructionLocationLine(?string $displayPath): string
{
    $displayPath = trim((string)$displayPath);
    return ($displayPath === '' || $displayPath === '-') ? '' : "_Lokasi file: {$displayPath}_";
}

/** Caption: template khusus lama tetap memperoleh lokasi file tepat satu kali. */
function productionInstructionEnsureLocation(string $message, string $locationLine): string
{
    $message = trim($message);
    $locationLine = trim($locationLine);
    if ($locationLine === '' || str_contains($message, $locationLine)) return $message;
    return $message . "\n" . $locationLine;
}

/**
 * Caption: instruksi produksi hanya membawa catatan umum dan catatan khusus
 * produksi; catatan per nomor berhenti di grup desainer karena desain sudah final.
 */
function productionInstructionBuildNotes(array $source): string
{
    $notes = [];
    if (!empty($source['order_notes'])) {
        $notes[] = trim((string)$source['order_notes']);
    }
    if (!empty($source['catatan_produksi'])) {
        $notes[] = '📌 _Catatan untuk Produksi:_ ' . trim((string)$source['catatan_produksi']);
    }
    return $notes ? implode("\n", $notes) : '-';
}
