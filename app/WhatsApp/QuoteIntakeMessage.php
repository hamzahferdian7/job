<?php
declare(strict_types=1);

namespace App\WhatsApp;

/** Caption: template Meta dibaca sebagai petunjuk; harga dan stok tetap milik sales. */
final class QuoteIntakeMessage
{
    public const SESSION = 'main';
    public const SIGNAL = 'baik, kak. tim kami akan cek rincian ini untuk penawaran';
    private const DIMENSIONS = '~(?<![\d,.])(\d{1,5}(?:[.,]\d{1,2})?)\s*(mm|cm|m)?\s*[x×]\s*(\d{1,5}(?:[.,]\d{1,2})?)\s*(mm|cm|m)\b~iu';

    public static function text(string $body): string
    {
        $body = str_replace(['*', '_', '~', "`", "\u{200B}", "\u{FEFF}"], '', $body);
        return trim(preg_replace('/\s+/u', ' ', $body) ?? '');
    }

    /** Caption: variasi lanjutan diterima jika kalimat pembuka tetap berada di awal balasan keluar. */
    public static function isSignal(array $row): bool
    {
        if (($row['direction'] ?? '') !== 'out' || !empty($row['is_group']) || !empty($row['is_deleted'])) {
            return false;
        }
        return preg_match('/^' . preg_quote(self::SIGNAL, '/') . '\b/iu', self::text((string)($row['body'] ?? ''))) === 1;
    }

    /** Caption: ID asli chat diprioritaskan; digit LID tidak boleh diubah menjadi nomor HP. */
    public static function identity(array $row): array
    {
        $edge = (string)($row[($row['direction'] ?? '') === 'out' ? 'to_number' : 'from_number'] ?? '');
        $parts = explode('_', (string)($row['message_id'] ?? ''), 3);
        $remote = strtolower(trim($parts[1] ?? ''));
        $edge = strtolower(trim($edge));
        $phone = self::phone($remote) ?: self::phone($edge, !str_ends_with($remote, '@lid'));
        $key = self::canonical($remote) ?: self::canonical($edge);
        $aliases = array_values(array_unique(array_filter([$key, $remote, $edge, $phone,
            $phone ? $phone . '@c.us' : '', $phone ? $phone . '@s.whatsapp.net' : ''], self::canonical(...))));
        return ['key' => $key, 'aliases' => $aliases, 'phone' => $phone];
    }

    private static function canonical(string $id): string
    {
        if (preg_match('/^\d{6,24}@lid$/D', $id)) return $id;
        return self::phone($id, true);
    }

    private static function phone(string $id, bool $allowBare = false): string
    {
        if (preg_match('/^(\d{8,15})@(?:c\.us|s\.whatsapp\.net)$/D', $id, $m)) return $m[1];
        return $allowBare && preg_match('/^(?:62|[1-9])\d{8,14}$/D', $id) ? $id : '';
    }

    /** Caption: hanya satu ukuran jelas per baris. Daftar ambigu tetap tersedia utuh di ringkasan. */
    public static function summary(string $body): array
    {
        $lines = preg_split('/\R/u', trim($body)) ?: [];
        if (isset($lines[0])) {
            $lines[0] = preg_replace('/^.*?(?:untuk penawaran)(?:\s+dan dibuatkan nota resminya)?[.!]?\s*/iu', '', self::text($lines[0]), 1) ?? '';
        }
        $items = [];
        foreach ($lines as $line) {
            $line = self::text($line);
            if (!preg_match_all(self::DIMENSIONS, $line, $dimensions, PREG_SET_ORDER)) continue;
            if (count($dimensions) !== 1) continue;
            $size = $dimensions[0];
            $unit = strtolower($size[4]);
            $length = self::cm($size[1], strtolower($size[2] ?: $unit));
            $height = self::cm($size[3], $unit);
            if ($length <= 0 || $height <= 0 || $length > 2000 || $height > 2000) continue;
            // Caption: pisahkan klaim stok dan bagian estimasi sebelum membaca spesifikasi.
            $spec = preg_split('/\b(?:estimasi|perkiraan|sekitar|catatan harga|harga)\b/iu', $line, 2)[0];
            $spec = preg_replace('/\([^)]*(?:habis|stok)[^)]*\)/iu', ' ', $spec) ?? $spec;
            preg_match('/\b(\d{1,2}(?:[.,]\d{1,2})?)\s*mm\b/iu', preg_replace(self::DIMENSIONS, ' ', $spec) ?? '', $thickness);
            $product = trim(preg_replace('/^.*?\b(?:rincian|detail)(?:\s+[^:]{0,64})?:\s*/iu', '', strstr($spec, $size[0], true) ?: '') ?? '', " :-,");
            $material = self::material($spec);
            $candidate = [
                'length' => $length, 'height' => $height, 'quantity' => self::quantity($spec),
                'thickness' => isset($thickness[1]) ? self::number($thickness[1]) : null,
                'material' => $material, 'product' => mb_substr($product, 0, 90),
            ];
            if ($candidate['quantity'] !== null || $material !== '' || $candidate['thickness'] !== null) $items[] = $candidate;
            if (count($items) >= 15) break;
        }
        $plain = self::text($body);
        preg_match('/\b(?:estimasi|perkiraan)[^\n]{0,160}/iu', $body, $estimate);
        return [
            'items' => $items, 'summary' => mb_substr($plain, 0, 1500),
            'estimate' => mb_substr(self::text($estimate[0] ?? ''), 0, 160),
            'uses_photo' => preg_match('/\b(?:motif|desain|referensi|sesuai|seperti)\b.{0,40}\b(?:foto|gambar)\b/iu', $plain) === 1,
        ];
    }

