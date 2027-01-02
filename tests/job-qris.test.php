<?php
/** Pengujian memakai identitas contoh. Tidak ada kode merchant atau transaksi nyata di Git. */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Order/JobQris.php';

function checkQr(bool $ok): void {
    if (!$ok) throw new RuntimeException('Kontrak QRIS gagal di baris ' . debug_backtrace()[0]['line']);
}
foreach (['Hamzah Ferdian', 'Super Admin', 'M. Hamzah Ferdian N'] as $name) checkQr(JobQris::eligible($name));
foreach (['Marnoto', 'Marnoto Admin', ''] as $name) checkQr(!JobQris::eligible($name));
$job = ['total_price'=>120000,'diskon'=>20000,'dp_amount'=>100000,'sales_name'=>'Hamzah Ferdian'];
checkQr(JobQris::detail($job) === ['settled'=>true,'qr'=>null]);
$job['dp_amount'] = 30000;
checkQr(JobQris::detail($job + ['is_paid'=>1]) === ['settled'=>true,'qr'=>null]);
$job['sales_name'] = 'Marnoto';
checkQr(JobQris::detail($job) === ['settled'=>false,'qr'=>null]);
echo "Kontrak QRIS lulus\n";
/** Kontrak operasional menjaga pemisahan arsip dan jalur pemulihan saat rilis. */
checkQr(str_contains(file_get_contents(dirname(__DIR__).'/docs/BACKUP-RECOVERY.md'), 'qris/backup/source'));
checkQr(str_contains(file_get_contents(dirname(__DIR__).'/send-sq.php'), 'SqPaymentLink::url'));

/** Pastikan cap cetak dan tracking tidak kembali terpotong di batas tabel. */
checkQr(JobQris::stamp(false,true) === '');
$stamp = JobQris::stamp(true,true);
checkQr(!str_contains($stamp, 'overflow:hidden'));
foreach (['rotate(35deg)', 'border:5px solid', '>LUNAS<'] as $part) {
    checkQr(str_contains($stamp,$part));
    checkQr(str_contains(file_get_contents(dirname(__DIR__).'/assets/js/job-qris.js'),$part));
}

/** RAB hanya membuka pemilih nominal, tanpa mengambil rekening pengguna yang mencetak. */
$desktop = file_get_contents(dirname(__DIR__).'/index.html');
checkQr(substr_count($desktop,'JobQris.quotation(d.job_payment,') === 2);
checkQr(str_contains($desktop,'bank: sq.bank || null'));
checkQr(!str_contains($desktop,'bank: sq.bank || currentUser'));
checkQr(str_contains(file_get_contents(dirname(__DIR__).'/japi/sq.php'), "['job_payment']['checkout']"));

// Keterangan QRIS pada RAB tidak menyisipkan gambar atau petunjuk pindai.
$qrisScript = file_get_contents(dirname(__DIR__).'/assets/js/job-qris.js');
checkQr(str_contains($qrisScript,'atau Pembayaran melalui QRIS'));
checkQr(!str_contains($qrisScript,'qrPng(link.url)'));
checkQr(!str_contains($qrisScript,'Pindai dengan kamera HP'));

// Gambar pembayaran yang disimpan dan dibagikan harus berasal dari PNG yang sama.
$checkout = file_get_contents(dirname(__DIR__).'/bayar-sq.php');
foreach (['JobQris.paymentPng', 'save.href = image.src', 'new File([blob]', 'navigator.canShare', 'navigator.share', 'AbortError'] as $feature) {
    checkQr(str_contains($checkout,$feature));
}
checkQr(str_contains($qrisScript,"qrCanvas(payment.payload, 'H'"));

// Tracking hanya meminta bukti saat QRIS tersedia. Nota dan unduhan memakai gambar yang sama.
$tracking = file_get_contents(dirname(__DIR__).'/tracking.php');
checkQr(str_contains($tracking, "if (\$payment['qr']):"));
checkQr(str_contains($tracking,'Pindai QRIS di bawah ini') && str_contains($tracking,'kirim bukti pembayaran ke WhatsApp'));
checkQr(str_contains($qrisScript,'drawBcm(ctx, center'));
checkQr(str_contains($qrisScript,'paymentCanvas(payment).toDataURL()'));
checkQr(str_contains($qrisScript,'const canvas = paymentCanvas(payment);'));

/** Preview WA hanya menunjuk ke dua JPEG ilustrasi yang ditinjau untuk rilis ini. */
$previewFiles = [
    'tracking-laser-2.34.69.jpg' => $tracking,
    'pembayaran-qris-2.34.69.jpg' => $checkout,
];
$directory = dirname(__DIR__) . '/assets/link-previews';
checkQr(!is_link($directory));
$images = array_values(array_diff(scandir($directory), ['.', '..']));
$expectedImages = array_keys($previewFiles);
sort($expectedImages);
checkQr($images === $expectedImages);
foreach ($previewFiles as $name => $html) {
    $path = $directory . '/' . $name;
    checkQr(is_file($path) && !is_link($path));
    checkQr((new finfo(FILEINFO_MIME_TYPE))->file($path) === 'image/jpeg');
    $image = imagecreatefromjpeg($path);
    checkQr($image !== false && imagesx($image) === 1200 && imagesy($image) === 630);
    $url = 'https://job.barokahcncmadura.my.id/assets/link-previews/' . $name;
    checkQr(preg_match_all('/<meta property="og:image" content="([^"]+)">/', $html, $matches) === 1);
    checkQr($matches[1] === [$url]);
}
