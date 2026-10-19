<?php

declare(strict_types=1);

namespace App\Gallery;

/**
 * Caption pencarian: format nomor order diseragamkan supaya Dashboard dan
 * Portal Desainer memberi jawaban pemilik yang sama untuk input yang setara.
 */
final class GalleryOrderSearch
{
    public static function normalize(string $query): ?string
    {
        $compact = preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($query))) ?? '';
        if (!preg_match('/^JO(\d{8})(\d{3})$/', $compact, $matches)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Ymd', $matches[1]);
        if (!$date || $date->format('Ymd') !== $matches[1]) {
            return null;
        }

        return 'JO-' . $matches[1] . '-' . $matches[2];
    }

    /**
     * Caption hasil: pemilik hanya diambil dari item yang memang lolos kontrak
     * Galeri, sehingga pencarian tidak membuka data order di luar Galeri.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>|null
     */
    public static function buildLookup(?string $orderNumber, array $items): ?array
    {
        if ($orderNumber === null) {
            return null;
        }

        foreach ($items as $item) {
            if (strcasecmp((string)($item['order_number'] ?? ''), $orderNumber) !== 0) {
                continue;
            }

            return [
                'query' => $orderNumber,
                'found' => true,
                'order_number' => (string)($item['order_number'] ?? $orderNumber),
                'customer_name' => (string)($item['customer_name'] ?? ''),
                'customer_address' => (string)($item['customer_address'] ?? ''),
                'job_name' => (string)($item['job_name'] ?? ''),
            ];
        }

        return [
            'query' => $orderNumber,
            'found' => false,
            'order_number' => $orderNumber,
        ];
    }
}
