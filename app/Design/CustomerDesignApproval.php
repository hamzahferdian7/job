<?php

namespace App\Design;

/** Caption persetujuan: hanya balasan singkat dan tegas yang boleh memajukan desain ke produksi. */
final class CustomerDesignApproval
{
    private const APPROVAL_WORDS = ['setuju', 'stj', 'stju'];
    private const NEGATIONS = [
        'tidak', 'tak', 'bukan', 'bkn', 'kurang', 'krg',
        'belum', 'belom', 'blm',
        'gak', 'ga', 'gk', 'nggak', 'ngga', 'nggk', 'enggak', 'tdk',
        'jangan', 'jgn',
    ];

    /**
     * Caption parser: tanda baca dan emoji diabaikan, tetapi kata negasi selalu membatalkan persetujuan.
     *
     * @return array{matched:bool, words:array<int,string>, reference:?string}
     */
    public static function parse(string $message): array
    {
        $normalized = mb_strtolower(trim($message));
        $normalized = preg_replace('/[^\p{L}\p{N}_-]+/u', ' ', $normalized) ?? '';
        $words = array_values(array_filter(preg_split('/\s+/u', trim($normalized)) ?: []));
        $hasApproval = (bool)array_intersect($words, self::APPROVAL_WORDS);
        $hasNegation = (bool)array_intersect($words, self::NEGATIONS);
        $matched = $hasApproval && !$hasNegation && count($words) <= 2;

        $reference = null;
        if ($matched) {
            foreach ($words as $word) {
                if (!in_array($word, self::APPROVAL_WORDS, true)) {
                    $reference = $word;
                    break;
                }
            }
        }

        return ['matched' => $matched, 'words' => $words, 'reference' => $reference];
    }

    /** Caption pilihan Nota: referensi opsional harus cocok utuh dengan nomor order setelah tanda baca diseragamkan. */
    public static function referenceMatches(?string $reference, string $orderNumber): bool
    {
        if ($reference === null || trim($reference) === '') return false;
        $normalize = static fn(string $value): string => preg_replace('/[^a-z0-9]+/', '', strtolower($value)) ?? '';
        return $normalize($reference) !== '' && hash_equals($normalize($orderNumber), $normalize($reference));
    }
}
