<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/TikTok/StoryMedia.php';
require_once dirname(__DIR__) . '/app/TikTok/DrawingFrame.php';
require_once dirname(__DIR__) . '/app/TikTok/ReferenceFrame.php';
require_once dirname(__DIR__) . '/app/TikTok/FfmpegRenderer.php';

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

// Caption tes galeri: lima referensi tetap menjadi satu babak agar durasi total referensi tidak bertambah.
$manyReferences = array_map(static fn(int $index): string => '/designs/reference/ref-' . $index . '.jpg', range(1, 5));
$manyStages = TikTokStoryMedia::stages([
    'desain_referensi' => json_encode($manyReferences),
    'foto_approved' => '/designs/submissions/approved.png',
], '/designs/qc-photos/hasil.webp');
storyAssert(count($manyStages) === 3, 'Lima referensi wajib tetap memakai tiga babak cerita');
storyAssert(($manyStages[0]['urls'] ?? []) === $manyReferences, 'Semua referensi wajib dibawa ke animasi galeri');

// Caption tes orientasi: referensi sangat lebar diputar bila itu memperbesar gambar pada video vertikal.
$wideLayout = TikTokReferenceFrame::layout([['width' => 552, 'height' => 95]]);
storyAssert($wideLayout['items'][0]['rotate'] === true, 'Referensi landscape wajib diputar 90 derajat bila luas tampilnya bertambah');
$portraitLayout = TikTokReferenceFrame::layout([['width' => 95, 'height' => 552]]);
storyAssert($portraitLayout['items'][0]['rotate'] === false, 'Referensi portrait tidak boleh diputar bila sudah mengisi kanvas');

$bufferSource = (string)file_get_contents(dirname(__DIR__) . '/japi/buffer.php');
$rendererSource = (string)file_get_contents(dirname(__DIR__) . '/app/TikTok/FfmpegRenderer.php');
storyAssert(str_contains($bufferSource, 'TikTokFfmpegRenderer::render'), 'Video TikTok wajib memakai renderer FFmpeg');
storyAssert(!str_contains($bufferSource, 'TikTokRemotionRenderer::render'), 'Jalur produksi tidak boleh memanggil Remotion');
storyAssert(str_contains($bufferSource, 'TikTokReferenceFrame::prepareItems'), 'Referensi wajib memakai crop dan rotasi adaptif per gambar');
storyAssert(str_contains($bufferSource, 'TikTokDrawingFrame::prepare'), 'Drawing wajib memakai crop form dan perspektif adaptif');
storyAssert(str_contains($bufferSource, 'designImageApplyLogoWatermark($image, [])'), 'Drawing wajib memakai watermark tengah yang sama dengan gambar pelanggan');
storyAssert(str_contains($rendererSource, "overlay=x='max(0,1-t/0.8)*"), 'Drawing dan hasil produksi wajib memakai reveal dari kanan');
storyAssert(str_contains($rendererSource, 'force_original_aspect_ratio=increase,crop=1120:1590') && str_contains($rendererSource, 'force_original_aspect_ratio=decrease,pad=1120:1590'), 'Foto produksi wajib memenuhi bidang tanpa memotong Drawing');
storyAssert(str_contains($rendererSource, "x='w-text_w-72+180*max(0,1-t/2.4)'"), 'Judul wajib masuk menuju kanan atas');
storyAssert(str_contains($rendererSource, 'drawbox=x=337.5:y=248:w=405:h=2'), 'Garis di bawah nomor order wajib selebar 405 px dan berada di tengah');
storyAssert(str_contains($rendererSource, '$fontSize = 50') && str_contains($rendererSource, "y=164"), 'Nomor order wajib dua kali lebih tinggi dan digeser ke bawah');
storyAssert(str_contains($rendererSource, 'alphaextract[orderalpha]') && str_contains($rendererSource, 'T/2') && str_contains($rendererSource, 'alphamerge[orderrgb]'), 'Sapuan pelangi nomor order wajib bergerak dari kiri ke kanan dalam dua detik');
storyAssert(str_contains($rendererSource, '$entryGap = $duration / max(1, count($stage[\'sources\']))'), 'Referensi wajib masuk bergiliran dalam ukuran penuh');
storyAssert(str_contains($rendererSource, "noise=alls=22") && !str_contains($rendererSource, 'range(0, 35)'), 'Drawing wajib mempertahankan noise tanpa glitter kotak statis');
storyAssert(str_contains($rendererSource, "between(t,0.15,7.84)"), 'Gangguan Drawing wajib berhenti sebelum pergantian babak');
storyAssert(str_contains($rendererSource, 'private const MEDIA_WIDTH = 1080') && str_contains($rendererSource, 'private const MEDIA_HEIGHT = 1550'), 'Bidang gambar wajib memenuhi lebar video dan diperbesar');
storyAssert(str_contains($rendererSource, "'Pengerjaan cepat'") && str_contains($rendererSource, "'Hanya ' . \$label"), 'Badge wajib memuat dua baris promo');
storyAssert(str_contains($rendererSource, 'speedFireAsset') && str_contains($rendererSource, "sin(2*PI*t*2.7)"), 'Api badge wajib dipisahkan dan bergerak mandiri');
storyAssert(str_contains($rendererSource, "overlay=55:40") && str_contains($rendererSource, 'scale=180:-1'), 'Ukuran dan posisi logo wajib dipatenkan');
storyAssert(str_contains($rendererSource, "overlay=342.5:1745"), 'Badge promo wajib mepet ke tepi bawah');
storyAssert(str_contains($rendererSource, "overlay=x='(W-w)/2':y=164"), 'Nomor job wajib berada tepat di tengah');
storyAssert(str_contains($rendererSource, 'private const TRANSITION_SECONDS = 0.6'), 'Transisi wajib tetap 18 frame pada 30 fps');
storyAssert(str_contains($rendererSource, "'-filter_complex_script'"), 'Filtergraph wajib dikirim sebagai file agar escaping dapat ditelusuri');
storyAssert(str_contains($rendererSource, 'flock($lock, LOCK_EX)'), 'Render FFmpeg wajib diserialkan agar QC bersamaan tidak berebut CPU');
storyAssert(str_contains($rendererSource, 'rename($partial, $output)'), 'MP4 wajib dipindahkan secara atomik setelah render berhasil');
storyAssert(str_contains($rendererSource, "'audio_start_seconds'"), 'Ringkasan render wajib mencatat offset audio');
storyAssert(str_contains($rendererSource, "'directions' => \$directions[\$index]"), 'Arah masuk referensi wajib ikut identitas output');
storyAssert(str_contains($rendererSource, 'stream_select'), 'Stdout dan stderr renderer wajib dikuras bersama agar pipe tidak deadlock');
storyAssert(str_contains($rendererSource, "'--kill-after=10s'"), 'Renderer wajib dihentikan paksa setelah batas waktu');
storyAssert(str_contains($rendererSource, 'prepareWhatsAppStatusVideo'), 'Video penuh wajib memiliki salinan terkompresi untuk Status WhatsApp');
storyAssert(str_contains($rendererSource, "'-maxrate', '3500k'"), 'Bitrate Status WhatsApp wajib dibatasi agar ukuran tetap di bawah 16 MB');
storyAssert(str_contains($bufferSource, 'bfWhatsAppStatusVideoUrl($videoUrl)'), 'Pengiriman langsung dan Composer wajib memakai video khusus Status WhatsApp');
storyAssert(TikTokFfmpegRenderer::isAvailable(), 'Binary FFmpeg dan ffprobe wajib tersedia');

