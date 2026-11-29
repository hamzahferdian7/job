<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/WhatsApp/DraftDesignFormatter.php';
require_once dirname(__DIR__) . '/app/WhatsApp/DesignerDeliveryFallback.php';
require_once dirname(__DIR__) . '/app/WhatsApp/DraftReferenceMedia.php';

use App\Order\QuotationMalReference;
use App\WhatsApp\DraftReferenceMedia;

/**
 * Caption alat uji: memilih job selesai dengan 2-5 referensi, membuat kolase,
 * dan hanya mengirim nyata bila operator menambahkan opsi --send.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Alat uji kolase hanya boleh dijalankan dari terminal.\n");
    exit(1);
}

$options = getopt('', ['target:', 'session:', 'send']);
$target = draftDesignerNormalizePhone((string)($options['target'] ?? ''));
$session = trim((string)($options['session'] ?? 'main'));
$shouldSend = array_key_exists('send', $options);
if ($target === '' || $session === '') {
    fwrite(STDERR, "Pemakaian: php tools/send-draft-collage-samples.php --target=08xxxx [--session=main] [--send]\n");
    exit(1);
}

/** Caption seleksi: hanya file lokal di folder designs yang boleh menjadi sampel pelanggan. */
function collageSampleLocalReferences(array $job): array
{
    $decoded = json_decode((string)($job['desain_referensi'] ?? '[]'), true);
    $references = is_array($decoded) ? $decoded : [];
    $references = QuotationMalReference::filterReferenceGallery($references, $job['ukuran_items'] ?? null);
    $designRoot = realpath(JOB_ROOT . '/designs');
    if (!$designRoot) return [];

    $valid = [];
    foreach ($references as $reference) {
        if (!is_string($reference) || trim($reference) === '') continue;
        $path = parse_url($reference, PHP_URL_PATH);
        if (!is_string($path) || !str_starts_with($path, '/designs/')) continue;
        $absolute = realpath(JOB_ROOT . rawurldecode($path));
        if (!$absolute || !is_file($absolute) || !str_starts_with($absolute, $designRoot . DIRECTORY_SEPARATOR)) continue;
        $valid[] = $path;
    }
    return $valid;
}

/** Caption dummy: panel abu-abu diberi label terang agar tidak menyerupai referensi pelanggan asli. */
function collageSampleDummy(int $position, int $targetCount): string
{
    $image = imagecreatetruecolor(1200, 800);
    $background = imagecolorallocate($image, 75, 79, 86);
    $stripe = imagecolorallocate($image, 92, 97, 105);
    $text = imagecolorallocate($image, 255, 220, 70);
    $subtext = imagecolorallocate($image, 255, 255, 255);
    imagefill($image, 0, 0, $background);
    for ($x = -800; $x < 1200; $x += 90) {
        imagefilledpolygon($image, [$x, 0, $x + 45, 0, $x + 845, 800, $x + 800, 800], 4, $stripe);
    }
    imagestring($image, 5, 480, 345, 'DUMMY UJI KOLASE', $text);
    imagestring($image, 4, 520, 385, "Panel {$position} dari {$targetCount}", $subtext);
    imagestring($image, 3, 485, 420, 'Bukan referensi pelanggan', $subtext);
    ob_start();
    imagepng($image);
    $bytes = (string)ob_get_clean();
    imagedestroy($image);
    return 'data:image/png;base64,' . base64_encode($bytes);
}

/** Caption rincian: template produksi dipakai tanpa membuat link akses baru atau mengubah data job. */
function collageSampleCaption(array $job, int $targetCount, int $dummyCount): string
{
    $sizeData = json_decode((string)($job['ukuran_items'] ?? '{}'), true) ?: [];
    $items = is_array($sizeData['items'] ?? null) ? $sizeData['items'] : [];
    $message = draftDesignRenderTemplate(getRawMsgTemplate('draft_desainer'), [
        'nomor_order' => (string)$job['order_number'],
        'nama_pelanggan' => (string)$job['customer_name'],
        'alamat' => trim((string)($job['customer_address'] ?? '')) ?: '-',
        'detail_ukuran' => draftDesignBuildSizeTable($items),
        'catatan' => draftDesignBuildNotes($job, $items),
        'link_download_ukuran' => '',
        'nama_sales' => trim((string)($job['sales_name'] ?? '')) ?: '-',
    ]);
    $message = (string)preg_replace('/^Download ukuran\s*$/mi', '', $message);
    $message = trim((string)preg_replace('/\n{3,}/', "\n\n", $message));
    $dummyNote = $dummyCount > 0
        ? "\nCatatan uji: {$dummyCount} panel bertanda DUMMY, bukan referensi pelanggan."
        : '';
    return "*UJI KOLASE ADAPTIF {$targetCount} GAMBAR*{$dummyNote}\n\n{$message}";
}

