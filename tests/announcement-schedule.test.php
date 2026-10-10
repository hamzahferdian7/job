<?php

require_once dirname(__DIR__) . '/app/Announcement/AnnouncementScheduleService.php';

use App\Announcement\AnnouncementScheduleService;

/** Caption assertion: kegagalan konfigurasi alarm ditulis ringkas agar mudah ditemukan dalam npm test. */
function announcementAssert(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

$defaults = AnnouncementScheduleService::defaults();
announcementAssert(count($defaults) === 3, 'Harus tersedia tiga alarm contoh operasional.');
announcementAssert(array_column($defaults, 'time') === ['12:00', '12:50', '16:15'], 'Urutan jam contoh berubah.');
foreach ($defaults as $schedule) {
    announcementAssert($schedule['weekdays'] === [1, 2, 3, 4, 6, 7], 'Jumat harus dikecualikan dari hari kerja bawaan.');
    announcementAssert($schedule['skip_holidays'] === true, 'Kalender libur wajib dihormati secara bawaan.');
    announcementAssert($schedule['repeat_count'] === 2, 'Pengumuman contoh wajib diulang dua kali.');
    announcementAssert(strlen($schedule['revision']) === 16, 'Setiap alarm wajib memiliki revision stabil.');
}

$normalized = AnnouncementScheduleService::normalizeList([[
    'id' => ' Alarm Siang ', 'title' => '  Alarm Siang ', 'time' => '09:07',
    'message' => "Pesan   dengan\nspasi", 'weekdays' => [7, 1, 7, 12],
    'skip_holidays' => false, 'repeat_count' => 99, 'repeat_gap_seconds' => 1,
    'enabled' => false,
]])[0];
announcementAssert($normalized['id'] === 'alarm-siang', 'ID harus aman untuk kunci localStorage.');
announcementAssert($normalized['message'] === 'Pesan dengan spasi', 'Spasi kalimat harus dinormalisasi.');
announcementAssert($normalized['weekdays'] === [1, 7], 'Hari duplikat/tidak valid harus dibersihkan.');
announcementAssert($normalized['repeat_count'] === 3, 'Pengulangan harus dibatasi maksimal tiga.');
announcementAssert($normalized['repeat_gap_seconds'] === 2, 'Jeda harus dibatasi minimal dua detik.');
announcementAssert($normalized['skip_holidays'] === false && $normalized['enabled'] === false, 'Pilihan boolean admin harus dipertahankan.');

$invalidRejected = false;
try {
    AnnouncementScheduleService::normalizeList([[
        'title' => 'Rusak', 'time' => '25:00', 'message' => 'Tidak boleh', 'weekdays' => [1],
    ]]);
} catch (InvalidArgumentException) {
    $invalidRejected = true;
}
announcementAssert($invalidRejected, 'Jam tidak valid wajib ditolak fail-closed.');

echo "OK: konfigurasi pengumuman terjadwal tervalidasi.\n";
