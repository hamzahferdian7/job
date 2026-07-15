<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/design-image-lib.php';
/**
 * Kirim desain final ke grup produksi (SVG + instruksi)
 * POST /kirim-produksi.php
 * Auth: Bearer <admin JWT>
 * Body: { submissionId }
 * Returns: { success }
 */


$waConfig        = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$WA_GROUP_PRODUKSI = $waConfig['grup_produksi'] ?? '';
$WA_API_KEY        = $waConfig['wa_api_key']    ?? '';
$WA_BOT_URL        = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
$SEND_SVG_TO_PRODUCTION = array_key_exists('send_svg_to_production', $waConfig)
    ? filter_var($waConfig['send_svg_to_production'], FILTER_VALIDATE_BOOLEAN)
    : true;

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
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['body' => $resp, 'code' => $code];
}
function curlPut($url, $data, $headers = []) {
    $ch = curl_init($url);
    $body = json_encode($data);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json', 'Content-Length: '.strlen($body)], $headers),
        CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['body' => $resp, 'code' => $code];
}
function fmtDate($d) {
    if (!$d) return '-';
    $months = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
    $t = strtotime($d);
    return date('d', $t).' '.$months[(int)date('n',$t)-1].' '.date('Y',$t);
}
function fmtNum($n) { return rtrim(rtrim(number_format((float)$n,2,'.',''  ),'0'),'.'); }
function formatFiberDataPath(?string $path): string {
    $path = str_replace('\\', '/', trim((string)$path));
    if ($path === '') return '-';
    $fiberPrefix = rtrim(str_replace('\\', '/', FIBER_BASE), '/');
    if ($path === $fiberPrefix || strpos($path, $fiberPrefix . '/') === 0) {
        return 'FiberData:' . substr($path, strlen($fiberPrefix));
    }
    $needle = '/fiber/';
    $pos = strpos($path, $needle);
    if ($pos !== false) {
        return 'FiberData:/' . substr($path, $pos + strlen($needle));
    }
    return $path;
}
function stripProductionSalesFooter(string $text): string {
    $text = preg_replace('/\R?_Sales:\s*[^_\r\n]*_\s*/iu', "\n", $text);
    $text = preg_replace('/\R?Sales:\s*[^\r\n]*\s*/iu', "\n", $text);
    return trim(preg_replace("/\n{3,}/", "\n\n", $text));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);
$rawToken = $m[1];

if (empty($WA_GROUP_PRODUKSI)) jsonErr('ID Grup WA Produksi belum diisi di Pengaturan → WhatsApp');

$body         = json_decode(file_get_contents('php://input'), true);
$submissionId = (int)($body['submissionId'] ?? 0);
if (!$submissionId) jsonErr('submissionId tidak valid');

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    jsonErr('DB error', 500);
}
enforceInternetAccess($pdo, $payload);
designImageEnsureColumns($pdo);

// Fetch submission + job
$stmt = $pdo->prepare(
    "SELECT ds.*, jo.order_number, jo.customer_name, jo.customer_address,
            jo.material_type, jo.bahan_dari, jo.ukuran_items AS prod_ukuran_items, jo.deadline, jo.notes AS order_notes,
            jo.sales_name,
            jo.customer_phone,
            jo.catatan_produksi, jo.ukuran_items, jo.id AS job_id, jo.status
     FROM DesignSubmissions ds
     JOIN JobDetails jo ON jo.id = ds.job_order_id
     WHERE ds.id = ?"
);
$stmt->execute([$submissionId]);
$sub = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$sub) jsonErr('Submission tidak ditemukan', 404);

// ─── LOOKUP SALES WA SESSION ─────────────────────────────────────────────
$salesName = trim((string)($sub['sales_name'] ?? ''));
$preferredSession = findWaSessionForSales($pdo, $salesName);

