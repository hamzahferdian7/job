<?php
/** Pintu masuk publik SQ. Token diterima lewat POST agar tidak masuk log URL. */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/Order/JobQris.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'; script-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (!JobQris::available()) {
    http_response_code(503);
    exit('Pembayaran sedang tidak tersedia.');
}
header('X-Robots-Tag: noindex, nofollow, nosnippet');
// Tautan pendek langsung menampilkan nominal. Baca ulang status dan harga saat pelanggan memilih.
if (preg_match('~^/p/([BCDFGHJKLMNPQRSTVWXYZ]{3}[0-9]{3})$~D', $_SERVER['REQUEST_URI'] ?? '', $match)) {
    require_once __DIR__.'/app/Order/SqPaymentLink.php';
    $offer = SqPaymentLink::resolve(getDB(false), $match[1]);
    $submitted = isset($_POST['amount']);
    if ($submitted && (!isset($offer['token']) || !is_string($_POST['amount'])
        || !is_string($_POST['token'] ?? null) || !hash_equals($offer['token'], $_POST['token']))) {
        $offer = null;
    }
    if (!$offer) http_response_code(404);
    $quotation = isset($offer['token']);
    // QR bawaan penawaran hanya untuk perhitungan DP. Tampilkan QR setelah nominal dipilih.
    $qr = $quotation ? ($submitted ? BcmQris::choose($offer['net'], $_POST['amount']) : null) : ($offer['qr'] ?? null);
    $rp = static fn(int $n): string => 'Rp'.number_format($n, 0, ',', '.');
    ?>
    <!doctype html>
    <html lang="id"><head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Pembayaran QRIS · Barokah CNC Madura</title>
    <meta property="og:title" content="Pembayaran QRIS · Barokah CNC Madura">
    <meta property="og:description" content="Pilih nominal pembayaran untuk pesanan Anda.">
    <style>
    *{box-sizing:border-box}
    body{margin:0;background:#f1f5f9;color:#172033;font:1rem/1.5 system-ui,sans-serif}
    main{margin:4vh auto;background:white;padding:clamp(16px,5vw,32px);max-width:28rem;border-radius:16px;overflow-wrap:anywhere}
    header{color:#475569;font-weight:600;font-size:.9rem}
    h1{font-size:1.45rem;line-height:1.25;margin:8px 0}
    p{margin:8px 0 20px}button,summary,input,a{font:inherit;display:block;width:100%;min-height:50px;padding:13px 16px;border:1px solid #bccbd9;border-radius:10px;color:#18385b;background:white;margin:10px 0}
    button,summary,a{cursor:pointer;font-weight:650;text-decoration:none;text-align:center}
    button,summary{display:flex;align-items:center;justify-content:space-between;gap:4px 12px;flex-wrap:wrap}
    button:first-of-type,.save{background:#18385b;color:white;border-color:#18385b}
    summary::-webkit-details-marker{display:none}summary::after{content:'+';font-size:1.3rem;line-height:1}
    details[open] summary::after{content:'−'}details form{padding-top:4px}details button{justify-content:center}
    :focus-visible{outline:3px solid #007db5;outline-offset:2px}
    .notice{padding:12px 14px;border-left:4px solid #bd7806;background:#fff7df;color:#654000;font-size:.94rem;margin:18px 0 0;border-radius:5px}
    [role=alert]{color:#a32a22}.back{border:0;text-decoration:underline}
    </style></head><body><main>
    <header>Barokah CNC Madura</header>
    <?php if (!$offer): ?>
        <h1>Tautan tidak aktif</h1>
        <p>Hubungi sales untuk memeriksa tagihan sebelum membayar.</p>
    <?php elseif ($quotation && !$qr): ?>
        <h1>Pilih nominal QRIS</h1>
        <p>Total setelah diskon <strong><?= $rp($offer['net']) ?></strong></p>
        <form method="post">
            <input type="hidden" name="token" value="<?= $offer['token'] ?>">
            <button name="amount" value="<?= $offer['min'] ?>"><span>DP 50%</span><span><?= $rp($offer['min']) ?></span></button>
            <?php if ($offer['net'] <= $offer['max']): ?>
                <button name="amount" value="<?= $offer['net'] ?>"><span>Bayar penuh</span><span><?= $rp($offer['net']) ?></span></button>
            <?php endif; ?>
        </form>
        <?php if ($offer['max'] > $offer['min']): ?>
        <details <?= $submitted ? 'open' : '' ?>>
            <summary>Nominal lain</summary>
            <form method="post">
                <input type="hidden" name="token" value="<?= $offer['token'] ?>">
                <label for="amount">Masukkan <?= $rp($offer['min']) ?> hingga <?= $rp($offer['max']) ?></label>
                <input id="amount" name="amount" type="text" inputmode="numeric" required pattern="[1-9][0-9]{0,7}" placeholder="Angka tanpa titik">
                <?php if ($submitted): ?><p role="alert">Masukkan nominal dalam batas di atas, tanpa titik.</p><?php endif; ?>
                <button>Buat QRIS</button>
            </form>
        </details>
        <?php endif; ?>
    <?php else: ?>
        <h1><?= $quotation ? 'Bayar dengan QRIS' : 'Sisa pembayaran' ?></h1>
        <div id="code">QRIS belum tampil. Muat ulang halaman atau hubungi sales.</div>
        <script src="/assets/js/job-qris.js?v=2.34.43"></script>
        <script>
        // Gambar dan unduhan berasal dari satu QR yang nominalnya sudah diperiksa di server.
        const box = document.getElementById('code');
        const qr = <?= json_encode($qr, JSON_HEX_TAG) ?>;
        box.innerHTML = JobQris.image(qr, qr.amount, 'Bayar');
        const save = document.createElement('a');
        save.href = box.querySelector('img').src;
        save.download = 'QRIS-BCM-' + qr.amount + '.png';
        save.className = 'save';
        save.textContent = 'Simpan QRIS';
        box.after(save);
        </script>
        <?php if ($quotation): ?><a class="back" href="/p/<?= $match[1] ?>">Ubah nominal</a><?php endif; ?>
        <p>Periksa nama Barokah CNC Madura dan nominal sebelum membayar. Jika sudah membayar, jangan bayar lagi.</p>
    <?php endif; ?>
    <?php if ($offer): ?>
        <p class="notice"><strong>Setelah membayar, wajib kirim bukti transfer ke WhatsApp sales.</strong></p>
    <?php endif; ?>
    </main></body></html>
    <?php
    exit;
}
$offer = null;
$token = (string)($_POST['token'] ?? '');
if (preg_match('/^([1-9][0-9]{0,12})\\.[a-f0-9]{64}$/D', $token, $match)) {
    $pdo = getDB(false);
    $stmt = $pdo->prepare('SELECT id, quote_number, sales_name, assist_for_sales, total_price, diskon, createdAt, status, converted_jo_id FROM SalesQuotations WHERE id=?');
    $stmt->execute([$match[1]]);
    $sq = $stmt->fetch(PDO::FETCH_ASSOC);
    $candidate = $sq ? JobQris::offer($pdo, $sq) : null;
    if ($candidate && hash_equals($candidate['token'], $token)) $offer = $candidate;
}
if (!$offer && $_SERVER['REQUEST_METHOD'] === 'POST') http_response_code(404);
require JobQris::APP . '/checkout.php';
