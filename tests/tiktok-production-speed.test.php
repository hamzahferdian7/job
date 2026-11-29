<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/TikTok/ProductionSpeed.php';
require_once dirname(__DIR__) . '/japi/tiktok-lib.php';

/** Caption tes: kegagalan aturan promosi harus menghentikan suite dengan pesan jelas. */
function speedAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

speedAssert(
    TikTokProductionSpeed::elapsedDays('2026-09-16 08:00:00', '2026-09-17 07:59:59') === 1,
    'Durasi di bawah 24 jam wajib tampil sebagai 1 hari'
);
speedAssert(
    TikTokProductionSpeed::elapsedDays('2026-09-16 08:00:00', '2026-09-18 08:00:00') === 2,
    'Tepat dua hari wajib dihitung 2 hari'
);
speedAssert(
    TikTokProductionSpeed::elapsedDays('2026-09-16 08:00:00', '2026-09-19 07:59:59') === 2,
    'Dua hari 23 jam wajib tetap dihitung 2 hari'
);
speedAssert(
    TikTokProductionSpeed::elapsedDays('2026-09-16 08:00:00', '2026-09-19 08:00:00') === 3,
    'Tepat tiga hari wajib dihitung 3 hari'
);
speedAssert(
    TikTokProductionSpeed::elapsedDays('2026-09-16 08:00:00', '2026-09-20 07:59:59') === 3,
    'Tiga hari 23 jam 59 menit 59 detik wajib tetap dihitung 3 hari'
);
speedAssert(
    TikTokProductionSpeed::durationLabel(2, 56 * 3600) === '2 hari',
    'Durasi dua hari wajib memakai frasa 2 hari'
);
speedAssert(TikTokProductionSpeed::shouldShowDays(1.0, 3, (4 * 86400) - 1), 'Satu detik sebelum empat hari wajib tetap tampil');
speedAssert(TikTokProductionSpeed::shouldShowDays(999.0, 3, (4 * 86400) - 1), 'Aturan promo tidak boleh bergantung pada luas');
speedAssert(!TikTokProductionSpeed::shouldShowDays(1.0, 4, 4 * 86400), 'Tepat empat hari wajib menghilangkan promo');
speedAssert(!TikTokProductionSpeed::shouldShowDays(999.0, 4, (4 * 86400) + 1), 'Lebih dari empat hari wajib menghilangkan promo untuk semua luas');
speedAssert(!TikTokProductionSpeed::shouldShowDays(8.0, null), 'Durasi tanpa histori tidak boleh direka');

$visible = ['elapsed_days' => 3, 'duration_label' => '3 hari', 'show_days' => true];
$hidden = ['elapsed_days' => 4, 'duration_label' => '4 hari', 'show_days' => false];
speedAssert(TikTokProductionSpeed::captionLead($visible) === 'Pengerjaan cepat: hanya 3 hari', 'Caption wajib mengikuti frasa badge');
speedAssert(TikTokProductionSpeed::captionLead($hidden) === '', 'Seluruh kalimat promo wajib hilang pada empat hari');
$hiddenCaption = tiktokFallbackCaption(['ukuran_items' => '[]', 'material_type' => 'plat'], $hidden);
speedAssert(!str_contains($hiddenCaption, 'Pengerjaan cepat'), 'Caption empat hari tidak boleh memuat kalimat promo');
speedAssert(!str_starts_with($hiddenCaption, "\n"), 'Caption tanpa promo tidak boleh diawali baris kosong');

// Caption integrasi: pengikat ini mencegah generator Buffer atau caption terlepas dari aturan pusat.
$bufferSource = (string)file_get_contents(dirname(__DIR__) . '/japi/buffer.php');
$tiktokSource = (string)file_get_contents(dirname(__DIR__) . '/japi/tiktok-lib.php');
speedAssert(str_contains($bufferSource, 'bfTikTokProductionSpeed($pdo, $item)'), 'Video Buffer wajib menghitung metadata kecepatan');
speedAssert(str_contains($tiktokSource, 'TikTokProductionSpeed::captionLead'), 'Caption TikTok wajib mengikuti metadata badge');
speedAssert(str_contains($tiktokSource, 'if ($speedLead !== \'\')'), 'Caption tanpa promo tidak boleh menyisakan baris kosong di awal');

echo "tiktok-production-speed: batas empat hari dan caption promo terjaga\n";
