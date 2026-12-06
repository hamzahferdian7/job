<?php
/**
 * Worker penerbitan nota pelanggan setelah status Siap Jemput.
 *
 * Usage:
 *   php tools/send-ready-pickup-nota.php <jobId> [session] [delaySeconds]
 *
 * Caption foto QC dikirim oleh upload-qc-photo.php. Worker ini membuat gambar
 * nota independen tanpa status lalu mengirimnya dari sesi WA pemilik nota.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/db.php';

const READY_NOTA_DIR = JOB_ROOT . '/designs/nota-images';
const READY_NOTA_RENDER_BASE = 'http://127.0.0.1:3003';

function readyNotaResult(array $data, int $exitCode = 0): never {
    echo json_encode(array_merge(['time' => date('c')], $data), JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit($exitCode);
}

function readyNotaPhone(?string $phone): string {
    $digits = preg_replace('/\D/', '', (string)$phone);
    if (str_starts_with($digits, '0')) return '62' . substr($digits, 1);
    if (str_starts_with($digits, '8')) return '62' . $digits;
    return $digits;
}

function readyNotaSlug(string $orderNumber): string {
    return trim((string)preg_replace('/[^A-Za-z0-9\-]/', '-', $orderNumber), '-');
}

/**
 * Nota uji tidak dihitung sebagai kiriman pelanggan; hanya nota manual/otomatis.
 */
function readyNotaExistingImage(string $orderNumber): ?string {
    $slug = readyNotaSlug($orderNumber);
    if ($slug === '') return null;
    $files = array_merge(
        glob(READY_NOTA_DIR . '/nota-' . $slug . '-*') ?: [],
        glob(READY_NOTA_DIR . '/nota-auto-' . $slug . '-*') ?: []
    );
    if (!$files) return null;
    usort($files, static fn($a, $b) => filemtime($b) <=> filemtime($a));
    foreach ($files as $file) {
        if (is_file($file) && filesize($file) > 0) return $file;
    }
    return null;
}

function readyNotaChromium(): ?string {
    $candidates = array_merge(
        glob('/home/barokah/.cache/ms-playwright/chromium_headless_shell-*/chrome-headless-shell-linux64/chrome-headless-shell') ?: [],
        glob('/home/barokah/.cache/ms-playwright/chromium-*/chrome-linux/chrome') ?: [],
        ['/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/google-chrome']
    );
    rsort($candidates, SORT_NATURAL);
    foreach ($candidates as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) return $candidate;
    }
    return null;
}

function readyNotaRenderHeight(array $job): int {
    $raw = json_decode((string)($job['ukuran_items'] ?? ''), true);
    $items = is_array($raw['items'] ?? null) ? $raw['items'] : (is_array($raw) && array_is_list($raw) ? $raw : []);
    $chargeRaw = json_decode((string)($job['extra_charges'] ?? ''), true);
    $charges = is_array($chargeRaw) ? array_filter($chargeRaw, static function ($charge): bool {
        if (!is_array($charge)) return false;
        $included = array_key_exists('included', $charge) ? (bool)$charge['included'] : true;
        $name = trim((string)($charge['name'] ?? $charge['label'] ?? ''));
        $amount = (float)preg_replace('/[^0-9]/', '', (string)($charge['amount'] ?? $charge['nominal'] ?? '0'));
        return $included && ($name !== '' || $amount > 0);
    }) : [];
    // Caption: tinggi gambar menghitung biaya tambahan yang kini menjadi baris tabel agar bagian bawah Nota tidak terpotong.
    $extraRows = max(0, count($items) + count($charges) - 7);
    $noteHeight = trim((string)($job['notes'] ?? '')) !== '' ? 80 : 0;
    return min(3600, 1123 + ($extraRows * 46) + $noteHeight);
}

