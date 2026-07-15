<?php
/**
 * Background script: kirim foto QC ke pelanggan setelah delay 60 detik.
 * Dipanggil oleh konfirmasi-jemput.php via exec() di background.
 *
 * Usage: php wa-delayed-customer.php <jobId> <waSession>
 */
if (php_sapi_name() !== 'cli') exit;

$jobId      = (int)($argv[1] ?? 0);
$waSession  = $argv[2] ?? 'main';
if (!$jobId) exit;

// Delay 60 detik
sleep(60);

require_once __DIR__ . '/db.php';

$waConfig    = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_API_KEY  = $waConfig['wa_api_key']    ?? '';
$WA_BOT_URL  = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');

if (!$WA_API_KEY) exit;

$statusResp = @file_get_contents(
    $WA_BOT_URL . '/sessions/' . urlencode($waSession) . '/status?api_key=' . urlencode($WA_API_KEY)
);
$statusData = $statusResp ? json_decode($statusResp, true) : null;
if (!$statusData || !($statusData['isReady'] ?? false)) exit;

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { exit; }

$stmt = $pdo->prepare("SELECT order_number, customer_name, customer_phone, foto_qc FROM JobDetails WHERE id = ? LIMIT 1");
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job || !$job['customer_phone'] || !$job['foto_qc']) exit;

$caption = getMsgTemplate('notif_selesai_pelanggan', [
    'nomor_order' => $job['order_number'],
]);

$photoUrl = 'http://127.0.0.1:3003' . $job['foto_qc'];
$customerPhone = preg_replace('/[^0-9]/', '', $job['customer_phone']);
if (str_starts_with($customerPhone, '0')) $customerPhone = '62' . substr($customerPhone, 1);

$data = json_encode([
    'api_key'     => $WA_API_KEY,
    'number'      => $customerPhone,
    'mediaUrl'    => $photoUrl,
    'caption'     => $caption,
    'session'     => $waSession,
    'fromSession' => $waSession,
]);

$ch = curl_init($WA_BOT_URL . '/send-media');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $data,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_CONNECTTIMEOUT => 5,
]);
curl_exec($ch);
curl_close($ch);
