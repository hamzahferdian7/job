<?php
/** Caption: regresi dasar untuk validasi URL dan error upload bukti pembayaran. */

require_once dirname(__DIR__) . '/payment-proof-lib.php';

/** Caption: hentikan test dengan pesan yang langsung menunjuk kontrak yang rusak. */
function paymentProofAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

paymentProofAssert(
    paymentProofUploadErrorMessage(UPLOAD_ERR_PARTIAL) === 'Upload bukti pembayaran terputus sebelum selesai',
    'Kode upload parsial harus memiliki pesan yang mudah ditindaklanjuti'
);
paymentProofAssert(
    jobPaymentProofLocalPath('/designs/bukti-pembayaran/contoh.jpg') === dirname(__DIR__) . '/designs/bukti-pembayaran/contoh.jpg',
    'URL bukti pembayaran harus dipetakan ke folder lokal yang benar'
);
paymentProofAssert(
    jobPaymentProofLocalPath('/designs/bukti-pembayaran/../rahasia.txt') === null,
    'Traversal folder harus ditolak'
);
paymentProofAssert(
    jobPaymentProofUrlExists('/payment/manifest.json'),
    'File lokal yang tersedia harus terdeteksi'
);
paymentProofAssert(
    !jobPaymentProofUrlExists('/designs/bukti-pembayaran/tidak-ada.jpg'),
    'URL lokal tanpa file harus ditandai hilang'
);

try {
    storeJobPaymentProof(['error' => UPLOAD_ERR_NO_FILE], 1, 'JO-TEST');
    throw new RuntimeException('Upload tanpa file seharusnya ditolak');
} catch (PaymentProofUploadException $e) {
    paymentProofAssert($e->httpStatus === 400, 'Upload tanpa file harus menghasilkan HTTP 400');
}

echo "payment-proof-lib tests: OK\n";
