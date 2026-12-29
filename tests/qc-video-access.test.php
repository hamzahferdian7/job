<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
putenv('QC_VIDEO_SIGNING_KEY=' . bin2hex(random_bytes(32)));
require_once dirname(__DIR__) . '/japi/buffer.php';

function cekAksesVideo(bool $ok, string $pesan): void
{
    if (!$ok) throw new RuntimeException($pesan);
}

$name = 'qc-music-' . str_repeat('a', 24) . '.mp4';
$base = 'https://job.barokahcncmadura.my.id';
$video = "$base/designs/qc-photos/tiktok-videos/$name";
$input = bfInputForChannel(['mode' => 'customScheduled'], 'test', ['service' => 'tiktok'], [
    'tiktok_music_enabled' => true, 'tiktok_video_url' => $video, 'qc_queue_id' => 42,
], []);
$url = $input['assets'][0]['video']['url'];
cekAksesVideo(str_starts_with($url, "$base/qc-buffer/"), 'Buffer harus mendapat URL khusus');
$uri = substr($url, strlen($base));
cekAksesVideo(QcVideoAccess::valid($uri), 'Tanda tangan video seharusnya sah');
$expires = time() - 1;
$sig = hash_hmac('sha256', "buffer-qc-v1\n$name\n$expires", getenv('QC_VIDEO_SIGNING_KEY'));
foreach (["/qc-buffer/$name?expires=$expires&sig=$sig", "/qc-buffer/$name", $uri . '0',
    str_replace($name, str_replace('a', 'b', $name), $uri), str_replace($name, '../x', $uri)] as $bad) {
    cekAksesVideo(!QcVideoAccess::valid($bad), 'Tautan tidak sah harus ditolak');
}
putenv('QC_VIDEO_SIGNING_KEY=' . bin2hex(random_bytes(32)));
cekAksesVideo(!QcVideoAccess::valid($uri), 'Kunci lama harus ditolak');
echo "Akses MP4 Buffer dan masa berlaku tautan lulus.\n";