function readyNotaUserHasPermission(PDO $pdo, string $name, string $permission): bool {
    $name = trim($name);
    if ($name === '') return false;
    $stmt = $pdo->prepare('SELECT permissions FROM DashboardUsers WHERE name=? OR username=? LIMIT 1');
    $stmt->execute([$name, $name]);
    $raw = (string)($stmt->fetchColumn() ?: '');
    $permissions = json_decode($raw, true);
    return is_array($permissions)
        ? in_array($permission, $permissions, true)
        : str_contains($raw, $permission);
}

/**
 * Samakan pemilik sesi dengan handler nota lama, termasuk order dari asisten sales.
 */
function readyNotaOwnerName(PDO $pdo, array $job): string {
    $salesName = trim((string)($job['sales_name'] ?? ''));
    if (!readyNotaUserHasPermission($pdo, $salesName, 'job_asisten_sales')) return $salesName;

    $stmt = $pdo->prepare(
        "SELECT assist_for_sales FROM SalesQuotations
         WHERE converted_jo_id=? AND status != 'DELETE'
         ORDER BY updatedAt DESC, id DESC LIMIT 1"
    );
    $stmt->execute([(int)$job['id']]);
    $owner = trim((string)($stmt->fetchColumn() ?: ''));
    if ($owner !== '') return $owner;

    $assistant = trim((string)($job['assistant_name'] ?? ''));
    return ($assistant !== '' && !readyNotaUserHasPermission($pdo, $assistant, 'job_asisten_sales'))
        ? $assistant
        : $salesName;
}

$jobId = (int)($argv[1] ?? 0);
$requestedSession = trim((string)($argv[2] ?? ''));
$delaySeconds = max(0, min(300, (int)($argv[3] ?? 0)));
$waToken = trim((string)($argv[4] ?? ''));
if ($jobId <= 0) readyNotaResult(['ok' => false, 'error' => 'job_id_invalid'], 2);
if ($delaySeconds > 0) sleep($delaySeconds);

