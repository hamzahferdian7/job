<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/TikTok/ProductionSpeed.php';

/** Caption tes: kegagalan aturan promosi harus menghentikan suite dengan pesan jelas. */
function speedAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

speedAssert(
    TikTokProductionSpeed::elapsedDays('2026-09-16 08:00:00', '2026-09-16 08:05:00') === 1,
    'Pengerjaan hari yang sama wajib tampil sebagai 1 hari'
);
speedAssert(
    TikTokProductionSpeed::elapsedDays('2026-09-13 08:00:00', '2026-09-16 08:00:00') === 3,
    'Tepat 72 jam wajib dihitung 3 hari'
);
speedAssert(
    TikTokProductionSpeed::elapsedDays('2026-09-13 08:00:00', '2026-09-16 08:00:01') === 3,
    'Durasi parsial tidak boleh dibulatkan ke hari berikutnya'
);
speedAssert(
    TikTokProductionSpeed::elapsedDays('2026-09-13 07:23:41', '2026-09-15 15:45:58') === 2,
    'Dua hari delapan jam wajib tetap dihitung 2 harian'
);
speedAssert(
    TikTokProductionSpeed::durationLabel(2, 56 * 3600) === '2 harian',
    'Durasi dua sampai sebelum tiga hari wajib memakai frasa 2 harian'
);
speedAssert(!TikTokProductionSpeed::shouldShowDays(6.99, 3, (3 * 86400) + 1), 'Di bawah 7 m2 dan lebih dari 3 hari wajib disembunyikan');
speedAssert(TikTokProductionSpeed::shouldShowDays(6.99, 3), 'Di bawah 7 m2 selama 3 hari masih boleh tampil');
speedAssert(TikTokProductionSpeed::shouldShowDays(7.0, 4), 'Luas tepat 7 m2 tetap wajib menampilkan durasi');
speedAssert(!TikTokProductionSpeed::shouldShowDays(8.0, null), 'Durasi tanpa histori tidak boleh direka');

$visible = ['elapsed_days' => 2, 'duration_label' => '2 harian', 'show_days' => true];
$hidden = ['elapsed_days' => 5, 'duration_label' => '5 hari', 'show_days' => false];
speedAssert(str_contains(TikTokProductionSpeed::captionLead($visible), '2 harian'), 'Caption wajib mengikuti frasa badge');
speedAssert(!str_contains(TikTokProductionSpeed::captionLead($hidden), '5 hari'), 'Caption wajib menyembunyikan angka sesuai aturan');

// Caption integrasi: pengikat ini mencegah generator Buffer atau caption terlepas dari aturan pusat.
$bufferSource = (string)file_get_contents(dirname(__DIR__) . '/japi/buffer.php');
$tiktokSource = (string)file_get_contents(dirname(__DIR__) . '/japi/tiktok-lib.php');
speedAssert(str_contains($bufferSource, 'bfTikTokProductionSpeed($pdo, $item)'), 'Video Buffer wajib menghitung metadata kecepatan');
speedAssert(str_contains($bufferSource, "'Pengerjaan cepat'"), 'Badge video wajib memuat teks Pengerjaan cepat');
speedAssert(str_contains($tiktokSource, 'TikTokProductionSpeed::captionLead'), 'Caption TikTok wajib mengikuti metadata badge');

echo "tiktok-production-speed: aturan durasi dan luas terjaga\n";
