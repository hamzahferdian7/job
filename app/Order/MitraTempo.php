<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/WhatsApp/CustomerMessagePolicy.php';

/** Pembayaran tempo hanya berlaku sejak nota tertaut pertama dan pada nomor terdaftar. */
final class MitraTempo
{
    public const START = '2026-06-10';
    public const MESSAGE = 'Pembayaran tempo mengikuti pencocokan deposit di Mitra.';

    public static function applies(array $job): bool
    {
        return ($job['date_in'] ?? '') >= self::START && customerMessageIsHelmi($job);
    }

    /** Filter yang sama dipakai kartu piutang, daftar, dan sinkronisasi. */
    public static function sql(string $alias = ''): string
    {
        $p = $alias === '' ? '' : $alias . '.';
        $number = substr(CUSTOMER_MESSAGE_HELMI_PHONE, 2);
        return "({$p}date_in >= '" . self::START . "' AND REGEXP_LIKE(REGEXP_REPLACE({$p}customer_phone,'[^0-9]',''), '^(62|0)?{$number}$'))";
    }

    /** Tolak jalur kas lokal, termasuk pelunasan otomatis dan alokasi lebih bayar. */
    public static function requireLocal(array $job): void
    {
        if (self::applies($job)) throw new RuntimeException(self::MESSAGE);
    }
}
