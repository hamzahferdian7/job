<?php

require_once dirname(__DIR__) . '/app/WhatsApp/ReadyPickupSchedule.php';
require_once dirname(__DIR__) . '/app/WhatsApp/DeliverySchedule.php';

/** Caption: assertion sederhana menjaga kegagalan jadwal mudah dibaca pada npm test. */
function deliveryAssertSame($expected, $actual, string $label): void
{
    if ($expected === $actual) return;
    fwrite(STDERR, "FAIL {$label}\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
    exit(1);
}

$tz = new DateTimeZone('Asia/Jakarta');
$schedule = deliveryDefaultSchedule();
$noHoliday = static fn(DateTimeInterface $date): bool => false;

$cases = [
    ['2026-09-03 13:00:00', null, '2026-09-05', 'Kamis memilih Sabtu'],
    ['2026-09-04 13:00:00', null, '2026-09-05', 'Jumat memilih Sabtu'],
    ['2026-09-05 09:00:00', null, '2026-09-05', 'Sabtu pagi dapat diantar hari itu'],
    ['2026-09-05 16:01:00', null, '2026-09-07', 'Sabtu setelah jam armada memilih Senin'],
    ['2026-09-06 20:00:00', null, '2026-09-07', 'Minggu malam memilih Senin'],
    ['2026-09-07 08:00:00', '2026-09-09', '2026-09-09', 'Tanggal pilihan Rabu dipertahankan'],
];

foreach ($cases as [$nowText, $preferred, $expected, $label]) {
    $date = deliveryNextDateForSchedule($schedule, new DateTimeImmutable($nowText, $tz), $preferred, $noHoliday);
    deliveryAssertSame($expected, $date?->format('Y-m-d'), $label);
}

$saturdayHoliday = static fn(DateTimeInterface $date): bool => $date->format('Y-m-d') === '2026-09-05';
$afterHoliday = deliveryNextDateForSchedule($schedule, new DateTimeImmutable('2026-09-03 13:00:00', $tz), null, $saturdayHoliday);
deliveryAssertSame('2026-09-07', $afterHoliday?->format('Y-m-d'), 'Hari libur Sabtu dilewati ke Senin');

$estimatedAfterThursdayDeadline = deliveryEstimatedDateForSchedule($schedule, '2026-09-03', $noHoliday);
deliveryAssertSame('2026-09-05', $estimatedAfterThursdayDeadline?->format('Y-m-d'), 'Estimasi memilih jadwal armada setelah deadline');
$estimatedAfterSaturdayDeadline = deliveryEstimatedDateForSchedule($schedule, '2026-09-05', $noHoliday);
deliveryAssertSame('2026-09-07', $estimatedAfterSaturdayDeadline?->format('Y-m-d'), 'Deadline pada hari armada tetap memilih jadwal berikutnya');
$estimatedAfterHoliday = deliveryEstimatedDateForSchedule($schedule, '2026-09-03', $saturdayHoliday);
deliveryAssertSame('2026-09-07', $estimatedAfterHoliday?->format('Y-m-d'), 'Estimasi melewati jadwal armada yang libur');
deliveryAssertSame(null, deliveryEstimatedDateForSchedule($schedule, '2026-02-31', $noHoliday), 'Deadline tidak valid tidak dibuat estimasinya');

$normalized = deliveryNormalizeSchedule(['weekdays' => [6, 1, 6, 9], 'open' => '08:00', 'close' => '15:00']);
deliveryAssertSame([1, 6], $normalized['weekdays'], 'Hari duplikat dan tidak valid dibersihkan');
deliveryAssertSame('08:00', $normalized['open'], 'Jam armada dapat dikonfigurasi');

echo "Delivery schedule tests passed\n";
