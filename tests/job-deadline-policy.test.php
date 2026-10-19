<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/Order/JobDeadlinePolicy.php';

use App\Order\JobDeadlinePolicy;

/** Caption: kegagalan tes ditampilkan sebagai konteks bisnis yang mudah ditelusuri. */
function assertDeadlinePolicy(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$sql = JobDeadlinePolicy::overdueSql('jd');
assertDeadlinePolicy(str_contains($sql, "jd.status NOT IN ('SELESAI','DELETE','SIAP_JEMPUT','DALAM_PENGANTARAN')"), 'Job proses terlambat tidak tercakup');
assertDeadlinePolicy(str_contains($sql, "jd.status IN ('SIAP_JEMPUT','DALAM_PENGANTARAN')"), 'Job siap/diantar terlambat tidak tercakup');
assertDeadlinePolicy(str_contains($sql, 'SELECT MIN(overdue_history.createdAt)'), 'Waktu pertama Siap Jemput tidak dipakai');
assertDeadlinePolicy(str_contains($sql, "CONCAT(jd.deadline, ' 23:59:59')"), 'Batas akhir hari deadline tidak dipakai');

$invalidAliasRejected = false;
try {
    JobDeadlinePolicy::overdueSql('jd; DROP TABLE JobDetails');
} catch (InvalidArgumentException) {
    $invalidAliasRejected = true;
}
assertDeadlinePolicy($invalidAliasRejected, 'Alias SQL mentah tidak ditolak');

echo "job deadline policy tests: OK\n";