// Caption permission: PHP-FPM wajib dapat melintasi folder source, membaca renderer, dan menulis video.
$rendererPath = dirname(__DIR__) . '/app/TikTok/FfmpegRenderer.php';
foreach ([dirname(__DIR__) . '/app', dirname(__DIR__) . '/app/TikTok'] as $directory) {
    storyAssert(is_dir($directory) && (((int)fileperms($directory) & 0001) === 0001), 'Folder source wajib dapat dilintasi www-data: ' . $directory);
}
storyAssert(is_file($rendererPath) && (((int)fileperms($rendererPath) & 0004) === 0004), 'Renderer FFmpeg wajib dapat dibaca www-data');
$videoDirectory = dirname(__DIR__) . '/designs/qc-photos/tiktok-videos';
// Caption tes: tiru pembuatan folder oleh Buffer dan uji tulis tanpa membuka izin untuk semua pengguna.
if (!is_dir($videoDirectory)) {
    storyAssert(mkdir($videoDirectory, 0750, true) || is_dir($videoDirectory), 'Folder video TikTok gagal dibuat');
}
$probe = $videoDirectory . '/.uji-tulis-' . bin2hex(random_bytes(12));
try {
    storyAssert(file_put_contents($probe, 'video') === 5, 'Proses render gagal menulis video TikTok');
    storyAssert(file_get_contents($probe) === 'video', 'Hasil render TikTok gagal dibaca');
} finally {
    if (is_file($probe)) storyAssert(unlink($probe), 'File uji TikTok gagal dibersihkan');
}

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
if (TikTokFfmpegRenderer::isAvailable() && function_exists('imagettftext')) {
    $dir = sys_get_temp_dir() . '/qc-render-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    try {
        $result = TikTokFfmpegRenderer::render('QC-TEST', [
            ['label' => 'Hasil Produksi', 'local' => $fixturePng],
        ], '', '', [], 4, $dir);
        $mp4 = $result['output_path'];
        storyAssert(filesize($mp4) > 1024, 'Foto QC tanpa lagu wajib menghasilkan MP4');
        storyAssert(TikTokFfmpegRenderer::prepareWhatsAppStatusVideo($mp4) === $mp4,
            'Status WA harus memakai MP4 kecil yang sama dengan Buffer');
    } finally {
        foreach (glob($dir . '/*') as $file) unlink($file);
        @unlink($dir . '/.ffmpeg-render.lock');
        rmdir($dir);
    }
}
@unlink($fixturePng);

echo "tiktok-story-media: preprocessing, visual FFmpeg, timeout, dan output atomik terjaga\n";
