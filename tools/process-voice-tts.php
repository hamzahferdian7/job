<?php

/**
 * Caption operasi: worker membuat MP3 TTS di luar PHP-FPM agar semua role
 * tetap mendapat worker web ketika layanan suara eksternal lambat.
 */

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Audio/VoiceTtsQueue.php';

$options = getopt('', ['once', 'health', 'ensure', 'max::', 'sleep::']);
$runOnce = array_key_exists('once', $options);
$showHealth = array_key_exists('health', $options);
$ensureOnly = array_key_exists('ensure', $options);
$maxPerCycle = max(1, min(50, (int)($options['max'] ?? 10)));
$sleepSeconds = max(1, min(30, (int)($options['sleep'] ?? 2)));

/** Caption koneksi: daemon membuat objek baru setelah database sempat terputus. */
function voiceTtsWorkerConnection(): array
{
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $queue = new \App\Audio\VoiceTtsQueue($pdo, dirname(__DIR__) . '/voice-messages');
    $queue->ensureSchema();
    return [$pdo, $queue];
}

[$pdo, $queue] = voiceTtsWorkerConnection();
if ($ensureOnly) {
    echo "Skema antrean TTS siap.\n";
    exit(0);
}
if ($showHealth) {
    echo json_encode($queue->health(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

// Caption mutex: health tetap dapat diperiksa, tetapi hanya satu daemon boleh mengunduh audio.
$lock = fopen(sys_get_temp_dir() . '/dashboard-bcm-voice-tts.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Worker TTS lain masih aktif.\n");
    exit(2);
}

do {
    $processed = 0;
    try {
        while ($processed < $maxPerCycle && $queue->processOne()) $processed++;
    } catch (Throwable $error) {
        error_log('Worker TTS kehilangan koneksi: ' . $error->getMessage());
        sleep($sleepSeconds);
        try {
            [$pdo, $queue] = voiceTtsWorkerConnection();
        } catch (Throwable $reconnectError) {
            error_log('Worker TTS gagal menyambung ulang: ' . $reconnectError->getMessage());
        }
    }

    if ($runOnce) break;
    if ($processed === 0) sleep($sleepSeconds);
} while (true);

exit(0);
