<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/japi/buffer.php';

/** Caption: hentikan tes dengan pesan yang langsung menunjukkan kontrak masking yang rusak. */
function bufferMaskAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "GAGAL: {$message}\n");
        exit(1);
    }
}

// Caption: token normal hanya memperlihatkan tiga karakter awal/akhir dan mempertahankan panjang visual.
$token = 'fsdgfuhqawefiohwqaeiofgqai';
$masked = bfMaskSecret($token);
$expected = 'fsd' . str_repeat('*', mb_strlen($token) - 6) . 'qai';
bufferMaskAssert($masked === $expected, 'token panjang tidak dimasking dengan benar');
bufferMaskAssert(mb_strlen($masked) === mb_strlen($token), 'panjang masking berubah');

// Caption: token pendek disembunyikan seluruhnya agar tidak membocorkan isi rahasia.
bufferMaskAssert(bfMaskSecret('abc123') === '******', 'token pendek belum tertutup penuh');
bufferMaskAssert(bfMaskSecret('') === '', 'token kosong harus tetap kosong');

echo "buffer-api-key-mask: API key publik hanya menampilkan awalan dan akhiran aman\n";