// ─── PREPARE SVG STORAGE INFO ─────────────────────────────────────────────
$svgFile = '';
$svgLocal = '';
$destSvg = '';
$svgStored = false;
$svgRecorded = false;
if (!empty($sub['svg_path'])) {
    $svgFile = ($sub['order_number'] ?: 'desain') . '.svg';
    $svgLocal = JOB_ROOT . $sub['svg_path'];

    try {
        $ffRow = $pdo->prepare("SELECT folder_path FROM FiberFolders WHERE job_id = ?");
        $ffRow->execute([$sub['job_id']]);
        $fiberFolder = $ffRow->fetchColumn();
        if (!$fiberFolder || !is_dir($fiberFolder)) {
            $fiberFolder = createFiberFolder(
                $pdo,
                (int)$sub['job_id'],
                $salesName ?: 'produksi',
                $sub['customer_name'] ?? '',
                $sub['customer_address'] ?? '',
                $sub['customer_phone'] ?? ''
            );
        }
        if ($fiberFolder && is_dir($fiberFolder)) {
            $destSvg = rtrim($fiberFolder, '/') . '/' . $svgFile;
        }
    } catch (Exception $e) { /* non-fatal */ }

    if ($svgLocal && file_exists($svgLocal)) {
        if ($destSvg) {
            try {
                if (copy($svgLocal, $destSvg)) {
                    @chmod($destSvg, 0666);
                    $svgStored = true;
                }
            } catch (Exception $e) { /* non-fatal */ }
        }

        // Append path SVG ke JSON array (simpan semua revisi)
        try {
            $svgStmt = $pdo->prepare("SELECT file_svg FROM JobDetails WHERE id=?");
            $svgStmt->execute([$sub['job_id']]);
            $existing = $svgStmt->fetchColumn();
            $svgArr   = json_decode($existing ?: '[]', true);
            if (!is_array($svgArr)) $svgArr = $existing ? [['path'=>$existing,'rev'=>0,'at'=>date('Y-m-d H:i:s')]] : [];
            $paths = array_map(fn($x) => is_array($x) ? (string)($x['path'] ?? '') : (string)$x, $svgArr);
            if (!in_array($sub['svg_path'], $paths, true)) {
                $svgArr[] = ['path' => $sub['svg_path'], 'rev' => count($svgArr), 'at' => date('Y-m-d H:i:s')];
                $pdo->prepare("UPDATE JobDetails SET file_svg=?, updatedAt=NOW() WHERE id=?")
                    ->execute([json_encode($svgArr), $sub['job_id']]);
            }
            $svgRecorded = true;
        } catch (Exception $e) { /* non-fatal */ }
    }
}

$sizeData = json_decode($sub['ukuran_items'] ?? '{}', true) ?: [];
$items    = $sizeData['items'] ?? [];
$prodSizeData = json_decode($sub['prod_ukuran_items'] ?? '{}', true) ?: [];
$prodFirstItem = $prodSizeData['items'][0] ?? [];
$firstTebal  = isset($prodFirstItem['tebal']) && $prodFirstItem['tebal'] > 0
               ? rtrim(rtrim(number_format((float)$prodFirstItem['tebal'], 2, '.', ''), '0'), '.') . 'mm' : '';
$materialDesc = trim(($sub['material_type'] ?? '-') . ($firstTebal ? ' ' . $firstTebal : ''));

// ── Auto-deteksi item > 240cm ──────────────────────────────────────────────
$warnings = [];
foreach ($items as $idx => $item) {
    $no = $idx + 1;
    if (($item['panjang'] ?? 0) > 240) $warnings[] = "⚠️ Item {$no}: Panjang ".fmtNum($item['panjang'])."cm melebihi 240cm";
    if (($item['lebar']   ?? 0) > 240) $warnings[] = "⚠️ Item {$no}: Lebar ".fmtNum($item['lebar'])."cm melebihi 240cm";
}

// ── Build tabel ukuran (monospace) ─────────────────────────────────────────
$tH = ['No','P','T','Tbl','Qty'];
$tR = [];
foreach ($items as $i => $item) {
    $tR[] = [(string)($i+1), fmtNum($item['panjang']??0), fmtNum($item['lebar']??0), fmtNum($item['tebal']??0), (string)($item['qty']??1)];
}
$nc = count($tH); $cw = [];
for ($c=0;$c<$nc;$c++) {
    $cw[$c] = strlen($tH[$c]);
    foreach ($tR as $row) { $cw[$c] = max($cw[$c], strlen($row[$c])); }
}
$mkRow = function($cells) use ($nc,$cw) {
    $out='|'; for($c=0;$c<$nc;$c++) $out .= str_pad($cells[$c],$cw[$c]).'|'; return $out;
};
$totalW = array_sum($cw) + $nc + 1;
$tabelLines = ['```', $mkRow($tH), str_repeat('-',$totalW)];
foreach ($tR as $row) { $tabelLines[] = $mkRow($row); }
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

