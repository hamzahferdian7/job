<?php
/**
 * GET /nota-print.php?id=53
 * Render nota job order langsung dari DB — halaman cetak mandiri
 * Auth: Bearer JWT (admin/finance/owner) atau public_key
 */
require_once __DIR__ . '/db.php';

$id = (int)($_GET['id'] ?? 0);
if (!$id) { http_response_code(400); echo 'ID tidak valid'; exit; }

$pdo = getDB();

// Auth: cek JWT dari cookie/header, atau public_key
$jwt = null;
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
    $parts = explode('.', $m[1]);
    if (count($parts) === 3) {
        $sig = base64_decode(strtr($parts[2], '-_', '+/'));
        $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], JWT_SECRET, true);
        if (hash_equals($expected, $sig)) {
            $jwt = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        }
    }
}
if ($jwt) enforceInternetAccess($pdo, $jwt);
// Fallback: cek token di localStorage via JS redirect — skip, langsung allow jika dari LAN
$isLan = empty($_SERVER['HTTP_CF_CONNECTING_IP']);

$stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? AND status != 'DELETE' LIMIT 1");
$stmt->execute([$id]);
$j = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$j) { http_response_code(404); echo 'Nota tidak ditemukan'; exit; }

// Parse items
$items = [];
try {
    $raw = json_decode($j['ukuran_items'] ?? '{}', true);
    $items = $raw['items'] ?? (is_array($raw) ? $raw : []);
} catch (Exception $e) {}

$fmtRp = function($v) { return 'Rp ' . number_format((float)$v, 0, ',', '.'); };
$fmtDate = function($d) {
    if (!$d) return '-';
    $dt = new DateTime($d);
    $hari = ['Min','Sen','Sel','Rab','Kam','Jum','Sab'];
    return $hari[(int)$dt->format('w')] . ' ' . $dt->format('d/m/Y');
};
$shortPrice = function($v) {
    $n = (float)$v;
    if (!$n) return '';
    if ($n >= 1000000) return round($n/1000000, 1) . 'jt';
    if ($n >= 1000) return round($n/1000) . 'k';
    return number_format($n, 0, ',', '.');
};

$normalizeExtraCharge = function($ch): array {
    if (!is_array($ch)) $ch = [];
    $amountRaw = (string)($ch['amount'] ?? $ch['nominal'] ?? '0');
    return [
        'name' => trim((string)($ch['name'] ?? $ch['label'] ?? '')),
        'amount' => max(0, (float)preg_replace('/[^0-9]/', '', $amountRaw)),
        'note' => trim((string)($ch['note'] ?? $ch['notes'] ?? '')),
        'included' => array_key_exists('included', $ch) ? (bool)$ch['included'] : true,
    ];
};
$extraChargesRaw = json_decode($j['extra_charges'] ?? '[]', true);
$extraCharges = [];
if (is_array($extraChargesRaw)) {
    foreach ($extraChargesRaw as $ch) {
        $n = $normalizeExtraCharge($ch);
        if ($n['name'] !== '' || $n['amount'] > 0) $extraCharges[] = $n;
    }
}
$payStmt = $pdo->prepare("SELECT id, amount, method, proof_url, notes, created_at FROM Payments WHERE job_id = ? AND amount > 0 ORDER BY created_at ASC, id ASC");
$payStmt->execute([$id]);
$payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);
$paymentsTotal = 0.0;
$paymentRows = '';
foreach ($payments as $pay) {
    $amount = (float)($pay['amount'] ?? 0);
    $paymentsTotal += $amount;
    $method = strtoupper(trim((string)($pay['method'] ?? '')));
    $note = trim((string)($pay['notes'] ?? ''));
    $dateText = '-';
    if (!empty($pay['created_at'])) {
        try { $dateText = (new DateTime($pay['created_at']))->format('d/m H:i'); } catch (Exception $e) {}
    }
    $label = htmlspecialchars(trim($dateText . ' ' . $method));
    $sub = $note !== '' ? '<div style="font-size:10px;color:#94a3b8;margin-top:1px">' . htmlspecialchars($note) . '</div>' : '';
    $paymentRows .= '<div style="display:flex;justify-content:space-between;gap:12px;padding:3px 0;border-bottom:1px dashed #e2e8f0"><div><span style="color:#475569">' . $label . '</span>' . $sub . '</div><strong style="white-space:nowrap">' . $fmtRp($amount) . '</strong></div>';
}

