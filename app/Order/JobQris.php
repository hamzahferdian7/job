<?php
/** QRIS Job hanya untuk pemilik yang disetujui. Tidak mengubah status pembayaran. */
final class JobQris
{
    public const APP = '/opt/bcm-qris';

    /** Identitas berasal dari dokumen, tidak mengikuti admin yang sedang membukanya. */
    public static function eligible(string $owner): bool
    {
        return in_array(salesIdentityKey($owner), ['hamzahferdian', 'superadmin', 'admin', 'administrator'], true);
    }

    /** Aplikasi terpisah boleh tidak terpasang di mesin pengembangan. */
    public static function available(): bool
    {
        if (!is_readable(self::APP . '/Qris.php')) return false;
        require_once self::APP . '/Qris.php';
        return true;
    }

    public static function payment(string $owner, float $amount): ?array
    {
        return self::eligible($owner) && self::available() ? BcmQris::forAmount($amount) : null;
    }

    /** Jangan buka pembayaran bila SQ kedaluwarsa, sudah dikonversi, atau bukti sedang diperiksa. */
    public static function offer(PDO $pdo, array $sq): ?array
    {
        $owner = trim((string)($sq['assist_for_sales'] ?? '')) ?: (string)($sq['sales_name'] ?? '');
        if (!self::eligible($owner) || $sq['status'] !== 'PENAWARAN' || !empty($sq['converted_jo_id'])
            || strtotime($sq['createdAt'] . ' +7 days') <= time() || !self::available()) return null;
        $net = (float)$sq['total_price'] - (float)($sq['diskon'] ?? 0);
        $range = BcmQris::range($net);
        if (!$range) return null;
        $pending = $pdo->prepare("SELECT 1 FROM AssistantJobRequests WHERE sq_id=? AND status IN ('PENDING','APPROVED') LIMIT 1");
        $pending->execute([$sq['id']]);
        if ($pending->fetchColumn()) return null;
        $token = BcmQris::token($sq, $owner, (int)$net);
        $qr = BcmQris::forAmount($range['min']);
        return $token && $qr ? $range + ['net'=>(int)$net, 'qr'=>$qr, 'token'=>$token] : null;
    }

    /** Samakan pelunasan berdasarkan flag dan jumlah yang benar-benar sudah dibayar. */
    public static function detail(array $job): array
    {
        $net = (float)($job['total_price'] ?? 0) - (float)($job['diskon'] ?? 0);
        $paid = (float)($job['dp_amount'] ?? 0);
        $settled = !empty($job['is_paid']) || ($net > 0 && $paid >= $net);
        $blocked = $settled || $paid < 0 || in_array($job['status'] ?? '', ['DELETE','BATAL','CANCELLED','CANCELED'], true);
        return ['settled' => $settled, 'qr' => $blocked ? null : self::payment((string)($job['sales_name'] ?? ''), $net - $paid)];
    }

    /** Sisipkan gambar lokal yang sama pada halaman tracking dan hasil tangkapan Chromium. */
    public static function html(?array $qr): string
    {
        if (!$qr) return '';
        return '<div data-job-qris></div><script src="/assets/js/job-qris.js?v=2.34.35"></script>'
            . '<script>document.currentScript.previousElementSibling.previousElementSibling.innerHTML=JobQris.image('
            . json_encode($qr, JSON_HEX_TAG) . ');</script>';
    }

    /** Cap besar melintasi batas tabel nota. Pada tracking, sesuaikan dengan lebar kartu. */
    public static function stamp(bool $paid, bool $items = false): string
    {
        if (!$paid) return '';
        $style = $items ? 'left:58px;top:34px;' : 'overflow:hidden;';
        $compact = $items ? '' : 'width:180px;height:54px;font-size:36px;letter-spacing:3px;border-width:3px;border-radius:5px;';
        return '<span aria-hidden="true" style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none;z-index:1;' . $style . '"><span style="box-sizing:border-box;display:flex;align-items:center;justify-content:center;flex:none;border:5px solid rgba(0,140,68,.44);border-radius:9px;color:rgba(0,145,68,.31);font:900 98px/1 Arial,sans-serif;letter-spacing:8px;width:458px;height:132px;transform:rotate(35deg);print-color-adjust:exact;-webkit-print-color-adjust:exact;' . $compact . '">LUNAS</span></span>';
    }
}