// ── Build variabel peringatan dan catatan ─────────────────────────────────
$peringatanLines = [];
if ($warnings) {
    $peringatanLines[] = '';
    foreach ($warnings as $w) { $peringatanLines[] = $w; }
    $peringatanLines[] = '_Perlu pemotongan/penyambungan material!_';
}
$peringatanStr = implode("\n", $peringatanLines);

$catatanParts = [];
if (!empty($sub['order_notes']))       $catatanParts[] = $sub['order_notes'];
if (!empty($sub['catatan_produksi']))  $catatanParts[] = '📌 _Catatan untuk Produksi:_ ' . $sub['catatan_produksi'];
$catatanStr = $catatanParts ? implode("\n", $catatanParts) : '-';

// ── Build pesan WA produksi (dari template) ────────────────────────────────
// Label bahan_dari
$bahanMap = ['perusahaan'=>'Dari Perusahaan','pelanggan'=>'Dari Pelanggan','campuran'=>'Campuran'];
$bahanLabel = $bahanMap[$sub['bahan_dari'] ?? ''] ?? 'Dari Perusahaan';

$salesLabel = $salesName !== '' ? $salesName : '-';
$svgInfoPath = $destSvg ?: $svgLocal;
$svgDisplayPath = formatFiberDataPath($svgInfoPath);
$svgLocationInfo = $svgFile
    ? "_Lokasi: {$svgDisplayPath}_"
    : '';
$svgNoWaBase = $destSvg
    ? '📎 _File SVG tidak dikirim via WhatsApp. Gunakan file di folder fiber._'
    : '📎 _File SVG tidak dikirim via WhatsApp. File belum tersalin ke folder fiber; gunakan SVG dari detail job._';
if ($svgFile && $SEND_SVG_TO_PRODUCTION) {
    $svgInfo = '📎 _File SVG terlampir. Konversi ke DXF lalu import ke sistem dashboard._';
} elseif ($svgFile) {
    $svgInfo = $svgNoWaBase . ($svgLocationInfo ? "\n\n{$svgLocationInfo}" : '');
} else {
    $svgInfo = '📎 _File SVG belum tersedia._';
}

$templateRaw = getRawMsgTemplate('instruksi_produksi');
$templateHasSales = strpos($templateRaw, '{nama_sales}') !== false;
$templateHasSvgInfo = strpos($templateRaw, '{svg_info}') !== false;

$textMsg = getMsgTemplate('instruksi_produksi', [
    'nomor_order'    => $sub['order_number'],
    'nama_pelanggan' => $sub['customer_name'],
    'alamat'         => $sub['customer_address'] ?: '-',
    'material'       => $materialDesc,
    'status_bahan'   => $bahanLabel,
    'deadline'       => $sub['deadline'] ? fmtDate($sub['deadline']) : '-',
    'detail_ukuran'  => implode("\n", $tabelLines),
    'peringatan'     => $peringatanStr,
    'catatan'        => $catatanStr,
    'nama_sales'     => $salesLabel,
    'svg_info'       => $svgInfo,
]);

if (!$SEND_SVG_TO_PRODUCTION && !$templateHasSvgInfo) {
    $textMsg = str_replace(
        [
            '📎 _File SVG terlampir. Konversi ke DXF lalu import ke sistem dashboard._',
            '_File SVG terlampir. Konversi ke DXF lalu import ke sistem dashboard._',
        ],
        $svgNoWaBase,
        $textMsg
    );
}
$textMsg = stripProductionSalesFooter($textMsg);

