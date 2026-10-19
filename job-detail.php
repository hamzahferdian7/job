<?php
require_once __DIR__ . '/db.php';

/**
 * GET /job-detail.php?key=<public_key>
 *
 * Caption bisnis: halaman publik ini memberi pelanggan dan tim produksi ringkasan
 * order serta visual ukuran bentuk tanpa membuka data internal selain isi nota.
 */

$key = trim($_GET['key'] ?? '');
$notFound = '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tidak ditemukan</title></head><body style="font-family:sans-serif;text-align:center;padding:60px 20px"><h2>Order tidak ditemukan</h2><p style="color:#666;margin-top:8px">Link tidak valid atau sudah kedaluwarsa.</p></body></html>';

if (!$key || !preg_match('/^[a-z0-9]{7}$/', $key)) {
    http_response_code(404);
    echo $notFound;
    exit;
}

try {
    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE public_key = ? LIMIT 1");
    $stmt->execute([$key]);
    $j = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    http_response_code(500);
    echo 'Error';
    exit;
}

if (!$j) {
    http_response_code(404);
    echo $notFound;
    exit;
}

/** Caption troubleshooting: format array lama dan pembungkus `items` baru dibaca seragam. */
function parseSizeItems($payload) {
    $raw = json_decode((string)$payload, true);
    if (!is_array($raw)) return [];
    if (isset($raw['items']) && is_array($raw['items'])) return $raw['items'];
    return isset($raw[0]) ? $raw : [];
}

/** Caption keamanan: seluruh teks dari database wajib melewati encoder HTML tunggal. */
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Caption format: nominal, tanggal, dan desimal mengikuti kebiasaan baca pelanggan Indonesia. */
function fmtCurrency($value) {
    return 'Rp ' . number_format((float)$value, 0, ',', '.');
}

function fmtDate($date) {
    if (!$date) return '-';
    $timestamp = strtotime($date);
    return $timestamp ? date('d/m/Y', $timestamp) : '-';
}

function fmtNum($value) {
    return str_replace('.', ',', rtrim(rtrim(number_format((float)$value, 2, '.', ''), '0'), '.'));
}

/** Caption bisnis: alias lama dipertahankan agar nota sebelum fitur bentuk tetap terbaca. */
function publicItemType($item) {
    $type = strtolower(trim((string)($item['jenis'] ?? $item['type'] ?? $item['tipe_bentuk'] ?? '')));
    if (in_array($type, ['tangga', 'stair', 'stairs'], true)) return 'tangga';
    if (in_array($type, ['polygon', 'poligon', 'freeform'], true)) return 'polygon';
    $polygonPoints = $item['polygon_points'] ?? $item['polygonPoints'] ?? $item['points_polygon'] ?? [];
    if (is_array($polygonPoints) && count($polygonPoints) >= 3) return 'polygon';
    return 'kotak';
}

/** Caption kompatibilitas: kolom stair_details memulihkan tipe dan ukuran nota lama sebelum HTML dibentuk. */
function hydratePublicStairItems($items, $payload) {
    if (!is_array($items)) return [];
    $details = json_decode((string)$payload, true);
    $rows = is_array($details['rows'] ?? null) ? $details['rows'] : [];
    $validFields = ['ab', 'bc', 'cd', 'at', 'dt', 'da', 'dh', 'ch', 'ac', 'bd'];
    foreach ($rows as $fallbackIndex => $record) {
        if (!is_array($record)) continue;
        $index = isset($record['row_index']) && is_numeric($record['row_index']) ? (int)$record['row_index'] : $fallbackIndex;
        if (!isset($items[$index]) || !is_array($items[$index])) continue;
        $items[$index]['jenis'] = 'tangga';
        $items[$index]['arah_tangga'] = ($record['direction'] ?? '') === 'kiri' ? 'kiri' : 'kanan';
        $items[$index]['stair_measurement_method'] = ($record['measurement_method'] ?? '') === 'diagonal' ? 'diagonal' : 'dt';
        $dimensions = is_array($record['dimensions'] ?? null) ? $record['dimensions'] : [];
        foreach ($validFields as $field) {
            $items[$index]['stair_' . $field] = (float)($dimensions[$field] ?? 0) > 0 ? (float)$dimensions[$field] : '';
        }
        $links = is_array($record['links'] ?? null) ? $record['links'] : [];
        $items[$index]['stair_manual_fields'] = array_values(array_intersect((array)($record['manual_fields'] ?? []), $validFields));
        $items[$index]['stair_custom_fields'] = array_values(array_intersect((array)($record['custom_fields'] ?? []), ['cd', 'da', 'dh', 'ch']));
        $items[$index]['stair_link_ab_cd'] = (bool)($links['ab_cd'] ?? true);
        $items[$index]['stair_link_bc_da'] = (bool)($links['bc_da'] ?? true);
    }
    return $items;
}

/**
 * Caption keamanan: viewer hanya menerima field geometri dan catatan yang memang
 * ditampilkan; harga satuan serta metadata internal tidak disalin ke sumber publik.
 */
function publicShapeItem($item) {
    if (!is_array($item)) return [];
    $allowed = [
        'qty', 'jumlah', 'opsi', 'jenis', 'type', 'tipe_bentuk',
        'panjang', 'lebar', 'tinggi', 'tebal', 'catatan', 'notes', 'keterangan',
        'arah_tangga', 'arah', 'direction', 'stair_measurement_method', 'measurement_method',
        'stair_manual_fields', 'stair_custom_fields', 'stair_link_ab_cd', 'stair_link_bc_da',
        'polygon_points', 'polygonPoints', 'points_polygon', 'polygon_side_lengths',
        'polygonSideLengths', 'polygon_distance_constraints', 'polygonDistanceConstraints',
        'polygon_axis_constraints', 'polygonAxisConstraints',
        'dimensi_tangga', 'stair_dimensions',
    ];
    foreach (['ab', 'bc', 'cd', 'at', 'dt', 'da', 'dh', 'ch', 'ac', 'bd'] as $field) {
        $allowed[] = $field;
        $allowed[] = 'stair_' . $field;
    }
    $public = array_intersect_key($item, array_flip($allowed));
    $public['jenis'] = publicItemType($item);
    return $public;
}

