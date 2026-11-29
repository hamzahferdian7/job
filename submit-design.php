<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/design-image-lib.php';
require_once __DIR__ . '/app/WhatsApp/GroupDeliveryFallback.php';
require_once __DIR__ . '/app/Design/DesignWorkflowRepository.php';

use App\Design\DesignWorkflowRepository;
/**
 * Submit design (JPG + SVG) from designer
 * POST /submit-design.php
 * Auth: Bearer <designer JWT>
 * Body: { jobOrderId, jpgCleanData (base64 data URL), jpgRenderMeta, svgData (SVG text or base64), notes }
 * Returns: { success, submissionId }
 */


$waConfig      = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_GROUP_DESAIN = $waConfig['grup_desain']  ?? '';
$WA_API_KEY      = $waConfig['wa_api_key']   ?? '';
$WA_BOT_URL      = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
$BASE_URL        = rtrim($waConfig['base_url']   ?? 'http://127.0.0.1:3003', '/');

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) {
    ob_clean(); http_response_code($code);
    echo json_encode(['error' => $msg]); exit;
}
function jsonOk($data) {
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data)); exit;
}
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
    curl_close($ch);
    return ['body' => $resp, 'code' => $code];
}

function normalizeJpgRenderMeta($meta): string {
    if (!is_array($meta)) $meta = [];
    // Caption: metadata kualitas disimpan agar kasus gambar buram dapat ditelusuri
    // tanpa menebak apakah desainer memakai mode Normal atau HD.
    $qualityMode = ($meta['qualityMode'] ?? '') === 'hd' ? 'hd' : 'normal';
    $out = [
        'designY' => max(0, (int)round((float)($meta['designY'] ?? 0))),
        'designHeight' => max(1, (int)round((float)($meta['designHeight'] ?? 1))),
        'canvasWidth' => max(1, (int)round((float)($meta['canvasWidth'] ?? 1))),
        'canvasHeight' => max(1, (int)round((float)($meta['canvasHeight'] ?? 1))),
        'qualityMode' => $qualityMode,
        'sourceMaxWidth' => $qualityMode === 'hd' ? 3400 : 1200,
        'sourceQuality' => $qualityMode === 'hd' ? 0.98 : 0.85,
        'outputQuality' => $qualityMode === 'hd' ? 0.96 : 0.88,
    ];
    return json_encode($out);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
$perms = (array)($payload['permissions'] ?? []);
$isAdmin = in_array('job_admin', $perms);
if (!$payload || (($payload['role'] ?? '') !== 'desainer' && !$isAdmin)) jsonErr('Akses ditolak', 403);
$designerId = (int)$payload['id'];

$body            = json_decode(file_get_contents('php://input'), true);
$jobOrderId      = (int)($body['jobOrderId'] ?? 0);
$jpgCleanData    = $body['jpgCleanData'] ?? '';
$jpgData         = $body['jpgData'] ?? ''; // legacy clients: already-rendered JPG
$jpgRenderMeta   = $body['jpgRenderMeta'] ?? [];
$svgData         = $body['svgData'] ?? '';
$svgOriginalName = trim($body['svgOriginalName'] ?? '');
$notes           = trim($body['notes'] ?? '');

if (!$jobOrderId) jsonErr('jobOrderId tidak valid');
if (!$jpgCleanData && !$jpgData) jsonErr('JPG wajib diisi');
if (!$svgData)    jsonErr('SVG wajib diisi');

// DB
try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    jsonErr('DB error', 500);
}
enforceInternetAccess($pdo, $payload);
designImageEnsureColumns($pdo);
$designWorkflow = new DesignWorkflowRepository($pdo);
$designWorkflow->ensureSchema();

$stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? AND status IN ('PROSES_DESAIN','REVIEW_DESAIN','SVG_TO_DXF')");
$stmt->execute([$jobOrderId]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Order tidak ditemukan atau status tidak sesuai (harus PROSES_DESAIN / SVG_TO_DXF)', 404);

$salesName = trim((string)($job['sales_name'] ?? ''));
$salesLabel = $salesName !== '' ? $salesName : '-';
$preferredSession = findWaSessionForSales($pdo, $salesName);
// Caption: jika sesi sales bukan anggota grup desain, hanya WA Utama yang boleh
// mengambil alih, bukan sesi sales lain yang tidak menangani nota ini.
$groupSessionCandidates = draftGroupSessionCandidates($preferredSession);

// Hitung revision number
$rStmt = $pdo->prepare("SELECT COUNT(*) FROM DesignSubmissions WHERE job_order_id = ? AND notes NOT LIKE 'REVISI:%'");
$rStmt->execute([$jobOrderId]);
$revNum = (int)$rStmt->fetchColumn() + 1;

$orderSlug  = preg_replace('/[^A-Za-z0-9\-]/', '-', $job['order_number']);
$subDir     = __DIR__ . '/designs/submissions';
if (!is_dir($subDir)) @mkdir($subDir, 0777, true);
$cleanDir   = $subDir . '/clean';
if (!is_dir($cleanDir)) @mkdir($cleanDir, 0777, true);

// Save JPG. New clients store only the clean image; legacy clients still save jpg_path.
$jpgPath = null;
$jpgCleanPath = null;
$jpgMetaJson = null;
if ($jpgCleanData && preg_match('/^data:image\/(\w+);base64,(.*)$/s', $jpgCleanData, $dm)) {
    $ext     = strtolower($dm[1]) === 'jpeg' ? 'jpg' : strtolower($dm[1]);
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) $ext = 'jpg';
    $fname   = $orderSlug . '-rev' . $revNum . '-clean.' . $ext;
    $fpath   = $cleanDir . '/' . $fname;
    if (@file_put_contents($fpath, base64_decode($dm[2])) !== false) {
        @chmod($fpath, 0644);
        $jpgCleanPath = '/designs/submissions/clean/' . $fname;
        $jpgMetaJson = normalizeJpgRenderMeta($jpgRenderMeta);
    }
} elseif ($jpgCleanData) {
    jsonErr('Format JPG clean tidak valid (harus data URL base64)');
} elseif (preg_match('/^data:image\/(\w+);base64,(.*)$/s', $jpgData, $dm)) {
    $ext     = strtolower($dm[1]) === 'jpeg' ? 'jpg' : strtolower($dm[1]);
    $fname   = $orderSlug . '-rev' . $revNum . '.' . $ext;
    $fpath   = $subDir . '/' . $fname;
    if (@file_put_contents($fpath, base64_decode($dm[2])) !== false) {
        @chmod($fpath, 0644);
        $jpgPath = '/designs/submissions/' . $fname;
    }
} elseif (!empty($jpgData)) {
    jsonErr('Format JPG tidak valid (harus data URL base64)');
}
if (!$jpgCleanPath && !$jpgPath) jsonErr('Gagal menyimpan JPG', 500);

// Save SVG
$svgPath = null;
$svgContent = $svgData;
// SVG bisa berupa teks XML langsung atau base64 data URL
if (strpos($svgData, 'data:') === 0) {
    if (preg_match('/^data:[^;]+;base64,(.*)$/s', $svgData, $sm)) {
        $svgContent = base64_decode($sm[1]);
    }
}
// Keep the designer's filename hint, but always include revision to prevent
// later submissions with the same original SVG name from overwriting it.
if ($svgOriginalName) {
    $svgBase  = preg_replace('/\.svg$/i', '', basename($svgOriginalName));
    $svgBase  = preg_replace('/[^A-Za-z0-9_\-]/', '_', $svgBase);
    $svgBase  = trim($svgBase, '_-') ?: 'desain';
    $svgFname = $svgBase . '_' . $orderSlug . '-rev' . $revNum . '.svg';
} else {
    $svgFname = $orderSlug . '-rev' . $revNum . '.svg';
}
$svgFpath = $subDir . '/' . $svgFname;
if (@file_put_contents($svgFpath, $svgContent) !== false) {
    @chmod($svgFpath, 0644);
    $svgPath = '/designs/submissions/' . $svgFname;
}

