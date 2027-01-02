<?php
/**
 * Template gambar nota otomatis saat Siap Jemput.
 *
 * Template ini sengaja berdiri sendiri dan tidak menampilkan status pekerjaan,
 * sehingga perubahan status tidak mengganggu template nota cetak/manual.
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Order/NotaPriceGuard.php';

require_once dirname(__DIR__) . '/app/Order/JobQris.php';

function nsjError(string $message, int $code = 400): void {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

function nsjBase64UrlDecode(string $value): string|false {
    $value = strtr($value, '-_', '+/');
    $padding = strlen($value) % 4;
    if ($padding) $value .= str_repeat('=', 4 - $padding);
    return base64_decode($value, true);
}

function nsjVerifyJwt(string $token): array|false {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;

    $signature = nsjBase64UrlDecode($parts[2]);
    if ($signature === false) return false;
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $signature)) return false;

    $rawPayload = nsjBase64UrlDecode($parts[1]);
    $payload = $rawPayload !== false ? json_decode($rawPayload, true) : null;
    if (!is_array($payload)) return false;
    if (isset($payload['exp']) && (int)$payload['exp'] < time()) return false;
    return $payload;
}

function nsjAuthPayload(): array|false {
    $token = '';
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(.+)$/i', $auth, $match)) {
        $token = trim($match[1]);
    } elseif (!empty($_GET['token'])) {
        $token = trim((string)$_GET['token']);
    }
    if ($token !== '') return nsjVerifyJwt($token);

    // Akses lokal dipakai untuk rendering headless dan pemeriksaan server.
    return empty($_SERVER['HTTP_CF_CONNECTING_IP']) ? [] : false;
}

function nsjEsc($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function nsjMoney($value): float {
    if (is_numeric($value)) return (float)$value;
    return (float)preg_replace('/[^0-9.-]/', '', (string)$value);
}

function nsjRp($value): string {
    return 'Rp ' . number_format(nsjMoney($value), 0, ',', '.');
}

function nsjNumber($value): string {
    $number = round((float)$value, 1);
    if (abs($number - round($number)) < 0.001) return number_format($number, 0, ',', '.');
    return number_format($number, 1, ',', '.');
}

/** Caption: tipe Tangga dibaca dari semua alias lama agar penanda birunya tidak hilang. */
function nsjIsStair(array $item): bool {
    return in_array(strtolower((string)($item['jenis'] ?? $item['type'] ?? '')), ['tangga', 'stair', 'stairs'], true);
}

/** Caption: tipe Polygon dikenali dari alias lama agar penanda ungu konsisten pada Nota otomatis. */
function nsjIsPolygon(array $item): bool {
    return in_array(strtolower((string)($item['jenis'] ?? $item['type'] ?? '')), ['polygon', 'poligon', 'freeform'], true);
}

function nsjDate($value): string {
    if (!$value) return '-';
    try {
        $date = new DateTime((string)$value);
        $days = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
        return $days[(int)$date->format('w')] . ' ' . $date->format('d/m/Y');
    } catch (Throwable $e) {
        return '-';
    }
}

function nsjItems($raw): array {
    $data = is_array($raw) ? $raw : json_decode((string)$raw, true);
    if (!is_array($data)) return [];
    if (isset($data['items']) && is_array($data['items'])) return array_values($data['items']);
    return array_is_list($data) ? array_values($data) : [];
}

function nsjExtraCharges($raw): array {
    $data = is_array($raw) ? $raw : json_decode((string)$raw, true);
    if (!is_array($data)) return [];
    $result = [];
    foreach ($data as $charge) {
        if (!is_array($charge)) continue;
        $name = trim((string)($charge['name'] ?? $charge['label'] ?? ''));
        $note = trim((string)($charge['note'] ?? $charge['notes'] ?? ''));
        $amount = max(0, nsjMoney($charge['amount'] ?? $charge['nominal'] ?? 0));
        $included = array_key_exists('included', $charge) ? (bool)$charge['included'] : true;
        if (($name !== '' || $amount > 0) && $included) {
            $result[] = ['name' => $name ?: 'Biaya tambahan', 'note' => $note, 'amount' => $amount];
        }
    }
    return $result;
}

