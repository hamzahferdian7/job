<?php

declare(strict_types=1);

namespace App\Order;

use InvalidArgumentException;

/**
 * Caption: definisi SQL keterlambatan dipusatkan agar angka ringkasan dan isi
 * panel selalu menghitung Nota aktif dengan aturan bisnis yang sama.
 */
final class JobDeadlinePolicy
{
    public static function overdueSql(string $jobAlias = 'jd'): string
    {
        $job = self::validatedAlias($jobAlias);

        return "((
            {$job}.status NOT IN ('SELESAI','DELETE','SIAP_JEMPUT','DALAM_PENGANTARAN')
            AND {$job}.deadline IS NOT NULL
            AND {$job}.deadline < CURDATE()
        ) OR (
            {$job}.status IN ('SIAP_JEMPUT','DALAM_PENGANTARAN')
            AND {$job}.deadline IS NOT NULL
            AND (
                SELECT MIN(overdue_history.createdAt)
                FROM JobOrderHistories overdue_history
                WHERE overdue_history.job_order_id = {$job}.id
                  AND overdue_history.to_status = 'SIAP_JEMPUT'
            ) > CONCAT({$job}.deadline, ' 23:59:59')
        ))";
    }

    /** Caption troubleshooting: alias dibatasi ke identifier SQL, bukan input mentah. */
    private static function validatedAlias(string $alias): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
            throw new InvalidArgumentException('Alias tabel job tidak valid');
        }

        return $alias;
    }
}
