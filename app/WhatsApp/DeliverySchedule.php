<?php

const DELIVERY_SCHEDULE_SETTING_KEY = 'delivery_schedule';

/**
 * Caption: jadwal pengantaran baku hanya Senin, Rabu, dan Sabtu dengan
 * jendela operasional yang sama seperti bengkel serta tetap melewati hari libur.
 */
function deliveryDefaultSchedule(): array
{
    return [
        'weekdays' => [1, 3, 6],
        'open' => '07:00',
        'close' => '16:00',
        'break_start' => '12:00',
        'break_end' => '13:00',
    ];
}

/**
 * Caption: konfigurasi pengantaran dibersihkan agar hari dan jam yang tersimpan
 * selalu dapat dipakai untuk membuat janji pengiriman kepada pelanggan.
 */
function deliveryNormalizeSchedule(array $raw): array
{
    $defaults = deliveryDefaultSchedule();
    $weekdays = array_values(array_unique(array_filter(
        array_map('intval', is_array($raw['weekdays'] ?? null) ? $raw['weekdays'] : $defaults['weekdays']),
        static fn(int $day): bool => $day >= 1 && $day <= 7
    )));
    sort($weekdays);
    if (!$weekdays) $weekdays = $defaults['weekdays'];

    $open = readyPickupNormalizeTime($raw['open'] ?? '', $defaults['open']);
    $close = readyPickupNormalizeTime($raw['close'] ?? '', $defaults['close']);
    if ($close <= $open) {
        $open = $defaults['open'];
        $close = $defaults['close'];
    }
    $breakStart = readyPickupNormalizeTime($raw['break_start'] ?? '', $defaults['break_start']);
    $breakEnd = readyPickupNormalizeTime($raw['break_end'] ?? '', $defaults['break_end']);
    if ($breakEnd <= $breakStart || $breakStart < $open || $breakEnd > $close) {
        $breakStart = $defaults['break_start'];
        $breakEnd = $defaults['break_end'];
    }

    return [
        'weekdays' => $weekdays,
        'open' => $open,
        'close' => $close,
        'break_start' => $breakStart,
        'break_end' => $breakEnd,
    ];
}

/**
 * Caption: jadwal dari Settings memakai nilai baku saat belum dikonfigurasi,
 * sehingga fitur langsung siap tanpa memerlukan migrasi konfigurasi manual.
 */
function deliveryScheduleFromDatabase(PDO $pdo): array
{
    try {
        $stmt = $pdo->prepare('SELECT value FROM Settings WHERE `key` = ? LIMIT 1');
        $stmt->execute([DELIVERY_SCHEDULE_SETTING_KEY]);
        $decoded = json_decode((string)($stmt->fetchColumn() ?: ''), true);
        return deliveryNormalizeSchedule(is_array($decoded) ? $decoded : []);
    } catch (Throwable $e) {
        return deliveryDefaultSchedule();
    }
}

/**
 * Caption: tanggal sah bila masuk hari armada dan bukan libur kalender; kegagalan
 * kalender dianggap libur agar sistem tidak membuat janji pengantaran yang salah.
 */
function deliveryIsValidDate(PDO $pdo, DateTimeInterface $date, ?array $schedule = null): bool
{
    $schedule ??= deliveryScheduleFromDatabase($pdo);
    return in_array((int)$date->format('N'), $schedule['weekdays'], true)
        && !readyPickupIsHoliday($pdo, $date);
}

/** Caption: versi murni aturan tanggal memudahkan pengujian tanpa database produksi. */
function deliveryIsValidDateForSchedule(DateTimeInterface $date, array $schedule, callable $isHoliday): bool
{
    return in_array((int)$date->format('N'), $schedule['weekdays'], true) && !$isHoliday($date);
}

