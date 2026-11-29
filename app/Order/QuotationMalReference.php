<?php

declare(strict_types=1);

namespace App\Order;

/**
 * Menjaga tautan foto +Mal saat ukuran Penawaran dipindahkan menjadi Nota.
 *
 * Caption troubleshooting: hanya metadata referensi yang dilengkapi dari Penawaran;
 * harga, jumlah, catatan, dan geometri yang dikirim editor Nota tidak ditimpa.
 */
final class QuotationMalReference
{
    private const REFERENCE_FIELDS = [
        'perspective_reference_url',
        'reference_transform',
        'perspective_reference_width_cm',
        'perspective_reference_height_cm',
    ];

    public static function mergeItemPayload(mixed $jobPayload, mixed $quotationPayload): mixed
    {
        $jobDocument = self::decodeDocument($jobPayload);
        $quotationDocument = self::decodeDocument($quotationPayload);
        if ($jobDocument === null || $quotationDocument === null) {
            return $jobPayload;
        }

        $jobItems = self::items($jobDocument);
        $quotationItems = self::items($quotationDocument);
        if ($jobItems === null || $quotationItems === null) {
            return $jobPayload;
        }

        $usedQuotationRows = [];
        foreach ($jobItems as $jobIndex => $jobItem) {
            if (!is_array($jobItem)) {
                continue;
            }

            $quotationIndex = self::matchingQuotationIndex(
                $jobItem,
                $jobIndex,
                $quotationItems,
                $usedQuotationRows
            );
            if ($quotationIndex === null) {
                continue;
            }

            $usedQuotationRows[$quotationIndex] = true;
            $quotationItem = $quotationItems[$quotationIndex];
            foreach (self::REFERENCE_FIELDS as $field) {
                if (!self::hasValue($jobItem[$field] ?? null) && self::hasValue($quotationItem[$field] ?? null)) {
                    $jobItem[$field] = $quotationItem[$field];
                }
            }
            $jobItems[$jobIndex] = $jobItem;
        }

        $merged = self::withItems($jobDocument, $jobItems);
        return is_string($jobPayload)
            ? json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $merged;
    }

    /**
     * Memisahkan foto kerja +Mal dari galeri motif tanpa menghapus berkasnya.
     *
     * Caption troubleshooting: hanya URL yang juga tercatat pada baris ukuran
     * yang dibuang, sehingga referensi motif asli tetap aman.
     */
    public static function filterReferenceGallery(mixed $references, mixed $itemPayload): mixed
    {
        $referenceList = self::referenceList($references);
        $malUrls = self::malReferenceUrls($itemPayload);
        $filtered = array_values(array_filter(
            $referenceList,
            static fn (string $reference): bool => !isset($malUrls[$reference])
        ));

        return is_array($references)
            ? $filtered
            : json_encode($filtered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Memindahkan galeri motif dari Penawaran ke Nota setelah foto +Mal disaring.
     */
    public static function transferReferenceGallery(
        mixed $jobReferences,
        mixed $quotationReferences,
        mixed $itemPayload
    ): mixed {
        $jobList = self::referenceList(self::filterReferenceGallery($jobReferences, $itemPayload));
        $quotationList = self::referenceList(self::filterReferenceGallery($quotationReferences, $itemPayload));
        $selected = $jobList !== [] ? $jobList : $quotationList;

        return is_array($jobReferences)
            ? $selected
            : json_encode($selected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<mixed>|null */
    private static function decodeDocument(mixed $payload): ?array
    {
        if (is_array($payload)) {
            return $payload;
        }
        if (!is_string($payload) || trim($payload) === '') {
            return null;
        }

        $decoded = json_decode($payload, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @return list<mixed>|null */
    private static function items(array $document): ?array
    {
        if (array_is_list($document)) {
            return array_values($document);
        }

        return isset($document['items']) && is_array($document['items'])
            ? array_values($document['items'])
            : null;
    }

    /** @param list<mixed> $items */
    private static function withItems(array $document, array $items): array
    {
        if (array_is_list($document)) {
            return array_values($items);
        }

        $document['items'] = array_values($items);
        return $document;
    }

    /**
     * Caption pencocokan: posisi baris dipakai lebih dulu, lalu sidik geometri
     * menangani baris yang sempat diurutkan ulang sebelum Nota disimpan.
     *
     * @param list<mixed> $quotationItems
     * @param array<int, bool> $usedRows
     */
    private static function matchingQuotationIndex(
        array $jobItem,
        int $jobIndex,
        array $quotationItems,
        array $usedRows
    ): ?int {
        if (
            isset($quotationItems[$jobIndex])
            && is_array($quotationItems[$jobIndex])
            && empty($usedRows[$jobIndex])
            && self::sameShape($jobItem, $quotationItems[$jobIndex])
        ) {
            return $jobIndex;
        }

        $matches = [];
        foreach ($quotationItems as $index => $quotationItem) {
            if (!is_array($quotationItem) || !empty($usedRows[$index])) {
                continue;
            }
            if (self::sameShape($jobItem, $quotationItem)) {
                $matches[] = $index;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    private static function sameShape(array $left, array $right): bool
    {
        foreach (['polygon_photo_reference_points', 'polygon_points'] as $field) {
            $leftPoints = self::normalizedPoints($left[$field] ?? null);
            $rightPoints = self::normalizedPoints($right[$field] ?? null);
            if ($leftPoints !== [] || $rightPoints !== []) {
                return $leftPoints !== [] && $leftPoints === $rightPoints;
            }
        }

        $leftType = strtolower(trim((string)($left['jenis'] ?? $left['type'] ?? 'kotak')));
        $rightType = strtolower(trim((string)($right['jenis'] ?? $right['type'] ?? 'kotak')));
        return $leftType === $rightType
            && self::number($left['panjang'] ?? null) === self::number($right['panjang'] ?? null)
            && self::number($left['lebar'] ?? $left['tinggi'] ?? null) === self::number($right['lebar'] ?? $right['tinggi'] ?? null);
    }

    /** @return list<array{0: float, 1: float}> */
    private static function normalizedPoints(mixed $points): array
    {
        if (!is_array($points)) {
            return [];
        }

        $normalized = [];
        foreach ($points as $point) {
            if (!is_array($point) || count($point) < 2) {
                return [];
            }
            $normalized[] = [round(self::number($point[0]), 6), round(self::number($point[1]), 6)];
        }
        return $normalized;
    }

    private static function number(mixed $value): float
    {
        $normalized = str_replace(',', '.', trim((string)$value));
        return is_numeric($normalized) ? round((float)$normalized, 6) : 0.0;
    }

    /** @return list<string> */
    private static function referenceList(mixed $references): array
    {
        $decoded = is_string($references) ? json_decode($references, true) : $references;
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $reference): string => trim((string)$reference),
            $decoded
        ), static fn (string $reference): bool => $reference !== ''));
    }

    /** @return array<string, true> */
    private static function malReferenceUrls(mixed $itemPayload): array
    {
        $document = self::decodeDocument($itemPayload);
        if ($document === null) {
            return [];
        }

        $items = self::items($document);
        if ($items === null) {
            return [];
        }

        $urls = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $url = trim((string)($item['perspective_reference_url'] ?? ''));
            if ($url !== '') {
                $urls[$url] = true;
            }
        }
        return $urls;
    }

    private static function hasValue(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }
}
