<?php

declare(strict_types=1);

namespace App\Order;

/**
 * Menjaga agar Nota tidak dicetak/dikirim saat salah satu baris aktif belum memiliki harga.
 *
 * Caption troubleshooting: nomor baris yang dikembalikan selalu berbasis satu agar sama dengan
 * nomor yang dilihat operator pada form dan dokumen Nota.
 */
final class NotaPriceGuard
{
    /** @return list<int> */
    public static function missingPriceRows(mixed $rawItems): array
    {
        $items = self::decodeItems($rawItems);
        $missing = [];

        foreach ($items as $index => $rawItem) {
            $item = is_array($rawItem) ? $rawItem : (array)$rawItem;
            if (self::isBlank($item) || self::hasEffectivePrice($item)) {
                continue;
            }
            $missing[] = $index + 1;
        }

        return $missing;
    }

    /** @return list<array<string, mixed>|object> */
    private static function decodeItems(mixed $rawItems): array
    {
        if (is_string($rawItems)) {
            $decoded = json_decode($rawItems, true);
        } else {
            $decoded = $rawItems;
        }
        if (!is_array($decoded)) {
            return [];
        }

        $items = array_is_list($decoded) ? $decoded : ($decoded['items'] ?? []);
        return is_array($items) ? array_values($items) : [];
    }

    /** Caption: Tangga/Polygon tetap dianggap aktif meski dimensinya sedang nol karena tipenya eksplisit. */
    private static function isBlank(array $item): bool
    {
        $type = strtolower(trim((string)($item['jenis'] ?? $item['type'] ?? '')));
        if (in_array($type, ['tangga', 'stair', 'stairs', 'polygon', 'poligon', 'freeform'], true)) {
            return false;
        }

        foreach (['panjang', 'lebar', 'tinggi', 'tebal', 'harga_m2', 'harga_pcs', 'total'] as $field) {
            if (self::number($item[$field] ?? 0) > 0) {
                return false;
            }
        }
        return true;
    }

    /** Caption: harga efektif menerima harga/pcs, total baris, atau harga/m2 yang sudah punya luas. */
    private static function hasEffectivePrice(array $item): bool
    {
        if (self::number($item['harga_pcs'] ?? 0) > 0 || self::number($item['total'] ?? 0) > 0) {
            return true;
        }

        $priceM2 = self::number($item['harga_m2'] ?? 0);
        $length = self::number($item['panjang'] ?? 0);
        $height = self::number($item['lebar'] ?? $item['tinggi'] ?? 0);
        return $priceM2 > 0 && $length > 0 && $height > 0;
    }

    private static function number(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float)$value;
        }
        $normalized = str_replace(',', '.', trim((string)$value));
        return is_numeric($normalized) ? (float)$normalized : 0.0;
    }
}