/** Caption: kalkulasi murni memilih jadwal armada terdekat dan menghormati tanggal pilihan. */
function deliveryNextDateForSchedule(
    array $rawSchedule,
    DateTimeImmutable $from,
    ?string $preferred,
    callable $isHoliday
): ?DateTimeImmutable {
    $schedule = deliveryNormalizeSchedule($rawSchedule);
    if ($preferred && preg_match('/^\d{4}-\d{2}-\d{2}$/', $preferred)) {
        $candidate = DateTimeImmutable::createFromFormat('!Y-m-d', $preferred, $from->getTimezone());
        $sameDayAfterClose = $candidate
            && $candidate->format('Y-m-d') === $from->format('Y-m-d')
            && $from->format('H:i') >= $schedule['close'];
        if ($candidate && $candidate >= $from->setTime(0, 0) && !$sameDayAfterClose
            && deliveryIsValidDateForSchedule($candidate, $schedule, $isHoliday)) {
            return $candidate;
        }
    }
    for ($offset = 0; $offset <= 366; $offset++) {
        $candidate = $from->setTime(0, 0)->modify("+{$offset} days");
        if (!deliveryIsValidDateForSchedule($candidate, $schedule, $isHoliday)) continue;
        if ($offset === 0 && $from->format('H:i') >= $schedule['close']) continue;
        return $candidate;
    }
    return null;
}

/**
 * Caption: pencarian tanggal armada dibatasi setahun untuk mencegah loop tanpa
 * batas ketika kalender atau konfigurasi hari pengantaran bermasalah.
 */
function deliveryNextDate(PDO $pdo, DateTimeImmutable $from, ?string $preferred = null): ?DateTimeImmutable
{
    $schedule = deliveryScheduleFromDatabase($pdo);
    return deliveryNextDateForSchedule($schedule, $from, $preferred, readyPickupHolidayResolver($pdo));
}

/**
 * Caption: estimasi pra-QC mengambil hari armada pertama sesudah deadline;
 * tanggal resmi tetap dihitung ulang dari waktu pekerjaan benar-benar selesai.
 */
function deliveryEstimatedDateForSchedule(
    array $rawSchedule,
    ?string $deadline,
    callable $isHoliday
): ?DateTimeImmutable {
    if (!$deadline || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) return null;
    $timezone = new DateTimeZone('Asia/Jakarta');
    $deadlineDate = DateTimeImmutable::createFromFormat('!Y-m-d', $deadline, $timezone);
    if (!$deadlineDate || $deadlineDate->format('Y-m-d') !== $deadline) return null;
    return deliveryNextDateForSchedule($rawSchedule, $deadlineDate->modify('+1 day'), null, $isHoliday);
}

/** Caption: versi database menghormati jadwal armada aktif dan kalender libur. */
function deliveryEstimatedDate(PDO $pdo, ?string $deadline): ?DateTimeImmutable
{
    return deliveryEstimatedDateForSchedule(
        deliveryScheduleFromDatabase($pdo),
        $deadline,
        readyPickupHolidayResolver($pdo)
    );
}

/**
 * Caption: pesan siap diantar menyebut tanggal dan jam secara tegas, lalu memberi
 * tahu pelanggan bahwa notifikasi berikutnya dikirim saat kendaraan berangkat.
 */
function deliveryReadyCustomerMessage(PDO $pdo, array $job, ?DateTimeImmutable $now = null): string
{
    $now ??= new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    $schedule = deliveryScheduleFromDatabase($pdo);
    $date = deliveryNextDate($pdo, $now, trim((string)($job['delivery_scheduled_date'] ?? '')) ?: null);
    if (!$date) {
        $scheduleText = 'Jadwal pengantaran akan dikonfirmasi oleh admin.';
    } else {
        $scheduleText = 'Pesanan dijadwalkan diantar ' . readyPickupDateLabel($date) . ' '
            . readyPickupWindowHoursLabel(array_merge($schedule, ['date' => $date->format('Y-m-d')])) . '.';
    }
    return "✅ *Pesanan Selesai*\n📦 No. Order: *" . ($job['order_number'] ?? '-') . "*\n🚚 {$scheduleText}\nKami akan mengabari saat pesanan mulai dalam perjalanan.";
}

/**
 * Caption: pesan status perjalanan hanya menyampaikan keadaan operasional;
 * koordinat driver sengaja tidak pernah dimasukkan ke pesan pelanggan.
 */
function deliveryTransitCustomerMessage(array $job): string
{
    return "🚚 *Pesanan Dalam Perjalanan*\n📦 No. Order: *" . ($job['order_number'] ?? '-')
        . "*\nPesanan sedang diantar menuju lokasi tujuan.";
}

/** Caption: konfirmasi tiba dibuat singkat dan tidak membocorkan posisi driver. */
function deliveryArrivedCustomerMessage(array $job): string
{
    return "✅ *Pesanan Sudah Sampai*\n📦 No. Order: *" . ($job['order_number'] ?? '-')
        . "*\nPesanan telah tiba di lokasi tujuan. Terima kasih.";
}
