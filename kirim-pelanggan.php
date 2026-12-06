<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/design-image-lib.php';
require_once __DIR__ . '/app/Design/DesignWorkflowRepository.php';

use App\Design\DesignWorkflowRepository;
/**
 * Kirim preview desain ke pelanggan via WA
 * POST /kirim-pelanggan.php
 * Auth: Bearer <admin JWT>
 * Body: { submissionId }
 * Returns: { success, usedSession, fallback, manualForward }
 */


$waConfig      = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_API_KEY    = $waConfig['wa_api_key']  ?? '';
$WA_BOT_URL    = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
$BASE_URL      = rtrim($waConfig['base_url']   ?? 'http://127.0.0.1:3003', '/');
$WA_MAIN_PHONE = $waConfig['wa_main_phone'] ?? '';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data) { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}
function curlPost($url, $data) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $resp = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['body' => $resp, 'code' => $code];
}

function waErrorMessage($body): string {
    $text = (string)($body ?? '');
    $json = json_decode($text, true);
    if (is_array($json)) {
        $msg = $json['error'] ?? $json['message'] ?? '';
        if ($msg) return (string)$msg;
    }
    $clean = trim(preg_replace('/\s+/', ' ', strip_tags($text)));
    if (stripos($clean, 'cloudflare') !== false || stripos($clean, 'bad gateway') !== false) {
        return 'Server file gambar sedang tidak bisa diakses (502 Bad Gateway). Coba ulang beberapa detik lagi.';
    }
    return $clean ?: 'WA bot tidak mengembalikan pesan error';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$body         = json_decode(file_get_contents('php://input'), true);
$submissionId = (int)($body['submissionId'] ?? 0);
if (!$submissionId) jsonErr('submissionId tidak valid');

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $payload);
designImageEnsureColumns($pdo);
$designWorkflow = new DesignWorkflowRepository($pdo);
$designWorkflow->ensureSchema();

// Ambil submission + job order
try {
    $stmt = $pdo->prepare(
        "SELECT ds.id, ds.jpg_path, ds.jpg_clean_path, ds.jpg_render_meta, ds.revision_num, ds.notes AS sub_notes,
                jo.id AS job_id, jo.order_number, jo.customer_name,
                jo.customer_phone, jo.customer_address, jo.status,
                jo.sales_name, jo.assistant_name,
                jo.material_type, jo.ukuran_items AS pel_ukuran_items, jo.deadline
         FROM DesignSubmissions ds
         JOIN JobDetails jo ON jo.id = ds.job_order_id
         WHERE ds.id = ?"
    );
    $stmt->execute([$submissionId]);
    $sub = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) { jsonErr('Gagal membaca submission: ' . $e->getMessage(), 500); }
if (!$sub) jsonErr('Submission tidak ditemukan', 404);
$previewUndo = jobWaStageUndo($pdo);
if ($previewUndo && !jobWaStageCanManage($payload,(string)$sub['sales_name'])) jsonErr('Hanya admin atau sales pemilik Nota yang boleh mengirim preview.',403);
if (!$sub['customer_phone']) jsonErr('Nomor HP pelanggan belum diisi di data order', 422);
$BOT_LOCAL = 'http://127.0.0.1:3003';
$jpgUrl = designImageUrl($sub, $BOT_LOCAL);
if (!$jpgUrl) jsonErr('File JPG preview belum tersedia', 422);

// Normalkan nomor HP pelanggan (62xxx)
$phone = preg_replace('/[^0-9]/', '', $sub['customer_phone']);
if (str_starts_with($phone, '0')) $phone = '62' . substr($phone, 1);

// Pemilik WA mengikuti sales penanggung jawab nota, bukan history operator pertama.
$creator = trim((string)($sub['sales_name'] ?? ''));
try {
    if ($creator === '') {
        $hStmt = $pdo->prepare(
            "SELECT changed_by FROM JobOrderHistories
             WHERE job_order_id = ?
             ORDER BY id ASC LIMIT 1"
        );
        $hStmt->execute([$sub['job_id']]);
        $creator = trim((string)($hStmt->fetchColumn() ?: ''));
    }
} catch (PDOException $e) { /* tabel mungkin belum ada, lanjut */ }

