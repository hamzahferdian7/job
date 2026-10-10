<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/WhatsApp/CustomerMessagePolicy.php';

/** Caption: assertion murni menjaga pengecualian Helmi tanpa mengirim WhatsApp nyata. */
function assertCustomerMessagePolicy(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$helmi = ['customer_name' => 'Helmi', 'customer_phone' => '+62 819-9901-7895'];
$namesake = ['customer_name' => 'Helmi', 'customer_phone' => '0812-1111-2222'];

assertCustomerMessagePolicy(customerMessageIsHelmi($helmi), 'Nomor resmi Helmi harus dikenali.');
assertCustomerMessagePolicy(!customerMessageAllowed($helmi, CUSTOMER_MESSAGE_KIND_NOTA), 'Nota Helmi harus diblokir.');
assertCustomerMessagePolicy(!customerMessageAllowed($helmi, CUSTOMER_MESSAGE_KIND_REVIEW), 'Pesan ulasan Helmi harus diblokir.');
assertCustomerMessagePolicy(customerMessageAllowed($helmi, 'status_qc'), 'Notifikasi operasional Helmi harus tetap diizinkan.');
assertCustomerMessagePolicy(!customerMessageIsHelmi($namesake), 'Nama sama dengan nomor lain tidak boleh ikut diblokir.');
assertCustomerMessagePolicy(customerMessageAllowed($namesake, CUSTOMER_MESSAGE_KIND_NOTA), 'Pelanggan lain tetap menerima Nota.');

assertCustomerMessagePolicy(customerMessagePendingBlocked(
    ['context' => 'Nota otomatis siap jemput JO-1'],
    ['number' => '6281999017895', 'caption' => 'Nota Orderan']
), 'Nota Helmi dalam antrean lama harus dibatalkan.');
assertCustomerMessagePolicy(customerMessagePendingBlocked(
    ['context' => 'Status pengantaran JO-1'],
    ['number' => '6281999017895', 'message' => 'Mohon beri bintang 5 di Google Maps']
), 'Pesan ulasan Helmi dalam antrean lama harus dibatalkan.');
assertCustomerMessagePolicy(!customerMessagePendingBlocked(
    ['context' => 'Bukti pengantaran JO-1'],
    ['number' => '6281999017895', 'caption' => 'Pesanan sudah sampai']
), 'Bukti pengantaran Helmi tidak boleh ikut diblokir.');

echo "OK: Helmi dikecualikan hanya dari Nota dan pesan ulasan.\n";
