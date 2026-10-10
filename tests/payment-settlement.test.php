<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Order/PaymentSettlement.php';

use App\Order\PaymentSettlement;

/** Caption: tes berhenti pada hitungan pelunasan pertama yang tidak sesuai. */
function assertPaymentAmount(float $actual, float $expected, string $message): void
{
    if (abs($actual - $expected) > 0.001) {
        fwrite(STDERR, "FAIL: {$message}; aktual={$actual}, harapan={$expected}\n");
        exit(1);
    }
}

assertPaymentAmount(
    PaymentSettlement::remainingAmount(1_000_000, 100_000, 400_000),
    500_000,
    'sisa setelah diskon dan DP harus menjadi nominal pelunasan'
);
assertPaymentAmount(
    PaymentSettlement::remainingAmount(1_000_000, 100_000, 900_000),
    0,
    'nota yang sudah tertutup tidak boleh membuat pembayaran ganda'
);
assertPaymentAmount(
    PaymentSettlement::remainingAmount(1_000_000, 1_000_000, 0),
    0,
    'diskon penuh tidak boleh membuat pembayaran nol rupiah'
);
assertPaymentAmount(
    PaymentSettlement::remainingAmount(1000.55, 100.10, 400.20),
    500.25,
    'pembulatan dua desimal harus stabil untuk data lama'
);

echo "payment-settlement: semua pengujian lulus\n";
