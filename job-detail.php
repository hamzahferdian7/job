<?php
require_once __DIR__ . '/db.php';
/**
 * GET /job-detail.php?key=<public_key>
 * Halaman publik (tanpa auth) — menampilkan detail job order.
 * Diakses via QR code di lembar Gambar Teknik.
 */

$key = trim($_GET['key'] ?? '');
$notFound = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tidak ditemukan</title></head><body style="font-family:sans-serif;text-align:center;padding:60px 20px"><h2>Order tidak ditemukan</h2><p style="color:#666;margin-top:8px">Link tidak valid atau sudah kadaluarsa.</p></body></html>';

if (!$key || !preg_match('/^[a-z0-9]{7}$/', $key)) { http_response_code(404); echo $notFound; exit; }

try {
    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE public_key = ? LIMIT 1");
    $stmt->execute([$key]);
    $j = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    http_response_code(500); echo 'Error'; exit;
}

if (!$j) { http_response_code(404); echo $notFound; exit; }

// Parse ukuran items
$items = [];
$raw = json_decode($j['ukuran_items'] ?? '{}', true);
if ($raw) {
    $items = isset($raw['items']) ? $raw['items'] : (is_array($raw) && isset($raw[0]) ? $raw : []);
}

$total   = (float)($j['total_price'] ?? 0);
$diskon  = (float)($j['diskon'] ?? 0);
$dp      = (float)($j['dp_amount'] ?? 0);
$grand   = $total - $diskon;
$sisa    = $grand - $dp;
$isPaid  = (bool)($j['is_paid'] ?? false);

