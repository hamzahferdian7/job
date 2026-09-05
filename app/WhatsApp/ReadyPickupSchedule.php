<?php

const READY_PICKUP_SCHEDULE_SETTING_KEY = 'ready_pickup_schedule';

/**
 * Caption: jadwal baku penjemputan mengikuti operasional bengkel; hari Jumat
 * selalu libur kecuali admin membuat jadwal buka/lembur khusus pada tanggal itu.
 */
function readyPickupDefaultSchedule(): array
{
    return [
        'open' => '07:00',
        'close' => '16:00',
        'break_start' => '12:00',
        'break_end' => '13:00',
        'warning_minutes' => 90,
        'closed_weekdays' => [5],
        'overrides' => [],
    ];
}

/**
 * Caption: nilai jam dinormalisasi sebelum dipakai untuk mencegah konfigurasi
 * salah menghasilkan janji waktu penjemputan yang menyesatkan pelanggan.
 */
function readyPickupNormalizeTime($value, string $fallback): string
{
    $value = trim((string)$value);
    if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value)) return $fallback;
    return $value;
}

/**
 * Caption: konfigurasi dari database dibersihkan menjadi bentuk yang konsisten,
 * termasuk daftar lembur per tanggal yang boleh membuka Jumat atau hari libur.
 */
function readyPickupNormalizeSchedule(array $raw): array
{
    $defaults = readyPickupDefaultSchedule();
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

    $warningMinutes = max(15, min(240, (int)($raw['warning_minutes'] ?? $defaults['warning_minutes'])));
    $overridesByDate = [];
    foreach (($raw['overrides'] ?? []) as $key => $override) {
        if (!is_array($override)) continue;
        $date = trim((string)($override['date'] ?? (is_string($key) ? $key : '')));
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) continue;

        $overrideOpen = readyPickupNormalizeTime($override['open'] ?? '', $open);
        $overrideClose = readyPickupNormalizeTime($override['close'] ?? '', $close);
        if ($overrideClose <= $overrideOpen) continue;
        $overridesByDate[$date] = [
            'date' => $date,
            'open' => $overrideOpen,
            'close' => $overrideClose,
            'note' => mb_substr(trim((string)($override['note'] ?? 'Lembur')), 0, 120),
        ];
    }
    ksort($overridesByDate);

    return [
        'open' => $open,
        'close' => $close,
        'break_start' => $breakStart,
        'break_end' => $breakEnd,
        'warning_minutes' => $warningMinutes,
        // Jumat (ISO-8601: 5) tetap menjadi hari libur baku aplikasi.
        'closed_weekdays' => [5],
        'overrides' => array_values($overridesByDate),
    ];
}

/**
 * Caption: jadwal penjemputan dibaca dari Settings dengan fallback aman ke
 * jadwal baku apabila data belum pernah disimpan atau tidak dapat dibaca.
 */
function readyPickupScheduleFromDatabase(PDO $pdo): array
{
    try {
        $stmt = $pdo->prepare('SELECT value FROM Settings WHERE `key` = ? LIMIT 1');
        $stmt->execute([READY_PICKUP_SCHEDULE_SETTING_KEY]);
        $decoded = json_decode((string)($stmt->fetchColumn() ?: ''), true);
        return readyPickupNormalizeSchedule(is_array($decoded) ? $decoded : []);
    } catch (Throwable $e) {
        return readyPickupDefaultSchedule();
    }
}

/**
 * Caption: pengecekan hari libur mencakup tanggal satu kali dan tanggal
 * berulang tahunan dari kalender admin agar pesan tidak menjanjikan hari tutup.
 */
function readyPickupIsHoliday(PDO $pdo, DateTimeInterface $date): bool
{
    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM Holidays
             WHERE date = ? OR (recurring = 1 AND DATE_FORMAT(date, '%m-%d') = ?)"
        );
        $stmt->execute([$date->format('Y-m-d'), $date->format('m-d')]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        // Gagal membaca kalender diperlakukan sebagai tutup agar tidak memberi janji palsu.
        return true;
    }
}