/** Caption pembayaran: nama field lama dinormalisasi tanpa mengubah kontrak total nota. */
function normalizeExtraCharge($charge) {
    if (!is_array($charge)) $charge = [];
    $amountRaw = (string)($charge['amount'] ?? $charge['nominal'] ?? '0');
    return [
        'name' => trim((string)($charge['name'] ?? $charge['label'] ?? '')),
        'amount' => max(0, (float)preg_replace('/[^0-9]/', '', $amountRaw)),
        'note' => trim((string)($charge['note'] ?? $charge['notes'] ?? '')),
        'included' => array_key_exists('included', $charge) ? (bool)$charge['included'] : true,
    ];
}

$items = hydratePublicStairItems(parseSizeItems($j['ukuran_items'] ?? ''), $j['stair_details'] ?? '');
$publicItems = array_map('publicShapeItem', $items);
$total = (float)($j['total_price'] ?? 0);
$diskon = (float)($j['diskon'] ?? 0);
$dp = (float)($j['dp_amount'] ?? 0);
$grand = $total - $diskon;
$sisa = $grand - $dp;
$isPaid = (bool)($j['is_paid'] ?? false);

$statusLabels = [
    'DP_MASUK' => ['DP Masuk', '#3b82f6'],
    'PROSES_DESAIN' => ['Proses Desain', '#8b5cf6'],
    'REVIEW_DESAIN' => ['Review Desain', '#a855f7'],
    'SVG_TO_DXF' => ['Convert SVG → DXF', '#f59e0b'],
    'ANTRI_CUTTING' => ['Antri Cutting', '#6366f1'],
    'PROSES_CUTTING' => ['Proses Cutting', '#0ea5e9'],
    'FINISHING' => ['Finishing', '#14b8a6'],
    'QC' => ['Quality Control', '#f97316'],
    'SIAP_JEMPUT' => [(($j['delivery_method'] ?? 'PICKUP') === 'DELIVERY' ? 'Siap Diantar' : 'Siap Dijemput'), '#22c55e'],
    'DALAM_PENGANTARAN' => ['Dalam Pengantaran', '#0ea5e9'],
    'SELESAI' => ['Selesai', '#10b981'],
];
$status = $statusLabels[$j['status'] ?? ''] ?? [$j['status'] ?? '-', '#6b7280'];

$extraChargesRaw = json_decode($j['extra_charges'] ?? '[]', true);
$extraCharges = [];
if (is_array($extraChargesRaw)) {
    foreach ($extraChargesRaw as $charge) {
        $normalized = normalizeExtraCharge($charge);
        if ($normalized['name'] !== '' || $normalized['amount'] > 0) $extraCharges[] = $normalized;
    }
}

$itemSubtotal = 0;
$shapeCounts = ['tangga' => 0, 'polygon' => 0, 'kotak' => 0];
foreach ($items as $item) {
    $itemSubtotal += (float)($item['total'] ?? 0);
    $shapeCounts[publicItemType($item)]++;
}

$materialStr = e($j['material_type'] ?? '-');
if (!empty($items[0]['tebal']) && (float)$items[0]['tebal'] > 0) {
    $materialStr .= ' <span class="material-separator">/</span> ' . fmtNum($items[0]['tebal']) . ' mm';
}