$statusLabels = [
    'DP_MASUK' => ['DP Masuk','#3b82f6'],
    'PROSES_DESAIN' => ['Proses Desain','#8b5cf6'],
    'REVIEW_DESAIN' => ['Review Desain','#a855f7'],
    'SVG_TO_DXF' => ['Convert SVG → DXF','#f59e0b'],
    'ANTRI_CUTTING' => ['Antri Cutting','#6366f1'],
    'PROSES_CUTTING' => ['Proses Cutting','#0ea5e9'],
    'FINISHING' => ['Finishing','#14b8a6'],
    'QC' => ['Quality Control','#f97316'],
    'SIAP_JEMPUT' => [(($j['delivery_method'] ?? 'PICKUP') === 'DELIVERY' ? 'Siap Diantar' : 'Siap Dijemput'),'#22c55e'],
    'DALAM_PENGANTARAN' => ['Dalam Pengantaran','#0ea5e9'],
    'SELESAI' => ['Selesai','#10b981'],
];
$st = $statusLabels[$j['status'] ?? ''] ?? [$j['status'] ?? '-', '#6b7280'];

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function fmtCurrency($v) { return 'Rp ' . number_format((float)$v, 0, ',', '.'); }
function fmtDate($d) { if (!$d) return '-'; return date('d/m/Y', strtotime($d)); }
function fmtNum($v) { return str_replace('.', ',', rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.')); }
function normalizeExtraCharge($ch) {
    if (!is_array($ch)) $ch = [];
    $amountRaw = (string)($ch['amount'] ?? $ch['nominal'] ?? '0');
    return [
        'name' => trim((string)($ch['name'] ?? $ch['label'] ?? '')),
        'amount' => max(0, (float)preg_replace('/[^0-9]/', '', $amountRaw)),
        'note' => trim((string)($ch['note'] ?? $ch['notes'] ?? '')),
        'included' => array_key_exists('included', $ch) ? (bool)$ch['included'] : true,
    ];
}

$extraChargesRaw = json_decode($j['extra_charges'] ?? '[]', true);
$extraCharges = [];
if (is_array($extraChargesRaw)) {
    foreach ($extraChargesRaw as $ch) {
        $n = normalizeExtraCharge($ch);
        if ($n['name'] !== '' || $n['amount'] > 0) $extraCharges[] = $n;
    }
}
$itemSubtotal = 0;
foreach ($items as $it) $itemSubtotal += (float)($it['total'] ?? 0);

$materialStr = e($j['material_type'] ?? '-');
if (!empty($items[0]['tebal']) && $items[0]['tebal'] > 0) {
    $materialStr .= ' / ' . fmtNum($items[0]['tebal']) . 'mm';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Detail Order <?= e($j['order_number']) ?></title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI',Arial,sans-serif;background:#f1f5f9;color:#222;min-height:100vh}
.header{background:linear-gradient(135deg,#0f172a 0%,#1e293b 60%,#334155 100%);color:#fff;padding:20px 20px 36px;position:relative;overflow:hidden}
.header svg{position:absolute;bottom:-1px;left:0;width:100%;height:40px}
.header-inner{display:flex;align-items:center;gap:14px}
.header-inner img{height:44px;border-radius:6px}
.header h1{font-size:15px;font-weight:700;letter-spacing:.3px}
.header p{font-size:11px;opacity:.75;margin-top:2px}
.card{background:#fff;margin:0 16px;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.08);padding:20px;position:relative;top:-20px}
.order-num{font-size:18px;font-weight:800;color:#0f172a;margin-bottom:2px}
.customer{font-size:14px;color:#475569;margin-bottom:14px}
.status-pill{display:inline-block;padding:4px 14px;border-radius:20px;font-size:12px;font-weight:600;margin-bottom:16px}
.info-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px 16px;margin-bottom:18px}
.info-item .label{font-size:10px;font-weight:700;text-transform:uppercase;color:#94a3b8;letter-spacing:.3px}
.info-item .value{font-size:13px;color:#1e293b;font-weight:500;margin-top:1px}
.divider{border:none;border-top:1px solid #e2e8f0;margin:16px 0}
h3{font-size:13px;font-weight:700;color:#0f172a;margin-bottom:10px}
.item-table{width:100%;border-collapse:collapse;margin-bottom:16px}
.item-table thead{background:#1e293b;color:#fff}
.item-table th{padding:7px 10px;font-size:10px;font-weight:600;text-transform:uppercase;text-align:center}
.item-table td{padding:8px 10px;font-size:12px;border-bottom:1px solid #f1f5f9;text-align:center}
.item-table tr:nth-child(even){background:#f8fafc}
.pay-row{display:flex;justify-content:space-between;padding:5px 0;font-size:13px}
.pay-row .lbl{color:#64748b}
.pay-row .val{font-weight:600;color:#1e293b}
.pay-total{display:flex;justify-content:space-between;padding:10px 14px;border-radius:8px;font-weight:700;font-size:15px;margin-top:8px}
.pay-total.lunas{background:#dcfce7;color:#16a34a}
.pay-total.sisa{background:#1e293b;color:#fbbf24}
.notes{background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:10px 14px;font-size:12px;margin-top:14px}
.notes strong{color:#92400e}
.footer{text-align:center;padding:16px;font-size:10px;color:#94a3b8}
</style>
</head>
<body>
<div class="header">
  <svg viewBox="0 0 1440 100" preserveAspectRatio="none"><path fill="#f1f5f9" d="M0,60 C320,100 520,20 720,50 C920,80 1200,10 1440,40 L1440,100 L0,100Z"/></svg>
  <div class="header-inner">
    <img src="https://lh3.googleusercontent.com/d/1DdwZMUnDLBb9i18te9QU7ol0aIOi-tMI" onerror="this.style.display='none'" alt="">
    <div>
      <h1>Barokah CNC Madura</h1>
      <p>Jasa Laser Cutting & CNC Router</p>
    </div>
  </div>
</div>

<div class="card">
  <div class="order-num"><?= e($j['order_number']) ?></div>
  <div class="customer"><?= e($j['customer_name']) ?></div>
  <div class="status-pill" style="background:<?= $st[1] ?>18;color:<?= $st[1] ?>"><?= $st[0] ?></div>

  <div class="info-grid">
    <div class="info-item"><div class="label">Pekerjaan</div><div class="value"><?= e($j['job_name'] ?: '-') ?></div></div>
    <div class="info-item"><div class="label">Material</div><div class="value"><?= $materialStr ?></div></div>
    <div class="info-item"><div class="label">Deadline</div><div class="value"><?= fmtDate($j['deadline']) ?></div></div>
    <div class="info-item"><div class="label">Qty Total</div><div class="value"><?= e($j['qty_total'] ?: ($j['qty'] ?: '-')) ?></div></div>
  </div>

  <?php if (!empty($items)): ?>
  <hr class="divider">
  <h3>Detail Ukuran</h3>
  <table class="item-table">
    <thead><tr>
      <th style="width:30px">No</th>
      <th>Panjang</th>
      <th>Tinggi</th>
      <th>Tebal</th>
      <th style="width:45px">Qty</th>
    </tr></thead>
    <tbody>
    <?php foreach ($items as $i => $it): ?>
    <tr>
      <td><?= $i + 1 ?></td>
      <td><?= !empty($it['panjang']) ? fmtNum($it['panjang']).'cm' : '-' ?></td>
      <td><?= !empty($it['lebar']) ? fmtNum($it['lebar']).'cm' : '-' ?></td>
      <td><?= !empty($it['tebal']) ? fmtNum($it['tebal']).'mm' : '-' ?></td>
      <td><?= (int)($it['qty'] ?? 1) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <hr class="divider">
  <h3>Pembayaran</h3>
  <?php if (!empty($extraCharges)): ?>
  <div class="pay-row"><span class="lbl">Subtotal Ukuran</span><span class="val"><?= fmtCurrency($itemSubtotal) ?></span></div>
  <?php foreach ($extraCharges as $ch): ?>
  <div class="pay-row">
    <span class="lbl"><?= e($ch['name'] ?: 'Biaya tambahan') ?><?= $ch['note'] !== '' ? '<br><small style="color:#94a3b8">' . e($ch['note']) . '</small>' : '' ?><?= !$ch['included'] ? '<br><small style="color:#f59e0b">Info saja</small>' : '' ?></span>
    <span class="val"><?= $ch['included'] ? fmtCurrency($ch['amount']) : '-' ?></span>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
  <div class="pay-row"><span class="lbl">Total Harga</span><span class="val"><?= fmtCurrency($total) ?></span></div>
  <?php if ($diskon > 0): ?>
  <div class="pay-row"><span class="lbl" style="color:#16a34a">Diskon</span><span class="val" style="color:#16a34a">- <?= fmtCurrency($diskon) ?></span></div>
  <?php endif; ?>
  <div class="pay-row"><span class="lbl">DP</span><span class="val"><?= fmtCurrency($dp) ?></span></div>
  <?php if ($isPaid): ?>
  <div class="pay-total lunas"><span>Status</span><span>LUNAS</span></div>
  <?php else: ?>
  <div class="pay-total sisa"><span>Sisa</span><span><?= fmtCurrency($sisa > 0 ? $sisa : 0) ?></span></div>
  <?php endif; ?>

  <?php if (!empty($j['notes'])): ?>
  <div class="notes"><strong>Catatan:</strong> <?= e($j['notes']) ?></div>
  <?php endif; ?>
</div>

<div class="footer">Barokah CNC Madura &mdash; Jln. Gilih, Dusun Bates, Desa Bulay, Galis, Pamekasan</div>
</body>
</html>