/**
 * Caption: prepared statement kalender dipakai ulang selama satu penyusunan
 * pesan; jika tabel gagal dibaca, semua tanggal dianggap tutup secara aman.
 */
function readyPickupHolidayResolver(PDO $pdo): callable
{
    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM Holidays
             WHERE date = ? OR (recurring = 1 AND DATE_FORMAT(date, '%m-%d') = ?)"
        );
    } catch (Throwable $e) {
        return static fn(DateTimeImmutable $date): bool => true;
    }

    $failed = false;
    return static function (DateTimeImmutable $date) use ($stmt, &$failed): bool {
        if ($failed) return true;
        try {
            $stmt->execute([$date->format('Y-m-d'), $date->format('m-d')]);
            return (int)$stmt->fetchColumn() > 0;
        } catch (Throwable $e) {
            $failed = true;
            return true;
        }
    };
}

/**
 * Caption: jam teks diubah menjadi waktu pada tanggal target tanpa mengubah
 * zona waktu Asia/Jakarta milik waktu pemicu notifikasi.
 */
function readyPickupAtTime(DateTimeImmutable $date, string $time): DateTimeImmutable
{
    [$hour, $minute] = array_map('intval', explode(':', $time));
    return $date->setTime($hour, $minute, 0);
}

/**
 * Caption: satu tanggal diterjemahkan menjadi jendela buka; jadwal khusus
 * diprioritaskan sehingga lembur dapat berlaku juga pada Jumat/hari libur.
 */
function readyPickupDayWindow(array $schedule, DateTimeImmutable $date, callable $isHoliday): ?array
{
    $dateKey = $date->format('Y-m-d');
    foreach (($schedule['overrides'] ?? []) as $override) {
        if (($override['date'] ?? '') !== $dateKey) continue;
        return [
            'date' => $dateKey,
            'open' => (string)$override['open'],
            'close' => (string)$override['close'],
            'break_start' => (string)$schedule['break_start'],
            'break_end' => (string)$schedule['break_end'],
            'is_override' => true,
            'note' => (string)($override['note'] ?? 'Lembur'),
        ];
    }

    if (in_array((int)$date->format('N'), $schedule['closed_weekdays'] ?? [5], true)) return null;
    if ($isHoliday($date)) return null;

    return [
        'date' => $dateKey,
        'open' => (string)$schedule['open'],
        'close' => (string)$schedule['close'],
        'break_start' => (string)$schedule['break_start'],
        'break_end' => (string)$schedule['break_end'],
        'is_override' => false,
        'note' => '',
    ];
}

/**
 * Caption: pencarian dibatasi satu tahun agar konfigurasi kalender yang rusak
 * tidak membuat proses pengiriman WhatsApp berjalan tanpa batas.
 */
function readyPickupNextWindow(
    array $schedule,
    DateTimeImmutable $from,
    callable $isHoliday,
    int $startOffset = 0
): ?array {
    for ($offset = max(0, $startOffset); $offset <= 366; $offset++) {
        $date = $from->setTime(0, 0)->modify("+{$offset} days");
        $window = readyPickupDayWindow($schedule, $date, $isHoliday);
        if ($window) return $window;
    }
    return null;
}

/**
 * Caption: nama hari dan tanggal ditulis dalam bahasa Indonesia supaya jadwal
 * berikutnya tidak ambigu ketika melewati Jumat atau beberapa hari libur.
 */
