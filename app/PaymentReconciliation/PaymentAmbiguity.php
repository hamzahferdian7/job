<?php

namespace App\PaymentReconciliation;

/**
 * Caption pilihan pelanggan: kandidat pembayaran diurutkan secara hati-hati,
 * tetapi keputusan ambigu tetap diminta lewat balasan angka di WhatsApp.
 */
final class PaymentAmbiguity
{
    private const MAX_VISIBLE_CANDIDATES = 9;

    /** Caption balasan angka: bentuk singkat seperti "1", "No 1", dan "pilih 1" diterima. */
    public static function choiceNumber(string $message): ?int
    {
        if (!preg_match(
            '/^\s*(?:(?:pilih|no(?:mor)?\.?)\s*)?([1-9])(?:\s*(?:saja|aja|ya|deh))?\s*[.]?\s*$/iu',
            $message,
            $match
        )) return null;
        return (int)$match[1];
    }

    /** Caption peringkat: tahap lazim dan kedekatan DP 50% hanya mengurutkan, tidak mengesahkan pembayaran. */
    public static function rankedCandidates(array $targets, float $amount): array
    {
        $ranked = [];
        foreach (array_values($targets) as $index => $target) {
            $target['_ambiguity_order'] = $index;
            $target['_ambiguity_score'] = self::score($target, $amount);
            $ranked[] = $target;
        }
        usort($ranked, static function (array $left, array $right): int {
            $scoreOrder = ((float)$right['_ambiguity_score']) <=> ((float)$left['_ambiguity_score']);
            return $scoreOrder !== 0
                ? $scoreOrder
                : ((int)$left['_ambiguity_order'] <=> (int)$right['_ambiguity_order']);
        });
        return array_map(static function (array $target): array {
            unset($target['_ambiguity_order'], $target['_ambiguity_score']);
            return $target;
        }, $ranked);
    }

    /** Caption snapshot: daftar dibatasi sembilan agar instruksi WA tetap terbaca dan pilihannya satu digit. */
    public static function visibleCandidates(array $targets, float $amount): array
    {
        return array_slice(self::rankedCandidates($targets, $amount), 0, self::MAX_VISIBLE_CANDIDATES);
    }

    /** Caption pertanyaan: pelanggan cukup membalas nomor kandidat tanpa menulis SQ atau JO. */
    public static function prompt(float $amount, array $candidates, bool $invalidChoice = false): string
    {
        if (!$candidates) return 'Job aktif tidak lagi tersedia. Hubungi admin untuk pemeriksaan.';
        $lines = [];
        if ($invalidChoice) $lines[] = 'Pilihan tidak tersedia.';
        $lines[] = 'Pilih alokasi pembayaran ' . self::rupiah($amount) . '.';
        $lines[] = '*Balas angka saja:*';
        $lines[] = '';
        foreach (array_values($candidates) as $index => $candidate) {
            $lines[] = sprintf(
                '%d. %s | %s | %s',
                $index + 1,
                trim((string)($candidate['reference'] ?? 'Tanpa nomor')),
                self::statusLabel((string)($candidate['status'] ?? '')),
                self::rupiah((float)($candidate['remaining_amount'] ?? 0))
            );
        }
        return implode("\n", $lines);
    }

    /** Caption konfirmasi tunggu: pilihan disimpan, tetapi ledger menunggu mutasi BRImo yang sah. */
    public static function waitingReply(float $amount, array $target): string
    {
        return 'Pilihan disimpan untuk ' . trim((string)($target['reference'] ?? 'job'))
            . ' | ' . trim((string)($target['customer_name'] ?? 'pelanggan')) . ".\n"
            . 'Pembayaran baru dicatat setelah mutasi BRImo ' . self::rupiah($amount) . ' ditemukan.';
    }

    /** Caption konfirmasi ledger: hasil DP, lunas, atau lebih bayar disebut setelah pasangan BRImo sah. */
    public static function matchedReply(float $amount, array $target, array $position): string
    {
        $reply = 'Pembayaran ' . self::rupiah($amount) . ' sudah tercatat untuk '
            . trim((string)($target['reference'] ?? 'job')) . ".\n";
        return $reply . match ((string)($position['status'] ?? 'DP')) {
            'LUNAS' => 'Status lunas.',
            'LEBIH_BAYAR' => 'Status lebih bayar. Saldo lebih ' . self::rupiah((float)($position['overpayment_amount'] ?? 0)) . '.',
            default => 'Status DP. Sisa ' . self::rupiah((float)($position['remaining_amount'] ?? 0)) . '.',
        };
    }

    /** Caption nominal: format rupiah ringkas dipakai konsisten pada pertanyaan dan konfirmasi WA. */
    public static function rupiah(float $amount): string
    {
        return 'Rp' . number_format($amount, 0, ',', '.');
    }

    /** Caption heuristik: nilai hanya menentukan urutan saat kandidat belum dapat dipastikan. */
    private static function score(array $target, float $amount): float
    {
        $status = strtoupper(trim((string)($target['status'] ?? '')));
        $score = match ($status) {
            'PENAWARAN' => 40.0,
            'SIAP_JEMPUT' => 35.0,
            default => 10.0,
        };
        $remaining = (float)($target['remaining_amount'] ?? 0);
        if ($remaining > 0 && abs($remaining - $amount) < 0.5) $score += 80.0;

        $netTotal = (float)($target['net_total'] ?? 0);
        $paid = (float)($target['paid_amount'] ?? 0);
        if ($netTotal > 0 && $paid < 0.5) {
            $distance = abs(($amount / $netTotal) - 0.5);
            if ($distance <= 0.15) $score += 30.0 * (1.0 - ($distance / 0.15));
        }
        return $score;
    }

    /** Caption status: kode internal dibuat mudah dipahami pelanggan tanpa membocorkan detail teknis. */
    private static function statusLabel(string $status): string
    {
        return match (strtoupper(trim($status))) {
            'PENAWARAN' => 'Penawaran',
            'SIAP_JEMPUT' => 'Siap jemput',
            'DP_MASUK' => 'DP masuk',
            'PROSES_DESAIN', 'REVIEW_DESAIN', 'SVG_TO_DXF' => 'Proses desain',
            'ANTRI_CUTTING', 'PROSES_CUTTING' => 'Proses cutting',
            'FINISHING', 'QC' => 'Finishing',
            'DALAM_PENGANTARAN' => 'Pengantaran',
            default => ucwords(strtolower(str_replace('_', ' ', $status ?: 'Job aktif'))),
        };
    }
}
