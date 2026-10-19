#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Caption: pengingat pemeriksaan backup dikirim dari WA Utama ke akun Sales 1.
 * Nomor tujuan dibaca dari sesi WhatsApp agar tidak disimpan di source code.
 *
 * Penggunaan:
 *   php tools/send-backup-review-reminder.php --once-key=backup-review-2026-10-11
 *   php tools/send-backup-review-reminder.php --dry-run --once-key=tes
 */

require_once dirname(__DIR__) . '/db.php';

/** Caption konfigurasi: secret tetap dibaca dari file lokal yang sudah ada. */
function backupReminderWaConfig(): array
{
    $settings = [];
    if (is_file(SETTINGS_FILE)) {
        $decoded = json_decode((string)file_get_contents(SETTINGS_FILE), true);
        if (is_array($decoded)) {
            $settings = $decoded;
        }
    }

    $jobCfg = $GLOBALS['jobCfg'] ?? null;
    $fallbackKey = is_callable($jobCfg) ? $jobCfg('WA_API_KEY', '') : '';

    return [
        'bot_url' => rtrim((string)($settings['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/'),
        'api_key' => trim((string)($settings['wa_api_key'] ?? $fallbackKey)),
    ];
}

/** Caption nomor: hanya digit dikirim ke WA bot dan awalan lokal diubah ke 62. */
function backupReminderNormalizePhone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    }
    return $digits;
}

/** Caption tujuan: sesi sales1 menjadi sumber utama, database hanya cadangan. */
function backupReminderSales1Phone(string $botUrl, string $apiKey): string
{
    $url = $botUrl . '/sessions/sales1/status?api_key=' . urlencode($apiKey);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    $body = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 200 && $httpCode < 300 && is_string($body)) {
        $status = json_decode($body, true);
        $phone = backupReminderNormalizePhone((string)($status['phone'] ?? ''));
        if (strlen($phone) >= 9) {
            return $phone;
        }
    }

    $stmt = getDB(false)->prepare(
        "SELECT phone FROM WASales WHERE session_id = 'sales1' AND phone IS NOT NULL AND phone != '' LIMIT 1"
    );
    $stmt->execute();
    $phone = backupReminderNormalizePhone((string)($stmt->fetchColumn() ?: ''));
    if (strlen($phone) >= 9) {
        return $phone;
    }

    throw new RuntimeException('Nomor Sales 1 belum tersedia dari sesi WhatsApp maupun WASales.');
}

/** Caption idempotensi: satu kunci hanya boleh menghasilkan satu pesan/antrean. */
function backupReminderState(string $onceKey): array
{
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,100}$/i', $onceKey)) {
        throw new InvalidArgumentException('once-key hanya boleh berisi huruf, angka, titik, garis, dan garis bawah.');
    }

    $home = (string)(getenv('HOME') ?: '/home/barokah');
    $baseDir = rtrim((string)(getenv('XDG_STATE_HOME') ?: $home . '/.local/state'), '/');
    $stateDir = $baseDir . '/bcm-reminders';
    if (!is_dir($stateDir) && !mkdir($stateDir, 0700, true) && !is_dir($stateDir)) {
        throw new RuntimeException('Folder status pengingat tidak dapat dibuat.');
    }

    $lockHandle = fopen($stateDir . '/' . $onceKey . '.lock', 'c+');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
        throw new RuntimeException('Kunci pengingat tidak dapat diperoleh.');
    }

    return [
        'lock' => $lockHandle,
        'marker' => $stateDir . '/' . $onceKey . '.accepted',
    ];
}

/** Caption pesan: keputusan menghapus folder lama tetap menunggu sinkronisasi selesai. */
function backupReminderMessage(): string
{
    return "Pengingat backup Google Drive\n\n"
        . "Mohon cek Google Drive Desktop > Sync status. Pastikan backup media "
        . "Dashboard Barokah CNC Madura sudah selesai dan tersinkron sebelum "
        . "menghapus folder Cadangan Barokah CNC Madura.";
}

/**
 * Caption retry: antrean database dari percobaan sebelumnya dituntaskan oleh
 * service ini sendiri, sehingga pengguna tidak perlu menekan Retry di dashboard.
 */
function backupReminderRetryPending(string $context): ?array
{
    $stmt = getDB(false)->prepare(
        "SELECT id FROM WaPendingMessages WHERE context = ? AND status = 'pending' ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$context]);
    $pendingId = (int)($stmt->fetchColumn() ?: 0);
    if ($pendingId <= 0) {
        return null;
    }

    $result = retryPendingWa(getDB(false), $pendingId);
    if (!empty($result['ok'])) {
        return $result;
    }

    throw new RuntimeException(
        'WA Utama belum siap; pengingat akan dicoba lagi otomatis. '
        . (string)($result['error'] ?? '')
    );
}

$options = getopt('', ['dry-run', 'once-key:']);
$dryRun = array_key_exists('dry-run', $options);
$onceKey = trim((string)($options['once-key'] ?? ''));

try {
    if ($onceKey === '') {
        throw new InvalidArgumentException('Parameter --once-key wajib diisi.');
    }

    $config = backupReminderWaConfig();
    if ($config['api_key'] === '') {
        throw new RuntimeException('WA API key belum dikonfigurasi.');
    }

    $phone = backupReminderSales1Phone($config['bot_url'], $config['api_key']);
    if ($dryRun) {
        echo "DRY RUN OK: tujuan Sales 1 tersedia; pengirim main; pesan tidak dikirim.\n";
        exit(0);
    }

    $state = backupReminderState($onceKey);
    if (is_file($state['marker'])) {
        echo "SKIP: pengingat dengan kunci {$onceKey} sudah pernah diterima sistem.\n";
        exit(0);
    }

    $context = 'Pengingat cek backup Google Drive untuk Sales 1';
    $pendingResult = backupReminderRetryPending($context);
    if ($pendingResult !== null) {
        file_put_contents($state['marker'], 'sent ' . date(DATE_ATOM) . PHP_EOL, LOCK_EX);
        echo "OK: antrean pengingat terkirim dari WA Utama ke Sales 1.\n";
        exit(0);
    }

    $result = sendWaToGrup(
        $config['bot_url'],
        $config['api_key'],
        '/send-message',
        [
            'number' => $phone,
            'message' => backupReminderMessage(),
            '_preferred_session' => 'main',
            '_strict_session' => true,
        ],
        $context,
        'main'
    );

    if (!empty($result['ok']) || (!empty($result['buffered']) && empty($result['pending_id']))) {
        $status = !empty($result['ok']) ? 'sent' : 'queued';
        file_put_contents($state['marker'], $status . ' ' . date(DATE_ATOM) . PHP_EOL, LOCK_EX);
        echo $status === 'sent'
            ? "OK: pengingat terkirim dari WA Utama ke Sales 1.\n"
            : "OK: pengingat diterima antrean otomatis WA Utama.\n";
        exit(0);
    }

    if (!empty($result['buffered'])) {
        throw new RuntimeException('WA Utama belum siap; pengingat akan dicoba lagi otomatis.');
    }

    throw new RuntimeException((string)($result['error'] ?? 'WA bot menolak pengingat.'));
} catch (Throwable $error) {
    fwrite(STDERR, 'ERROR: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
