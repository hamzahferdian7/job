<?php

require_once dirname(__DIR__) . '/app/WhatsApp/PendingMessagePresenter.php';

function waPendingAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$row = [
    'id' => 17,
    'endpoint' => '/send-media',
    'context' => 'Nota pelanggan BCM-17',
    'attempts' => 2,
    'last_error' => 'Session sales1 not ready',
    'created_at' => '2026-10-18 09:30:00',
];
$payload = [
    'number' => '628123456789',
    'mediaUrl' => 'http://127.0.0.1:3003/designs/nota-images/BCM-17.jpg?token=rahasia',
    'caption' => "Nota BCM-17\nTerima kasih",
    '_preferred_session' => 'sales1',
    '_strict_session' => true,
    '_customer_message_kind' => 'nota',
    'api_key' => 'tidak-boleh-keluar',
];

$presented = waPendingPresentRow($row, $payload);
waPendingAssert($presented['kind'] === 'media', 'Kiriman media harus dikenali.');
waPendingAssert($presented['destination'] === '628123456789', 'Tujuan kiriman harus ditampilkan.');
waPendingAssert($presented['caption'] === "Nota BCM-17\nTerima kasih", 'Caption harus tetap utuh.');
waPendingAssert($presented['media_name'] === 'BCM-17.jpg', 'Nama lampiran harus diturunkan tanpa query URL.');
waPendingAssert($presented['media_preview'], 'Foto antrean harus memiliki pratinjau.');
waPendingAssert($presented['preferred_session'] === 'sales1' && $presented['strict_session'] === true, 'Identitas sesi pemilik harus tampil.');
waPendingAssert(!array_key_exists('payload', $presented), 'Payload mentah tidak boleh berada pada hasil presenter.');
waPendingAssert(!array_key_exists('mediaUrl', $presented), 'URL media lokal tidak boleh berada pada hasil presenter.');
waPendingAssert(!array_key_exists('api_key', $presented), 'API key tidak boleh berada pada hasil presenter.');
waPendingAssert(!str_contains(json_encode($presented), 'tidak-boleh-keluar'), 'Secret tidak boleh bocor melalui nilai presenter.');

$document = waPendingPresentRow($row, [
    'to' => '1203630@g.us',
    'mediaUrl' => 'data:application/pdf;base64,AAAA',
    'filename' => '../Surat Penawaran.pdf',
    'sendAsDocument' => true,
]);
waPendingAssert($document['kind'] === 'document', 'Dokumen harus dibedakan dari gambar.');
waPendingAssert($document['media_name'] === 'Surat Penawaran.pdf', 'Nama dokumen harus aman dari path traversal.');
waPendingAssert($document['destination'] === '1203630@g.us', 'ID grup lama harus tetap terbaca.');
waPendingAssert(!$document['media_preview'], 'Dokumen tidak boleh dirender sebagai gambar.');

// Caption: foto hanya dapat dibaca dari sumber Dashboard yang diizinkan, termasuk foto lama dalam data URL.
$root = sys_get_temp_dir() . '/wa-pending-' . bin2hex(random_bytes(6));
mkdir($root . '/designs', 0700, true);
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jpYQAAAAASUVORK5CYII=';
file_put_contents($root . '/designs/foto.png', base64_decode($png));
file_put_contents($root . '/private.png', base64_decode($png));
symlink($root . '/private.png', $root . '/designs/link.png');
try {
    $local = waPendingMediaContent('http://127.0.0.1:3003/designs/foto.png', $root, ['127.0.0.1']);
    waPendingAssert(waPendingRasterPreview($local['mime'] ?? ''), 'Foto lokal harus bisa ditampilkan.');
    $inline = waPendingMediaContent('data:image/png;base64,' . $png, $root, []);
    waPendingAssert(($inline['bytes'] ?? null) === base64_decode($png), 'Byte foto antrean harus tetap utuh.');
    foreach (['https://external.example/designs/foto.png', '/designs/%2e%2e/private.png', '/designs/link.png', '/private.png'] as $source) {
        waPendingAssert(waPendingMediaContent($source, $root, ['127.0.0.1']) === null, 'Sumber di luar folder yang diizinkan harus ditolak.');
    }
} finally {
    unlink($root . '/designs/link.png');
    unlink($root . '/designs/foto.png');
    unlink($root . '/private.png');
    rmdir($root . '/designs');
    rmdir($root);
}

echo "wa-pending-presenter: ringkasan operasional aman dan lengkap\n";