// Cari session WA finance tsb
$sessionId = null; $financePhone = null;
if ($creator) {
    $sessionId = findWaSessionForSales($pdo, $creator);
    try {
        if ($sessionId) {
            $fStmt = $pdo->prepare("SELECT session_id, phone FROM WASales WHERE session_id = ? LIMIT 1");
            $fStmt->execute([$sessionId]);
        } else {
            $fStmt = $pdo->prepare(
                "SELECT session_id, phone FROM WASales
                 WHERE user_name = ? OR LOWER(user_name) = LOWER(?)
                    OR ? LIKE CONCAT('%', user_name, '%')
                    OR user_name LIKE CONCAT('%', ?, '%')
                 LIMIT 1"
            );
            $fStmt->execute([$creator, $creator, $creator, $creator]);
        }
        $finRow = $fStmt->fetch(PDO::FETCH_ASSOC);
        if ($finRow) {
            $sessionId = $sessionId ?: $finRow['session_id'];
            $financePhone = $finRow['phone'];
        }
    } catch (PDOException $e) { /* lanjut tanpa finance session */ }
}
if (!$financePhone && $sessionId === 'main' && $WA_MAIN_PHONE) {
    $financePhone = $WA_MAIN_PHONE;
}

// Cek status session di WA bot
$usedSession = 'main'; $isFallback = false;
if ($sessionId) {
    $statusResp = @file_get_contents(
        $WA_BOT_URL . '/sessions/' . urlencode($sessionId) . '/status?api_key=' . urlencode($WA_API_KEY)
    );
    $statusData = $statusResp ? json_decode($statusResp, true) : null;
    if ($statusData && ($statusData['isReady'] ?? false)) { $usedSession = $sessionId; }
    else { $isFallback = true; }
} elseif ($creator) {
    $isFallback = true;
}

// Buat caption untuk pelanggan
$months = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
$deadlineFmt = '';
if ($sub['deadline']) {
    $t = strtotime($sub['deadline']);
    $deadlineFmt = date('d', $t).' '.$months[(int)date('n',$t)-1].' '.date('Y',$t);
}
$pelSizeData  = json_decode($sub['pel_ukuran_items'] ?? '{}', true) ?: [];
$pelFirstItem = $pelSizeData['items'][0] ?? [];
$pelTebal     = isset($pelFirstItem['tebal']) && $pelFirstItem['tebal'] > 0
                ? rtrim(rtrim(number_format((float)$pelFirstItem['tebal'], 2, '.', ''), '0'), '.') . 'mm' : '';
$material = trim(($sub['material_type'] ?? '') . ($pelTebal ? ' ' . $pelTebal : ''));
$caption = getMsgTemplate('preview_pelanggan', [
    'nama_pelanggan' => $sub['customer_name'],
    'nomor_order'    => $sub['order_number'],
    'material'       => $material ?: '-',
    'deadline'       => $deadlineFmt ?: '-',
]);
$previewStage = null;
if ($previewUndo) {
    try {
        $previewStage = $previewUndo->open((int)$sub['job_id'],'REVIEW_DESAIN',$submissionId,newRevision:true);
    } catch (Throwable $error) {
        jsonErr($error->getMessage(),409);
    }
}

// Jika WA sales pembuat order offline, jangan kirim ke customer memakai session lain.
// Titipkan preview ke sales tersebut lewat WA aktif agar dia kirim manual dari WA-nya sendiri.
if ($isFallback) {
    if (!$financePhone) {
        jsonErr('WA sales sedang offline dan nomor WA sales belum terdaftar. Preview belum dikirim ke pelanggan.', 422);
    }

    $salesPhone = preg_replace('/[^0-9]/', '', $financePhone);
    if (str_starts_with($salesPhone, '0')) $salesPhone = '62' . substr($salesPhone, 1);
    if (!$salesPhone) {
        jsonErr('Nomor WA sales tidak valid. Preview belum dikirim ke pelanggan.', 422);
    }

    $publicJpgUrl = designImageUrl($sub, $BASE_URL) ?: '';
    $manualCaption = "⚠️ *Notifikasi Sistem*\n\nWA kamu sedang tidak terhubung.\n"
        . "Preview *BELUM* dikirim otomatis ke pelanggan.\n\n"
        . "Tolong kirim manual preview desain ini dari WA kamu sendiri ke:\n"
        . "👤 *{$sub['customer_name']}* ({$phone})\n"
        . "🧾 *{$sub['order_number']}*\n\n"
        . "*Caption untuk pelanggan:*\n{$caption}\n\n"
        . "Link preview: {$publicJpgUrl}\n\n"
        . "Silakan hubungkan kembali WA kamu di dashboard.";

    $handoffPayload = [
        'number'   => $salesPhone,
        'mediaUrl' => $jpgUrl,
        'caption'  => $manualCaption,
    ];
    if ($previewUndo) $handoffPayload = $previewUndo->track($previewStage,'preview_titipan',$handoffPayload,false);
    $handoff = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', $handoffPayload, 'Handoff preview manual ' . $sub['order_number']);

    if (!($handoff['ok'] ?? false) && !($handoff['buffered'] ?? false)) {
        jsonErr('WA sales offline dan tidak ada WA aktif untuk menitipkan preview. Preview belum dikirim ke pelanggan.', 502);
    }

    // Caption jejak pelanggan: handoff ke sales belum membuktikan pelanggan menerima revisi tersebut.
    $designWorkflow->markCustomerDelivery($submissionId, 'MANUAL_PENDING', $handoff['session'] ?? null);

    $handoffMessage = ($handoff['buffered'] ?? false)
        ? 'WA sales offline. Preview belum dikirim ke pelanggan; instruksi manual disimpan di antrian WA.'
        : 'WA sales offline. Preview belum dikirim ke pelanggan; instruksi manual sudah dikirim ke sales.';

    jsonOk([
        'message' => $handoffMessage,
        'usedSession' => $handoff['session'] ?? '',
        'fallback' => true,
        'manualForward' => true,
        'buffered' => (bool)($handoff['buffered'] ?? false),
        'customerPhone' => $phone,
        'salesPhone' => $salesPhone,
    ]);
}

