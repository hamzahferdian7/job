<?php

require_once dirname(__DIR__) . '/app/Audio/VoiceTtsQueue.php';

/** Caption unit: backoff TTS harus bertingkat tetapi tidak pernah melewati lima menit. */
$cases = [1 => 2, 2 => 4, 3 => 8, 5 => 32, 20 => 256];
foreach ($cases as $attempt => $expected) {
    $actual = \App\Audio\VoiceTtsQueue::retryDelay($attempt);
    if ($actual !== $expected) {
        fwrite(STDERR, "Backoff percobaan {$attempt}: {$actual}, seharusnya {$expected}\n");
        exit(1);
    }
}
if (\App\Audio\VoiceTtsQueue::retryDelay(100) !== 256) {
    fwrite(STDERR, "Backoff maksimum TTS berubah.\n");
    exit(1);
}

echo "voice TTS queue tests: OK\n";