try {
    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id=? AND status != 'DELETE' LIMIT 1");
    $stmt->execute([$jobId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    readyNotaResult(['ok' => false, 'job_id' => $jobId, 'error' => 'database_unavailable'], 3);
}
if (!$job) readyNotaResult(['ok' => false, 'job_id' => $jobId, 'error' => 'job_not_found'], 4);
// Caption: worker berhenti sebelum render agar Helmi tidak menerima atau mengantrikan Nota otomatis.
if (!customerMessageAllowed($job, CUSTOMER_MESSAGE_KIND_NOTA)) {
    readyNotaResult([
        'ok' => true,
        'job_id' => $jobId,
        'skipped' => true,
        'reason' => 'customer_excluded',
    ]);
}
if (!in_array((string)($job['status'] ?? ''), ['SIAP_JEMPUT', 'DALAM_PENGANTARAN', 'SELESAI'], true)) {
    readyNotaResult(['ok' => true, 'job_id' => $jobId, 'skipped' => true, 'reason' => 'status_not_ready']);
}

$orderNumber = trim((string)($job['order_number'] ?? ''));
$phone = readyNotaPhone($job['customer_phone'] ?? '');
if ($phone === '') readyNotaResult(['ok' => false, 'job_id' => $jobId, 'order_number' => $orderNumber, 'error' => 'customer_phone_empty'], 5);

if (!is_dir(READY_NOTA_DIR) && !@mkdir(READY_NOTA_DIR, 0777, true) && !is_dir(READY_NOTA_DIR)) {
    readyNotaResult(['ok' => false, 'job_id' => $jobId, 'error' => 'image_directory_unavailable'], 6);
}
$lockDir = READY_NOTA_DIR . '/.locks';
if (!is_dir($lockDir)) @mkdir($lockDir, 0777, true);
@chmod($lockDir, 0777);
$lockPath = $lockDir . '/job-' . $jobId . '.lock';
$lock = @fopen($lockPath, 'c');
if ($lock) @chmod($lockPath, 0666);
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    readyNotaResult(['ok' => true, 'job_id' => $jobId, 'order_number' => $orderNumber, 'skipped' => true, 'reason' => 'already_processing']);
}

$existingImage = readyNotaExistingImage($orderNumber);
if ($existingImage) {
    readyNotaResult([
        'ok' => true,
        'job_id' => $jobId,
        'order_number' => $orderNumber,
        'skipped' => true,
        'reason' => 'nota_already_published',
        'image' => basename($existingImage),
    ]);
}

$chromium = readyNotaChromium();
if (!$chromium) readyNotaResult(['ok' => false, 'job_id' => $jobId, 'order_number' => $orderNumber, 'error' => 'chromium_not_found'], 7);

$slug = readyNotaSlug($orderNumber) ?: ('job-' . $jobId);
$filename = 'nota-auto-' . $slug . '-' . date('Ymd-His') . '.png';
$imagePath = READY_NOTA_DIR . '/' . $filename;
$renderUrl = READY_NOTA_RENDER_BASE . '/templates/nota-siap-jemput.php?id=' . $jobId;
$renderHeight = readyNotaRenderHeight($job);
$command = escapeshellarg($chromium)
    // Skala 2x menjaga teks harga, DP, dan sisa tetap tajam saat dilihat di WhatsApp.
    . ' --headless --no-sandbox --disable-gpu --hide-scrollbars --force-device-scale-factor=2'
    . ' --window-size=794,' . $renderHeight
    . ' --screenshot=' . escapeshellarg($imagePath)
    . ' ' . escapeshellarg($renderUrl);
$renderOutput = [];
$renderExit = 0;
exec($command . ' 2>&1', $renderOutput, $renderExit);
if ($renderExit !== 0 || !is_file($imagePath) || filesize($imagePath) <= 0 || !@getimagesize($imagePath)) {
    @unlink($imagePath);
    readyNotaResult([
        'ok' => false,
        'job_id' => $jobId,
        'order_number' => $orderNumber,
        'error' => 'nota_render_failed',
        'detail' => substr(implode(' | ', array_slice($renderOutput, -3)), 0, 500),
    ], 8);
}
@chmod($imagePath, 0644);

$waConfig = is_file(SETTINGS_FILE) ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$botUrl = rtrim((string)($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
$apiKey = trim((string)($waConfig['wa_api_key'] ?? ''));
$ownerName = readyNotaOwnerName($pdo, $job);
$session = $requestedSession !== '' ? $requestedSession : (findWaSessionForSales($pdo, $ownerName) ?: 'main');
$caption = "🧾 *Nota Orderan*\n🔖 No. JO: *{$orderNumber}*";

$notaPayload = [
    'number' => $phone,
    'mediaUrl' => READY_NOTA_RENDER_BASE . '/designs/nota-images/' . $filename,
    'caption' => $caption,
    '_strict_session' => true,
    '_customer_message_kind' => CUSTOMER_MESSAGE_KIND_NOTA,
];
// Caption: token mengikuti jadwal asli meski render Nota selesai setelah tahap dibatalkan.
if ($waToken !== '') $notaPayload['_job_wa_token'] = $waToken;
$send = sendWaToGrup($botUrl, $apiKey, '/send-media', $notaPayload, 'Nota otomatis siap jemput ' . $orderNumber, $session);

if (!empty($send['ok']) || !empty($send['buffered'])) {
    readyNotaResult([
        'ok' => !empty($send['ok']),
        'buffered' => !empty($send['buffered']),
        'job_id' => $jobId,
        'order_number' => $orderNumber,
        'target' => $phone,
        'session' => $send['session'] ?? $session,
        'image' => '/designs/nota-images/' . $filename,
    ]);
}

@unlink($imagePath);
readyNotaResult([
    'ok' => false,
    'job_id' => $jobId,
    'order_number' => $orderNumber,
    'target' => $phone,
    'session' => $session,
    'error' => (string)($send['error'] ?? 'wa_send_failed'),
], 9);