$footerLines = [];
if (!$SEND_SVG_TO_PRODUCTION && !$templateHasSvgInfo) $footerLines[] = $svgLocationInfo ?: $svgInfo;
if ($footerLines) {
    $textMsg .= "\n\n" . implode("\n", $footerLines);
}

	// ── Send text message to produksi group (kunci ke WA sales/admin pemilik) ──
	// Jangan fallback ke sales lain; jika WA pemilik tidak siap, simpan ke antrian.
	$r1 = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-message', [
	    'number'      => $WA_GROUP_PRODUKSI,
	    'message'     => $textMsg,
	    '_strict_session' => true,
	], 'Kirim ke produksi ' . ($sub['order_number'] ?? ''), $preferredSession);
// Jika gagal tapi sudah di-buffer → lanjut (jangan block status advance)
if (!$r1['ok'] && !($r1['buffered'] ?? false)) jsonErr('Gagal kirim pesan WA produksi: semua session offline', 502);
$sendSession = ($r1['session'] ?? '') ?: $preferredSession;

// ── Send JPG preview ke WA produksi ───────────────────────────────────────
$jpgSent = false;
$jpgUrl = designImageUrl($sub, 'http://127.0.0.1:3003');
if ($jpgUrl) {
	    $rJpg = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
	        'number'      => $WA_GROUP_PRODUKSI,
	        'mediaUrl'    => $jpgUrl,
	        'caption'     => '🖼️ Preview desain — ' . $sub['order_number'],
	        '_strict_session' => true,
	    ], 'JPG preview ' . ($sub['order_number'] ?? ''), $sendSession);
    $jpgSent = ($rJpg['ok'] ?? false) || ($rJpg['buffered'] ?? false);
}

// ── Send SVG as document ke WA ─────────────────────────────────────────────
$svgSent = false;
if ($SEND_SVG_TO_PRODUCTION && $sub['svg_path']) {
    $svgUrl  = 'http://127.0.0.1:3003' . $sub['svg_path'];
    $r2 = sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-media', [
        'number'         => $WA_GROUP_PRODUKSI,
        'mediaUrl'       => $svgUrl,
	        'caption'        => $sub['order_number'],
	        'filename'       => $svgFile,
	        'sendAsDocument' => true,
	        '_strict_session' => true,
	    ], 'SVG produksi ' . ($sub['order_number'] ?? ''), $sendSession);
    $svgSent = ($r2['ok'] ?? false) || ($r2['buffered'] ?? false);
}

// ── Set status → SVG_TO_DXF (tim produksi perlu konversi SVG→DXF) ──────
$statusNote = '';
$statusChanged = false;
try {
	$upd = $pdo->prepare("UPDATE JobDetails SET status='SVG_TO_DXF', updatedAt=NOW() WHERE id=? AND status='REVIEW_DESAIN'");
	$upd->execute([$sub['job_id']]);
	$approvedSourcePath = designImageSourcePath($sub);
	if ($approvedSourcePath) {
	    $pdo->prepare("UPDATE JobDetails SET foto_approved = ? WHERE id = ?")
	        ->execute([$approvedSourcePath, $sub['job_id']]);
	}
    if ($upd->rowCount() > 0) {
        $statusChanged = true;
        // Catat history perubahan status
        $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt) VALUES (?,?,?,?,?,NOW())")
            ->execute([$sub['job_id'], 'REVIEW_DESAIN', 'SVG_TO_DXF', $payload['name'] ?? $payload['username'] ?? 'system', 'Dikirim ke grup produksi']);
        notifySSE('job_changed', ['action' => 'status', 'id' => (int)$sub['job_id'], 'status' => 'SVG_TO_DXF']);
        syncToMitra($pdo, (int)$sub['job_id']);
    } else {
        $statusNote = ' ⚠️ Status tidak berubah (bukan REVIEW_DESAIN).';
    }
} catch (Exception $e) {
    $statusNote = ' ⚠️ Status gagal diperbarui, lakukan manual.';
}

jsonOk([
    'message'                => 'Berhasil dikirim ke grup produksi. Status → Convert SVG → DXF.' . $statusNote,
    'jpg_sent'               => $jpgSent,
    'svg_sent'               => $svgSent,
    'svg_skipped'            => (!$SEND_SVG_TO_PRODUCTION && !empty($sub['svg_path'])),
    'svg_stored'             => $svgStored,
    'svg_recorded'           => $svgRecorded,
    'wa_session'             => $r1['session'] ?? '',
    'preferred_wa_session'   => $preferredSession,
]);