/** Caption keamanan: flag HEX mencegah isi catatan menutup elemen script JSON. */
$shapePayload = json_encode([
    'items' => $publicItems,
    'stairDetails' => $j['stair_details'] ?? '',
    'materialSource' => $j['bahan_dari'] ?? 'perusahaan',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$vectorScriptVersion = file_exists(__DIR__ . '/assets/js/vector-design.js') ? (string)filemtime(__DIR__ . '/assets/js/vector-design.js') : '1';
$vectorStyleVersion = file_exists(__DIR__ . '/assets/css/vector-design.css') ? (string)filemtime(__DIR__ . '/assets/css/vector-design.css') : '1';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#0f172a">
<title>Detail Order <?= e($j['order_number']) ?></title>
<link rel="stylesheet" href="assets/css/vector-design.css?v=<?= e($vectorStyleVersion) ?>">
<style>
/* Caption UI: token warna tunggal menjaga halaman publik mudah disesuaikan dan ditelusuri. */
:root{
  --ink:#0f172a;--muted:#64748b;--line:#e2e8f0;--surface:#fff;--canvas:#f4f7fb;
  --brand:#0ea5e9;--brand-dark:#075985;--purple:#8b5cf6;--success:#16a34a;--warning:#f59e0b;
  --bg:#08111f;--bg2:#111c2f;--bg3:#25324a;--text:#f8fafc;--text2:#cbd5e1;--text3:#94a3b8;
  --accent:#2563eb;--cyan:#22d3ee;--green:#22c55e;--red:#ef4444;--yellow:#facc15;
}
*{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;min-height:100vh;background:var(--canvas);color:var(--ink);font-family:Inter,'Segoe UI',Arial,sans-serif;-webkit-font-smoothing:antialiased}
button{font:inherit}
.top-shell{position:relative;padding:22px 20px 98px;overflow:hidden;color:#fff;background:radial-gradient(circle at 78% 12%,rgba(14,165,233,.23),transparent 28%),radial-gradient(circle at 10% 120%,rgba(139,92,246,.20),transparent 34%),linear-gradient(135deg,#08111f 0%,#17243a 62%,#1e3a5f 100%)}
.top-shell::after{content:"";position:absolute;inset:auto -4% -58px;height:104px;border-radius:50% 50% 0 0/45% 45% 0 0;background:var(--canvas)}
.top-inner{position:relative;z-index:1;width:min(1080px,100%);margin:auto}
.brand-row{display:flex;align-items:center;justify-content:space-between;gap:20px}
.brand{display:flex;align-items:center;gap:13px;min-width:0}
.brand img{width:96px;height:48px;object-fit:contain;object-position:left center;border-radius:7px}
.brand-title{font-size:16px;font-weight:800;letter-spacing:.1px}
.brand-subtitle{margin-top:3px;color:#b9c8dc;font-size:11px}
.public-badge{display:inline-flex;align-items:center;gap:7px;padding:7px 11px;border:1px solid rgba(255,255,255,.15);border-radius:999px;background:rgba(255,255,255,.07);color:#dbeafe;font-size:11px;font-weight:700;white-space:nowrap}
.public-badge::before{content:"";width:7px;height:7px;border-radius:50%;background:#38bdf8;box-shadow:0 0 0 4px rgba(56,189,248,.14)}
.order-hero{display:flex;align-items:flex-end;justify-content:space-between;gap:28px;margin-top:36px}
.eyebrow{margin:0 0 8px;color:#7dd3fc;font-size:11px;font-weight:800;letter-spacing:1.2px;text-transform:uppercase}
.order-number{margin:0;font-size:clamp(26px,4vw,42px);line-height:1.05;letter-spacing:-1px}
.customer-name{margin:9px 0 0;color:#cbd5e1;font-size:15px}
.status-pill{display:inline-flex;align-items:center;gap:8px;padding:9px 14px;border:1px solid color-mix(in srgb,var(--status-color) 46%,transparent);border-radius:999px;background:color-mix(in srgb,var(--status-color) 16%,transparent);color:color-mix(in srgb,var(--status-color) 74%,white);font-size:12px;font-weight:800;white-space:nowrap}
.status-pill::before{content:"";width:8px;height:8px;border-radius:50%;background:var(--status-color);box-shadow:0 0 0 4px color-mix(in srgb,var(--status-color) 20%,transparent)}
.page{position:relative;z-index:2;width:min(1080px,calc(100% - 32px));margin:-68px auto 40px}
.panel{border:1px solid rgba(226,232,240,.9);border-radius:20px;background:rgba(255,255,255,.96);box-shadow:0 22px 55px rgba(15,23,42,.09)}
.overview{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));padding:8px}
.overview-item{position:relative;min-width:0;padding:18px 20px}
.overview-item:not(:last-child)::after{content:"";position:absolute;top:18px;right:0;bottom:18px;width:1px;background:var(--line)}
.overview-icon{display:grid;width:34px;height:34px;margin-bottom:12px;place-items:center;border-radius:10px;background:#eff6ff;color:#0284c7;font-size:17px}
.overview-label{color:#94a3b8;font-size:10px;font-weight:800;letter-spacing:.65px;text-transform:uppercase}
.overview-value{margin-top:4px;color:#1e293b;font-size:13px;font-weight:700;line-height:1.45;overflow-wrap:anywhere}
.material-separator{color:#cbd5e1;padding:0 2px}
.content-panel{margin-top:18px;padding:26px}
.section-head{display:flex;align-items:flex-start;justify-content:space-between;gap:20px;margin-bottom:18px}
.section-head h2{margin:0;font-size:19px;letter-spacing:-.25px}
.section-head p{margin:6px 0 0;color:var(--muted);font-size:12px;line-height:1.5}
.shape-summary{display:flex;justify-content:flex-end;flex-wrap:wrap;gap:7px}
.summary-chip{display:inline-flex;align-items:center;gap:6px;padding:6px 9px;border:1px solid var(--line);border-radius:999px;background:#f8fafc;color:#475569;font-size:10px;font-weight:800;white-space:nowrap}
.summary-chip i{width:7px;height:7px;border-radius:50%;background:#94a3b8}
.summary-chip.stair i{background:#06b6d4}.summary-chip.polygon i{background:#a855f7}
.item-list{display:grid;gap:14px}
.size-card{position:relative;overflow:hidden;border:1px solid var(--line);border-radius:16px;background:#fff;transition:transform .18s ease,box-shadow .18s ease,border-color .18s ease}
.size-card:hover{transform:translateY(-2px);box-shadow:0 15px 30px rgba(15,23,42,.08)}
.size-card::before{content:"";position:absolute;inset:0 auto 0 0;width:4px;background:#94a3b8}
.size-card.is-stair{border-color:#bae6fd}.size-card.is-stair::before{background:linear-gradient(#22d3ee,#0284c7)}
.size-card.is-polygon{border-color:#ddd6fe}.size-card.is-polygon::before{background:linear-gradient(#c084fc,#7c3aed)}
.item-topline{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:13px 16px 11px 20px;border-bottom:1px solid #eef2f7}
.item-identity{display:flex;align-items:center;gap:9px}
.item-number{color:#64748b;font-size:11px;font-weight:800;letter-spacing:.4px;text-transform:uppercase}
.kind-badge{display:inline-flex;align-items:center;padding:4px 8px;border-radius:999px;background:#f1f5f9;color:#475569;font-size:9px;font-weight:900;letter-spacing:.65px;text-transform:uppercase}
.kind-badge.stair{background:#ecfeff;color:#0e7490}.kind-badge.polygon{background:#f5f3ff;color:#7c3aed}
.item-qty{color:#475569;font-size:11px;font-weight:800}
.item-body{display:grid;grid-template-columns:minmax(300px,1.05fr) minmax(360px,1.25fr);min-height:236px}
.preview-column{display:grid;min-width:0;padding:16px;background:linear-gradient(145deg,#07111f,#111d30)}
.shape-preview{display:grid;min-height:200px;place-items:center;overflow:hidden;border:1px solid rgba(148,163,184,.15);border-radius:12px;background:radial-gradient(circle at 50% 30%,rgba(34,211,238,.07),transparent 55%),#08111f;color:var(--cyan)}
.shape-preview .stair-design-svg,.shape-preview .polygon-design-svg{display:block;width:100%;height:auto;max-height:240px}
.shape-preview .polygon-design-svg{min-height:190px}
.preview-loading{display:grid;gap:9px;place-items:center;color:#94a3b8;font-size:11px;text-align:center}
.preview-loading::before{content:"";width:28px;height:28px;border:2px solid rgba(148,163,184,.24);border-top-color:#22d3ee;border-radius:50%;animation:spin .8s linear infinite}
@keyframes spin{to{transform:rotate(360deg)}}
.rect-preview{display:grid;min-height:200px;place-items:center;overflow:hidden;border:1px solid rgba(148,163,184,.15);border-radius:12px;background:radial-gradient(circle at 50% 30%,rgba(56,189,248,.07),transparent 55%),#08111f;color:#cbd5e1}
.rect-diagram{position:relative;width:min(70%,260px);aspect-ratio:1.9/1;border:2px solid #22d3ee;background:rgba(34,211,238,.08);box-shadow:0 0 24px rgba(34,211,238,.08)}
.rect-diagram::before,.rect-diagram::after{position:absolute;color:#f87171;font-size:10px;font-weight:800;white-space:nowrap}
.rect-diagram::before{content:attr(data-length);top:-25px;left:50%;transform:translateX(-50%)}
.rect-diagram::after{content:attr(data-height);top:50%;right:-52px;transform:translateY(-50%) rotate(-90deg)}
.rect-name{position:absolute;inset:0;display:grid;place-items:center;color:#67e8f9;font-size:10px;font-weight:800;letter-spacing:.8px;text-transform:uppercase}
.item-details{display:flex;min-width:0;flex-direction:column;padding:20px}
.dimension-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
.dimension{padding:11px 12px;border:1px solid #edf1f6;border-radius:10px;background:#f8fafc}
.dimension span{display:block;color:#94a3b8;font-size:9px;font-weight:800;letter-spacing:.55px;text-transform:uppercase}
.dimension strong{display:block;margin-top:4px;color:#1e293b;font-size:14px}
.shape-live-summary{min-height:34px;margin-top:12px;padding:9px 11px;border-left:3px solid #22d3ee;border-radius:0 8px 8px 0;background:#ecfeff;color:#155e75;font-size:10px;font-weight:700;line-height:1.55}
.size-card.is-polygon .shape-live-summary{border-color:#a855f7;background:#f5f3ff;color:#6d28d9}
.item-note{margin-top:11px;padding:9px 11px;border-radius:8px;background:#fffbeb;color:#92400e;font-size:11px;line-height:1.5}
.item-actions{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:auto;padding-top:14px}
.detail-hint{color:#94a3b8;font-size:10px;line-height:1.4}
.detail-button{display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:9px 12px;border:0;border-radius:9px;background:#0f172a;color:#fff;font-size:11px;font-weight:800;cursor:pointer;transition:background .18s ease,transform .18s ease}
.detail-button:hover{background:#075985;transform:translateY(-1px)}
.detail-button svg{width:14px;height:14px}
.payment-layout{display:grid;grid-template-columns:minmax(0,1.25fr) minmax(280px,.75fr);gap:26px;align-items:start}
.pay-stack{display:grid;gap:2px}
.pay-row{display:flex;justify-content:space-between;gap:24px;padding:8px 0;border-bottom:1px dashed #e2e8f0;font-size:12px}
.pay-row .label{color:var(--muted)}.pay-row .value{color:#1e293b;font-weight:800;text-align:right}
.pay-row small{color:#94a3b8;line-height:1.45}.pay-row .info-only{color:#f59e0b}
.balance-card{padding:20px;border-radius:14px;color:#fff;background:radial-gradient(circle at 80% 0,rgba(56,189,248,.20),transparent 36%),linear-gradient(145deg,#0f172a,#1e293b)}
.balance-card.paid{background:linear-gradient(145deg,#14532d,#166534)}
.balance-label{color:#94a3b8;font-size:10px;font-weight:800;letter-spacing:.8px;text-transform:uppercase}.paid .balance-label{color:#bbf7d0}
.balance-value{margin-top:8px;color:#fbbf24;font-size:clamp(22px,4vw,30px);font-weight:900;letter-spacing:-.7px}.paid .balance-value{color:#dcfce7}
.balance-caption{margin-top:8px;color:#cbd5e1;font-size:10px;line-height:1.5}.paid .balance-caption{color:#bbf7d0}
.order-notes{margin-top:16px;padding:13px 15px;border:1px solid #fde68a;border-radius:10px;background:#fffbeb;color:#78350f;font-size:12px;line-height:1.6}
.footer{width:min(1080px,calc(100% - 32px));margin:0 auto;padding:4px 0 30px;color:#94a3b8;font-size:10px;text-align:center}

/* Caption UI: dialog memakai kanvas besar dan daftar angka terpisah agar bentuk rumit tetap terbaca. */
.shape-dialog{width:min(1120px,calc(100vw - 28px));max-width:none;max-height:calc(100dvh - 28px);padding:0;border:0;border-radius:20px;background:#fff;box-shadow:0 30px 90px rgba(2,6,23,.45);overflow:hidden}
.shape-dialog::backdrop{background:rgba(2,6,23,.74);backdrop-filter:blur(7px)}
.dialog-shell{display:flex;max-height:calc(100dvh - 28px);flex-direction:column}
.dialog-head{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:16px 18px;border-bottom:1px solid #e2e8f0;background:#fff}
.dialog-title{margin:0;font-size:17px}.dialog-subtitle{margin:4px 0 0;color:#64748b;font-size:10px}
.dialog-tools{display:flex;align-items:center;gap:7px}
.zoom-group{display:flex;align-items:center;border:1px solid #e2e8f0;border-radius:9px;overflow:hidden}
.zoom-group button,.dialog-close{display:grid;width:34px;height:34px;padding:0;place-items:center;border:0;background:#fff;color:#475569;font-weight:900;cursor:pointer}
.zoom-group button:hover,.dialog-close:hover{background:#f1f5f9;color:#0f172a}
.zoom-label{min-width:49px;color:#64748b;font-size:10px;font-weight:800;text-align:center}
.dialog-close{border:1px solid #e2e8f0;border-radius:9px;font-size:20px}
.dialog-content{display:grid;grid-template-columns:minmax(0,1.55fr) minmax(310px,.65fr);min-height:0;overflow:hidden}
.dialog-stage{min-height:420px;padding:18px;overflow:auto;background:radial-gradient(circle at 50% 26%,rgba(34,211,238,.08),transparent 45%),#07111f}
.dialog-preview{display:grid;min-width:620px;min-height:410px;place-items:center;color:#22d3ee;transition:width .18s ease}
.dialog-preview .stair-design-svg,.dialog-preview .polygon-design-svg{display:block;width:100%;height:auto;max-height:none}
.dialog-side{padding:20px;overflow:auto;background:#fff}
.dialog-side h3{margin:0 0 12px;font-size:13px}
.metric-section+.metric-section{margin-top:18px;padding-top:18px;border-top:1px solid #e2e8f0}
.metric-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.metric{padding:10px;border:1px solid #e8edf3;border-radius:9px;background:#f8fafc}
.metric span{display:block;color:#94a3b8;font-size:8px;font-weight:900;letter-spacing:.45px;text-transform:uppercase}.metric strong{display:block;margin-top:4px;color:#1e293b;font-size:12px;overflow-wrap:anywhere}
.metric.wide{grid-column:1/-1}
.legend-list{display:grid;gap:9px;margin:0;padding:0;list-style:none;color:#64748b;font-size:10px;line-height:1.45}
.legend-list li{display:flex;align-items:flex-start;gap:8px}.legend-line{flex:0 0 24px;height:0;margin-top:7px;border-top:2px solid #22d3ee}.legend-line.red{border-color:#ef4444;border-top-style:dashed}.legend-line.gold{border-color:#f59e0b}.legend-dot{flex:0 0 8px;height:8px;margin:4px 8px 0;border-radius:50%;background:#ef4444}
.dialog-error{padding:12px;border:1px solid #fecaca;border-radius:9px;background:#fef2f2;color:#b91c1c;font-size:11px;line-height:1.5}
.dialog-open{overflow:hidden}

/* Caption responsif: kartu beralih satu kolom sebelum angka dan preview terasa sempit. */
@media (max-width:820px){
  .top-shell{padding-inline:16px}.page{width:min(100% - 20px,1080px)}
  .overview{grid-template-columns:repeat(2,minmax(0,1fr))}.overview-item:nth-child(2)::after{display:none}.overview-item:nth-child(-n+2){border-bottom:1px solid var(--line)}
  .item-body{grid-template-columns:1fr}.preview-column{padding:12px}.shape-preview,.rect-preview{min-height:180px}.item-details{padding:16px}
  .payment-layout{grid-template-columns:1fr}.dialog-content{grid-template-columns:1fr;overflow:auto}.dialog-stage{min-height:360px}.dialog-side{overflow:visible}.dialog-preview{min-height:350px}
}
@media (max-width:560px){
  .top-shell{padding-top:15px;padding-bottom:82px}.brand img{width:72px;height:38px}.brand-title{font-size:14px}.brand-subtitle{font-size:9px}.public-badge{display:none}
  .order-hero{display:block;margin-top:28px}.order-number{font-size:26px}.customer-name{font-size:13px}.status-pill{margin-top:18px;padding:8px 12px}
  .page{margin-top:-52px}.overview-item{padding:14px}.overview-icon{width:30px;height:30px;margin-bottom:9px}.overview-value{font-size:12px}
  .content-panel{padding:18px 14px}.section-head{display:block}.shape-summary{justify-content:flex-start;margin-top:12px}
  .item-topline{padding-left:17px}.item-body{min-height:0}.shape-preview{overflow:hidden}.shape-preview .stair-design-svg,.shape-preview .polygon-design-svg{min-width:0;width:100%}
  .dimension-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.dimension{padding:9px}.dimension strong{font-size:12px}.item-actions{align-items:flex-end}.detail-hint{max-width:140px}
  .shape-dialog{width:100vw;max-height:100dvh;border-radius:0}.dialog-shell{max-height:100dvh}.dialog-head{padding:12px}.dialog-title{font-size:14px}.zoom-group{display:none}.dialog-content{display:block}.dialog-stage{min-height:330px;padding:10px}.dialog-preview{min-width:540px;min-height:320px}.dialog-side{padding:16px}.metric-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
  .payment-layout{gap:16px}.balance-card{padding:17px}.footer{padding-bottom:20px}
}
@media print{
  body{background:#fff}.top-shell{padding-bottom:70px;-webkit-print-color-adjust:exact;print-color-adjust:exact}.page{width:calc(100% - 24px);margin-top:-52px}.panel{box-shadow:none}.detail-button,.shape-dialog{display:none!important}.size-card{break-inside:avoid}.size-card:hover{transform:none;box-shadow:none}.footer{padding-bottom:0}
}
</style>
<!-- Caption tampilan: polish bersama menjaga halaman detail publik selaras tanpa mengubah data Nota. -->
<link rel="stylesheet" href="/assets/css/ui-polish.css?v=2.31.5">
<!-- Caption pointer: efek desktop dimuat bersama dan viewer desain tetap memakai kursor native. -->
<script src="/assets/js/pointer-cursor.js?v=2.31.5" defer></script>
</head>
<body>
<header class="top-shell">
  <div class="top-inner">
    <div class="brand-row">
      <div class="brand">
        <img src="https://lh3.googleusercontent.com/d/1DdwZMUnDLBb9i18te9QU7ol0aIOi-tMI" onerror="this.style.display='none'" alt="Logo Barokah CNC Madura">
        <div>
          <div class="brand-title ui-gradient-text">Barokah CNC Madura</div>
          <div class="brand-subtitle">Jasa Laser Cutting &amp; CNC Router</div>
        </div>
      </div>
      <div class="public-badge">Detail order terverifikasi</div>
    </div>
    <div class="order-hero">
      <div>
        <p class="eyebrow">Detail Job Order</p>
        <h1 class="order-number"><?= e($j['order_number']) ?></h1>
        <p class="customer-name"><?= e($j['customer_name']) ?></p>
      </div>
      <div class="status-pill" style="--status-color:<?= e($status[1]) ?>"><?= e($status[0]) ?></div>
    </div>
  </div>
</header>

<main class="page">
  <section class="panel overview" aria-label="Ringkasan order">
    <div class="overview-item">
      <div class="overview-icon" aria-hidden="true">⌁</div>
      <div class="overview-label">Pekerjaan</div>
      <div class="overview-value"><?= e($j['job_name'] ?: '-') ?></div>
    </div>
    <div class="overview-item">
      <div class="overview-icon" aria-hidden="true">◇</div>
      <div class="overview-label">Material</div>
      <div class="overview-value"><?= $materialStr ?></div>
    </div>
    <div class="overview-item">
      <div class="overview-icon" aria-hidden="true">◷</div>
      <div class="overview-label">Deadline</div>
      <div class="overview-value"><?= fmtDate($j['deadline']) ?></div>
    </div>
    <div class="overview-item">
      <div class="overview-icon" aria-hidden="true">▦</div>
      <div class="overview-label">Total Kuantitas</div>
      <div class="overview-value"><?= e(($j['qty_total'] ?? 0) ?: (($j['qty'] ?? 0) ?: '-')) ?> pcs</div>
    </div>
  </section>

  <?php if (!empty($items)): ?>
  <section class="panel content-panel" aria-labelledby="sizeTitle">
    <div class="section-head">
      <div>
        <h2 id="sizeTitle">Detail ukuran &amp; bentuk</h2>
        <p>Ukuran dalam sentimeter. Tekan detail bentuk untuk membuka gambar kerja lebih besar.</p>
      </div>
      <div class="shape-summary" aria-label="Ringkasan jenis bentuk">
        <span class="summary-chip"><i></i><?= count($items) ?> baris</span>
        <?php if ($shapeCounts['tangga'] > 0): ?><span class="summary-chip stair"><i></i><?= $shapeCounts['tangga'] ?> tangga</span><?php endif; ?>
        <?php if ($shapeCounts['polygon'] > 0): ?><span class="summary-chip polygon"><i></i><?= $shapeCounts['polygon'] ?> poligon</span><?php endif; ?>
      </div>
    </div>

    <div class="item-list">
      <?php foreach ($items as $index => $item):
        $type = publicItemType($item);
        $typeLabel = $type === 'tangga' ? 'Tangga' : ($type === 'polygon' ? 'Poligon' : 'Persegi');
        $note = trim((string)($item['catatan'] ?? $item['notes'] ?? $item['keterangan'] ?? ''));
        $length = (float)($item['panjang'] ?? 0);
        $height = (float)($item['lebar'] ?? $item['tinggi'] ?? 0);
        $thickness = (float)($item['tebal'] ?? 0);
        $qty = max(1, (int)($item['qty'] ?? $item['jumlah'] ?? 1));
        $direction = strtolower((string)($item['arah_tangga'] ?? $item['arah'] ?? 'kanan')) === 'kiri' ? 'Naik ke kiri' : 'Naik ke kanan';
        $method = strtolower((string)($item['stair_measurement_method'] ?? $item['measurement_method'] ?? 'dt')) === 'diagonal' ? 'Diagonal silang' : 'Titik bantu DT';
        $polygonPoints = $item['polygon_points'] ?? $item['polygonPoints'] ?? $item['points_polygon'] ?? [];
        $pointCount = is_array($polygonPoints) ? count($polygonPoints) : 0;
      ?>
      <article class="size-card<?= $type === 'tangga' ? ' is-stair' : ($type === 'polygon' ? ' is-polygon' : '') ?>" data-public-item="<?= $index ?>">
        <div class="item-topline">
          <div class="item-identity">
            <span class="item-number">Item <?= str_pad((string)($index + 1), 2, '0', STR_PAD_LEFT) ?></span>
            <span class="kind-badge<?= $type === 'tangga' ? ' stair' : ($type === 'polygon' ? ' polygon' : '') ?>"><?= $typeLabel ?></span>
          </div>
          <span class="item-qty">Qty <?= $qty ?> pcs</span>
        </div>
        <div class="item-body">
          <div class="preview-column">
            <?php if ($type === 'kotak'): ?>
              <div class="rect-preview" role="img" aria-label="Bentuk persegi ukuran <?= fmtNum($length) ?> kali <?= fmtNum($height) ?> sentimeter">
                <div class="rect-diagram" data-length="<?= fmtNum($length) ?> cm" data-height="<?= fmtNum($height) ?> cm"><span class="rect-name">Bidang potong</span></div>
              </div>
            <?php else: ?>
              <div class="shape-preview" data-shape-preview="<?= $index ?>">
                <span class="preview-loading">Menyiapkan visual <?= strtolower($typeLabel) ?></span>
              </div>
            <?php endif; ?>
          </div>
          <div class="item-details">
            <div class="dimension-grid">
              <div class="dimension"><span><?= $type === 'kotak' ? 'Panjang' : 'Kebutuhan bahan' ?></span><strong><?= $length > 0 ? fmtNum($length) . ' cm' : '-' ?></strong></div>
              <div class="dimension"><span>Tinggi</span><strong><?= $height > 0 ? fmtNum($height) . ' cm' : '-' ?></strong></div>
              <div class="dimension"><span>Tebal</span><strong><?= $thickness > 0 ? fmtNum($thickness) . ' mm' : '-' ?></strong></div>
              <div class="dimension"><span><?= $type === 'tangga' ? 'Arah profil' : ($type === 'polygon' ? 'Jumlah titik' : 'Jumlah') ?></span><strong><?= $type === 'tangga' ? e($direction) : ($type === 'polygon' ? ($pointCount > 0 ? $pointCount . ' titik' : '-') : $qty . ' pcs') ?></strong></div>
            </div>
            <?php if ($type !== 'kotak'): ?>
              <div class="shape-live-summary" data-shape-summary="<?= $index ?>"><?= $type === 'tangga' ? e($method) . ' · memuat ukuran profil A–B–C–D' : 'Ukuran sisi, titik, luas, dan keliling akan ditampilkan pada detail.' ?></div>
            <?php endif; ?>
            <?php if ($note !== ''): ?><div class="item-note"><strong>Catatan item:</strong> <?= e($note) ?></div><?php endif; ?>
            <div class="item-actions">
              <span class="detail-hint"><?= $type === 'kotak' ? 'Bentuk potong persegi standar' : 'Kode titik dan semua ukuran tersedia' ?></span>
              <?php if ($type !== 'kotak'): ?>
                <button class="detail-button" type="button" onclick="openShapeDetail(<?= $index ?>)">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.5"/></svg>
                  Lihat detail bentuk
                </button>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <section class="panel content-panel" aria-labelledby="paymentTitle">
    <div class="section-head">
      <div><h2 id="paymentTitle">Ringkasan pembayaran</h2><p>Nominal mengikuti catatan pembayaran pada job order.</p></div>
    </div>
    <div class="payment-layout">
      <div class="pay-stack">
        <?php if (!empty($extraCharges)): ?>
          <div class="pay-row"><span class="label">Subtotal ukuran</span><span class="value"><?= fmtCurrency($itemSubtotal) ?></span></div>
          <?php foreach ($extraCharges as $charge): ?>
          <div class="pay-row">
            <span class="label"><?= e($charge['name'] ?: 'Biaya tambahan') ?><?= $charge['note'] !== '' ? '<br><small>' . e($charge['note']) . '</small>' : '' ?><?= !$charge['included'] ? '<br><small class="info-only">Info saja</small>' : '' ?></span>
            <span class="value"><?= $charge['included'] ? fmtCurrency($charge['amount']) : '-' ?></span>
          </div>
          <?php endforeach; ?>
        <?php endif; ?>
        <div class="pay-row"><span class="label">Total harga</span><span class="value"><?= fmtCurrency($total) ?></span></div>
        <?php if ($diskon > 0): ?><div class="pay-row"><span class="label" style="color:#16a34a">Diskon</span><span class="value" style="color:#16a34a">− <?= fmtCurrency($diskon) ?></span></div><?php endif; ?>
        <div class="pay-row"><span class="label">Pembayaran masuk (DP)</span><span class="value"><?= fmtCurrency($dp) ?></span></div>
      </div>
      <div class="balance-card<?= $isPaid ? ' paid' : '' ?>">
        <div class="balance-label"><?= $isPaid ? 'Status pembayaran' : 'Sisa pembayaran' ?></div>
        <div class="balance-value"><?= $isPaid ? 'LUNAS' : fmtCurrency($sisa > 0 ? $sisa : 0) ?></div>
        <div class="balance-caption"><?= $isPaid ? 'Pembayaran order ini sudah tercatat lunas.' : 'Hubungi admin bila ada pembayaran yang belum tercatat.' ?></div>
      </div>
    </div>
    <?php if (!empty($j['notes'])): ?><div class="order-notes"><strong>Catatan order:</strong> <?= e($j['notes']) ?></div><?php endif; ?>
  </section>
</main>

<footer class="footer">Barokah CNC Madura — Jln. Gilih, Dusun Bates, Desa Bulay, Galis, Pamekasan</footer>

<!-- Caption UI: dialog tunggal dipakai ulang agar halaman tetap ringan walau item bentuk banyak. -->
<dialog class="shape-dialog" id="shapeDetailDialog" aria-labelledby="shapeDialogTitle">
  <div class="dialog-shell">
    <header class="dialog-head">
      <div>
        <h2 class="dialog-title" id="shapeDialogTitle">Detail bentuk</h2>
        <p class="dialog-subtitle" id="shapeDialogSubtitle">Ukuran dalam sentimeter</p>
      </div>
      <div class="dialog-tools">
        <div class="zoom-group" aria-label="Kontrol pembesaran">
          <button type="button" onclick="changeShapeZoom(-.15)" aria-label="Perkecil">−</button>
          <span class="zoom-label" id="shapeZoomLabel">100%</span>
          <button type="button" onclick="changeShapeZoom(.15)" aria-label="Perbesar">+</button>
        </div>
        <button class="dialog-close" type="button" onclick="closeShapeDetail()" aria-label="Tutup detail">×</button>
      </div>
    </header>
    <div class="dialog-content">
      <div class="dialog-stage"><div class="dialog-preview" id="shapeDialogPreview"></div></div>
      <aside class="dialog-side" id="shapeDialogMetrics"></aside>
    </div>
  </div>
</dialog>

<script type="application/json" id="publicShapeData"><?= $shapePayload ?: '{}' ?></script>
<script src="assets/js/vector-design.js?v=<?= e($vectorScriptVersion) ?>"></script>
<script>
/** Caption UI: semua visual publik berasal dari payload geometri yang sudah disaring server. */
const publicShapeState = (() => {
  try {
    return JSON.parse(document.getElementById('publicShapeData')?.textContent || '{}');
  } catch (error) {
    return { items: [], stairDetails: '', materialSource: 'perusahaan' };
  }
})();
const publicShapeItems = Array.isArray(publicShapeState.items) ? publicShapeState.items : [];
let publicShapeZoom = 1;

/** Caption UI: format angka konsisten dengan nota Indonesia dan membatasi desimal visual. */
function publicShapeNumber(value, suffix = '', maximumFractionDigits = 1) {
  const numeric = Number(value || 0);
  if (!Number.isFinite(numeric) || numeric <= 0) return '-';
  return `${new Intl.NumberFormat('id-ID', { maximumFractionDigits }).format(numeric)}${suffix}`;
}

/** Caption kompatibilitas: alias jenis bentuk di browser sama dengan resolver PHP. */
function publicShapeType(item) {
  const raw = String(item?.jenis || item?.type || item?.tipe_bentuk || '').toLowerCase();
  if (['tangga', 'stair', 'stairs'].includes(raw)) return 'tangga';
  if (['polygon', 'poligon', 'freeform'].includes(raw)) return 'polygon';
  return 'kotak';
}

/** Caption UI: pembuat metrik tunggal menjaga panel Tangga dan Poligon konsisten. */
function publicMetric(label, value, wide = false) {
  return `<div class="metric${wide ? ' wide' : ''}"><span>${label}</span><strong>${value}</strong></div>`;
}

/** Caption troubleshooting: kegagalan mesin vektor ditampilkan per kartu tanpa merusak order lain. */
function renderPublicShapePreviews() {
  if (!window.VectorDesign) {
    document.querySelectorAll('[data-shape-preview]').forEach(node => {
      node.innerHTML = '<div class="dialog-error">Visual belum dapat dimuat. Muat ulang halaman atau hubungi admin.</div>';
    });
    return;
  }
  VectorDesign.hydrateStairDetails(publicShapeItems, publicShapeState.stairDetails || '');
  document.querySelectorAll('[data-shape-preview]').forEach(node => {
    const index = Number(node.dataset.shapePreview);
    const item = publicShapeItems[index] || {};
    const type = publicShapeType(item);
    try {
      if (type === 'tangga') {
        const profile = VectorDesign.stairProfileMetrics(item);
        const billing = VectorDesign.stairBillingMetrics(item, publicShapeState.materialSource || 'perusahaan', profile);
        node.innerHTML = VectorDesign.stairPreviewSvg(item, { materialSource: publicShapeState.materialSource || 'perusahaan' });
        const summary = document.querySelector(`[data-shape-summary="${index}"]`);
        if (summary) summary.textContent = profile.valid
          ? `${billing.label} ${publicShapeNumber(billing.widthCm)} × ${publicShapeNumber(billing.heightCm)} cm · ${item.arah_tangga === 'kiri' ? 'naik ke kiri' : 'naik ke kanan'}`
          : (profile.errors?.[0] || 'Detail profil tangga belum lengkap.');
      } else if (type === 'polygon') {
        const metrics = VectorDesign.polygonMetrics(item);
        node.innerHTML = VectorDesign.polygonPreviewSvg(item);
        const summary = document.querySelector(`[data-shape-summary="${index}"]`);
        if (summary) summary.textContent = metrics.valid
          ? `${metrics.rawPointsCm.length} titik · keliling ${publicShapeNumber(metrics.perimeterCm, ' cm')} · luas ${publicShapeNumber(metrics.areaCm2 / 10000, ' m²')}`
          : (metrics.errors?.[0] || 'Detail poligon belum lengkap.');
      }
    } catch (error) {
      node.innerHTML = '<div class="dialog-error">Visual bentuk gagal dibuat. Angka ukuran tetap tersedia pada detail order.</div>';
    }
  });
}

/** Caption bisnis: panel Tangga memisahkan ukuran lapangan, ukuran hitung, dan kebutuhan bahan. */
function publicStairMetrics(item) {
  const profile = VectorDesign.stairProfileMetrics(item);
  if (!profile.valid) {
    return `<div class="metric-section"><h3>Validasi bentuk</h3><div class="dialog-error">${profile.errors?.[0] || 'Ukuran profil tangga belum lengkap.'}</div></div>`;
  }
  const billing = VectorDesign.stairBillingMetrics(item, publicShapeState.materialSource || 'perusahaan', profile);
  const method = VectorDesign.stairMeasurementMethod(item) === 'diagonal' ? 'Diagonal silang' : 'Titik bantu DT';
  const direction = item.arah_tangga === 'kiri' ? 'Naik ke kiri' : 'Naik ke kanan';
  const fields = VectorDesign.stairMeasurementMethod(item) === 'diagonal'
    ? ['ab', 'bc', 'cd', 'da', 'ac', 'bd', 'at', 'dt', 'ch', 'dh']
    : ['ab', 'at', 'bc', 'cd', 'dt', 'da', 'ac', 'bd', 'ch', 'dh'];
  const dimensions = fields.filter(field => Number(profile[`${field}Cm`] || 0) > 0).map(field => (
    publicMetric(VectorDesign.stairFieldLabel(field), publicShapeNumber(profile[`${field}Cm`], ' cm'))
  )).join('');
  return `<div class="metric-section"><h3>Ringkasan bentuk</h3><div class="metric-grid">${publicMetric('Metode ukur', method, true)}${publicMetric('Arah profil', direction)}${publicMetric('Qty', `${Number(item.qty || 1)} pcs`)}${publicMetric(billing.label, `${publicShapeNumber(billing.widthCm)} × ${publicShapeNumber(billing.heightCm)} cm`, true)}</div></div><div class="metric-section"><h3>Ukuran profil</h3><div class="metric-grid">${dimensions}</div></div>${publicLegend()}`;
}

/** Caption bisnis: panel Poligon menamai ruas sesuai titik agar mudah dicocokkan dengan pengukuran lapangan. */
function publicPolygonMetrics(item) {
  const metrics = VectorDesign.polygonMetrics(item);
  if (!metrics.valid) {
    return `<div class="metric-section"><h3>Validasi bentuk</h3><div class="dialog-error">${metrics.errors?.[0] || 'Ukuran poligon belum lengkap.'}</div></div>`;
  }
  const sideMetrics = metrics.sideLengthsCm.map((length, index) => {
    const next = (index + 1) % metrics.rawPointsCm.length;
    const label = `${VectorDesign.polygonPointLabel(index)}${VectorDesign.polygonPointLabel(next)}`;
    return publicMetric(`Sisi ${label}`, publicShapeNumber(length, ' cm'));
  }).join('');
  const diagonalMetrics = metrics.distanceConstraintsCm.map(constraint => {
    const label = `${VectorDesign.polygonPointLabel(constraint.from)}${VectorDesign.polygonPointLabel(constraint.to)}`;
    return publicMetric(`Jarak ${label}`, publicShapeNumber(constraint.length, ' cm'));
  }).join('');
  return `<div class="metric-section"><h3>Ringkasan bentuk</h3><div class="metric-grid">${publicMetric('Jumlah titik', `${metrics.rawPointsCm.length} titik`)}${publicMetric('Qty', `${Number(item.qty || 1)} pcs`)}${publicMetric('Kebutuhan bahan', `${publicShapeNumber(metrics.widthCm)} × ${publicShapeNumber(metrics.heightCm)} cm`, true)}${publicMetric('Keliling', publicShapeNumber(metrics.perimeterCm, ' cm'))}${publicMetric('Luas bidang', publicShapeNumber(metrics.areaCm2 / 10000, ' m²', 3))}</div></div><div class="metric-section"><h3>Ukuran setiap sisi</h3><div class="metric-grid">${sideMetrics}${diagonalMetrics}</div></div>${publicLegend()}`;
}

function publicLegend() {
  return '<div class="metric-section"><h3>Panduan gambar</h3><ul class="legend-list"><li><span class="legend-line"></span><span>Garis biru adalah bentuk atau jalur potong.</span></li><li><span class="legend-dot"></span><span>Huruf merah adalah kode titik pengukuran.</span></li><li><span class="legend-line red"></span><span>Kotak putus-putus merah adalah kebutuhan bahan.</span></li><li><span class="legend-line gold"></span><span>Garis emas adalah sisi atau diagonal yang dikunci.</span></li></ul></div>';
}

/** Caption UI: viewer besar memakai dialog native agar tombol Escape dan fokus keyboard tetap benar. */
function openShapeDetail(index) {
  if (!window.VectorDesign) return;
  const item = publicShapeItems[Number(index)] || {};
  const type = publicShapeType(item);
  if (type === 'kotak') return;
  const dialog = document.getElementById('shapeDetailDialog');
  const preview = document.getElementById('shapeDialogPreview');
  const title = document.getElementById('shapeDialogTitle');
  const subtitle = document.getElementById('shapeDialogSubtitle');
  const metrics = document.getElementById('shapeDialogMetrics');
  publicShapeZoom = 1;
  title.textContent = `Item ${Number(index) + 1} — ${type === 'tangga' ? 'Detail Tangga' : 'Detail Poligon'}`;
  subtitle.textContent = `Qty ${Number(item.qty || 1)} pcs · seluruh ukuran dalam sentimeter`;
  preview.innerHTML = type === 'tangga'
    ? VectorDesign.stairPreviewSvg(item, { materialSource: publicShapeState.materialSource || 'perusahaan' })
    : VectorDesign.polygonPreviewSvg(item, { layout: 'wide' });
  metrics.innerHTML = type === 'tangga' ? publicStairMetrics(item) : publicPolygonMetrics(item);
  applyShapeZoom();
  document.body.classList.add('dialog-open');
  if (typeof dialog.showModal === 'function') dialog.showModal();
  else dialog.setAttribute('open', '');
}

/** Caption UI: penutup tunggal membersihkan dialog native dan fallback browser lama. */
function closeShapeDetail() {
  const dialog = document.getElementById('shapeDetailDialog');
  if (typeof dialog.close === 'function' && dialog.open) dialog.close();
  else dialog.removeAttribute('open');
  document.body.classList.remove('dialog-open');
}

/** Caption UI: zoom dibatasi agar gambar tetap dapat dipulihkan tanpa kehilangan orientasi. */
function changeShapeZoom(delta) {
  publicShapeZoom = Math.max(.7, Math.min(2.2, publicShapeZoom + Number(delta || 0)));
  applyShapeZoom();
}

/** Caption UI: nilai zoom selalu dicerminkan ke lebar kanvas dan label kontrol. */
function applyShapeZoom() {
  const preview = document.getElementById('shapeDialogPreview');
  const label = document.getElementById('shapeZoomLabel');
  if (preview) preview.style.width = `${Math.round(publicShapeZoom * 100)}%`;
  if (label) label.textContent = `${Math.round(publicShapeZoom * 100)}%`;
}

document.getElementById('shapeDetailDialog')?.addEventListener('close', () => document.body.classList.remove('dialog-open'));
document.getElementById('shapeDetailDialog')?.addEventListener('click', event => {
  if (event.target === event.currentTarget) closeShapeDetail();
});
renderPublicShapePreviews();
</script>
</body>
</html>
