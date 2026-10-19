<?php

namespace App\PaymentReconciliation;

use RuntimeException;

/** Caption error: status HTTP ikut exception agar endpoint memberi alasan yang konsisten. */
final class PaymentReconciliationException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}
