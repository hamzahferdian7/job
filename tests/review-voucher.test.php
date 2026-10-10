<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/ReviewVoucher/ReviewVoucherService.php';

/** Caption: assertion ringan menjaga aturan voucher tanpa menyentuh database produksi. */
function assertReviewVoucher(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

assertReviewVoucher(ReviewVoucherService::AMOUNT === 50000, 'Nominal voucher harus tetap Rp50.000.');
assertReviewVoucher(
    ReviewVoucherService::MAPS_URL === 'https://g.page/r/CQqZbh8y67A1EBM/review',
    'Tautan ulasan Google Maps berubah.'
);
assertReviewVoucher(
    ReviewVoucherService::normalizeGoogleAccount('  Ahmad   Fauzi ') === 'ahmad fauzi',
    'Nama akun Google dari screenshot harus dinormalisasi.'
);
assertReviewVoucher(
    ReviewVoucherService::normalizePhone('0812-3456-7890') === '6281234567890',
    'Nomor lokal harus dinormalisasi ke format WhatsApp Indonesia.'
);

$invalidRejected = false;
try {
    ReviewVoucherService::normalizeGoogleAccount(' ');
} catch (ReviewVoucherException $e) {
    $invalidRejected = $e->httpStatus() === 422;
}
assertReviewVoucher($invalidRejected, 'Nama akun kosong tidak boleh menjadi identitas voucher.');

$messages = ReviewVoucherService::completionMessages([
    'customer_name' => 'Budi',
    'order_number' => 'JO-123',
]);
assertReviewVoucher(count($messages) === 2, 'Pesan selesai harus terdiri dari dua chat terpisah.');
assertReviewVoucher(
    $messages[0] === "🙏✨ *Terima kasih atas orderannya* ✨🙏\n\n🎉 Kami senang garapan *JO-123* telah selesai.\n\n⭐⭐⭐⭐⭐ mohon bantu berikan ulasan serta bintang 5 di Google Maps ini :\n📍 " . ReviewVoucherService::MAPS_URL,
    'Chat ajakan ulasan harus memakai redaksi dan emoji yang disetujui.'
);
assertReviewVoucher(
    $messages[1] === "🎁✨ Dapatkan *voucher diskon Rp50.000* untuk garapan berikutnya! 🎉\n\n📸 dg cara kirim *screenshot ulasan* ke WhatsApp ini ya. 🙏",
    'Chat voucher harus menarik dan tidak membawa bagian S&K.'
);
assertReviewVoucher(str_contains($messages[0], 'JO-123'), 'Nomor order harus tampil di chat pertama.');
assertReviewVoucher(str_contains($messages[0], ReviewVoucherService::MAPS_URL), 'Chat pertama harus memuat tautan Google Maps.');
assertReviewVoucher(!str_contains($messages[0], 'Rp50.000'), 'Informasi voucher tidak boleh digabung ke chat pertama.');
assertReviewVoucher(str_contains($messages[1], 'Rp50.000'), 'Chat kedua harus menyebut voucher Rp50.000.');
assertReviewVoucher(!str_contains(implode("\n", $messages), '50%'), 'Pesan tidak boleh menyebut diskon 50%.');
assertReviewVoucher(!str_contains($messages[1], 'S&K'), 'Bagian S&K harus dihapus dari pesan pelanggan.');
assertReviewVoucher(!str_contains(implode("\n", $messages), 'email akun Google'), 'Pelanggan cukup diminta mengirim screenshot ulasan.');

$custom = ReviewVoucherService::completionMessage(
    ['customer_name' => 'Siti', 'order_number' => 'JO-9'],
    'Halo {nama_pelanggan} {nomor_order} {link_ulasan} {nilai_voucher}'
);
assertReviewVoucher(
    $custom === 'Halo Siti JO-9 ' . ReviewVoucherService::MAPS_URL . ' Rp50.000',
    'Placeholder template pesan ulasan harus diganti seluruhnya.'
);

assertReviewVoucher(ReviewVoucherService::TEST_PHONE === '6282338512285', 'Nomor tujuan tes tidak boleh berubah.');
assertReviewVoucher(
    ReviewVoucherService::commissionBase(500000, 50000, 50000) === 500000.0,
    'Voucher perusahaan tidak boleh mengurangi dasar komisi sales.'
);
assertReviewVoucher(
    ReviewVoucherService::commissionBase(500000, 70000, 50000) === 480000.0,
    'Diskon biasa tetap harus mengurangi dasar komisi setelah subsidi voucher dinetralkan.'
);
assertReviewVoucher(
    ReviewVoucherService::discountAfterRelease(75000, 50000) === 25000.0,
    'Penghapusan job harus mencabut subsidi voucher tanpa menghapus diskon biasa.'
);
assertReviewVoucher(
    ReviewVoucherService::discountAfterRelease(30000, 50000) === 0.0,
    'Pencabutan voucher tidak boleh membuat diskon job negatif.'
);

$issued = ReviewVoucherService::issuedMessage(['voucher_code' => 'BCM50-ABC12345', 'amount' => 50000]);
assertReviewVoucher(str_contains($issued, 'BCM50-ABC12345'), 'Pesan penerbitan harus memuat kode voucher.');
assertReviewVoucher(str_contains($issued, 'Rp50.000'), 'Pesan penerbitan harus memuat nominal voucher.');

echo "OK: formatter dan aturan dasar voucher ulasan Rp50.000 lulus.\n";
