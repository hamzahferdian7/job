<?php

require_once dirname(__DIR__) . '/app/WhatsApp/DraftReferenceMedia.php';

use App\WhatsApp\DraftReferenceMedia;

/** Caption tes: kegagalan kolase harus menghentikan tes dengan alasan yang mudah dicari. */
function collageAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

/** Caption fixture: warna dan rasio berbeda membuktikan layout contain tidak bergantung pada satu bentuk foto. */
function collageFixture(string $path, int $width, int $height, array $rgb, string $label): void
{
    $image = imagecreatetruecolor($width, $height);
    $background = imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]);
    $text = imagecolorallocate($image, 255, 255, 255);
    imagefill($image, 0, 0, $background);
    imagestring($image, 5, 18, 18, $label, $text);
    imagejpeg($image, $path, 92);
    imagedestroy($image);
}

/** Caption fixture border: bidang putih lebar menguji pemangkasan tanpa memotong panel berwarna. */
function collageBorderFixture(string $path, array $rgb): void
{
    $image = imagecreatetruecolor(1200, 800);
    $white = imagecolorallocate($image, 255, 255, 255);
    $panel = imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]);
    imagefill($image, 0, 0, $white);
    imagefilledrectangle($image, 400, 0, 799, 799, $panel);
    imagejpeg($image, $path, 96);
    imagedestroy($image);
}

/** Caption cleanup: hanya folder acak milik tes ini yang boleh dihapus. */
function collageCleanup(string $root): void
{
    if (!str_starts_with($root, sys_get_temp_dir() . '/bcm-collage-test-')) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}

$root = sys_get_temp_dir() . '/bcm-collage-test-' . bin2hex(random_bytes(5));
$referenceDirectory = $root . '/designs/reference';
mkdir($referenceDirectory, 0775, true);

try {
    $specifications = [
        [900, 500, [135, 47, 47]],
        [500, 900, [38, 92, 138]],
        [800, 800, [42, 112, 75]],
        [1200, 600, [115, 76, 35]],
        [600, 1000, [95, 61, 138]],
    ];
    $references = [];
    foreach ($specifications as $index => [$width, $height, $rgb]) {
        $filename = 'ref-' . ($index + 1) . '.jpg';
        collageFixture($referenceDirectory . '/' . $filename, $width, $height, $rgb, 'REF ' . ($index + 1));
        $references[] = '/designs/reference/' . $filename;
    }

    $single = DraftReferenceMedia::prepare([$references[0]], 'JO-UJI-001', $root);
    collageAssert($single['is_collage'] === false, 'Satu gambar tidak boleh diubah menjadi kolase.');
    collageAssert($single['reference_total'] === 1, 'Jumlah referensi tunggal harus satu.');
    collageAssert(str_ends_with($single['media_url'], '/designs/reference/ref-1.jpg'), 'Gambar tunggal harus memakai URL media asli.');

    foreach ([2, 3, 4, 5] as $count) {
        $result = DraftReferenceMedia::prepare(array_slice($references, 0, $count), 'JO-UJI-' . $count, $root);
        collageAssert($result['is_collage'] === true, "{$count} gambar harus menjadi kolase.");
        collageAssert($result['reference_total'] === $count, "Kolase {$count} gambar harus melaporkan jumlah asli.");
        collageAssert(is_file((string)$result['media_path']), "File kolase {$count} gambar harus tersedia.");
        $dimensions = getimagesize((string)$result['media_path']);
        collageAssert((int)$dimensions[0] === 1600, "Lebar kolase {$count} gambar harus 1600 piksel.");
        collageAssert((int)$dimensions[1] >= 600, "Tinggi kolase {$count} gambar harus cukup terbaca di ponsel.");
        collageAssert(str_contains($result['media_url'], "-collage-{$count}-"), "URL kolase {$count} gambar harus mudah ditelusuri.");

        $cached = DraftReferenceMedia::prepare(array_slice($references, 0, $count), 'JO-UJI-' . $count, $root);
        collageAssert($cached['media_path'] === $result['media_path'], "Kolase {$count} gambar harus memakai cache stabil.");
    }

    $borderReferences = [];
    foreach ([[172, 54, 54], [44, 102, 156]] as $index => $rgb) {
        $filename = 'border-' . ($index + 1) . '.jpg';
        collageBorderFixture($referenceDirectory . '/' . $filename, $rgb);
        $borderReferences[] = '/designs/reference/' . $filename;
    }
    $trimmed = DraftReferenceMedia::prepare($borderReferences, 'JO-UJI-BORDER', $root);
    $trimmedDimensions = getimagesize((string)$trimmed['media_path']);
    collageAssert(
        (int)$trimmedDimensions[1] >= 880,
        'Border polos harus dibuang agar dua panel portrait memakai tinggi kolase secara maksimal.'
    );

    echo "draft-reference-collage: gambar tunggal, kolase 2-5, dan border polos lolos\n";
} finally {
    collageCleanup($root);
}