    private static function material(string $text): string
    {
        $map = [
            'Galvanis' => '/\b(?:galvanis|galvanized)\b/i',
            'Plat Baja Hitam' => '/\b(?:plat(?: baja)? hitam|besi hitam)\b/i',
            'Stainless Steel' => '/\b(?:stainless|ss\s*(?:201|304|316))\b/i',
            'Titanium' => '/\btitanium\b/i',
        ];
        $picked = array_keys(array_filter($map, static fn ($pattern) => preg_match($pattern, $text)));
        return count($picked) === 1 ? $picked[0] : '';
    }

    private static function number(string $value): float
    {
        return (float)str_replace(',', '.', $value);
    }

    private static function cm(string $value, string $unit): float
    {
        return round(self::number($value) * match ($unit) { 'mm' => 0.1, 'm' => 100, default => 1 }, 3);
    }

    private static function quantity(string $text): ?int
    {
        if (!preg_match('/(?<![\d.,])([1-9]\d{0,3})\s*(?:pcs|lembar|buah|unit|biji|set)\b/iu', $text, $m)) return null;
        return (int)$m[1];
    }

    /** Caption: revisi pelanggan langsung dipakai jika jumlah baru eksplisit, tanpa menunggu AI. */
    public static function revisionQuantity(string $body): ?int
    {
        $body = self::text($body);
        if (preg_match('/\b(?:revisi|ubah|ganti|koreksi|rubah|jumlah(?:nya)?|qty|jadi(?:nya)?)\b/iu', $body) !== 1
            || preg_match('/[?]|\b(?:kalau|kalo|jika|misal|mungkin|apakah|berapa)\b/iu', $body)) return null;
        if (preg_match('/\b(?:jadi(?:nya)?|ke|menjadi)\s+([1-9]\d{0,3})\s*(?:pcs|lembar|buah|unit|biji|set)\b/iu', $body, $m)) return (int)$m[1];
        if (preg_match('/\b(?:jumlah(?:nya)?|qty|revisi)\s*(?:jadi(?:nya)?|menjadi|ke|=|:)\s*([1-9]\d{0,3})(?![\d.,])(?:\s*(?:pcs|lembar|buah|unit|biji|set))?\s*[.!]?$/iu', $body, $m)) return (int)$m[1];
        preg_match_all('/(?<![\d.,])\d+\s*(?:pcs|lembar|buah|unit|biji|set)\b/iu', $body, $counts);
        return count($counts[0]) === 1 ? self::quantity($body) : null;
    }

    /** Caption: sumber bahan mengikuti pernyataan pelanggan terbaru yang pasti, bukan pertanyaan atau perkiraan. */
    public static function materialSource(string $body): string
    {
        $sentences = preg_split('/(?<=[.!?])\h+|\R+/u', $body) ?: [];
        $material = '(?:bahan|material|plat)(?:nya)?';
        $owner = '(?:saya|aku|kami|kita|sy|sya)';
        $supply = '(?:bawa|siapkan|sediakan|bawakan|menyiapkan|menyediakan)';
        $company = '(?:bcm|barokah(?:\s+cnc(?:\s+madura)?)?|perusahaan|bengkel|toko|kakak|kalian)';
        $customerPatterns = [
            "{$material}\s+(?:(?:dari|punya)\s+{$owner}|{$owner}\s+(?:sendiri|(?:yang\s+)?{$supply})|{$supply}\s+sendiri|dari\s+pelanggan)",
            "{$owner}\s+(?:yang\s+|akan\s+|udah\s+|sudah\s+)?{$supply}\s+(?:sendiri\s+)?{$material}",
            "(?:pakai|pake)\s+{$material}\s+sendiri",
        ];
        $customerPattern = '/\b(?:' . implode('|', $customerPatterns) . ')\b/iu';
        $source = '';
        foreach ($sentences as $sentence) {
            if (preg_match('/\b(?:kalau|kalo|klau|klu|jika|misal\w*|mungkin|seandainya|rencana\w*)\b/iu', $sentence)) continue;
            foreach (preg_split('/[,;]\h+|\s+(?:tapi|tetapi|melainkan)\s+/iu', $sentence) ?: [] as $clause) {
                $clause = self::text($clause);
                if (preg_match('/[?]|\b(?:bukan|tidak|tak|gak|nggak|enggak|ga|ngga|belum|batal|apakah|bolehkah|bisakah)\b/iu', $clause)) continue;
                $fromCustomer = preg_match($customerPattern, $clause);
                $fromCompany = preg_match("/\b{$material}\s+(?:dari|ikut|punya|pakai|pake)\s+{$company}\b/iu", $clause);
                if ($fromCustomer xor $fromCompany) $source = $fromCustomer ? 'pelanggan' : 'perusahaan';
            }
        }
        return $source;
    }

    public static function delivery(string $body): string
    {
        $body = self::text($body);
        if (preg_match('/^(?:(?:saya|aku|mau|akan|nanti|kami)\s+)*(?:ambil|jemput|pickup|diambil|dijemput)(?:\s+(?:sendiri|ke bengkel|di bengkel|kak|aja|saja))*[.!]?$/iu', $body)) return 'PICKUP';
        if (preg_match('/^(?:(?:mohon|tolong|bisa|saya|kami|mau|minta)\s+)*(?:antar|diantar|dikirim|kirim)(?:\s+(?:ke alamat saya|kak|aja|saja))*[.!]?$/iu', $body)) return 'DELIVERY';
        return '';
    }
}