// Kirim JPG ke pelanggan hanya jika session sales pembuat order siap.
$previewPayload = [
    'api_key'     => $WA_API_KEY,
    'number'      => $phone,
    'mediaUrl'    => $jpgUrl,
    'caption'     => $caption,
    'session'     => $usedSession,
    'fromSession' => $usedSession,
];
if ($previewUndo) $previewPayload = $previewUndo->track($previewStage,'preview_pelanggan',$previewPayload);
$r = curlPost($WA_BOT_URL . jobWaStageEndpoint('/send-media',$previewPayload), $previewPayload);
if ($r['code'] !== 200 || ($previewUndo && empty(json_decode((string)$r['body'],true)['messageId']))) {
    $errMsg = waErrorMessage($r['body']);
    $errCode = (stripos($errMsg, 'Nomor WhatsApp tidak ditemukan/aktif') !== false) ? 422 : 502;
    jsonErr('Gagal kirim WA ke pelanggan: ' . substr($errMsg, 0, 200), $errCode);
}

// Caption jejak pelanggan: hanya HTTP sukses dari kiriman langsung yang boleh menjadi kandidat persetujuan otomatis.
if (!$previewUndo) $designWorkflow->markCustomerDelivery($submissionId, 'SENT', $usedSession);

// Advance status → REVIEW_DESAIN via direct DB update (non-fatal)
try {
    if ($previewUndo) {
        $advanced = $previewUndo->enter($previewStage,(string)($payload['name'] ?? $payload['username'] ?? 'system'),
            'Preview dikirim ke pelanggan',
            static fn() => $designWorkflow->markCustomerDelivery($submissionId,'SENT',$usedSession));
        if (!$advanced && !$previewUndo->isActive($previewStage)) jsonErr('Paket preview sudah dibatalkan atau tahap Nota berubah.',409);
    } else {
        $upd = $pdo->prepare("UPDATE JobDetails SET status='REVIEW_DESAIN', updatedAt=NOW() WHERE id=? AND status='PROSES_DESAIN'");
        $upd->execute([$sub['job_id']]);
        $advanced = $upd->rowCount() > 0;
    }
    if ($advanced) {
        notifySSE('job_changed', ['action' => 'status', 'id' => (int)$sub['job_id'], 'status' => 'REVIEW_DESAIN']);
        shopNotifyWaGroupForJob($pdo, (int)$sub['job_id'], 'status', [
            'from_status' => 'PROSES_DESAIN',
            'to_status' => 'REVIEW_DESAIN',
            'actor' => $payload['name'] ?? $payload['username'] ?? 'system',
            'note' => 'Preview dikirim ke pelanggan',
            'wa_stage_id' => $previewStage,
        ]);
    }
} catch (Exception $e) {
    if ($previewUndo) {
        error_log('[wa-stage-preview] ' . $e->getMessage());
        jsonErr('Preview diproses WA tetapi pembaruan status Nota perlu diperiksa.',502);
    }
}

jsonOk(['message' => 'Preview berhasil dikirim ke pelanggan.', 'usedSession' => $usedSession, 'fallback' => false, 'manualForward' => false, 'customerPhone' => $phone]);
