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
