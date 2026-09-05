<?php

require_once dirname(__DIR__) . '/app/WhatsApp/ReadyPickupSchedule.php';

/**
 * Caption: assertion ringan menguji janji waktu pelanggan tanpa database dan
 * tanpa mengirim WhatsApp sungguhan.
 */
function assertReadyPickup(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

/**
 * Caption: waktu uji selalu memakai WIB agar hasil tidak bergantung pada zona
 * waktu mesin yang menjalankan rangkaian tes.
 */
function readyPickupTestTime(string $value): DateTimeImmutable
{
    return new DateTimeImmutable($value, new DateTimeZone('Asia/Jakarta'));
}

$schedule = readyPickupDefaultSchedule();
$noHoliday = static fn(DateTimeImmutable $date): bool => false;

$thursdayTight = readyPickupBuildNotice($schedule, readyPickupTestTime('2026-09-03 14:30:00'), $noHoliday);
assertReadyPickup(
    $thursdayTight === 'Pesanan bisa dijemput sebelum pukul 16.00. Jika belum sempat, bisa dijemput hari Sabtu pukul 07.00–16.00 (istirahat 12.00–13.00).',
    'Kamis sore harus menyebut batas hari ini dan Sabtu karena Jumat libur.'
);

$thursdayClosed = readyPickupBuildNotice($schedule, readyPickupTestTime('2026-09-03 16:01:00'), $noHoliday);
assertReadyPickup(
    $thursdayClosed === 'Pesanan bisa dijemput hari Sabtu pukul 07.00–16.00 (istirahat 12.00–13.00).',
    'Setelah tutup pada Kamis tidak boleh mengarahkan pelanggan datang malam atau Jumat.'
);

$beforeBreak = readyPickupBuildNotice($schedule, readyPickupTestTime('2026-09-02 11:30:00'), $noHoliday);
assertReadyPickup(
    $beforeBreak === 'Pesanan bisa dijemput sebelum pukul 16.00. Istirahat pukul 12.00–13.00.',
    'Pesan sebelum istirahat harus memberi tahu jeda pukul 12.00–13.00.'
);

$duringBreak = readyPickupBuildNotice($schedule, readyPickupTestTime('2026-09-02 12:15:00'), $noHoliday);
assertReadyPickup(
    $duringBreak === 'Saat ini sedang istirahat sampai pukul 13.00. Pesanan bisa dijemput setelahnya sampai pukul 16.00.',
    'Pesan saat istirahat harus mengarahkan pelanggan datang mulai pukul 13.00.'
);

$holidayDates = ['2026-09-03', '2026-09-05'];
$holidayResolver = static fn(DateTimeImmutable $date): bool => in_array($date->format('Y-m-d'), $holidayDates, true);
$holidayNotice = readyPickupBuildNotice($schedule, readyPickupTestTime('2026-09-03 10:00:00'), $holidayResolver);
assertReadyPickup(
    $holidayNotice === 'Pesanan bisa dijemput hari Minggu pukul 07.00–16.00 (istirahat 12.00–13.00).',
    'Hari libur kalender dan Jumat harus dilewati sampai hari buka berikutnya.'
);

$overtimeToday = $schedule;
$overtimeToday['overrides'] = [[
    'date' => '2026-09-03', 'open' => '07:00', 'close' => '19:00', 'note' => 'Lembur',
]];
$overtimeNotice = readyPickupBuildNotice($overtimeToday, readyPickupTestTime('2026-09-03 16:30:00'), $noHoliday);
assertReadyPickup(
    $overtimeNotice === 'Pesanan bisa dijemput sebelum pukul 19.00.',
    'Lembur harus memperpanjang batas jemput dan peringatan mepet mengikuti jam tutup baru.'
);

$fridayOvertime = $schedule;
$fridayOvertime['overrides'] = [[
    'date' => '2026-09-04', 'open' => '07:00', 'close' => '18:00', 'note' => 'Buka khusus',
]];
$fridayNotice = readyPickupBuildNotice($fridayOvertime, readyPickupTestTime('2026-09-03 16:01:00'), $noHoliday);
assertReadyPickup(
    $fridayNotice === 'Pesanan bisa dijemput besok pukul 07.00–18.00 (istirahat 12.00–13.00).',
    'Jadwal khusus harus dapat membuka Jumat dan mengalahkan aturan libur reguler.'
);

$fridayAfternoon = readyPickupBuildNotice($schedule, readyPickupTestTime('2026-09-04 13:00:00'), $noHoliday);
assertReadyPickup(
    $fridayAfternoon === 'Pesanan bisa dijemput besok pukul 07.00–16.00 (istirahat 12.00–13.00).',
    'Pesanan yang selesai Jumat harus memakai kata besok untuk jadwal Sabtu.'
);

$saturdayMorning = readyPickupBuildNotice($schedule, readyPickupTestTime('2026-09-05 09:00:00'), $noHoliday);
assertReadyPickup(
    $saturdayMorning === 'Pesanan bisa dijemput sebelum pukul 16.00. Istirahat pukul 12.00–13.00.',
    'Sabtu pagi harus memakai kalimat ramah serta mengingatkan waktu istirahat.'
);

$saturdayNight = readyPickupBuildNotice($schedule, readyPickupTestTime('2026-09-05 20:00:00'), $noHoliday);
assertReadyPickup(
    $saturdayNight === 'Pesanan bisa dijemput besok pukul 07.00–16.00 (istirahat 12.00–13.00).',
    'Sabtu malam harus mengarahkan pelanggan ke Minggu dengan kata besok.'
);

$legacyTemplate = "✅ *Pesanan Selesai*\n📦 No. Order: *{nomor_order}*\n🚚 Siap dijemput.";
$legacyMessage = readyPickupRenderCustomerMessage($legacyTemplate, 'JO-20260903-001', $thursdayTight);
assertReadyPickup(!str_contains($legacyMessage, '{nomor_order}'), 'Nomor order pada template lama harus tetap dirender.');
assertReadyPickup(!str_contains($legacyMessage, '🚚 Siap dijemput.'), 'Kalimat kaku dari template lama harus diganti.');
assertReadyPickup(substr_count($legacyMessage, 'Pesanan bisa dijemput') === 1, 'Template lama tidak boleh menggandakan info jadwal.');
assertReadyPickup(str_contains($legacyMessage, 'hari Sabtu'), 'Template lama harus memperoleh jadwal berikutnya.');

$placeholderTemplate = "Order {nomor_order}\n🚚 {jadwal_jemput}";
$placeholderMessage = readyPickupRenderCustomerMessage($placeholderTemplate, 'JO-TEST', $duringBreak);
assertReadyPickup(
    $placeholderMessage === "Order JO-TEST\n🚚 Saat ini sedang istirahat sampai pukul 13.00. Pesanan bisa dijemput setelahnya sampai pukul 16.00.",
    'Placeholder jadwal baru harus diganti tanpa mengubah bagian template lain.'
);

echo "OK: jadwal dan disclaimer Siap Jemput sesuai jam operasional.\n";