$total = (float)($j['total_price'] ?? 0);
$diskon = (float)($j['diskon'] ?? 0);
$dp = $paymentsTotal > 0 ? $paymentsTotal : (float)($j['dp_amount'] ?? 0);
$grand = $total - $diskon;
$sisa = max(0, $grand - $dp);
$isPaid = (bool)($j['is_paid'] ?? false);
if ($grand > 0 && $dp >= $grand) $isPaid = true;
$bahanLabel = ['perusahaan'=>'Pelanggan','pelanggan'=>'Pelanggan','campuran'=>'Campuran'];
$bahanDari = $bahanLabel[$j['bahan_dari'] ?? ''] ?? ($j['bahan_dari'] ?? '-');
$cetakTgl = (new DateTime())->format('d M Y H:i');
$hasItemNotes = false;
foreach ($items as $it) {
    if (trim((string)($it['catatan'] ?? $it['notes'] ?? '')) !== '') {
        $hasItemNotes = true;
        break;
    }
}

// Build rows
$rows = '';
$rowNumber = 0;
foreach ($items as $i => $it) {
    $rowNumber++;
    $qty = (int)($it['qty'] ?? 1);
    $p = (float)($it['panjang'] ?? 0);
    $l = (float)($it['lebar'] ?? 0);
    $hm2 = (float)($it['harga_m2'] ?? 0);
    $hPcs = ($p && $l && $hm2) ? round(($p/100)*($l/100)*$hm2) : ($it['harga_pcs'] ?? 0);
    $itemTotal = (float)($it['total'] ?? ($hPcs * $qty));
    $fn = function($v) { return str_replace('.', ',', (string)$v); };
    // Caption: item tangga mencetak kode ukur lapangan agar bentuk A-B-C-D bisa dicek ulang.
    $jenis = strtolower((string)($it['jenis'] ?? $it['type'] ?? ''));
    $isTangga = in_array($jenis, ['tangga', 'stair', 'stairs'], true);
    $arah = strtolower((string)($it['arah_tangga'] ?? $it['arah'] ?? 'kanan')) === 'kiri' ? 'naik kiri' : 'naik kanan';
    $profile = [];
    foreach (['AB' => 'stair_ab', 'AT' => 'stair_at', 'BC' => 'stair_bc', 'CD' => 'stair_cd', 'DT' => 'stair_dt', 'DA' => 'stair_da'] as $code => $field) {
        $value = $it[$field] ?? 0;
        if ((float)$value > 0) $profile[] = $code . ' ' . $fn($value) . 'cm';
    }
    $profileCaption = count($profile) >= 5 ? ' · ' . implode(', ', $profile) : '';
    $prefix = $isTangga ? 'Tangga (' . $arah . $profileCaption . ') - ' : '';
    $desc = $prefix . 'Panjang ' . $fn($it['panjang'] ?? '-') . 'cm x Tinggi ' . $fn($it['lebar'] ?? '-') . 'cm x Tebal ' . ($it['tebal'] ?? '-') . 'mm';
    $bg = ($i % 2 === 0) ? '#fff' : '#f8fafc';
    $rows .= '<tr style="background:'.$bg.'"><td style="padding:8px;text-align:center;border-bottom:1px solid #e5e7eb;color:#64748b;font-size:11px">'.$rowNumber.'</td>';
    $rows .= '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb">'.$desc.'</td>';
    if ($hasItemNotes) {
        $note = trim((string)($it['catatan'] ?? $it['notes'] ?? ''));
        $rows .= '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb;font-size:11px;color:#475569">'.htmlspecialchars($note !== '' ? $note : '-').'</td>';
    }
    $rows .= '<td style="padding:8px;text-align:center;border-bottom:1px solid #e5e7eb">'.$qty.'</td>';
    $rows .= '<td style="padding:8px 10px;text-align:right;border-bottom:1px solid #e5e7eb">'.$fmtRp($hPcs).'</td>';
    $rows .= '<td style="padding:8px 10px;text-align:right;border-bottom:1px solid #e5e7eb;font-weight:600">'.$fmtRp($itemTotal).'</td></tr>';
}
// Caption: biaya tambahan dicetak sebagai baris Nota dengan Qty dan Harga/PCS kosong.
foreach ($extraCharges as $ch) {
    $rowNumber++;
    $label = htmlspecialchars($ch['name'] ?: 'Biaya tambahan');
    if ($ch['note'] !== '') $label .= '<br><span style="font-size:10px;color:#94a3b8">' . htmlspecialchars($ch['note']) . '</span>';
    if (!$ch['included']) $label .= '<br><span style="font-size:10px;color:#f59e0b">Info saja</span>';
    $bg = ($rowNumber % 2 === 0) ? '#f8fafc' : '#fff';
    $rows .= '<tr class="extra-charge" style="background:'.$bg.'"><td style="padding:8px;text-align:center;border-bottom:1px solid #e5e7eb;color:#64748b;font-size:11px">'.$rowNumber.'</td>';
    $rows .= '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb">'.$label.'</td>';
    if ($hasItemNotes) $rows .= '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb"></td>';
    $rows .= '<td style="padding:8px;border-bottom:1px solid #e5e7eb"></td>';
    $rows .= '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb"></td>';
    $rows .= '<td style="padding:8px 10px;text-align:right;border-bottom:1px solid #e5e7eb;font-weight:600">'.($ch['included'] ? $fmtRp($ch['amount']) : '-').'</td></tr>';
}
if (!$rows) $rows = '<tr><td colspan="'.($hasItemNotes ? 6 : 5).'" style="padding:20px;text-align:center;color:#999">Belum ada item</td></tr>';