// Caption notifikasi: submission dan antrean popup disahkan bersama agar desain baru tidak pernah terlewat.
try {
    $pdo->beginTransaction();
    $ins = $pdo->prepare(
        "INSERT INTO DesignSubmissions (job_order_id, designer_id, revision_num, jpg_path, jpg_clean_path, jpg_render_meta, svg_path, notes, wa_sent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)"
    );
    $ins->execute([$jobOrderId, $designerId, $revNum, $jpgPath, $jpgCleanPath, $jpgMetaJson, $svgPath, $notes]);
    $submissionId = (int)$pdo->lastInsertId();
    $noticeId = $designWorkflow->createSubmissionNotice(
        $submissionId,
        $jobOrderId,
        $salesName,
        (string)$job['status']
    );
    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    jsonErr('Gagal menyimpan desain dan notifikasi: ' . $error->getMessage(), 500);
}
// Note: foto_approved tidak di-update di sini — hanya saat status berubah ke SVG_TO_DXF (konsumen setujui)

if ($noticeId > 0) {
    notifySSE('design_submission_created', [
        'notice_id' => $noticeId,
        'submission_id' => $submissionId,
        'job_id' => $jobOrderId,
    ]);
}

// Send JPG + SVG to WA design group
// WA bot harus fetch via localhost — tidak bisa akses URL HTTPS publik
$BOT_LOCAL = 'http://127.0.0.1:3003';
$waSent = false;
if ($WA_GROUP_DESAIN && $WA_BOT_URL) {
    $sendSession = $preferredSession;
    // 1. JPG preview. Session dikunci ke WA pemilik sales; kalau offline, antrikan.
    // Jangan fallback ke sales lain karena nama pengirim di grup jadi salah.
    $previewSub = [
        'id' => $submissionId,
        'jpg_path' => $jpgPath,
        'jpg_clean_path' => $jpgCleanPath,
        'jpg_render_meta' => $jpgMetaJson,
    ];
    $jpgUrl = designImageUrl($previewSub, $BOT_LOCAL);
    if ($jpgUrl) {
        $label = $revNum === 1 ? 'Desain Awal' : 'Revisi ke-' . ($revNum - 1);
        $caption = "🎨 *{$label} — {$job['order_number']}*\n👤 {$job['customer_name']}\nSales: {$salesLabel}";
        if ($notes) $caption .= "\n📝 {$notes}";
        $r = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
            'number'   => $WA_GROUP_DESAIN,
            'mediaUrl' => $jpgUrl,
            'caption'  => $caption,
            '_session_candidates' => $groupSessionCandidates,
        ], 'Submit desain ' . $job['order_number'], $preferredSession);
        if (!empty($r['session'])) $sendSession = $r['session'];
        $waSent = ($r['ok'] ?? false) || ($r['buffered'] ?? false);
    }
    // 2. SVG file (dokumen) — kirim sebagai file, bukan gambar
    if ($svgPath) {
        $svgUrl = $BOT_LOCAL . $svgPath;
        sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
            'number'         => $WA_GROUP_DESAIN,
            'mediaUrl'       => $svgUrl,
            'filename'       => $svgFname,
            'sendAsDocument' => true,
            'caption'        => "{$job['customer_name']} - {$job['order_number']}\nSales: {$salesLabel}",
            '_session_candidates' => draftGroupSessionCandidates($sendSession ?: $preferredSession),
        ], 'SVG file ' . $job['order_number'], $sendSession);
    }
    if ($waSent) {
        $pdo->prepare("UPDATE DesignSubmissions SET wa_sent=1 WHERE id=?")->execute([$submissionId]);
    }
}

jsonOk([
    'submissionId' => $submissionId,
    'revisionNum' => $revNum,
    'wa_sent' => $waSent,
    'no_wm_available' => (bool)$jpgCleanPath,
    'preferred_wa_session' => $preferredSession,
]);
