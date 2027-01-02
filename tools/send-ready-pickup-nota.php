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
const READY_NOTA_MEDIA_BASE = 'https://job.barokahcncmadura.my.id';

function readyNotaResult(array $data, int $exitCode = 0): never {
    unset($data['target'], $data['session'], $data['image']);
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

/** Siapkan HTML di proses CLI agar nota privat tidak melewati alamat web atau halaman login. */
function readyNotaHtml(int $jobId): string {
    $_GET['id'] = $jobId;
    ob_start();
    try {
        require JOB_ROOT . '/templates/nota-siap-jemput.php';
        return (string)ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

/** Proses peramban hanya menerima HTML, tanpa konfigurasi database atau sesi WA. */
function readyNotaRender(string $html, string $path): bool {
    $script = <<<'JS'
// Render hanya dari template dan aset lokal Job. Browser tidak perlu autentikasi web atau akses jaringan.
const fs = require('node:fs');
const { chromium } = require('/opt/bcm-job-nota/playwright-core');
async function render() {
    const html = fs.readFileSync(0, 'utf8');
    const browser = await chromium.launch({ executablePath: '/opt/bcm-job-nota/chrome/chrome-headless-shell' });
    try {
        const page = await browser.newPage({viewport:{width:794,height:1123},deviceScaleFactor:2,offline:true});
        page.setDefaultTimeout(8000);
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin !== 'https://nota.invalid') return route.abort();
            if (url.pathname === '/') return route.fulfill({contentType:'text/html',body:html});
            if (['/icons/logo-original.png','/assets/js/job-qris.js'].includes(url.pathname)) {
                return route.fulfill({path:'.'+url.pathname});
            }
            return route.abort();
        });
        await page.goto('https://nota.invalid/');
        const sheet = page.locator('#notaReadySheet');
        await sheet.locator('.render-marker').waitFor({state:'attached'});
        // Jangan kirim halaman login, gambar kosong atau QRIS yang gagal dimuat.
        await sheet.evaluate(async root => {
            if (root.querySelector('[data-job-qris]') && !root.querySelector('[data-job-qris] img')) throw Error('QRIS');
            await Promise.all([...root.querySelectorAll('img')].map(img => img.decode()));
            await document.fonts.ready;
        });
        process.stdout.write(await sheet.screenshot({type:'png'}));
    } finally {
        await browser.close();
    }
}
render().catch(() => { console.error('Gagal membuat gambar nota lokal.'); process.exitCode=1; });
JS;
    $pipes = [];
    $process = proc_open(['/usr/bin/timeout', '35', '/opt/bcm-job-nota/node', '-e', $script],
        [['pipe','r'], ['file',$path,'xb'], ['file','/dev/null','a']], $pipes, JOB_ROOT,
        ['PATH'=>'/usr/bin:/bin', 'LANG'=>'C.UTF-8', 'HOME'=>'/tmp']);
    if (!is_resource($process)) return false;
    $written = fwrite($pipes[0], $html);
    fclose($pipes[0]);
    $exit = proc_close($process);
    $size = @getimagesize($path);
    return $exit === 0 && $written === strlen($html) && $size && $size[2] === IMAGETYPE_PNG && $size[0] >= 1500;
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

// Periksa riwayat pengiriman meski gambar lama sudah dipindahkan atau sedang menunggu sesi WA.
$pending = $pdo->prepare("SELECT 1 FROM WaPendingMessages WHERE status IN ('pending','sent')
    AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.mediaUrl')) LIKE ? LIMIT 1");
$pending->execute(['%/designs/nota-images/nota-%' . readyNotaSlug($orderNumber) . '-%']);
if ($pending->fetchColumn()) {
    readyNotaResult(['ok'=>true,'job_id'=>$jobId,'skipped'=>true,'reason'=>'nota_already_queued']);
}
if ($waToken !== '') {
    $stage = $pdo->prepare("SELECT m.state, m.pending_id, m.wa_id, m.peer FROM JobWaStageMessages m
        JOIN JobWaStages s ON s.id=m.stage_id WHERE s.job_id=? AND s.cancelled=0 AND m.part='qc_nota' AND m.token=?");
    $stage->execute([$jobId,$waToken]);
    $message = $stage->fetch(PDO::FETCH_ASSOC);
    if (!$message || $message['state'] !== 'pending' || $message['pending_id'] || $message['wa_id'] || $message['peer'] !== $phone) {
        readyNotaResult(['ok'=>true,'job_id'=>$jobId,'skipped'=>true,'reason'=>'stage_not_pending']);
    }
}

$ownerName = readyNotaOwnerName($pdo, $job);
$session = findWaSessionForSales($pdo, $ownerName);
if (!$session || ($requestedSession !== '' && $requestedSession !== $session)) {
    readyNotaResult(['ok'=>false,'job_id'=>$jobId,'error'=>'owner_session_unavailable'], 7);
}
$slug = readyNotaSlug($orderNumber) ?: ('job-' . $jobId);
$filename = 'nota-auto-' . $slug . '-' . bin2hex(random_bytes(12)) . '.png';
$imagePath = READY_NOTA_DIR . '/' . $filename;
if (!readyNotaRender(readyNotaHtml($jobId), $imagePath)) {
    @unlink($imagePath);
    readyNotaResult(['ok'=>false,'job_id'=>$jobId,'error'=>'nota_render_failed'], 8);
}
// Jangan kirim gambar lama apabila status, penerima atau pembayaran berubah selama render.
$stmt->execute([$jobId]);
$current = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$current || $current !== $job || ($waToken !== '' && !jobWaStageUndo($pdo)?->canQueue($waToken))) {
    @unlink($imagePath);
    readyNotaResult(['ok'=>false,'job_id'=>$jobId,'error'=>'job_changed_during_render'], 8);
}
@chmod($imagePath, 0644);

$waConfig = is_file(SETTINGS_FILE) ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$botUrl = rtrim((string)($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
$apiKey = trim((string)($waConfig['wa_api_key'] ?? ''));
$caption = "🧾 *Nota Orderan*\n🔖 No. JO: *{$orderNumber}*";

$notaPayload = [
    'number' => $phone,
    'mediaUrl' => READY_NOTA_MEDIA_BASE . '/designs/nota-images/' . $filename,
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
