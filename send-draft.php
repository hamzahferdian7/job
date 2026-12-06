<?php
ob_start(); // buffer any stray output (warnings, notices) before JSON response
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/WhatsApp/DraftDesignFormatter.php';
require_once __DIR__ . '/app/WhatsApp/DraftSizeAccess.php';
require_once __DIR__ . '/app/WhatsApp/DesignerRecipient.php';
require_once __DIR__ . '/app/WhatsApp/DesignerDeliveryFallback.php';
require_once __DIR__ . '/app/WhatsApp/GroupDeliveryFallback.php';
require_once __DIR__ . '/app/WhatsApp/DraftReferenceMedia.php';
require_once __DIR__ . '/app/Order/QuotationMalReference.php';
require_once __DIR__ . '/app/Design/DesignWorkflowException.php';
require_once __DIR__ . '/app/Design/DesignDraftDeliveryService.php';

use App\Order\QuotationMalReference;
use App\Design\DesignDraftDeliveryService;
use App\Design\DesignWorkflowException;
use App\WhatsApp\DraftReferenceMedia;
/**
 * Kirim draft desain ke grup desainer atau langsung ke Joko.
 * POST /send-draft.php
 * Body (JSON): { jobOrderId: int, recipient?: "group"|"joko" }
 * Header: Authorization: Bearer <token>
 *
 * Flow:
 *   1. Validate JWT
 *   2. Fetch job order from MySQL
 *   3. Susun satu gambar atau kolase dari seluruh referensi
 *   4. Kirim media dan rincian order sebagai satu chat WhatsApp
 *   5. Advance status → PROSES_DESAIN
 *   6. Return JSON success
 */

// ─── CONFIG ────────────────────────────────────────────────────────────────
define('INVOICE_API',   'http://127.0.0.1:5000');

// Load WA settings from config file
$waConfig = [];
if (file_exists(SETTINGS_FILE)) {
    $waConfig = json_decode(file_get_contents(SETTINGS_FILE), true) ?: [];
}
$WA_GROUP_DESAIN   = $waConfig['grup_desain']   ?? '';
$WA_DESAINER_BCM   = array_key_exists('desainer_bcm', $waConfig)
    ? (string)$waConfig['desainer_bcm']
    : BCM_DESIGNER_JOKO['number'];
$WA_GROUP_PRODUKSI = $waConfig['grup_produksi'] ?? '';
$WA_API_KEY        = $waConfig['wa_api_key']    ?? $GLOBALS['jobCfg']('WA_API_KEY', '');
$WA_BOT_URL        = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
$BASE_URL          = rtrim($waConfig['base_url']   ?? 'https://job.barokahcncmadura.my.id', '/');
// ───────────────────────────────────────────────────────────────────────────

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error'=>'Method not allowed']); exit; }

// ─── HELPERS ───────────────────────────────────────────────────────────────
function jsonErr($msg, $code = 400) {
    ob_clean(); // discard any stray output before sending JSON
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function jsonOk($data) {
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data));
    exit;
}

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    return hash_equals($expected, $sig) ? json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) : false;
}

function curlPost($url, $data, $headers = []) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['body' => $resp, 'code' => $code, 'err' => $err];
}

function curlPut($url, $data, $headers = []) {
    $ch = curl_init($url);
    $body = json_encode($data);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => 'PUT',
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json', 'Content-Length: ' . strlen($body)], $headers),
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['body' => $resp, 'code' => $code, 'err' => $err];
}

function fmtDate($d) {
    if (!$d) return '-';
    $months = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
    $t = strtotime($d);
    return date('d', $t) . ' ' . $months[(int)date('n', $t)-1] . ' ' . date('Y', $t);
}

function maskPhone($phone) {
    $digits = preg_replace('/\D/', '', $phone ?? '');
    if (strlen($digits) <= 4) return $digits ?: '-';
    return '****-' . substr($digits, -4);
}

function fmtNum($n) {
    // Strip trailing zeros: 60.0 → 60, 64.8 → 64.8, 1.50 → 1.5
    return rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
}

function bahanStatusLabel($bahanDari) {
    $map = [
        'perusahaan' => 'Dari Perusahaan',
        'pelanggan'     => 'Dari Pelanggan',
        'campuran'         => 'Campuran',
    ];
    return $map[$bahanDari] ?? 'Dari Perusahaan';
}

// ─── AUTH ──────────────────────────────────────────────────────────────────
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);
// ─── PARSE BODY ────────────────────────────────────────────────────────────
$body = json_decode(file_get_contents('php://input'), true);
$jobOrderId = (int)($body['jobOrderId'] ?? 0);
if (!$jobOrderId) jsonErr('jobOrderId tidak valid');

