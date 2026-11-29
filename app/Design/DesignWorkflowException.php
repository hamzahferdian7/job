<?php

namespace App\Design;

use RuntimeException;

/** Caption error: status HTTP dibawa bersama pesan agar endpoint memberi petunjuk perbaikan yang tepat. */
final class DesignWorkflowException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 400)
    {
        parent::__construct($message);
    }
}
