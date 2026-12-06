<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/PrintAgent/PrintQueueService.php';

/** Caption assertion: kegagalan kontrak Print Agent harus menyebut perilaku bisnis yang rusak. */
function printAgentAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$admin = ['name' => 'Admin BCM', 'permissions' => ['job_admin']];
$sales = ['name' => 'Siti', 'permissions' => ['job_finance']];
$production = ['name' => 'Produksi', 'permissions' => ['job_produksi']];
$finishing = ['name' => 'Finishing', 'permissions' => ['job_finishing']];
$assistant = ['name' => 'Asisten', 'permissions' => ['job_asisten_sales']];

// Caption role: backend harus sama ketatnya dengan tombol Cetak yang terlihat pada Dashboard.
printAgentAssert(PrintQueueService::canPrintJob($admin, ['status' => 'DP_MASUK'], 'nota'), 'Admin harus dapat mencetak nota.');
printAgentAssert(PrintQueueService::canPrintJob($sales, ['status' => 'DP_MASUK', 'sales_name' => 'Siti'], 'nota'), 'Sales pemilik harus dapat mencetak nota.');
printAgentAssert(!PrintQueueService::canPrintJob($sales, ['status' => 'DP_MASUK', 'sales_name' => 'Sales Lain'], 'nota'), 'Sales lain tidak boleh mencetak nota.');
printAgentAssert(PrintQueueService::canPrintJob($production, ['status' => 'PROSES_CUTTING'], 'gambar_teknik'), 'Produksi harus dapat mencetak gambar teknik pada tahapnya.');
printAgentAssert(!PrintQueueService::canPrintJob($production, ['status' => 'QC'], 'gambar_teknik'), 'Produksi tidak boleh mencetak di luar tahapnya.');
printAgentAssert(PrintQueueService::canPrintJob($finishing, ['status' => 'QC'], 'checklist_qc'), 'Finishing harus dapat mencetak checklist QC.');
printAgentAssert(PrintQueueService::canPrintJob($finishing, ['status' => 'SELESAI'], 'nota'), 'Finishing harus dapat mencetak Nota pada bagian Selesai.');
printAgentAssert(!PrintQueueService::canPrintJob($finishing, ['status' => 'QC'], 'nota'), 'Finishing belum boleh mencetak Nota sebelum job Selesai.');
printAgentAssert(PrintQueueService::canPrintJob($assistant, ['status' => 'SIAP_JEMPUT'], 'surat_jalan'), 'Role Dashboard harus dapat mencetak surat jalan ketika siap jemput.');
printAgentAssert(PrintQueueService::canPrintQuotation($admin, ['sales_name' => 'Sales Lain']), 'Admin harus dapat mencetak semua quotation.');
printAgentAssert(PrintQueueService::canPrintQuotation($sales, ['sales_name' => 'Siti']), 'Sales pemilik harus dapat mencetak quotation miliknya.');
printAgentAssert(!PrintQueueService::canPrintQuotation($sales, ['sales_name' => 'Sales Lain']), 'Sales lain tidak boleh mencetak quotation yang bukan miliknya.');

// Caption keamanan: HTML aktif dibuang, sedangkan isi dan CSS dokumen tetap utuh untuk hasil cetak.
$sanitized = PrintQueueService::sanitizeDocumentHtml('<!doctype html><html><head><style>body{color:#111}</style></head><body onload="x()"><script>alert(1)</script><iframe src="https://jahat.invalid"></iframe><h1>Nota Aman</h1><img src="logo.png" onerror="x()"></body></html>');
printAgentAssert(!str_contains(strtolower($sanitized), '<script'), 'Script harus dibuang dari snapshot.');
printAgentAssert(!str_contains(strtolower($sanitized), '<iframe'), 'Iframe harus dibuang dari snapshot.');
printAgentAssert(!str_contains(strtolower($sanitized), 'onerror='), 'Handler event gambar harus dibuang.');
printAgentAssert(!str_contains(strtolower($sanitized), 'onload='), 'Handler event body harus dibuang.');
printAgentAssert(str_contains($sanitized, 'Nota Aman') && str_contains($sanitized, 'body{color:#111}'), 'Isi dan CSS pasif harus dipertahankan.');

$rejected = false;
try {
    PrintQueueService::sanitizeDocumentHtml('<p>kecil</p>');
} catch (InvalidArgumentException) {
    $rejected = true;
}
printAgentAssert($rejected, 'Dokumen terlalu pendek harus ditolak.');

echo "print-agent: role dan sanitasi snapshot lulus\n";
