<?php
ob_start(); // buffer any stray output (warnings, notices) before JSON response
require_once __DIR__ . '/db.php';
/**
 * Send Draft Desain ke WA Grup Desainer
 * POST /send-draft.php
 * Body (JSON): { jobOrderId: int }
 * Header: Authorization: Bearer <token>
 *
 * Flow:
 *   1. Validate JWT
 *   2. Fetch job order from MySQL
 *   3. Send text summary to WA design group
 *   4. Send PDF (via /send-media → bot fetches from draft-pdf.php URL)
 *   5. Call invoice backend to advance status → PROSES_DESAIN (PUT)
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
$WA_GROUP_PRODUKSI = $waConfig['grup_produksi'] ?? '';
$WA_API_KEY        = $waConfig['wa_api_key']    ?? $GLOBALS['jobCfg']('WA_API_KEY', '');
$WA_BOT_URL        = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
$BASE_URL          = rtrim($waConfig['base_url']   ?? 'http://192.168.1.254:3003', '/');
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
$rawToken = $m[1];

// ─── PARSE BODY ────────────────────────────────────────────────────────────
$body = json_decode(file_get_contents('php://input'), true);
$jobOrderId = (int)($body['jobOrderId'] ?? 0);
if (!$jobOrderId) jsonErr('jobOrderId tidak valid');

// ─── CHECK GROUP ID ────────────────────────────────────────────────────────
if (empty($WA_GROUP_DESAIN)) {
    jsonErr('ID Grup/Nomor WA Desainer belum diisi. Buka Pengaturan → WhatsApp untuk mengisinya.');
}

// ─── FETCH JOB ORDER ───────────────────────────────────────────────────────
try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    jsonErr('DB error: ' . $e->getMessage(), 500);
}
enforceInternetAccess($pdo, $payload);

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

if ($job['status'] !== 'DP_MASUK') {
    jsonErr('Order ini bukan status DP_MASUK, status saat ini: ' . $job['status']);
}

// ─── LOOKUP SALES WA SESSION ─────────────────────────────────────────────
$usedSession = 'main';
$salesName = trim((string)($job['sales_name'] ?? ''));
$salesLabel = $salesName !== '' ? $salesName : '-';
$preferredSession = findWaSessionForSales($pdo, $salesName);

// ─── PARSE SIZE/ITEMS ──────────────────────────────────────────────────────
$sizeData    = json_decode($job['ukuran_items'] ?? '{}', true) ?: [];
$items       = $sizeData['items'] ?? [];
$firstItem   = ($sizeData['items'][0] ?? []);
$firstTebal  = isset($firstItem['tebal']) && $firstItem['tebal'] > 0
               ? rtrim(rtrim(number_format((float)$firstItem['tebal'], 2, '.', ''), '0'), '.') . 'mm' : '';
$materialDesc = trim(($job['material_type'] ?? '-') . ($firstTebal ? ' ' . $firstTebal : ''));
$bahanStatus  = bahanStatusLabel($job['bahan_dari'] ?? '');
$phoneMasked  = maskPhone($job['customer_phone'] ?? '');

// ─── BUILD TABEL UKURAN (detail_ukuran placeholder) ───────────────────────
$tHeaders = ['No', 'P', 'T', 'Tbl', 'Qty'];
$tRows = [];
foreach ($items as $i => $item) {
    $tRows[] = [
        (string)($i + 1),
        fmtNum($item['panjang'] ?? 0),
        fmtNum($item['lebar']   ?? 0),
        fmtNum($item['tebal']   ?? 0),
        (string)($item['qty']   ?? 1),
    ];
}
$nc = count($tHeaders);
$cw = [];
for ($c = 0; $c < $nc; $c++) {
    $cw[$c] = strlen($tHeaders[$c]);
    foreach ($tRows as $row) { $cw[$c] = max($cw[$c], strlen($row[$c])); }
}
$mkRow = function($cells) use ($nc, $cw) {
    $out = '|';
    for ($c = 0; $c < $nc; $c++) { $out .= str_pad($cells[$c], $cw[$c]) . '|'; }
    return $out;
};
$totalW = array_sum($cw) + $nc + 1;
$tabelLines = ['```', $mkRow($tHeaders), str_repeat('-', $totalW)];
foreach ($tRows as $row) { $tabelLines[] = $mkRow($row); }
$tabelLines[] = '```';
$itemNoteLines = [];
foreach ($items as $i => $item) {
    $note = trim((string)($item['catatan'] ?? $item['notes'] ?? ''));
    if ($note !== '') $itemNoteLines[] = ($i + 1) . '. ' . $note;
}
if ($itemNoteLines) {
    $tabelLines[] = "*Catatan per item:*";
    foreach ($itemNoteLines as $line) $tabelLines[] = $line;
}
$detailUkuran = implode("\n", $tabelLines);

// ─── BUILD WA TEXT MESSAGE (dari template) ────────────────────────────────
// Gabungkan catatan umum + catatan khusus desainer
$catatanParts = [];
if (!empty($job['notes']))            $catatanParts[] = $job['notes'];
if (!empty($job['catatan_desainer']))  $catatanParts[] = '📌 _Catatan untuk Desainer:_ ' . $job['catatan_desainer'];
$catatanGabungan = $catatanParts ? implode("\n", $catatanParts) : '-';

$textMsg = getMsgTemplate('draft_desainer', [
    'nomor_order'    => $job['order_number'],
    'nama_pelanggan' => $job['customer_name'],
    'alamat'         => $job['customer_address'] ?: '-',
    'telepon'        => ($phoneMasked && $phoneMasked !== '-') ? $phoneMasked : '-',
    'material'       => $materialDesc,
    'status_bahan'   => $bahanStatus,
	'deadline'       => $job['deadline'] ? fmtDate($job['deadline']) : '-',
	'detail_ukuran'  => $detailUkuran,
	'catatan'        => $catatanGabungan,
    'nama_sales'     => $salesLabel,
]);

$templateRaw = getRawMsgTemplate('draft_desainer');
if (strpos($templateRaw, '{nama_sales}') === false) {
    $textMsg .= "\n_Sales: {$salesLabel}_";
}

    // ─── SEND TEXT TO WA GROUP (kunci ke WA sales/admin pemilik) ──────────────
    // Jangan fallback ke sales lain; jika WA pemilik tidak siap, simpan ke antrian.
    $r1 = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-message', [
        'number'      => $WA_GROUP_DESAIN,
        'message'     => $textMsg,
        '_strict_session' => true,
    ], 'Kirim draft desain ' . $job['order_number'] . ' ke grup desainer', $preferredSession);
if (!$r1['ok'] && !($r1['buffered'] ?? false)) {
    jsonErr('Gagal kirim pesan WA: semua session offline', 502);
}
$usedSession = $r1['session'];
$sendSession = $usedSession ?: $preferredSession;

// ─── SAVE & SEND DESIGN IMAGES TO WA ──────────────────────────────────────
// WA bot harus fetch dari localhost (tidak bisa akses HTTPS publik)
$BOT_LOCAL = 'http://127.0.0.1:3003';

$designImages = json_decode($job['desain_referensi'] ?? '[]', true) ?: [];
$designDir    = __DIR__ . '/designs/reference';
if (!is_dir($designDir)) @mkdir($designDir, 0777, true);
$orderSlug    = preg_replace('/[^A-Za-z0-9\-]/', '-', $job['order_number']);

foreach ($designImages as $n => $imgData) {
    if (empty($imgData)) continue;
    $idx      = $n + 1;
    $mediaUrl = null;

    if (strpos($imgData, 'data:') === 0) {
        // Decode base64 and save to public path, bot fetches via localhost
        if (preg_match('/^data:image\/(\w+);base64,(.*)$/s', $imgData, $dm)) {
            $imgType  = strtolower($dm[1]);
            $ext      = ($imgType === 'jpeg') ? 'jpg' : $imgType;
            $filename = $orderSlug . '-' . $idx . '.' . $ext;
            $filepath = $designDir . '/' . $filename;
            if (@file_put_contents($filepath, base64_decode($dm[2])) !== false) {
                @chmod($filepath, 0644);
                $mediaUrl = $BOT_LOCAL . '/designs/reference/' . $filename;
            }
        }
    } else {
        // Relative URL (starts with /): bot fetches from localhost
        if (strpos($imgData, '/') === 0) {
            $mediaUrl = $BOT_LOCAL . $imgData;
        } else {
            $mediaUrl = $imgData; // already a full URL
        }
    }

    if ($mediaUrl) {
        sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
            'number'      => $WA_GROUP_DESAIN,
            'mediaUrl'    => $mediaUrl,
            'caption'     => "Gambar Referensi {$idx} — {$job['order_number']}\nSales: {$salesLabel}",
            '_strict_session' => true,
        ], 'Referensi ' . $job['order_number'], $sendSession);
    }
}

// ─── SEND PDF ──────────────────────────────────────────────────────────────
// Bot fetch PDF via localhost — WA bot tidak bisa akses URL HTTPS publik
$pdfUrl = $BOT_LOCAL . '/draft-pdf.php?id=' . $jobOrderId . '&token=' . urlencode($rawToken);

$r2 = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
    'number'         => $WA_GROUP_DESAIN,
    'mediaUrl'       => $pdfUrl,
    'caption'        => $job['order_number'] . "\nSales: {$salesLabel}",
    'filename'       => 'draft-' . $orderSlug . '.pdf',
    'sendAsDocument' => true,
    '_strict_session' => true,
], 'PDF draft ' . $job['order_number'], $sendSession);
// Non-fatal: if PDF fails, still proceed with status advance
$pdfSent = ($r2['ok'] ?? false);

// ─── ADVANCE STATUS → PROSES_DESAIN (langsung DB) ─────────────────────────
try {
    $newStatus = 'PROSES_DESAIN';
    $actor     = $payload['name'] ?? $payload['username'] ?? 'system';
    $upd = $pdo->prepare("UPDATE JobDetails SET status=?, updatedAt=NOW() WHERE id=? AND status='DP_MASUK'");
    $upd->execute([$newStatus, $jobOrderId]);
    if ($upd->rowCount() < 1) {
        jsonOk([
            'message' => 'Status sudah diproses sebelumnya.',
            'already_changed' => true,
            'pdf_sent' => $pdfSent,
            'wa_group' => $WA_GROUP_DESAIN,
            'wa_session' => $usedSession,
            'preferred_wa_session' => $preferredSession,
        ]);
    }
    $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
                   VALUES (?,?,?,?,?,NOW())")
        ->execute([$jobOrderId, $job['status'], $newStatus, $actor, 'Kirim ke desainer via WA']);
    notifySSE('job_changed', ['action' => 'status', 'id' => $jobOrderId, 'status' => $newStatus]);
    syncToMitra($pdo, $jobOrderId);
} catch (PDOException $e) {
    jsonErr('Pesan WA terkirim tapi gagal update status: ' . $e->getMessage(), 502);
}

// ─── DONE ──────────────────────────────────────────────────────────────────
jsonOk([
    'message'  => 'Berhasil dikirim ke grup desainer. Status → Proses Desain.',
    'pdf_sent' => $pdfSent,
    'wa_group' => $WA_GROUP_DESAIN,
    'wa_session' => $usedSession,
    'preferred_wa_session' => $preferredSession,
]);
