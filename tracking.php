<?php
/**
 * Public tracking page - NO login required
 * Access: /tracking.php?key=XXXXXXX  (public_key from JobDetails)
 * Or:     /tracking.php  (manual search form)
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/Order/JobQris.php';
header('Cache-Control: private, no-store');
$pdo = getDB();

$key = $_GET['key'] ?? '';
$search = $_GET['q'] ?? '';   // order_number search
$phone4 = $_GET['p'] ?? '';   // last 4 digits verification
$job = null;
$history = [];
$error = '';

// Method 1: Direct access via public_key (from WA link - no verification needed)
if ($key) {
    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE public_key = ? AND status != 'DELETE'");
    $stmt->execute([$key]);
    $job = $stmt->fetch();
    if (!$job) $error = 'Order tidak ditemukan.';
}

// Method 2: Search by order_number + phone verification
if (!$job && $search && $phone4) {
    $stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE order_number = ? AND status != 'DELETE'");
    $stmt->execute([strtoupper(trim($search))]);
    $job = $stmt->fetch();

    if ($job) {
        $actualPhone = preg_replace('/\D/', '', $job['customer_phone']);
        $actualLast4 = substr($actualPhone, -4);
        if ($phone4 !== $actualLast4) {
            $job = null;
            $error = 'Kode verifikasi tidak cocok.';
        }
    } else {
        $error = 'Nomor order tidak ditemukan.';
    }
}

// Load status history if job found
if ($job) {
    $stmt = $pdo->prepare("SELECT from_status, to_status, changed_by, note, createdAt FROM JobOrderHistories WHERE job_order_id = ? ORDER BY id ASC");
    $stmt->execute([$job['id']]);
    $history = $stmt->fetchAll();
}

// Status definitions
$statusFlow = [
    'DP_MASUK'       => ['label' => 'DP Diterima',      'icon' => '💰', 'pct' => 10],
    'PROSES_DESAIN'  => ['label' => 'Proses Desain',    'icon' => '🎨', 'pct' => 20],
    'REVIEW_DESAIN'  => ['label' => 'Review Desain',    'icon' => '👁️', 'pct' => 30],
    'SVG_TO_DXF'     => ['label' => 'Konversi File',    'icon' => '📐', 'pct' => 40],
    'ANTRI_CUTTING'  => ['label' => 'Antri Cutting',    'icon' => '⏳', 'pct' => 50],
    'PROSES_CUTTING' => ['label' => 'Proses Cutting',   'icon' => '⚙️', 'pct' => 65],
    'FINISHING'       => ['label' => 'Finishing',        'icon' => '🔧', 'pct' => 80],
    'QC'             => ['label' => 'Quality Check',     'icon' => '✅', 'pct' => 90],
    'SIAP_JEMPUT'    => ['label' => 'Siap Jemput',      'icon' => '📦', 'pct' => 95],
    'DALAM_PENGANTARAN' => ['label' => 'Dalam Perjalanan', 'icon' => '🚚', 'pct' => 97],
    'SELESAI'        => ['label' => 'Selesai',           'icon' => '🏁', 'pct' => 100],
];

// Caption: pelanggan hanya melihat tahap perjalanan, tanpa koordinat realtime driver.
if ($job && ($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY') {
    $statusFlow['SIAP_JEMPUT']['label'] = 'Siap Diantar';
    $statusFlow['SELESAI']['label'] = 'Sudah Sampai';
} else {
    unset($statusFlow['DALAM_PENGANTARAN']);
}

$months = ['','Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
function fmtDate($d) {
    global $months;
    if (!$d) return '-';
    $t = strtotime($d);
    return date('d',$t).' '.$months[(int)date('n',$t)].' '.date('Y',$t);
}
function fmtDateTime($d) {
    if (!$d) return '';
    return date('d/m/Y H:i', strtotime($d));
}

$currentStatus = $job ? $job['status'] : '';
$currentPct = $statusFlow[$currentStatus]['pct'] ?? 0;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tracking Order - Barokah CNC Madura</title>
    <!-- Preview WhatsApp memakai ilustrasi umum tanpa data Nota atau pelanggan. -->
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Barokah CNC Madura">
    <meta property="og:title" content="Pantau Progres Pesanan · Barokah CNC Madura">
    <meta property="og:description" content="Lihat tahap produksi dan estimasi selesai pesanan Anda.">
    <meta property="og:image" content="https://job.barokahcncmadura.my.id/assets/link-previews/tracking-laser-2.34.64.jpg">
    <meta property="og:image:type" content="image/jpeg">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="Ilustrasi mesin laser cutting sedang memotong plat logam">
    <link rel="icon" href="/icons/icon-192.png">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #1a2332;
            --accent: #3b82f6;
            --success: #22c55e;
            --warning: #f59e0b;
            --danger: #ef4444;
            --bg: #f0f2f5;
            --card: #ffffff;
        }
        * { box-sizing: border-box; margin: 0; }
        body {
            font-family: 'Poppins', sans-serif;
            background: var(--bg); min-height: 100vh; color: #333;
        }

        .header {
            background: linear-gradient(135deg, var(--primary) 0%, #0f172a 100%);
            color: white; padding: 25px 20px 35px; text-align: center;
        }
        .header h1 { font-size: 18px; font-weight: 700; margin: 5px 0 0; }
        .header p { font-size: 12px; opacity: 0.6; }
        .logo-row { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 5px; }
        .logo-row img { height: 32px; }

        .container { max-width: 520px; margin: -20px auto 30px; padding: 0 15px; }

        .card {
            background: var(--card); border-radius: 14px;
            box-shadow: 0 2px 20px rgba(0,0,0,0.06);
            padding: 20px; margin-bottom: 12px;
        }

        /* Search */
        .search-form label {
            display: block; font-size: 13px; font-weight: 600;
            color: #555; margin-bottom: 5px;
        }
        .search-form input {
            width: 100%; padding: 12px 14px; border: 2px solid #e0e0e0;
            border-radius: 10px; font-family: inherit; font-size: 15px;
            transition: border-color 0.2s; margin-bottom: 12px;
        }
        .search-form input:focus { outline: none; border-color: var(--accent); }
        .btn-track {
            width: 100%; padding: 14px; border: none; border-radius: 10px;
            background: var(--accent); color: white; font-size: 15px;
            font-weight: 700; font-family: inherit; cursor: pointer;
        }
        .btn-track:hover { background: #2563eb; }

        .error-msg {
            background: #fef2f2; color: var(--danger); padding: 12px 15px;
            border-radius: 10px; font-size: 13px; font-weight: 600;
            text-align: center; margin-bottom: 12px;
        }

        /* Order header */
        .order-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 12px; }
        .order-num { font-size: 11px; color: var(--accent); font-weight: 700; letter-spacing: 0.5px; }
        .order-name { font-size: 17px; font-weight: 700; color: var(--primary); margin-top: 2px; }
        .order-customer { font-size: 12px; color: #888; }
        .status-pill {
            display: inline-block; padding: 5px 14px; border-radius: 20px;
            font-size: 11px; font-weight: 700; white-space: nowrap;
        }
        .status-active { background: #dbeafe; color: #1d4ed8; }
        .status-done { background: #dcfce7; color: #166534; }
        .status-wait { background: #fef3c7; color: #92400e; }

        /* Progress bar */
        .progress-wrap { margin: 15px 0; }
        .progress-bar {
            height: 8px; background: #e5e7eb; border-radius: 4px; overflow: hidden;
        }
        .progress-bar.progress-race {
            position: relative;
            overflow: visible;
            background: #e5e7eb;
            border-radius: 999px;
            box-shadow: inset 0 0 0 1px rgba(148, 163, 184, .22);
        }
        .progress-fill {
            height: 100%; border-radius: 4px; transition: width 0.6s ease;
            background: linear-gradient(90deg, var(--accent), var(--success));
        }
        .progress-bar.progress-race .progress-fill {
            position: relative;
            min-width: 10px;
            overflow: visible;
            border-radius: 999px;
            background: linear-gradient(90deg, #00c246, #00d94e 80%, #4eff8e);
            box-shadow: 0 0 14px rgba(0, 217, 78, .28);
        }
        .progress-bar.progress-race .progress-fill::before {
            content: '';
            position: absolute;
            inset: 0;
            border-radius: inherit;
            background: repeating-linear-gradient(110deg, rgba(255, 255, 255, .28) 0 8px, transparent 8px 18px);
            background-size: 32px 100%;
            animation: progressStripeFlow .55s linear infinite;
        }
        .progress-bar.progress-race .progress-fill::after {
            content: '';
            position: absolute;
            top: 50%;
            right: 0;
            width: 40px;
            height: 40px;
            background: url('/icons/progress-rocket.svg') center / contain no-repeat;
            filter: drop-shadow(0 0 10px rgba(0, 217, 78, .46)) drop-shadow(0 2px 4px rgba(0, 0, 0, .28));
            transform: translate(52%, -50%) rotate(7deg);
            animation: progressRocketFloat .9s ease-in-out infinite;
        }
        @keyframes progressStripeFlow {
            from { background-position: 0 0; }
            to { background-position: 32px 0; }
        }
        @keyframes progressRocketFloat {
            0%, 100% { transform: translate(52%, -50%) rotate(7deg) scale(.96); }
            50% { transform: translate(58%, -62%) rotate(13deg) scale(1.04); }
        }
        .progress-label { display: flex; justify-content: space-between; margin-top: 4px; font-size: 11px; color: #888; }

        /* Timeline */
        .timeline { margin-top: 5px; }
        .tl-step {
            display: flex; gap: 12px; position: relative;
            padding-bottom: 0;
        }
        .tl-track {
            display: flex; flex-direction: column; align-items: center;
            width: 24px; flex-shrink: 0;
        }
        .tl-dot {
            width: 24px; height: 24px; border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 12px; flex-shrink: 0; position: relative; z-index: 1;
        }
        .tl-dot.done { background: var(--success); color: white; }
        .tl-dot.current { background: var(--accent); color: white; box-shadow: 0 0 0 4px rgba(59,130,246,0.2); }
        .tl-dot.pending { background: #e5e7eb; color: #aaa; }
        .tl-line {
            width: 2px; flex: 1; min-height: 20px;
        }
        .tl-line.done { background: var(--success); }
        .tl-line.pending { background: #e5e7eb; }
        .tl-content { padding-bottom: 16px; flex: 1; }
        .tl-content h4 { font-size: 13px; font-weight: 600; color: var(--primary); }
        .tl-content .tl-time { font-size: 10px; color: #999; margin-top: 1px; }
        .tl-step:last-child .tl-line { display: none; }
        .tl-step:last-child .tl-content { padding-bottom: 0; }

        /* Info grid */
        .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .info-item { padding: 10px; background: #f8fafc; border-radius: 8px; }
        .info-item .lbl { font-size: 10px; color: #888; font-weight: 600; text-transform: uppercase; }
        .info-item .val { font-size: 13px; font-weight: 600; color: var(--primary); margin-top: 2px; }

        .footer-note {
            text-align: center; font-size: 11px; color: #aaa; padding: 20px 0;
        }

        @media (max-width: 400px) {
            .info-grid { grid-template-columns: 1fr; }
        }
    </style>
    <!-- Caption tampilan: polish bersama memperjelas status tracking tanpa mengubah data order. -->
    <link rel="stylesheet" href="/assets/css/ui-polish.css?v=2.31.5">
    <!-- Caption pointer: efek desktop dimuat bersama tanpa memblokir pencarian tracking. -->
    <script src="/assets/js/pointer-cursor.js?v=2.31.5" defer></script>
</head>
<body>

<div class="header ui-header-static">
    <div class="logo-row">
        <span style="font-size:24px;">📦</span>
        <div>
            <h1 class="ui-gradient-text">TRACKING ORDER</h1>
            <p>Barokah CNC Madura</p>
        </div>
    </div>
</div>

<div class="container">
<?php if (!$job): ?>
    <!-- Search Form -->
    <div class="card search-form">
        <?php if ($error): ?>
            <div class="error-msg"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <form method="GET" action="/tracking.php">
            <label>Nomor Order</label>
            <input type="text" name="q" placeholder="Contoh: JO-20260312-001" value="<?= htmlspecialchars($search) ?>" required>

            <label>4 Digit Terakhir No. HP</label>
            <input type="text" name="p" placeholder="Contoh: 3964" maxlength="4" inputmode="numeric" value="<?= htmlspecialchars($phone4) ?>" required>

            <button type="submit" class="btn-track">🔍 Lacak Order</button>
        </form>
    </div>
<?php else: ?>
    <?php
        // Determine status pill class
        $pillClass = 'status-active';
        if ($currentStatus === 'SELESAI') $pillClass = 'status-done';
        elseif (in_array($currentStatus, ['DP_MASUK', 'ANTRI_CUTTING'])) $pillClass = 'status-wait';

        // Parse ukuran_items
        $ukuranData = json_decode($job['ukuran_items'] ?? '{}', true) ?: [];
        $materialDisplay = $job['material_type'] ?? '-';
    ?>

    <!-- Order Info -->
    <div class="card">
        <div class="order-header">
            <div>
                <div class="order-num"><?= htmlspecialchars($job['order_number']) ?></div>
                <div class="order-name"><?= htmlspecialchars($job['job_name'] ?: $job['customer_name']) ?></div>
                <div class="order-customer">👤 <?= htmlspecialchars($job['customer_name']) ?></div>
            </div>
            <span class="status-pill <?= $pillClass ?>">
                <?= ($statusFlow[$currentStatus]['icon'] ?? '') . ' ' . ($statusFlow[$currentStatus]['label'] ?? $currentStatus) ?>
            </span>
        </div>

        <!-- Progress bar -->
        <div class="progress-wrap">
            <div class="progress-bar progress-race">
                <div class="progress-fill" style="width:<?= $currentPct ?>%"></div>
            </div>
            <div class="progress-label">
                <span>Order Masuk</span>
                <span><?= $currentPct ?>%</span>
                <span>Selesai</span>
            </div>
        </div>
    </div>

    <!-- Detail Info -->
    <div class="card">
        <h3 style="font-size:13px; font-weight:700; color:var(--primary); margin-bottom:10px;">Detail Order</h3>
        <div class="info-grid">
            <div class="info-item">
                <div class="lbl">Material</div>
                <div class="val"><?= htmlspecialchars($materialDisplay) ?></div>
            </div>
            <div class="info-item">
                <div class="lbl">Deadline</div>
                <div class="val"><?= fmtDate($job['deadline']) ?></div>
            </div>
            <div class="info-item">
                <div class="lbl">Tanggal Masuk</div>
                <div class="val"><?= fmtDate($job['date_in'] ?: $job['createdAt']) ?></div>
            </div>
            <div class="info-item">
                <div class="lbl">Prioritas</div>
                <div class="val"><?= ucfirst($job['priority'] ?? 'normal') ?></div>
            </div>
            <div class="info-item">
                <div class="lbl">Penyerahan</div>
                <div class="val"><?php if (($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY'): ?>Diantar<?= !empty($job['delivery_scheduled_date']) ? ' · ' . fmtDate($job['delivery_scheduled_date']) : '' ?><?php else: ?>Dijemput<?php endif; ?></div>
            </div>
        </div>
    </div>

    <!-- Progress cutting/QC data dihitung sekali, dipakai inline di timeline -->
    <?php
        $cutStatuses = ['PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'];
        $qcStatusesTrack = ['QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'];
        $cutItems = is_array($ukuranData) && isset($ukuranData['items']) ? $ukuranData['items'] : (is_array($ukuranData) ? $ukuranData : []);
        $showProgress = in_array($currentStatus, $cutStatuses) && !empty($cutItems) && isset($cutItems[0]['panjang']);
        $cutSaved = []; $qcSavedTrack = [];
        $cutTotalDone = 0; $cutTotalTarget = 0; $qcPassedCount = 0;
        $cutPct = 0; $cutColor = '#94a3b8'; $qcPct = 0; $qcColor = '#94a3b8';
        $showQcTrack = in_array($currentStatus, $qcStatusesTrack);
        $itemsPerStatus = []; // per-idx: {done, max, cuttingDone, qcPassed}
        if ($showProgress) {
            $cutSaved = json_decode($job['cutting_checklist'] ?? '{}', true) ?: [];
            $qcSavedTrack = json_decode($job['qc_checklist'] ?? '{}', true) ?: [];
            foreach ($cutItems as $idx => $cit) {
                $maxQ = max(1, (int)($cit['qty'] ?? 1));
                $qcRow = $qcSavedTrack[$idx] ?? [];
                $qcQty = isset($qcRow['qty']) ? (is_numeric($qcRow['qty']) ? (int)$qcRow['qty'] : ($qcRow['qty'] === true ? $maxQ : 0)) : 0;
                $qcPassed = !empty($qcRow['ukuran']) && !empty($qcRow['bersih']) && $qcQty >= $maxQ;
                $done = isset($cutSaved[$idx]) ? (is_numeric($cutSaved[$idx]) ? min((int)$cutSaved[$idx], $maxQ) : ($cutSaved[$idx] === true ? $maxQ : 0)) : 0;
                if ($qcPassed && $done < $maxQ) $done = $maxQ;
                $cuttingDone = $done >= $maxQ;
                $cutTotalDone += $done; $cutTotalTarget += $maxQ;
                if ($qcPassed) $qcPassedCount++;
                $itemsPerStatus[$idx] = compact('done', 'maxQ', 'cuttingDone', 'qcPassed');
            }
            $cutPct = $cutTotalTarget > 0 ? round($cutTotalDone / $cutTotalTarget * 100) : 0;
            $cutColor = $cutPct > 0 ? '#eab308' : '#94a3b8';
            $qcPct = count($cutItems) > 0 ? round($qcPassedCount / count($cutItems) * 100) : 0;
            $qcColor = $qcPct > 0 ? '#22c55e' : '#94a3b8';
        }
    ?>

    <!-- Pembayaran -->
    <?php
        $total  = (float)($job['total_price'] ?? 0);
        $diskon = (float)($job['diskon'] ?? 0);
        $dp     = (float)($job['dp_amount'] ?? 0);
        $grand  = $total - $diskon;
        $sisa   = max(0, $grand - $dp);
        $payment = JobQris::detail($job);
        $isPaid = $payment['settled'];
        $fmtRp  = function($v) { return 'Rp ' . number_format((float)$v, 0, ',', '.'); };
    ?>
    <div class="card">
        <h3 style="font-size:13px; font-weight:700; color:var(--primary); margin-bottom:10px;">Pembayaran</h3>
        <div style="position:relative">
        <?= JobQris::stamp($isPaid) ?>
        <table style="position:relative;width:100%;font-size:13px;border:none">
            <tr><td style="padding:4px 0;color:#666">Total Harga</td><td style="padding:4px 0;text-align:right;font-weight:600"><?= $fmtRp($total) ?></td></tr>
            <?php if ($diskon > 0): ?>
            <tr><td style="padding:4px 0;color:#16a34a">Diskon</td><td style="padding:4px 0;text-align:right;font-weight:600;color:#16a34a">-<?= $fmtRp($diskon) ?></td></tr>
            <?php endif; ?>
            <tr><td style="padding:4px 0;color:#666">DP</td><td style="padding:4px 0;text-align:right;font-weight:600"><?= $fmtRp($dp) ?></td></tr>
            <tr><td colspan="2" style="padding:0"><div style="border-top:1px solid #e5e7eb;margin:4px 0"></div></td></tr>
            <?php if ($isPaid): ?>
            <tr><td style="padding:6px 0;font-weight:700;font-size:14px">Status</td><td style="padding:6px 0;text-align:right;font-weight:800;font-size:14px;color:#16a34a">✅ LUNAS</td></tr>
            <?php else: ?>
            <tr><td style="padding:6px 0;font-weight:700;font-size:14px">Sisa Pelunasan</td><td style="padding:6px 0;text-align:right;font-weight:800;font-size:14px;color:#f59e0b"><?= $fmtRp($sisa > 0 ? $sisa : 0) ?></td></tr>
            <?php endif; ?>
        </table>
        </div>
        <?php if ($payment['qr']): ?>
        <p style="margin:12px 0;padding:10px 12px;background:#f1f5f9;border-radius:8px;font-size:13px;line-height:1.6;color:#334155">
            Pindai QRIS di bawah ini untuk melunasi pesanan. Setelah membayar, <strong>kirim bukti pembayaran ke WhatsApp tempat Anda menerima tautan ini.</strong>
        </p>
        <div style="margin-inline:-8px"><?= JobQris::html($payment['qr']) ?></div>
        <?php endif; ?>
    </div>

    <!-- Timeline -->
    <div class="card">
        <h3 style="font-size:13px; font-weight:700; color:var(--primary); margin-bottom:10px;">Progress Timeline</h3>
        <div class="timeline">
        <?php
            $statusKeys = array_keys($statusFlow);
            $currentIdx = array_search($currentStatus, $statusKeys);
            if ($currentIdx === false) $currentIdx = -1;

            // Build timestamp map from history
            $statusTimes = [];
            foreach ($history as $h) {
                if (!isset($statusTimes[$h['to_status']])) {
                    $statusTimes[$h['to_status']] = $h['createdAt'];
                }
            }
            // First status time from job creation
            if (!isset($statusTimes['DP_MASUK'])) {
                $statusTimes['DP_MASUK'] = $job['createdAt'];
            }

            foreach ($statusFlow as $sKey => $sInfo):
                $idx = array_search($sKey, $statusKeys);
                $isDone = $idx < $currentIdx;
                $isCurrent = $idx === $currentIdx;
                $isPending = $idx > $currentIdx;

                $dotClass = $isDone ? 'done' : ($isCurrent ? 'current' : 'pending');
                $lineClass = $isDone ? 'done' : 'pending';
                $timeStr = isset($statusTimes[$sKey]) ? fmtDateTime($statusTimes[$sKey]) : '';
        ?>
            <div class="tl-step">
                <div class="tl-track">
                    <div class="tl-dot <?= $dotClass ?>"><?= $isDone ? '✓' : ($isCurrent ? '●' : '○') ?></div>
                    <div class="tl-line <?= $lineClass ?>"></div>
                </div>
                <div class="tl-content">
                    <h4 style="<?= $isPending ? 'color:#bbb;' : '' ?>"><?= $sInfo['icon'] ?> <?= $sInfo['label'] ?></h4>
                    <?php if ($timeStr): ?><div class="tl-time"><?= $timeStr ?></div><?php endif; ?>

                    <?php // Inline Progress Cutting di tahap Proses Cutting ?>
                    <?php if ($sKey === 'PROSES_CUTTING' && $showProgress && !$isPending): ?>
                    <div style="margin-top:8px;background:#f8fafc;border-radius:6px;padding:8px 10px">
                        <div id="cutHeader" onclick="toggleCutDetail()" style="cursor:pointer;user-select:none" title="Klik untuk detail per item">
                            <div style="display:flex;align-items:center;gap:6px">
                                <span style="font-size:11px;color:#64748b;min-width:50px">✂️ Cutting</span>
                                <div style="flex:1;height:7px;background:#e5e7eb;border-radius:4px;overflow:hidden">
                                    <div style="height:100%;width:<?= $cutPct ?>%;background:<?= $cutColor ?>;border-radius:4px;transition:width .3s"></div>
                                </div>
                                <span style="font-size:11px;font-weight:700;color:<?= $cutColor ?>;min-width:70px;text-align:right"><?= $cutTotalDone ?>/<?= $cutTotalTarget ?> (<?= $cutPct ?>%)</span>
                            </div>
                            <div style="font-size:10px;color:#94a3b8;margin-top:4px;display:flex;justify-content:space-between;align-items:center">
                                <span>🟡 Cutting selesai<?= $showQcTrack ? ' · 🟢 QC lolos' : '' ?></span>
                                <span id="cutToggleHint" style="color:#3b82f6;font-weight:600">▼ Detail</span>
                            </div>
                        </div>
                        <div id="cutDetailWrap" style="display:none;margin-top:6px">
                            <table style="width:100%;font-size:11px;border-collapse:collapse">
                                <thead><tr style="background:#f1f5f9">
                                    <th style="padding:5px 6px;text-align:left">Ukuran</th>
                                    <th style="padding:5px 6px;text-align:center;width:70px">Status</th>
                                </tr></thead>
                                <tbody>
                                <?php foreach ($cutItems as $idx => $cit):
                                    $meta = $itemsPerStatus[$idx];
                                    if ($meta['qcPassed']) { $icn = '🟢'; $rc = '#22c55e'; $tx = $meta['maxQ']; }
                                    elseif ($meta['cuttingDone']) { $icn = '🟡'; $rc = '#eab308'; $tx = $meta['maxQ']; }
                                    else { $icn = ''; $rc = '#475569'; $tx = $meta['done'] . '/' . $meta['maxQ']; }
                                ?>
                                <tr style="border-bottom:1px solid #f1f5f9">
                                    <td style="padding:5px 6px"><?= htmlspecialchars(($cit['panjang'] ?? '-') . ' × ' . ($cit['lebar'] ?? '-') . ' cm') ?><?= !empty($cit['tebal']) ? ' <span style="color:#94a3b8">(' . htmlspecialchars($cit['tebal']) . 'mm)</span>' : '' ?></td>
                                    <td style="padding:5px 6px;text-align:center;font-weight:700;color:<?= $rc ?>"><?= $icn ?> <?= $tx ?></td>
                                </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php endif; ?>

                    <?php // Inline Progress QC di tahap Quality Check ?>
                    <?php if ($sKey === 'QC' && $showProgress && $showQcTrack && !$isPending): ?>
                    <div style="margin-top:8px;background:#f8fafc;border-radius:6px;padding:8px 10px">
                        <div style="display:flex;align-items:center;gap:6px">
                            <span style="font-size:11px;color:#64748b;min-width:50px">🔍 QC</span>
                            <div style="flex:1;height:7px;background:#e5e7eb;border-radius:4px;overflow:hidden">
                                <div style="height:100%;width:<?= $qcPct ?>%;background:<?= $qcColor ?>;border-radius:4px;transition:width .3s"></div>
                            </div>
                            <span style="font-size:11px;font-weight:700;color:<?= $qcColor ?>;min-width:70px;text-align:right"><?= $qcPassedCount ?>/<?= count($cutItems) ?> (<?= $qcPct ?>%)</span>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <script>
        function toggleCutDetail() {
            const el = document.getElementById('cutDetailWrap');
            const hint = document.getElementById('cutToggleHint');
            const shown = el.style.display !== 'none';
            el.style.display = shown ? 'none' : 'block';
            if (hint) hint.textContent = shown ? '▼ Detail' : '▲ Sembunyikan';
        }
        </script>
        </div>
    </div>

    <!-- Track another -->
    <div style="text-align:center; margin-top:8px;">
        <a href="/tracking.php" style="color:var(--accent); font-size:13px; font-weight:600; text-decoration:none;">← Lacak Order Lain</a>
    </div>

<?php endif; ?>
</div>

<div class="footer-note">
    &copy; <?= date('Y') ?> Barokah CNC Madura
</div>

</body>
</html>