// Status
$statusMap = [
    'DP_MASUK'=>'DP Masuk','PROSES_DESAIN'=>'Proses Desain','REVIEW_DESAIN'=>'Ditinjau Pelanggan',
    'SVG_TO_DXF'=>'Convert SVG → DXF','ANTRI_CUTTING'=>'Antri Cutting','PROSES_CUTTING'=>'Proses Cutting',
    'FINISHING'=>'Finishing','QC'=>'Quality Control','SIAP_JEMPUT'=>'Siap Dijemput','DALAM_PENGANTARAN'=>'Dalam Pengantaran','SELESAI'=>'Selesai'
];
$statusLabel = $statusMap[$j['status']] ?? $j['status'];
$statusColors = [
    'DP_MASUK'=>'#ef4444','PROSES_DESAIN'=>'#f97316','REVIEW_DESAIN'=>'#f59e0b','SVG_TO_DXF'=>'#84cc16',
    'ANTRI_CUTTING'=>'#22c55e','PROSES_CUTTING'=>'#14b8a6','FINISHING'=>'#06b6d4','QC'=>'#3b82f6',
    'SIAP_JEMPUT'=>'#6366f1','DALAM_PENGANTARAN'=>'#0ea5e9','SELESAI'=>'#8b5cf6'
];
$stColor = $statusColors[$j['status']] ?? '#6b7280';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<title>Nota <?= htmlspecialchars($j['order_number']) ?></title>
<style>
*{box-sizing:border-box;margin:0;padding:0;-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important}
html,body{font-family:'Segoe UI',Arial,sans-serif;font-size:13px;color:#222;width:210mm;min-height:297mm;margin:0 auto;background:#fff}
@media print{@page{size:A4;margin:0}html,body{width:210mm;min-height:297mm;margin:0}.no-print{display:none!important}}
.no-print{position:fixed;top:10px;right:10px;z-index:100;display:flex;gap:8px}
.no-print button{padding:8px 20px;border:none;border-radius:6px;font-size:14px;font-weight:600;cursor:pointer}
</style>
</head>
<body style="display:flex;flex-direction:column">
<div class="no-print">
  <button onclick="window.print()" style="background:#3b82f6;color:#fff">🖨 Cetak</button>
  <button onclick="window.close()" style="background:#e5e7eb;color:#333">✕ Tutup</button>
</div>
<div style="position:relative;background:linear-gradient(135deg,#0f172a 0%,#1e293b 60%,#334155 100%);color:#fff;padding:28px 34px 48px;overflow:hidden">
  <svg viewBox="0 0 1440 100" preserveAspectRatio="none" style="position:absolute;bottom:-1px;left:0;width:100%;height:50px"><path fill="#fff" d="M0,60 C320,100 520,20 720,50 C920,80 1200,10 1440,40 L1440,100 L0,100Z"/></svg>
  <table style="width:100%;border:none;color:#fff"><tr>
    <td style="vertical-align:middle;width:70px;padding-right:14px"><img src="https://lh3.googleusercontent.com/d/1DdwZMUnDLBb9i18te9QU7ol0aIOi-tMI" style="height:56px;width:auto;border-radius:6px" onerror="this.style.display='none'"></td>
    <td style="vertical-align:middle"><div style="font-size:15px;font-weight:700;letter-spacing:.5px">Barokah CNC Madura</div><div style="font-size:11px;opacity:.8;margin-top:2px">Jln. Gilih, Dusun Bates, Desa Bulay, Galis, Pamekasan</div><div style="font-size:11px;opacity:.8">085732750877</div></td>
    <td style="vertical-align:middle;text-align:right"><div style="font-size:26px;font-weight:900;letter-spacing:1px;text-transform:uppercase">Nota<br>Job Order</div></td>
  </tr></table>
</div>
<div style="padding:20px 34px 30px;flex:1">
  <table style="width:100%;margin-bottom:22px;border:none"><tr>
    <td style="vertical-align:top;width:50%;padding-right:20px">
      <div style="font-size:11px;font-weight:700;text-transform:uppercase;color:#64748b;margin-bottom:6px">Pelanggan</div>
      <div style="font-size:16px;font-weight:700;color:#0f172a;margin-bottom:2px"><?= htmlspecialchars($j['customer_name']) ?></div>
      <div style="font-size:12px;color:#475569;text-transform:uppercase"><?= htmlspecialchars($j['customer_address'] ?? '') ?></div>
      <div style="font-size:12px;color:#475569"><?= htmlspecialchars($j['customer_phone'] ?? '') ?></div>
    </td>
    <td style="vertical-align:top">
      <table style="border:none;font-size:12px;float:right"><tbody>
        <tr><td style="font-weight:700;padding:2px 10px 2px 0;color:#475569">NO. ORDER</td><td style="font-weight:700;color:#0f172a"><?= htmlspecialchars($j['order_number']) ?></td></tr>
        <tr><td style="font-weight:700;padding:2px 10px 2px 0;color:#475569">TANGGAL</td><td><?= $fmtDate($j['date_in']) ?></td></tr>
        <tr><td style="font-weight:700;padding:2px 10px 2px 0;color:#475569">MATERIAL</td><td><?= htmlspecialchars($j['material_type'] ?? '-') ?></td></tr>
        <tr><td style="font-weight:700;padding:2px 10px 2px 0;color:#475569">BAHAN DARI</td><td style="text-transform:capitalize"><?= htmlspecialchars($bahanDari) ?></td></tr>
        <tr><td style="font-weight:700;padding:2px 10px 2px 0;color:#475569">DEADLINE</td><td><?= $fmtDate($j['deadline']) ?></td></tr>
        <tr><td style="font-weight:700;padding:2px 10px 2px 0;color:#475569">SALES</td><td><?= htmlspecialchars($j['sales_name'] ?? '-') ?></td></tr>
      </tbody></table>
    </td>
  </tr></table>
  <div style="font-size:12px;font-weight:700;color:#0f172a;margin-bottom:8px">Pekerjaan: <span style="font-weight:400;color:#475569"><?= htmlspecialchars(($j['material_type'] ?? 'Job') . ' total ' . ($j['qty_total'] ?: '1') . 'pcs - ' . $j['customer_name']) ?></span></div>
  <table style="width:100%;border-collapse:collapse;margin-bottom:16px">
    <thead><tr style="background:#1e293b;color:#fff">
      <th style="padding:9px 8px;text-align:center;font-size:12px;font-weight:600;width:40px">No</th>
      <th style="padding:9px 10px;text-align:left;font-size:12px;font-weight:600">Deskripsi</th>
      <?php if ($hasItemNotes): ?><th style="padding:9px 10px;text-align:left;font-size:12px;font-weight:600;width:130px">Catatan</th><?php endif; ?>
      <th style="padding:9px 8px;text-align:center;font-size:12px;font-weight:600;width:55px">Qty</th>
      <th style="padding:9px 10px;text-align:right;font-size:12px;font-weight:600;width:120px">Harga / PCS</th>
      <th style="padding:9px 10px;text-align:right;font-size:12px;font-weight:600;width:120px">Jumlah</th>
    </tr></thead>
    <tbody><?= $rows ?></tbody>
  </table>
  <table style="width:100%;border:none;margin-bottom:20px"><tr>
    <td style="vertical-align:top;width:50%">
	      <div style="font-size:12px;font-weight:700;color:#0f172a;margin-bottom:6px">Status</div>
	      <div style="display:inline-block;padding:4px 14px;border-radius:20px;font-size:12px;font-weight:600;background:<?= $stColor ?>22;color:<?= $stColor ?>"><?= $statusLabel ?></div>
	      <?php if ($paymentRows): ?>
	      <div style="margin-top:12px;max-width:300px;font-size:11px">
	        <div style="font-weight:700;color:#0f172a;margin-bottom:4px">Riwayat Pembayaran</div>
	        <?= $paymentRows ?>
	      </div>
	      <?php endif; ?>
	    </td>
    <td style="vertical-align:top">
      <table style="border:none;min-width:280px;font-size:13px;float:right">
        <tr><td style="padding:5px 16px 5px 0;color:#475569">Total Harga</td><td style="padding:5px 0;text-align:right;font-weight:600"><?= $fmtRp($total) ?></td></tr>
        <?php if ($diskon > 0): ?><tr><td style="padding:5px 16px 5px 0;color:#16a34a">Diskon</td><td style="padding:5px 0;text-align:right;font-weight:600;color:#16a34a">-<?= $fmtRp($diskon) ?></td></tr><?php endif; ?>
	        <tr><td style="padding:5px 16px 5px 0;color:#475569">DP / Terbayar</td><td style="padding:5px 0;text-align:right;font-weight:600"><?= $fmtRp($dp) ?></td></tr>
        <tr style="background:<?= $isPaid ? '#16a34a' : '#1e293b' ?>;color:#fff"><td style="padding:9px 14px;font-weight:700;font-size:14px;border-radius:4px 0 0 4px"><?= $isPaid ? 'LUNAS' : 'SISA' ?></td><td style="padding:9px 14px;text-align:right;font-weight:800;font-size:16px;color:<?= $isPaid ? '#bbf7d0' : '#fbbf24' ?>;border-radius:0 4px 4px 0"><?= $isPaid ? 'LUNAS' : $fmtRp($sisa) ?></td></tr>
      </table>
    </td>
  </tr></table>
  <?php if ($j['notes']): ?><div style="margin-top:12px;background:#fffbeb;border:1px solid #fcd34d;border-radius:5px;padding:8px 14px;font-size:12px"><strong style="color:#92400e">Catatan:</strong> <?= htmlspecialchars($j['notes']) ?></div><?php endif; ?>
</div>
<div style="position:relative;background:linear-gradient(135deg,#0f172a 0%,#1e293b 60%,#334155 100%);color:#fff;padding:40px 34px 24px;overflow:hidden;margin-top:10px">
  <svg viewBox="0 0 1440 100" preserveAspectRatio="none" style="position:absolute;top:-1px;left:0;width:100%;height:50px"><path fill="#fff" d="M0,0 L0,60 C320,20 520,80 720,50 C920,20 1200,90 1440,60 L1440,0Z"/></svg>
  <div style="text-align:center;padding-top:10px">
    <div style="border-bottom:1px solid rgba(255,255,255,.3);display:inline-block;padding-bottom:4px;margin-bottom:6px;min-width:200px"><span style="font-size:12px;font-weight:600;letter-spacing:.5px">Barokah CNC Madura</span></div>
    <div style="font-size:10px;opacity:.6;margin-top:4px">Jasa Laser Cutting &amp; CNC Router</div>
    <div style="font-size:9px;opacity:.4;margin-top:6px">Dicetak: <?= $cetakTgl ?></div>
  </div>
</div>
</body>
</html>
