<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/WhatsApp/DraftDesignFormatter.php';

/**
 * Caption: alat pemulihan ini hanya menerima ID job eksplisit, memeriksa jejak
 * pesan keluar, lalu mengirim ulang draft yang terbukti belum pernah terkirim.
 * Mode bawaan adalah audit; pengiriman nyata wajib memakai opsi --send.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Alat ini hanya boleh dijalankan dari terminal.\n");
    exit(1);
}

$options = getopt('', ['job:', 'send', 'allow-session-fallback']);
$jobOption = trim((string)($options['job'] ?? ''));
$jobIds = array_values(array_unique(array_filter(
    array_map('intval', preg_split('/\s*,\s*/', $jobOption) ?: []),
    static fn(int $jobId): bool => $jobId > 0,
)));
$shouldSend = array_key_exists('send', $options);
$allowFallback = array_key_exists('allow-session-fallback', $options);

if (!$jobIds) {
    fwrite(STDERR, "Pemakaian: php tools/resend-missed-design-drafts.php --job=340,341 [--send] [--allow-session-fallback]\n");
    exit(1);
}

/** Caption: target grup disamakan dengan bentuk nomor yang disimpan gateway WA. */
function repairNormalizeWaGroup(string $target): string
{
    return preg_replace('/@g\.us$/i', '', trim($target)) ?: '';
}

/** Caption: jejak gateway mencegah alat pemulihan mengirim ulang job yang sama dua kali. */
function repairWasSent(PDO $waPdo, string $group, string $orderNumber, bool $repairOnly = false): bool
{
    $bodyNeedle = $repairOnly
        ? "%KIRIM ULANG JOB TERLEWAT%{$orderNumber}%"
        : "%DRAFT DESAIN BARU%{$orderNumber}%";
    $stmt = $waPdo->prepare(
        "SELECT 1 FROM messages
         WHERE direction='out' AND is_group=1
           AND (group_id=? OR to_number=?) AND body LIKE ?
         LIMIT 1"
    );
    $stmt->execute([$group, $group, $bodyNeedle]);
    return (bool)$stmt->fetchColumn();
}

/** Caption: pesan pemulihan yang sudah masuk antrean dihitung sebagai diterima agar tidak diduplikasi. */
function repairWasQueued(PDO $pdo, string $orderNumber): bool
{
    $stmt = $pdo->prepare(
        "SELECT 1 FROM WaPendingMessages
         WHERE context IN (?, ?) AND status IN ('pending', 'sent')
         LIMIT 1"
    );
    $stmt->execute([
        'Kirim ulang draft terlewat ' . $orderNumber,
        'Kirim ulang referensi terlewat ' . $orderNumber,
    ]);
    return (bool)$stmt->fetchColumn();
}

/** Caption: referensi pemulihan dibatasi ke folder desain lokal yang memang dicadangkan. */
function repairReferenceMediaUrl(string $reference): ?string
{
    $path = (string)(parse_url($reference, PHP_URL_PATH) ?: $reference);
    if (!str_starts_with($path, '/designs/')) return null;
    $absolute = realpath(JOB_ROOT . $path);
    $designRoot = realpath(JOB_ROOT . '/designs');
    if (!$absolute || !$designRoot || !str_starts_with($absolute, $designRoot . DIRECTORY_SEPARATOR)) return null;
    return 'http://127.0.0.1:3003' . $path;
}

/** Caption: pesan pemulihan tetap memakai formatter produksi, tetapi link capability lama dibuang. */
function repairBuildMessage(array $job): string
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
    $status = str_replace('_', ' ', (string)($job['status'] ?? '-'));
    return "🔁 *KIRIM ULANG JOB TERLEWAT*\n"
        . "_Dikirim ulang setelah audit sistem; status job saat ini: {$status}._\n\n"
        . $message;
}

