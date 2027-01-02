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
assertCustomerMessagePolicy(!customerMessageAllowed($helmi, CUSTOMER_MESSAGE_KIND_NOTA), 'Nota otomatis Helmi harus diblokir.');
assertCustomerMessagePolicy(customerMessageAllowed($helmi, CUSTOMER_MESSAGE_KIND_NOTA_MANUAL), 'Tombol Kirim Nota harus tersedia untuk Helmi.');

// Caption: saat sesi kembali aktif, kiriman manual dan titipan ke sales boleh dilanjutkan.
foreach ([$helmi['customer_phone'], $namesake['customer_phone']] as $target) {
    assertCustomerMessagePolicy(!customerMessagePendingBlocked(
        ['context' => 'Nota manual JO-1'],
        ['number' => $target, 'caption' => 'Nota ' . $helmi['customer_phone'], '_customer_message_kind' => CUSTOMER_MESSAGE_KIND_NOTA_MANUAL]
    ), 'Nota manual Helmi harus bisa dicoba ulang.');
}
assertCustomerMessagePolicy(customerMessagePendingBlocked(
    ['context' => 'Siap Jemput'],
    ['number' => $helmi['customer_phone'], '_customer_message_kind' => CUSTOMER_MESSAGE_KIND_NOTA]
), 'Antrean otomatis Helmi tetap diblokir.');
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

/** Caption: database tiruan membatasi promo satu nomor tanpa mengirim WhatsApp. */
$settings = new class extends PDO {
    public function __construct() {}

    public function prepare(string $query, array $options = []): PDOStatement
    {
        return new class extends PDOStatement {
            private array $params = [];

            public function execute(?array $params = null): bool
            {
                $this->params = $params ?? [];
                return true;
            }

            public function fetchColumn(int $column = 0): mixed
            {
                return $this->params === ['customer_review_628123'] ? 1 : false;
            }
        };
    }
};

$excluded = ['customer_phone' => '08123'];
assertCustomerMessagePolicy(!customerMessageAllowed($excluded, CUSTOMER_MESSAGE_KIND_REVIEW, $settings), 'Nomor dengan promo nonaktif harus dilewati.');
assertCustomerMessagePolicy(customerMessageAllowed($excluded, CUSTOMER_MESSAGE_KIND_NOTA, $settings), 'Pengecualian promo tidak memblokir Nota.');
assertCustomerMessagePolicy(customerMessageAllowed(['customer_phone' => '08124'], CUSTOMER_MESSAGE_KIND_REVIEW, $settings), 'Nomor lain tetap memenuhi aturan promo.');
assertCustomerMessagePolicy(customerMessagePendingBlocked(
    [],
    ['number' => '+62 812-3', '_customer_message_kind' => CUSTOMER_MESSAGE_KIND_REVIEW],
    $settings
), 'Promo baru untuk nomor yang dikecualikan harus dibatalkan.');
assertCustomerMessagePolicy(customerMessagePendingBlocked(
    ['context' => 'Nota JO-1'],
    ['number' => '628123', 'message' => 'Dapatkan voucher diskon'],
    $settings
), 'Chat voucher lama tetap dikenali jika konteks mencantumkan Nota.');
assertCustomerMessagePolicy(!customerMessagePendingBlocked(
    ['context' => 'Bukti pengantaran Nota JO-1'],
    ['number' => '628123', 'caption' => 'Pesanan sudah sampai'],
    $settings
), 'Pengantaran pelanggan yang dikecualikan tetap bisa dikirim.');

echo "OK: pengecualian WhatsApp berlaku hanya pada nomor dan tipe pesan yang sesuai.\n";
