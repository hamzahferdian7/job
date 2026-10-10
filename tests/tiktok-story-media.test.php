<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/TikTok/StoryMedia.php';
require_once dirname(__DIR__) . '/app/TikTok/DrawingFrame.php';
require_once dirname(__DIR__) . '/app/TikTok/ReferenceFrame.php';

/** Caption tes: kontrak urutan cerita gagal dengan pesan yang mudah ditelusuri. */
function storyAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$item = [
    'desain_referensi' => json_encode(['/designs/reference/contoh.jpg']),
    'foto_approved' => '/designs/submissions/approved.png',
];
$stages = TikTokStoryMedia::stages($item, 'https://contoh.test/designs/qc-photos/hasil.webp');
storyAssert(array_column($stages, 'label') === ['Desain Referensi', 'Drawing', 'Hasil Produksi'], 'Urutan montage wajib Desain Referensi, Drawing, lalu Hasil Produksi');
storyAssert(TikTokStoryMedia::firstReference('[{"path":"/designs/reference/ref.jpeg"}]') === '/designs/reference/ref.jpeg', 'Objek referensi lama wajib tetap dibaca');
storyAssert(TikTokStoryMedia::firstReference('["/payment/rahasia.jpg"]') === '', 'Aset di luar designs tidak boleh masuk montage');

// Caption tes kolase: lima referensi tetap menjadi satu babak agar durasi total referensi tidak bertambah.
$manyReferences = array_map(static fn(int $index): string => '/designs/reference/ref-' . $index . '.jpg', range(1, 5));
$manyStages = TikTokStoryMedia::stages([
    'desain_referensi' => json_encode($manyReferences),
    'foto_approved' => '/designs/submissions/approved.png',
], '/designs/qc-photos/hasil.webp');
storyAssert(count($manyStages) === 3, 'Lima referensi wajib tetap memakai tiga babak cerita');
storyAssert(($manyStages[0]['urls'] ?? []) === $manyReferences, 'Semua referensi wajib dibawa ke pembuat kolase');

// Caption tes orientasi: contoh sangat lebar seperti milik Fadli wajib diputar agar tampil lebih besar pada video vertikal.
$wideLayout = TikTokReferenceFrame::layout([['width' => 552, 'height' => 95]]);
storyAssert($wideLayout['items'][0]['rotate'] === true, 'Referensi landscape wajib diputar 90 derajat bila luas tampilnya bertambah');
$portraitLayout = TikTokReferenceFrame::layout([['width' => 95, 'height' => 552]]);
storyAssert($portraitLayout['items'][0]['rotate'] === false, 'Referensi portrait tidak boleh diputar bila sudah mengisi kanvas');

$bufferSource = (string)file_get_contents(dirname(__DIR__) . '/japi/buffer.php');
storyAssert(str_contains($bufferSource, 'xfade=transition='), 'Video montage wajib memakai transisi FFmpeg');
storyAssert(str_contains($bufferSource, 'zoompan='), 'Setiap tahap montage wajib memakai gerak Ken Burns');
storyAssert(str_contains($bufferSource, 'TikTokReferenceFrame::prepare'), 'Referensi wajib memakai rotasi adaptif dan kolase satu slot');
storyAssert(str_contains($bufferSource, 'TikTokDrawingFrame::prepare'), 'Drawing wajib memakai crop form dan perspektif adaptif');
storyAssert(str_contains($bufferSource, 'designImageApplyLogoWatermark($image, [])'), 'Drawing wajib memakai watermark tengah yang sama dengan gambar pelanggan');
storyAssert(str_contains($bufferSource, 'sin(on*0.21+'), 'Drawing wajib memakai gelombang cepat yang tidak mekanis');
storyAssert(str_contains($bufferSource, 'sin(on*0.055+'), 'Referensi wajib memakai gerak medium');
storyAssert(str_contains($bufferSource, 'zoom+0.00010'), 'Hasil produksi wajib memakai gerak slow');
storyAssert(str_contains($bufferSource, 'bfTikTokStageTitleLayout'), 'Kotak judul wajib menyesuaikan lebar tulisan');
storyAssert(str_contains($bufferSource, "BUFFER_TIKTOK_VIDEO_BADGE_WIDTH = 395"), 'Badge pengerjaan cepat wajib berukuran setengah dari versi awal');
storyAssert(str_contains($bufferSource, "BUFFER_TIKTOK_VIDEO_BADGE_Y = 1535"), 'Badge pengerjaan cepat wajib berada sekitar 80 persen bagian bawah');

// Caption tes: garis merah dan kotak detail terdeteksi tanpa memotong area motif di antaranya.
$fixture = tempnam(sys_get_temp_dir(), 'drawing-frame-');
$fixturePng = $fixture . '.png';
@unlink($fixture);
$image = imagecreatetruecolor(100, 200);
$white = imagecolorallocate($image, 255, 255, 255);
$red = imagecolorallocate($image, 220, 20, 20);
$black = imagecolorallocate($image, 0, 0, 0);
imagefill($image, 0, 0, $white);
imagefilledrectangle($image, 0, 0, 99, 19, $red);
imagefilledrectangle($image, 20, 35, 80, 160, $black);
imagefilledrectangle($image, 15, 170, 84, 179, $red);
imagefilledrectangle($image, 0, 190, 99, 199, $black);
imagepng($image, $fixturePng);
imagedestroy($image);
$bounds = TikTokDrawingFrame::cropBounds($fixturePng);
storyAssert($bounds['y'] === 21 && $bounds['height'] === 137, 'Crop Drawing wajib membuang judul serta tabel detail tanpa menyentuh motif');
@unlink($fixturePng);

echo "tiktok-story-media: watermark Drawing, rotasi/kolase referensi, ritme, judul, dan badge terjaga\n";