function readyPickupDateLabel(DateTimeImmutable $date): string
{
    $days = [1 => 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
    $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    return $days[(int)$date->format('N')] . ', ' . (int)$date->format('j') . ' '
        . $months[(int)$date->format('n')] . ' ' . $date->format('Y');
}

/**
 * Caption: hari buka berikutnya disebut “besok” bila tepat satu hari lagi;
 * untuk jeda lebih panjang cukup memakai nama hari agar terdengar alami.
 */
function readyPickupRelativeDayLabel(DateTimeImmutable $now, DateTimeImmutable $target): string
{
    $today = $now->setTime(0, 0);
    $targetDay = $target->setTime(0, 0);
    $daysAway = (int)$today->diff($targetDay)->format('%r%a');
    if ($daysAway === 1) return 'besok';

    $days = [1 => 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
    if ($daysAway >= 2 && $daysAway <= 6) return 'hari ' . $days[(int)$target->format('N')];
    return 'hari ' . readyPickupDateLabel($target);
}

/**
 * Caption: jam pelanggan memakai titik dan rentang pendek agar mudah dipindai
 * di WhatsApp, misalnya 07.00–16.00.
 */
function readyPickupTimeLabel(string $time): string
{
    return str_replace(':', '.', $time);
}

/**
 * Caption: rentang satu hari turut menyebut istirahat bila jedanya benar-benar
 * berada di dalam jam buka, sehingga pelanggan tidak datang saat loket tutup.
 */
function readyPickupWindowHoursLabel(array $window): string
{
    $label = 'pukul ' . readyPickupTimeLabel((string)$window['open'])
        . '–' . readyPickupTimeLabel((string)$window['close']);
    $breakStart = (string)($window['break_start'] ?? '');
    $breakEnd = (string)($window['break_end'] ?? '');
    if ($breakStart >= $window['open'] && $breakEnd <= $window['close'] && $breakEnd > $breakStart) {
        $label .= ' (istirahat ' . readyPickupTimeLabel($breakStart)
            . '–' . readyPickupTimeLabel($breakEnd) . ')';
    }
    return $label;
}

/**
 * Caption: info istirahat hari ini dipisah menjadi kalimat pendek yang lebih
 * ramah dan hanya ditampilkan bila waktu istirahat belum lewat.
 */
function readyPickupTodayBreakSentence(array $window): string
{
    $breakStart = (string)($window['break_start'] ?? '');
    $breakEnd = (string)($window['break_end'] ?? '');
    if ($breakStart < $window['open'] || $breakEnd > $window['close'] || $breakEnd <= $breakStart) return '';
    return ' Istirahat pukul ' . readyPickupTimeLabel($breakStart) . '–' . readyPickupTimeLabel($breakEnd) . '.';
}

/**
 * Caption: kalimat jadwal mempertimbangkan jam buka, istirahat, waktu mepet,
 * Jumat/libur, pilihan hari buka berikutnya, serta perpanjangan jam lembur.
 */
function readyPickupBuildNotice(array $rawSchedule, DateTimeImmutable $now, callable $isHoliday): string
{
    $schedule = readyPickupNormalizeSchedule($rawSchedule);
    $todayWindow = readyPickupDayWindow($schedule, $now, $isHoliday);

    if ($todayWindow) {
        $openAt = readyPickupAtTime($now, $todayWindow['open']);
        $closeAt = readyPickupAtTime($now, $todayWindow['close']);
        $breakStartAt = readyPickupAtTime($now, $todayWindow['break_start']);
        $breakEndAt = readyPickupAtTime($now, $todayWindow['break_end']);
        $hasBreak = $breakStartAt >= $openAt && $breakEndAt <= $closeAt && $breakEndAt > $breakStartAt;
        $closeLabel = readyPickupTimeLabel($todayWindow['close']);

        if ($now < $openAt) {
            return 'Pesanan bisa dijemput hari ini pukul ' . readyPickupTimeLabel($todayWindow['open'])
                . '–' . $closeLabel . '.' . readyPickupTodayBreakSentence($todayWindow);
        }

        if ($now < $closeAt) {
            if ($hasBreak && $now >= $breakStartAt && $now < $breakEndAt) {
                return 'Saat ini sedang istirahat sampai pukul ' . readyPickupTimeLabel($todayWindow['break_end'])
                    . '. Pesanan bisa dijemput setelahnya sampai pukul ' . $closeLabel . '.';
            }

            $warningAt = $closeAt->modify('-' . (int)$schedule['warning_minutes'] . ' minutes');
            if ($now >= $warningAt) {
                $notice = 'Pesanan bisa dijemput sebelum pukul ' . $closeLabel . '.';
                $nextWindow = readyPickupNextWindow($schedule, $now, $isHoliday, 1);
                if ($nextWindow) {
                    $nextDate = new DateTimeImmutable($nextWindow['date'], $now->getTimezone());
                    $notice .= ' Jika belum sempat, bisa dijemput ' . readyPickupRelativeDayLabel($now, $nextDate)
                        . ' ' . readyPickupWindowHoursLabel($nextWindow) . '.';
                }
                return $notice;
            }

            $notice = 'Pesanan bisa dijemput sebelum pukul ' . $closeLabel . '.';
            if ($hasBreak && $now < $breakStartAt) {
                $notice .= readyPickupTodayBreakSentence($todayWindow);
            }
            return $notice;
        }
    }

    $nextWindow = readyPickupNextWindow($schedule, $now, $isHoliday, 0);
    if ($nextWindow && $nextWindow['date'] === $now->format('Y-m-d')) {
        $nextWindow = readyPickupNextWindow($schedule, $now, $isHoliday, 1);
    }
    if (!$nextWindow) return 'Silakan konfirmasi jadwal penjemputan kepada admin.';

    $nextDate = new DateTimeImmutable($nextWindow['date'], $now->getTimezone());
    return 'Pesanan bisa dijemput ' . readyPickupRelativeDayLabel($now, $nextDate) . ' '
        . readyPickupWindowHoursLabel($nextWindow) . '.';
}

/**
 * Caption: template lama yang hanya berisi “Siap dijemput” tetap kompatibel;
 * frasa lama diganti atau info jadwal ditambahkan bila placeholder belum ada.
 */
function readyPickupRenderCustomerMessage(string $template, string $orderNumber, string $notice): string
{
    $message = str_replace('{nomor_order}', $orderNumber, $template);
    if (str_contains($message, '{jadwal_jemput}')) {
        return str_replace('{jadwal_jemput}', $notice, $message);
    }

    $replaced = 0;
    $message = (string)preg_replace('/Siap\s+dijemput\.?/iu', $notice, $message, 1, $replaced);
    if ($replaced === 0) $message = rtrim($message) . "\n🚚 " . $notice;
    return $message;
}

/**
 * Caption: pesan pelanggan dirakit dari template aktif dan kalender database
 * pada waktu pengiriman sebenarnya, bukan hanya saat status pertama berubah.
 */
function readyPickupCustomerMessage(
    PDO $pdo,
    string $orderNumber,
    string $template,
    ?DateTimeImmutable $now = null
): string {
    $now ??= new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    $schedule = readyPickupScheduleFromDatabase($pdo);
    $notice = readyPickupBuildNotice($schedule, $now, readyPickupHolidayResolver($pdo));
    return readyPickupRenderCustomerMessage($template, $orderNumber, $notice);
}

/**
 * Caption: metadata internal pada antrean dipakai untuk menyegarkan caption
 * Siap Jemput tepat sebelum kirim, lalu dihapus agar tidak sampai ke WA bot.
 */
function readyPickupPrepareWaPayload(PDO $pdo, array $payload): array
{
    $jobId = (int)($payload['_ready_pickup_job_id'] ?? 0);
    unset($payload['_ready_pickup_job_id']);
    if ($jobId <= 0) return $payload;

    try {
        $stmt = $pdo->prepare("SELECT order_number, status, delivery_method, delivery_scheduled_date FROM JobDetails WHERE id = ? LIMIT 1");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $orderNumber = trim((string)($job['order_number'] ?? ''));
        if ($orderNumber === '') return $payload;
        $messageField = array_key_exists('message', $payload) ? 'message' : 'caption';
        if (($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY') {
            $payload[$messageField] = match ((string)($job['status'] ?? '')) {
                'DALAM_PENGANTARAN' => deliveryTransitCustomerMessage($job),
                'SELESAI' => deliveryArrivedCustomerMessage($job),
                default => deliveryReadyCustomerMessage($pdo, $job),
            };
        } else {
            $payload[$messageField] = readyPickupCustomerMessage(
                $pdo,
                $orderNumber,
                getRawMsgTemplate('notif_selesai_pelanggan')
            );
        }
    } catch (Throwable $e) {
        // Caption yang sudah ada tetap dikirim bila penyegaran dinamis gagal.
    }
    return $payload;
}