// Caption: tujuan langsung dipetakan dari pilihan terbatas dan config server;
// nomor bebas dari payload browser tidak pernah diterima endpoint.
try {
    $recipient = draftDesignerRecipient(
        (string)($body['recipient'] ?? 'group'),
        $WA_GROUP_DESAIN,
        $WA_DESAINER_BCM
    );
} catch (InvalidArgumentException $error) {
    jsonErr($error->getMessage(), 422);
}
if ($recipient['number'] === '') {
    $emptyTargetLabel = $recipient['mode'] === 'joko' ? 'Desainer BCM' : 'Desainer';
    jsonErr('ID Grup/Nomor WA ' . $emptyTargetLabel . ' belum diisi. Buka Pengaturan → WhatsApp untuk mengisinya.');
}

// ─── FETCH JOB ORDER ───────────────────────────────────────────────────────
try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    jsonErr('DB error: ' . $e->getMessage(), 500);
}
enforceInternetAccess($pdo, $payload);
$draftUndo = jobWaStageUndo($pdo);

// Caption: pengiriman tambahan hanya boleh dibuat admin atau sales pemilik Nota.
if ($draftUndo) {
    $authJob = $pdo->prepare('SELECT sales_name FROM JobDetails WHERE id=?');
    $authJob->execute([$jobOrderId]);
    if (!jobWaStageCanManage($payload,(string)$authJob->fetchColumn())) {
        jsonErr('Hanya admin atau sales pemilik Nota yang boleh mengirim draft.',403);
    }
}

// Caption layanan bersama: kiriman grup manual memakai jalur yang sama dengan rekonsiliasi DP otomatis.
if ($recipient['mode'] === 'group') {
    try {
        $result = (new DesignDraftDeliveryService($pdo, $waConfig))->deliverGroup(
            $jobOrderId,
            (string)($payload['name'] ?? $payload['username'] ?? 'system'),
            'manual'
        );
        jsonOk($result);
    } catch (DesignWorkflowException $error) {
        jsonErr($error->getMessage(), $error->httpStatus);
    } catch (Throwable $error) {
        error_log('[send-draft-group] ' . $error->getMessage());
        jsonErr('Pengiriman ke grup desain gagal. Detail teknis sudah dicatat.', 500);
    }
}

$draftLockName = 'send_draft_job_' . $jobOrderId;
try {
    $lockStmt = $pdo->prepare("SELECT GET_LOCK(?, 0)");
    $lockStmt->execute([$draftLockName]);
    if ((int)$lockStmt->fetchColumn() !== 1) {
        jsonOk([
            'message' => 'Draft sedang dikirim, tunggu sebentar.',
            'already_processing' => true,
        ]);
    }
} catch (Exception $e) {
    // Jika advisory lock tidak tersedia, proses tetap berjalan seperti biasa.
}

$stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? AND status != 'DELETE'");
$stmt->execute([$jobOrderId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Job order tidak ditemukan', 404);

if ($job['status'] !== 'DP_MASUK' && !($draftUndo && $job['status'] === 'PROSES_DESAIN')) {
    jsonErr('Order ini bukan status DP_MASUK, status saat ini: ' . $job['status']);
}
$draftStageId = null;
if ($draftUndo) {
    try {
        $draftStageId = $draftUndo->open($jobOrderId,'PROSES_DESAIN',additional:true);
    } catch (Throwable $error) {
        jsonErr($error->getMessage(),409);
    }
}

// Caption: grup tetap menolak draft tanpa referensi agar tombol disabled tidak
// dapat dilewati; jalur Joko boleh membawa pesan teks saat referensi belum ada.
$referenceStmt = $pdo->prepare("SELECT desain_referensi FROM JobDetails WHERE id=? LIMIT 1");
$referenceStmt->execute([$jobOrderId]);
$latestReferenceRaw = $referenceStmt->fetchColumn();
$designImages = json_decode((string)($latestReferenceRaw ?: '[]'), true) ?: [];
$designImages = QuotationMalReference::filterReferenceGallery($designImages, $job['ukuran_items'] ?? null);
$availableReferences = array_values(array_filter($designImages, static fn($image) => is_string($image) && trim($image) !== ''));
if ($recipient['requires_reference'] && !$availableReferences) {
    jsonErr('Gambar referensi belum dicantumkan.', 422);
}

// ─── LOOKUP SALES WA SESSION ─────────────────────────────────────────────
$usedSession = 'main';
$salesName = trim((string)($job['sales_name'] ?? ''));
$salesLabel = $salesName !== '' ? $salesName : '-';
// Caption identitas: Desainer BCM menerima paket dari sesi sales pemilik nota;
// findWaSessionForSales juga memetakan pembuat admin ke sesi utama/admin.
$preferredSession = findWaSessionForSales($pdo, $salesName);
if ($recipient['mode'] === 'joko' && !$preferredSession) {
    jsonErr('Nomor WhatsApp sales/admin pemilik nota belum terhubung ke sesi bot.', 503);
}
// Caption: jalur Joko tidak memakai fallback pengirim generik. Resolver memilih
// tujuan handoff sesuai kontrak sales → Utama → sesi aktif lain.
$deliveryRoute = [
    'mode' => 'direct',
    'session' => $preferredSession,
    'target_number' => $recipient['number'],
    'manual_forward' => false,
];
if ($recipient['mode'] === 'joko') {
    try {
        $deliveryRoute = draftDesignerResolveDelivery(
            $pdo,
            $WA_BOT_URL,
            $WA_API_KEY,
            (string)$preferredSession,
            (string)$recipient['number'],
            $waConfig
        );
    } catch (RuntimeException $error) {
        jsonErr($error->getMessage(), 503);
    }
}
$deliverySession = $deliveryRoute['session'] ?: $preferredSession;
$deliveryTarget = (string)$deliveryRoute['target_number'];

// ─── PARSE SIZE/ITEMS ──────────────────────────────────────────────────────
$sizeData    = json_decode($job['ukuran_items'] ?? '{}', true) ?: [];
$items       = $sizeData['items'] ?? [];
// ─── BUILD TABEL UKURAN (detail_ukuran placeholder) ───────────────────────
$detailUkuran = draftDesignBuildSizeTable($items);

// ─── BUILD WA TEXT MESSAGE (dari template) ────────────────────────────────
$catatanGabungan = draftDesignBuildNotes($job, $items);
$templateRaw = getRawMsgTemplate('draft_desainer');
try {
    // Caption: kode acak diterbitkan sebelum WA dikirim agar link tanpa job_id selalu siap dipakai.
    $downloadUkuranCode = draftSizeAccessIssue($pdo, $jobOrderId);
} catch (Throwable $error) {
    jsonErr('Gagal membuat link download ukuran yang aman.', 500);
}
$downloadUkuranUrl = draftDesignSizeDownloadUrl($BASE_URL, $downloadUkuranCode);
$textMsg = draftDesignRenderTemplate($templateRaw, [
    'nomor_order'    => $job['order_number'],
    'nama_pelanggan' => $job['customer_name'],
    'alamat'         => $job['customer_address'] ?: '-',
    'detail_ukuran'  => $detailUkuran,
    'catatan'        => $catatanGabungan,
    'link_download_ukuran' => $downloadUkuranUrl,
    'nama_sales'     => $salesLabel,
]);

if (strpos($templateRaw, '{nama_sales}') === false) {
    $textMsg .= "\n_Sales: {$salesLabel}_";
}
$textMsg = draftDesignEnsureDownloadLink($textMsg, $downloadUkuranUrl);
$outgoingText = draftDesignerMessageForRoute(
    $textMsg,
    $deliveryRoute,
    (string)$job['order_number'],
    $salesLabel
);

// Caption paket WA: bila referensi tersedia, rincian menjadi caption media;
// Joko tetap menerima chat teks untuk job lama yang belum memiliki referensi.
$referenceMedia = null;
if ($availableReferences) {
    try {
        $referenceMedia = DraftReferenceMedia::prepare(
            $availableReferences,
            (string)$job['order_number'],
            __DIR__
        );
    } catch (RuntimeException $error) {
        jsonErr('Gagal menyiapkan media referensi: ' . $error->getMessage(), 500);
    }
}
$sendEndpoint = $referenceMedia ? '/send-media' : '/send-message';
$messagePayload = $referenceMedia
    ? [
        'number' => $deliveryTarget,
        'mediaUrl' => $referenceMedia['media_url'],
        'caption' => $outgoingText,
        '_strict_session' => true,
    ]
    : [
        'number' => $deliveryTarget,
        'message' => $outgoingText,
        '_strict_session' => true,
    ];
if ($draftUndo) {
    $messagePayload = $draftUndo->track($draftStageId, 'draft_' . $deliveryRoute['mode'], $messagePayload, !$deliveryRoute['manual_forward']);
}
$r1 = sendWaToGrup(
    $WA_BOT_URL,
    $WA_API_KEY,
    $sendEndpoint,
    $messagePayload,
    'Kirim draft desain ' . $job['order_number'] . ' via ' . $deliveryRoute['mode'],
    $deliverySession
);
if (!$r1['ok'] && !($r1['buffered'] ?? false)) {
    $failedTarget = $deliveryRoute['mode'] === 'sales_handoff'
        ? 'sales pemilik nota'
        : ($deliveryRoute['mode'] === 'main_handoff' ? 'WA Utama' : $recipient['name']);
    jsonErr('Gagal kirim pesan WA ke ' . $failedTarget . ': ' . ($r1['error'] ?? 'sesi tidak siap'), 502);
}
$usedSession = $r1['session'];
$referenceTotal = $referenceMedia ? (int)$referenceMedia['reference_total'] : 0;
$referenceSent = $referenceMedia && !empty($r1['ok']) ? $referenceTotal : 0;
$referenceBuffered = $referenceMedia && !empty($r1['buffered']) ? $referenceTotal : 0;

// Caption: PDF draft sengaja tidak dikirim agar percakapan grup desain tetap ringkas.
$pdfSent = false;

// ─── ADVANCE STATUS → PROSES_DESAIN (langsung DB) ─────────────────────────
try {
    $newStatus = 'PROSES_DESAIN';
    $actor     = $payload['name'] ?? $payload['username'] ?? 'system';
    if ($recipient['mode'] !== 'joko') {
        $historyNote = 'Kirim ke desainer via WA grup';
    } elseif ($deliveryRoute['mode'] === 'sales_handoff') {
        $historyNote = 'WA sales offline; WA Utama menitipkan draft ke sales untuk diteruskan ke Joko (' . $salesLabel . ')';
    } elseif ($deliveryRoute['mode'] === 'main_handoff') {
        $historyNote = 'WA sales/Utama offline; sesi aktif menitipkan draft ke WA Utama untuk diteruskan ke Joko (' . $salesLabel . ')';
    } else {
        $historyNote = 'Kirim ke Joko (Desainer BCM) via WA sales/admin pemilik nota (' . $salesLabel . ')';
    }
    if ($draftUndo) {
        $advanced = $draftUndo->enter($draftStageId,$actor,$historyNote);
    } else {
        $upd = $pdo->prepare("UPDATE JobDetails SET status=?, updatedAt=NOW() WHERE id=? AND status='DP_MASUK'");
        $upd->execute([$newStatus, $jobOrderId]);
        $advanced = $upd->rowCount() === 1;
    }
    if (!$advanced) {
        if ($draftUndo && !$draftUndo->isActive($draftStageId)) jsonErr('Paket draft sudah dibatalkan atau tahap Nota berubah.',409);
        jsonOk([
            'message' => $draftUndo ? 'Paket WA diproses pada tahap Proses Desain.' : 'Status sudah diproses sebelumnya.',
            'already_changed' => true,
            'pdf_sent' => $pdfSent,
            'wa_recipient' => $recipient['name'],
            'wa_session' => $usedSession,
            'preferred_wa_session' => $preferredSession,
            'delivery_mode' => $deliveryRoute['mode'],
            'manual_forward' => $deliveryRoute['manual_forward'],
            'reference_total' => $referenceTotal,
            'reference_sent' => $referenceSent,
            'reference_buffered' => $referenceBuffered,
        ]);
    }
    if (!$draftUndo) {
        $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
                   VALUES (?,?,?,?,?,NOW())")
        ->execute([$jobOrderId, $job['status'], $newStatus, $actor, $historyNote]);
    }
    notifySSE('job_changed', ['action' => 'status', 'id' => $jobOrderId, 'status' => $newStatus]);
    enqueueJobIntegrationSync($pdo, $jobOrderId, true, false);
    shopNotifyWaGroupForJob($pdo, $jobOrderId, 'status', [
        'from_status' => $job['status'],
        'to_status' => $newStatus,
        'actor' => $actor,
        'note' => $historyNote,
        'wa_stage_id' => $draftStageId,
    ]);
} catch (PDOException $e) {
    jsonErr('Pesan WA terkirim tapi gagal update status: ' . $e->getMessage(), 502);
}

// ─── DONE ──────────────────────────────────────────────────────────────────
if ($r1['buffered'] ?? false) {
    $deliveryMessage = 'Pesan fallback masuk antrean WA. Status → Proses Desain.';
} elseif ($deliveryRoute['mode'] === 'sales_handoff') {
    $deliveryMessage = 'WA sales offline. WA Utama sudah menitipkan pesan ke sales untuk diteruskan ke Joko. Status → Proses Desain.';
} elseif ($deliveryRoute['mode'] === 'main_handoff') {
    $deliveryMessage = 'WA sales dan WA Utama offline. Sesi aktif sudah menitipkan pesan ke WA Utama. Status → Proses Desain.';
} else {
    $deliveryMessage = 'Berhasil dikirim ke ' . $recipient['name'] . '. Status → Proses Desain.';
}
jsonOk([
    'message'  => $deliveryMessage,
    'pdf_sent' => $pdfSent,
    'wa_recipient' => $recipient['name'],
    'wa_session' => $usedSession,
    'preferred_wa_session' => $preferredSession,
    'delivery_mode' => $deliveryRoute['mode'],
    'manual_forward' => $deliveryRoute['manual_forward'],
    'reference_total' => $referenceTotal,
    'reference_sent' => $referenceSent,
    'reference_buffered' => $referenceBuffered,
]);