$pdo = getDB();
$settings = is_file(SETTINGS_FILE) ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$botUrl = rtrim((string)($settings['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
$apiKey = (string)($settings['wa_api_key'] ?? $GLOBALS['jobCfg']('WA_API_KEY', ''));
$groupTarget = trim((string)($settings['grup_desain'] ?? ''));
$groupNormalized = repairNormalizeWaGroup($groupTarget);

if ($groupTarget === '' || $apiKey === '' || $botUrl === '') {
    fwrite(STDERR, "Konfigurasi WA Grup Desain belum lengkap.\n");
    exit(1);
}

try {
    $waPdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=whatsapp;charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
    );
} catch (Throwable $error) {
    fwrite(STDERR, "Database jejak WA tidak dapat dibaca: {$error->getMessage()}\n");
    exit(1);
}

$results = [];
$hasFailure = false;
foreach ($jobIds as $jobId) {
    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id=? AND status!='DELETE' LIMIT 1");
    $stmt->execute([$jobId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) {
        $results[] = ['job_id' => $jobId, 'status' => 'failed', 'reason' => 'job_not_found'];
        $hasFailure = true;
        continue;
    }

    $orderNumber = (string)$job['order_number'];
    $references = json_decode((string)($job['desain_referensi'] ?? '[]'), true) ?: [];
    $references = array_values(array_filter($references, static fn($item): bool => is_string($item) && trim($item) !== ''));
    $standardSent = repairWasSent($waPdo, $groupNormalized, $orderNumber);
    $repairSent = repairWasSent($waPdo, $groupNormalized, $orderNumber, true);
    $repairQueued = repairWasQueued($pdo, $orderNumber);
    $row = [
        'job_id' => $jobId,
        'order_number' => $orderNumber,
        'customer_name' => (string)$job['customer_name'],
        'job_status' => (string)$job['status'],
        'reference_count' => count($references),
        'draft_already_sent' => $standardSent,
        'repair_already_sent' => $repairSent,
        'repair_already_queued' => $repairQueued,
        'mode' => $shouldSend ? 'send' : 'audit',
    ];

    if (!$shouldSend) {
        $row['status'] = ($standardSent || $repairSent || $repairQueued) ? 'already_accepted' : 'missed';
        $results[] = $row;
        continue;
    }
    if ($standardSent || $repairSent || $repairQueued) {
        $row['status'] = 'skipped_duplicate';
        $results[] = $row;
        continue;
    }
    if (!$references) {
        $row['status'] = 'failed';
        $row['reason'] = 'reference_missing';
        $results[] = $row;
        $hasFailure = true;
        continue;
    }

    $lockName = 'repair_draft_job_' . $jobId;
    $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 3)');
    $lockStmt->execute([$lockName]);
    if ((int)$lockStmt->fetchColumn() !== 1) {
        $row['status'] = 'failed';
        $row['reason'] = 'repair_in_progress';
        $results[] = $row;
        $hasFailure = true;
        continue;
    }

    try {
        // Caption: pemeriksaan diulang setelah lock untuk menutup celah dua terminal mengirim bersamaan.
        if (repairWasSent($waPdo, $groupNormalized, $orderNumber, true) || repairWasQueued($pdo, $orderNumber)) {
            $row['status'] = 'skipped_duplicate';
            $results[] = $row;
            continue;
        }

        // Caption: semua file dicek sebelum teks dikirim agar pemulihan tidak berhenti separuh jalan.
        $referenceMedia = [];
        foreach ($references as $index => $reference) {
            $mediaUrl = repairReferenceMediaUrl($reference);
            if (!$mediaUrl) {
                $row['status'] = 'failed';
                $row['reason'] = 'reference_' . ($index + 1) . '_invalid';
                $results[] = $row;
                $hasFailure = true;
                continue 2;
            }
            $referenceMedia[] = $mediaUrl;
        }

        $preferredSession = findWaSessionForSales($pdo, (string)($job['sales_name'] ?? ''));
        $textPayload = [
            'number' => $groupTarget,
            'message' => repairBuildMessage($job),
        ];
        if (!$allowFallback) $textPayload['_strict_session'] = true;
        $textResult = sendWaToGrup(
            $botUrl,
            $apiKey,
            '/send-message',
            $textPayload,
            'Kirim ulang draft terlewat ' . $orderNumber,
            $preferredSession,
        );

        $partResults = [['part' => 'text', 'ok' => (bool)($textResult['ok'] ?? false), 'buffered' => (bool)($textResult['buffered'] ?? false), 'session' => $textResult['session'] ?? '']];
        $referenceSession = ($textResult['session'] ?? '') ?: $preferredSession;
        foreach ($referenceMedia as $index => $mediaUrl) {
            $mediaPayload = [
                'number' => $groupTarget,
                'mediaUrl' => $mediaUrl,
                'caption' => "Kirim ulang Referensi " . ($index + 1) . " —\n{$orderNumber}",
            ];
            if (!$allowFallback) $mediaPayload['_strict_session'] = true;
            $mediaResult = sendWaToGrup(
                $botUrl,
                $apiKey,
                '/send-media',
                $mediaPayload,
                'Kirim ulang referensi terlewat ' . $orderNumber,
                $referenceSession,
            );
            $partResults[] = [
                'part' => 'reference_' . ($index + 1),
                'ok' => (bool)($mediaResult['ok'] ?? false),
                'buffered' => (bool)($mediaResult['buffered'] ?? false),
                'session' => $mediaResult['session'] ?? '',
                'error' => $mediaResult['error'] ?? null,
            ];
        }

        $accepted = array_reduce(
            $partResults,
            static fn(bool $ok, array $part): bool => $ok && (!empty($part['ok']) || !empty($part['buffered'])),
            true,
        );
        $row['status'] = $accepted ? 'accepted' : 'failed';
        $row['parts'] = $partResults;
        $results[] = $row;
        if (!$accepted) $hasFailure = true;
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}

echo json_encode(['ok' => !$hasFailure, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
exit($hasFailure ? 1 : 0);
