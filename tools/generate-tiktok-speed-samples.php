<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/japi/buffer.php';

/**
 * Caption alat: membuat ulang video sampel tanpa mengubah antrean Buffer;
 * kirim WA nyata hanya aktif bila nomor dan konfirmasi eksplisit diberikan.
 */
function sampleCliOptions(array $argv): array
{
    $options = ['limit' => 3, 'queue_id' => 0, 'audio_path' => '', 'send_wa' => '', 'confirm_real_send' => false];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--limit=')) {
            $options['limit'] = max(1, min(10, (int)substr($arg, 8)));
        } elseif (str_starts_with($arg, '--queue-id=')) {
            $options['queue_id'] = max(0, (int)substr($arg, 11));
        } elseif (str_starts_with($arg, '--audio-path=')) {
            $options['audio_path'] = trim(substr($arg, 13));
        } elseif (str_starts_with($arg, '--send-wa=')) {
            $options['send_wa'] = preg_replace('/\D+/', '', substr($arg, 10)) ?: '';
        } elseif ($arg === '--confirm-real-send') {
            $options['confirm_real_send'] = true;
        }
    }
    return $options;
}

/** Caption: tiga garapan terakhir ditentukan dari waktu foto QC masuk antrean TikTok. */
function sampleLatestQueueIds(PDO $pdo, int $limit): array
{
    $stmt = $pdo->query(
        "SELECT q.id
         FROM TikTokQcQueue q
         INNER JOIN JobDetails j ON j.id = q.job_id
         WHERE j.status <> 'DELETE'
           AND q.photo_path IS NOT NULL
           AND TRIM(q.photo_path) <> ''
         ORDER BY q.queuedAt DESC, q.id DESC
         LIMIT " . (int)$limit
    );
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Caption: nomor WA dibersihkan tanpa mencetak API key atau data pelanggan lain. */
function sampleSendVideoToWa(string $target, string $videoUrl, string $orderNumber, string $caption): array
{
    $wa = file_exists(SETTINGS_FILE) ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: []) : [];
    $botUrl = rtrim((string)($wa['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
    $apiKey = trim((string)($wa['wa_api_key'] ?? ''));
    if ($apiKey === '') throw new RuntimeException('API key WA belum dikonfigurasi');

    $result = sendWaToGrup($botUrl, $apiKey, '/send-media', [
        'number' => $target,
        'mediaUrl' => $videoUrl,
        'caption' => $caption,
        'filename' => 'TikTok-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', $orderNumber) . '.mp4',
        // Caption: false menjaga MP4 tampil sebagai video inline yang dapat langsung diputar.
        'sendAsDocument' => false,
    ], 'Sampel video TikTok cepat ' . $orderNumber, 'main');
    if (empty($result['ok'])) {
        $state = !empty($result['buffered']) ? 'masuk antrean WA, belum terkirim langsung' : 'gagal dikirim';
        throw new RuntimeException("Sampel {$orderNumber} {$state}");
    }
    return $result;
}

$options = sampleCliOptions($argv);
if ($options['send_wa'] !== '' && !$options['confirm_real_send']) {
    fwrite(STDERR, "Tambahkan --confirm-real-send untuk mengirim WhatsApp nyata.\n");
    exit(2);
}

$pdo = getDB();
$cfg = bfReadConfig($pdo);
if ($options['audio_path'] !== '') {
    // Caption sampel: override hanya hidup pada proses ini dan tidak mengubah pengaturan musik produksi.
    $cfg['tiktok_music_audio_mode'] = 'fixed';
    $cfg['tiktok_music_audio_path'] = bfNormalizeAudioPublicPath((string)$options['audio_path']);
}
$queueIds = (int)$options['queue_id'] > 0
    ? [(int)$options['queue_id']]
    : sampleLatestQueueIds($pdo, (int)$options['limit']);
if (!$queueIds) {
    fwrite(STDERR, "Tidak ada antrean TikTok dengan foto QC.\n");
    exit(1);
}

$results = [];
foreach ($queueIds as $queueId) {
    try {
        $item = tiktokQueueItem($pdo, $queueId);
        if (!$item) throw new RuntimeException('Antrean TikTok tidak ditemukan');

        $imageUrl = bfNormalizePublicUrl(
            (string)($item['photo_url'] ?? $item['photo_path'] ?? ''),
            (string)$cfg['public_base_url']
        );
        $imageUrl = bfPrepareImageUrl($pdo, $imageUrl, (string)$cfg['public_base_url']);
        $imageUrl = bfWatermarkImageUrl($imageUrl, $cfg);
        $speed = bfTikTokProductionSpeed($pdo, $item);
        $storyStages = bfTikTokStoryStages($item, $imageUrl, $cfg);
        $renderCfg = $cfg;
        $renderCfg['tiktok_render_order_number'] = (string)($item['order_number'] ?? '');
        $videoUrl = bfTikTokMusicVideoUrl($pdo, $imageUrl, $renderCfg, $speed, $storyStages);
        $caption = tiktokFallbackCaption($item, $speed);
        $orderNumber = (string)($item['order_number'] ?? ('queue-' . $queueId));

        $send = null;
        if ($options['send_wa'] !== '') {
            $send = sampleSendVideoToWa((string)$options['send_wa'], $videoUrl, $orderNumber, $caption);
        }

        $results[] = [
            'queue_id' => $queueId,
            'job_id' => (int)($item['job_id'] ?? 0),
            'order_number' => $orderNumber,
            'total_m2' => (float)($item['total_m2'] ?? 0),
            'speed' => $speed,
            'video_url' => $videoUrl,
            'video_path' => bfPublicUrlToLocalPath($videoUrl),
            'render' => $GLOBALS['bf_tiktok_last_render_summary'] ?? null,
            'caption' => $caption,
            'wa' => $send,
        ];
    } catch (Throwable $e) {
        $results[] = ['queue_id' => $queueId, 'error' => $e->getMessage()];
    }
}

echo json_encode([
    'success' => count(array_filter($results, static fn(array $row): bool => empty($row['error']))) === count($results),
    'count' => count($results),
    'sent_to_wa' => $options['send_wa'] !== '' ? $options['send_wa'] : null,
    'samples' => $results,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit(count(array_filter($results, static fn(array $row): bool => !empty($row['error']))) > 0 ? 1 : 0);
