<?php

declare(strict_types=1);

namespace App\Order;

/**
 * Caption: hitungan pelunasan dipusatkan agar edit Nota dan endpoint pembayaran
 * selalu memakai total setelah diskon serta tidak membuat pembayaran ganda.
 */
final class PaymentSettlement
{
    public static function remainingAmount(float $total, float $discount, float $paid): float
    {
        $grandTotal = max(0.0, round($total - max(0.0, $discount), 2));

        return max(0.0, round($grandTotal - $paid, 2));
    }
}