$payload = nsjAuthPayload();
if ($payload === false) nsjError('Token tidak valid atau akses tidak diizinkan', 401);

$jobId = (int)($_GET['id'] ?? 0);
if ($jobId <= 0) nsjError('ID nota tidak valid');

try {
    $pdo = getDB();
    if ($payload) enforceInternetAccess($pdo, $payload);
    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id=? AND status != 'DELETE' LIMIT 1");
    $stmt->execute([$jobId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    nsjError('Gagal memuat nota', 500);
}
if (!$job) nsjError('Nota tidak ditemukan', 404);
$missingPriceRows = \App\Order\NotaPriceGuard::missingPriceRows($job['ukuran_items'] ?? $job['size'] ?? '');
if ($missingPriceRows) {
    nsjError('Harga baris ' . implode(', ', $missingPriceRows) . ' belum diisi. Lengkapi harga sebelum menerbitkan Nota.', 422);
}

$items = nsjItems($job['ukuran_items'] ?? '');
$extraCharges = nsjExtraCharges($job['extra_charges'] ?? '');
$itemRows = '';
$itemRowNumber = 0;
foreach ($items as $index => $item) {
    if (!is_array($item)) continue;
    $itemRowNumber++;
    $qty = max(1, (int)($item['qty'] ?? 1));
    $length = (float)str_replace(',', '.', (string)($item['panjang'] ?? 0));
    $width = (float)str_replace(',', '.', (string)($item['lebar'] ?? 0));
    $thickness = (float)str_replace(',', '.', (string)($item['tebal'] ?? 0));
    $priceEach = nsjMoney($item['harga_pcs'] ?? 0);
    if ($priceEach <= 0 && $length > 0 && $width > 0) {
        $priceEach = round(($length / 100) * ($width / 100) * nsjMoney($item['harga_m2'] ?? 0));
    }
    $lineTotal = nsjMoney($item['total'] ?? 0);
    if ($lineTotal <= 0) $lineTotal = $priceEach * $qty;
    $description = 'P ' . nsjNumber($length) . 'cm × T ' . nsjNumber($width) . 'cm';
    if ($thickness > 0) $description .= ' × Tebal ' . nsjNumber($thickness) . 'mm';
    $isStair = nsjIsStair($item);
    $isPolygon = nsjIsPolygon($item);
    $shapeBadge = $isStair
        ? '<span class="stair-badge">Tangga</span>'
        : ($isPolygon ? '<span class="polygon-badge">Polygon</span>' : '');
    $shapeClass = $isStair ? ' class="is-stair"' : ($isPolygon ? ' class="is-polygon"' : '');
    $itemRows .= '<tr' . $shapeClass . '>'
        . '<td class="num">' . $itemRowNumber . '</td>'
        . '<td>' . $shapeBadge . nsjEsc($description) . '</td>'
        . '<td class="num">' . $qty . '</td>'
        . '<td class="money">' . nsjRp($priceEach) . '</td>'
        . '<td class="money strong">' . nsjRp($lineTotal) . '</td>'
        . '</tr>';
}
// Caption: biaya tambahan menyatu dengan rincian Nota; Qty dan Harga/PCS tidak berlaku sehingga dibiarkan kosong.
foreach ($extraCharges as $charge) {
    $itemRowNumber++;
    $description = nsjEsc($charge['name']);
    if ($charge['note'] !== '') $description .= '<br><span class="charge-note">' . nsjEsc($charge['note']) . '</span>';
    $itemRows .= '<tr class="extra-charge">'
        . '<td class="num">' . $itemRowNumber . '</td>'
        . '<td>' . $description . '</td>'
        . '<td class="num"></td>'
        . '<td class="money"></td>'
        . '<td class="money strong">' . nsjRp($charge['amount']) . '</td>'
        . '</tr>';
}
if ($itemRows === '') {
    $itemRows = '<tr><td colspan="5" class="empty">Belum ada rincian ukuran</td></tr>';
}

$paymentsTotal = 0.0;
try {
    $payStmt = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM Payments WHERE job_id=? AND amount>0');
    $payStmt->execute([$jobId]);
    $paymentsTotal = (float)$payStmt->fetchColumn();
} catch (Throwable $e) {
    $paymentsTotal = 0.0;
}

$total = nsjMoney($job['total_price'] ?? 0);
$discount = nsjMoney($job['diskon'] ?? 0);
$paid = $paymentsTotal > 0 ? $paymentsTotal : nsjMoney($job['dp_amount'] ?? 0);
$grandTotal = max(0, $total - $discount);
$remaining = max(0, $grandTotal - $paid);
$isPaid = !empty($job['is_paid']) || ($grandTotal > 0 && $paid >= $grandTotal);
$materialSource = [
    'perusahaan' => 'Perusahaan',
    'pelanggan' => 'Pelanggan',
    'campuran' => 'Campuran',
][$job['bahan_dari'] ?? ''] ?? ((string)($job['bahan_dari'] ?? '-') ?: '-');

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Nota <?= nsjEsc($job['order_number']) ?></title>
<style>
*{box-sizing:border-box}html,body{margin:0;background:#fff;color:#172033;font-family:Arial,"Segoe UI",sans-serif}.nota-ready-sheet{width:794px;min-height:1123px;margin:0 auto;background:#fff;display:flex;flex-direction:column}.head{height:176px;padding:34px 46px;color:#fff;background:linear-gradient(135deg,#101b31,#263754);display:flex;align-items:flex-start;justify-content:space-between}.brand{display:flex;align-items:center;gap:18px}.brand img{width:122px;height:80px;object-fit:contain;background:#fff;border-radius:8px;padding:5px}.brand h1{margin:5px 0 8px;font-size:22px}.brand p{margin:3px 0;color:#dbe4f1;font-size:12px}.doc-title{text-align:right;font-size:30px;font-weight:900;letter-spacing:2px;line-height:1.05}.body{padding:36px 46px 32px;flex:1}.meta{display:grid;grid-template-columns:1fr 1fr;gap:32px;margin-bottom:28px}.caption{font-size:10px;font-weight:800;letter-spacing:1px;color:#778399;text-transform:uppercase;margin-bottom:8px}.customer-name{font-size:22px;font-weight:800;margin-bottom:5px}.customer-line{color:#5e6a7d;font-size:13px;line-height:1.55}.facts{width:100%;border-collapse:collapse;font-size:13px}.facts td{padding:7px 0;border-bottom:1px solid #dce1e8}.facts td:first-child{color:#667085;font-weight:700;width:42%}.facts td:last-child{font-weight:700}.items{width:100%;border-collapse:collapse;font-size:12px;margin-top:10px}.items th{background:#202b42;color:#fff;text-align:left;padding:11px 9px;font-size:11px}.items td{padding:11px 9px;border-bottom:1px solid #e5e8ed}.items tr:nth-child(even) td{background:rgba(226,232,240,.3)}.items tr.is-stair td{background:#ecfeff!important}.items tr.is-stair td:first-child{border-left:4px solid #06b6d4;color:#0891b2;font-weight:800}.items tr.is-polygon td{background:#faf5ff!important}.items tr.is-polygon td:first-child{border-left:4px solid #a855f7;color:#7e22ce;font-weight:800}.stair-badge,.polygon-badge{display:inline-block;margin-right:6px;padding:1px 6px;border-radius:10px;font-size:10px;font-weight:700}.stair-badge{border:1px solid #06b6d4;color:#0891b2}.polygon-badge{border:1px solid #a855f7;color:#7e22ce}.charge-note{font-size:10px;color:#8b95a5}.items .num{text-align:center}.items .money{text-align:right;white-space:nowrap}.items .strong{font-weight:800}.items .empty{text-align:center;color:#8b95a5;padding:28px}.summary-wrap{display:flex;justify-content:flex-end;margin-top:28px}.summary{width:340px;border-collapse:collapse;font-size:14px}.summary td{padding:8px 12px}.summary td:last-child{text-align:right;font-weight:700}.summary .discount{color:#138a50}.summary .balance td{background:#202b42;color:#fff;font-weight:900;font-size:18px;padding:13px 12px}.summary .balance td:last-child{color:#ffd75e}.summary .paid td{background:#168354}.note{margin-top:22px;padding:12px 14px;background:#fff8df;border:1px solid #f2d675;border-radius:6px;font-size:12px;line-height:1.45}.footer{height:94px;padding:30px 46px 0;background:#17243b;color:#e4eaf3;text-align:center;font-size:12px}.footer small{display:block;color:#9facc0;margin-top:8px}.render-marker{display:none}
</style>
</head>
<body>
<main class="nota-ready-sheet" id="notaReadySheet">
  <header class="head">
    <div class="brand">
      <img src="/icons/logo-original.png" alt="BCM">
      <div><h1>Barokah CNC Madura</h1><p>Jln. Gilih, Dusun Bates, Desa Bulay, Galis, Pamekasan</p><p>085732750877</p></div>
    </div>
    <div class="doc-title">NOTA<br>ORDERAN</div>
  </header>
  <section class="body">
    <div class="meta">
      <div>
        <div class="caption">Pelanggan</div>
        <div class="customer-name"><?= nsjEsc($job['customer_name']) ?></div>
        <div class="customer-line"><?= nsjEsc($job['customer_address'] ?? '') ?></div>
        <div class="customer-line"><?= nsjEsc($job['customer_phone'] ?? '') ?></div>
      </div>
      <table class="facts">
        <tr><td>No. Order</td><td><?= nsjEsc($job['order_number']) ?></td></tr>
        <tr><td>Tanggal</td><td><?= nsjDate($job['date_in'] ?? '') ?></td></tr>
        <tr><td>Material</td><td><?= nsjEsc($job['material_type'] ?? '-') ?></td></tr>
        <tr><td>Bahan dari</td><td><?= nsjEsc($materialSource) ?></td></tr>
        <tr><td>Deadline</td><td><?= nsjDate($job['deadline'] ?? '') ?></td></tr>
        <tr><td>Sales</td><td><?= nsjEsc($job['sales_name'] ?? '-') ?></td></tr>
      </table>
    </div>
    <div class="caption">Rincian Pesanan</div>
    <div style="position:relative">
      <?= JobQris::stamp($isPaid, true) ?>
    <table class="items" style="position:relative;<?= $isPaid ? 'height:140px' : '' ?>">
      <thead><tr><th style="width:42px;text-align:center">No</th><th>Deskripsi</th><th style="width:52px;text-align:center">Qty</th><th style="width:116px;text-align:right">Harga/PCS</th><th style="width:116px;text-align:right">Jumlah</th></tr></thead>
      <tbody><?= $itemRows ?></tbody>
    </table>
    </div>
    <div class="summary-wrap" style="align-items:flex-start;gap:32px">
      <?php /* Jumlah pembayaran terkini juga dipakai sebagai dasar kode yang dikirim. */ ?>
      <?= JobQris::html(JobQris::detail(array_replace($job, ['dp_amount' => $paid]))['qr']) ?>
      <table class="summary">
        <tr><td>Total harga</td><td><?= nsjRp($total) ?></td></tr>
        <?php if ($discount > 0): ?><tr class="discount"><td>Diskon</td><td>-<?= nsjRp($discount) ?></td></tr><?php endif; ?>
        <tr><td>DP / Terbayar</td><td><?= nsjRp($paid) ?></td></tr>
        <tr class="balance <?= $isPaid ? 'paid' : '' ?>"><td><?= $isPaid ? 'LUNAS' : 'SISA' ?></td><td><?= $isPaid ? 'LUNAS' : nsjRp($remaining) ?></td></tr>
      </table>
    </div>
    <?php if (!empty($job['notes'])): ?><div class="note"><strong>Catatan:</strong> <?= nsjEsc($job['notes']) ?></div><?php endif; ?>
  </section>
  <footer class="footer">Barokah CNC Madura<small>Nota otomatis dibuat dari data pembayaran terbaru</small></footer>
  <span class="render-marker">ready</span>
</main>
</body>
</html>