/** Caption privasi: laporan terminal hanya menampilkan empat digit akhir tujuan. */
function collageSampleMaskPhone(string $phone): string
{
    return strlen($phone) <= 4 ? $phone : '****-' . substr($phone, -4);
}

$pdo = getDB();
$statement = $pdo->query(
    "SELECT * FROM JobDetails
     WHERE status='SELESAI' AND desain_referensi IS NOT NULL AND desain_referensi NOT IN ('', '[]')
     ORDER BY id DESC"
);
$candidates = [];
foreach ($statement as $job) {
    $references = collageSampleLocalReferences($job);
    $count = count($references);
    if ($count < 1 || $count > 5) continue;
    $job['_sample_references'] = $references;
    $candidates[] = $job;
}

// Caption pemilihan: job berbeda dipakai untuk setiap jumlah agar penerima
// dapat membandingkan empat contoh tanpa isi order yang berulang.
$selectedIds = [];
$samples = [];
foreach ([2, 3, 4, 5] as $targetCount) {
    $selected = null;
    foreach ($candidates as $candidate) {
        $candidateId = (int)$candidate['id'];
        if (isset($selectedIds[$candidateId])) continue;
        if (count($candidate['_sample_references']) === $targetCount) {
            $selected = $candidate;
            break;
        }
    }
    if ($selected === null) {
        foreach ($candidates as $candidate) {
            $candidateId = (int)$candidate['id'];
            $count = count($candidate['_sample_references']);
            if (isset($selectedIds[$candidateId]) || $count >= $targetCount) continue;
            if ($selected === null || $count > count($selected['_sample_references'])) $selected = $candidate;
        }
    }
    if ($selected === null) {
        fwrite(STDERR, "Tidak ada job lokal yang dapat membentuk sampel {$targetCount} gambar.\n");
        exit(1);
    }

    $selectedIds[(int)$selected['id']] = true;
    $references = array_slice($selected['_sample_references'], 0, $targetCount);
    $dummyCount = $targetCount - count($references);
    for ($index = 0; $index < $dummyCount; $index++) {
        $references[] = collageSampleDummy(count($references) + 1, $targetCount);
    }
    $media = DraftReferenceMedia::prepare(
        $references,
        (string)$selected['order_number'] . '-uji-' . $targetCount,
        JOB_ROOT
    );
    $samples[] = [
        'target_count' => $targetCount,
        'job_id' => (int)$selected['id'],
        'order_number' => (string)$selected['order_number'],
        'real_references' => $targetCount - $dummyCount,
        'dummy_references' => $dummyCount,
        'media_url' => $media['media_url'],
        'caption' => collageSampleCaption($selected, $targetCount, $dummyCount),
    ];
}

$settings = is_file(SETTINGS_FILE) ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$botUrl = rtrim((string)($settings['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
$apiKey = (string)($settings['wa_api_key'] ?? $GLOBALS['jobCfg']('WA_API_KEY', ''));
$results = [];
foreach ($samples as $sample) {
    $row = array_diff_key($sample, ['caption' => true]);
    $row['mode'] = $shouldSend ? 'send' : 'audit';
    if ($shouldSend) {
        $send = sendWaToGrup(
            $botUrl,
            $apiKey,
            '/send-media',
            [
                'number' => $target,
                'mediaUrl' => $sample['media_url'],
                'caption' => $sample['caption'],
                '_strict_session' => true,
            ],
            'Uji kolase ' . $sample['target_count'] . ' gambar ' . $sample['order_number'],
            $session
        );
        $row['status'] = !empty($send['ok']) ? 'sent' : (!empty($send['buffered']) ? 'buffered' : 'failed');
        $row['session'] = (string)($send['session'] ?? '');
        if (!empty($send['error'])) $row['error'] = (string)$send['error'];
    }
    $results[] = $row;
}

$failed = $shouldSend && array_filter($results, static fn(array $row): bool => $row['status'] === 'failed');
echo json_encode(['ok' => !$failed, 'target' => collageSampleMaskPhone($target), 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
exit($failed ? 1 : 0);
