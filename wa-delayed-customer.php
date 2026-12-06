<?php
/**
 * Background script: kirim foto QC ke pelanggan setelah delay 60 detik.
 * Dipanggil setelah status berubah menjadi Siap Jemput.
 *
 * Usage: php wa-delayed-customer.php <jobId> <waSession>
 */
if (php_sapi_name() !== 'cli') exit;

$jobId      = (int)($argv[1] ?? 0);
$waSession  = trim((string)($argv[2] ?? '')) ?: 'main';
$waToken = trim((string)($argv[3] ?? ''));
if (!$jobId) exit;

// Delay 60 detik
sleep(60);

require_once __DIR__ . '/db.php';

$waConfig    = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_API_KEY  = $waConfig['wa_api_key']    ?? '';
$WA_BOT_URL  = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');

if (!$WA_API_KEY) exit;

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { exit; }

$stmt = $pdo->prepare("SELECT order_number, customer_name, customer_phone, foto_qc, status, delivery_method, delivery_scheduled_date FROM JobDetails WHERE id = ? LIMIT 1");
$stmt->execute([$jobId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job || !$job['customer_phone'] || !$job['foto_qc']) exit;
if (($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY' && ($job['status'] ?? '') !== 'SIAP_JEMPUT') exit;

$caption = ($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY'
    ? deliveryReadyCustomerMessage($pdo, $job)
    : readyPickupCustomerMessage(
        $pdo,
        (string)$job['order_number'],
        getRawMsgTemplate('notif_selesai_pelanggan')
    );

$photoUrl = 'http://127.0.0.1:3003' . $job['foto_qc'];
$customerPhone = preg_replace('/[^0-9]/', '', $job['customer_phone']);
if (str_starts_with($customerPhone, '0')) $customerPhone = '62' . substr($customerPhone, 1);

// Sesi dibuat strict agar foto pelanggan tetap berasal dari WA pemilik order.
// Jika sesi sedang offline, helper menyimpannya ke antrean alih-alih menghilangkan kiriman.
$customerPayload = [
    'number' => $customerPhone,
    'mediaUrl' => $photoUrl,
    'caption' => $caption,
    '_strict_session' => true,
    // Caption: marker ini menjaga jadwal tetap aktual bila kiriman masuk antrean offline.
    '_ready_pickup_job_id' => $jobId,
];
// Caption: pakai token dari jadwal asli agar worker lama tidak mengirim foto pada siklus QC yang baru.
if ($waToken !== '') $customerPayload['_job_wa_token'] = $waToken;
sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', $customerPayload, 'Foto QC pelanggan siap jemput ' . $job['order_number'], $waSession);
