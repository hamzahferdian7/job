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
// Pratinjau WhatsApp tidak perlu membaca data tagihan. Periksa ulang setiap kali formulir dikirim.
if (preg_match('~^/p/([BCDFGHJKLMNPQRSTVWXYZ]{3}[0-9]{3})$~D', $_SERVER['REQUEST_URI'] ?? '', $match)) {
    require_once __DIR__.'/app/Order/SqPaymentLink.php';
    $open = $_SERVER['REQUEST_METHOD'] === 'POST';
    $offer = $open ? SqPaymentLink::resolve(getDB(false), $match[1]) : null;
    if (isset($_POST['amount']) && (!isset($offer['token']) || !is_string($_POST['amount'])
        || !is_string($_POST['token'] ?? null) || !hash_equals($offer['token'], $_POST['token']))) {
        $offer = null;
    }
    if (isset($offer['token'])) {
        $sq = ['quote_number' => 'Pembayaran QRIS'];
        $token = $offer['token'];
        require JobQris::APP.'/checkout.php';
        exit;
    }
    if ($open && !$offer) http_response_code(404);
    ?>
    <!doctype html><html lang="id"><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Pembayaran QRIS · Barokah CNC Madura</title>
    <style>
    body{margin:0;background:#f1f5f9;color:#172033;font:1rem/1.5 system-ui,sans-serif}
    main{margin:4vh auto;background:white;padding:clamp(16px,5vw,32px);max-width:24rem;border-radius:16px;overflow-wrap:anywhere}
    h1{font-size:1.4rem}button,a{display:block;box-sizing:border-box;width:100%;padding:12px;text-align:center;border:0;border-radius:9px;background:#18385b;color:white;font:inherit;cursor:pointer}
    </style><main><strong>Barokah CNC Madura</strong>
    <?php if (!$open): ?>
        <h1>Pembayaran QRIS</h1>
        <form method="post"><button>Buka pembayaran</button></form>
    <?php elseif (!$offer): ?>
        <h1>Tautan tidak aktif</h1>
        <p>Hubungi sales untuk memeriksa tagihan sebelum membayar.</p>
    <?php else: ?>
        <h1>Sisa pembayaran</h1>
        <?= JobQris::html($offer['qr']) ?>
        <script>
        const image = document.querySelector('[data-job-qris] img');
        if (image) {
            const save = document.createElement('a');
            save.href = image.src;
            save.download = 'QRIS-BCM.png';
            save.textContent = 'Simpan QRIS';
            image.closest('[data-job-qris]').after(save);
        }
        </script>
        <p>Periksa nama Barokah CNC Madura dan nominal. Jika sudah membayar, kirim bukti ke sales.</p>
    <?php endif; ?></main></html>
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
