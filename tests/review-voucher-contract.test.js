const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

/** Caption: kontrak source mencegah alur selesai kehilangan pesan atau proteksi voucher ganda. */
const service = read('app/ReviewVoucher/ReviewVoucherService.php');
const api = read('japi/review-vouchers.php');
const pickup = read('konfirmasi-jemput.php');
const delivery = read('japi/delivery.php');
const dashboard = read('index.html');
const db = read('db.php');
const voucherUi = read('assets/js/review-voucher-ui.js');
const jobsApi = read('japi/jobs.php');
const assistantJobs = read('japi/assistant-job-requests.php');
const shop = read('japi/shop.php');
const shopLib = read('japi/shop-lib.php');
const externalJobs = read('japi/external-job-api.php');
const customerMessagePolicy = read('app/WhatsApp/CustomerMessagePolicy.php');

assert.match(service, /public const AMOUNT = 50000/);
assert.match(service, /https:\/\/g\.page\/r\/CQqZbh8y67A1EBM\/review/);
assert.match(service, /UNIQUE KEY uq_review_google_account/);
assert.match(service, /UNIQUE KEY uq_review_source_job/);
assert.match(service, /UNIQUE KEY uq_review_proof_sha256/);
assert.match(service, /WHERE id=\? AND status='ACTIVE'/);
assert.match(service, /diskon=COALESCE\(diskon,0\)\+\?/);
assert.doesNotMatch(service, /autoRedeemForJob/);
assert.match(service, /companySubsidyForJob/);
assert.match(service, /commissionBase/);
assert.match(service, /releaseFromDeletedJob/);
assert.match(service, /attachAvailableVoucherSummaries/);
assert.match(service, /SET status='ACTIVE', redeemed_job_id=NULL, redeemed_by=NULL, redeemed_at=NULL/);
assert.match(service, /discountAfterRelease/);
assert.match(service, /customerAlreadyHasVoucher/);
assert.match(service, /status IN \('ACTIVE','USED'\)/);
assert.match(service, /review_voucher_live_enabled/);
assert.match(service, /6282338512285/);
assert.match(service, /used_voucher_on_job/);
assert.doesNotMatch(service, /50%/);
assert.doesNotMatch(service, /S&K/);

assert.match(api, /Screenshot ulasan wajib diunggah/);
assert.match(api, /reviewVoucherAuthorizeJob/);
assert.match(api, /enqueueJobIntegrationSync\(\$pdo, \$targetJobId, false, true\)/);
assert.doesNotMatch(api, /syncCashflowJobPaymentsForJob/);
assert.match(api, /action === 'send-test'/);
assert.match(api, /ReviewVoucherService::TEST_PHONE/);
assert.match(pickup, /ReviewVoucherService::completionMessages/);
assert.match(pickup, /liveSendingEnabled/);
assert.match(pickup, /!\$alreadyHasVoucher/);
assert.match(delivery, /deliveryArrivedCustomerMessage\(\$job\), \$photoPath/);
assert.match(delivery, /ReviewVoucherService::completionMessages/);
assert.match(delivery, /!\$alreadyHasVoucher/);
assert.match(pickup, /customerMessageAllowed\(\$job, CUSTOMER_MESSAGE_KIND_REVIEW, \$pdo\)/);
assert.match(delivery, /customerMessageAllowed\(\$job, CUSTOMER_MESSAGE_KIND_REVIEW, \$pdo\)/);
assert.match(customerMessagePolicy, /CUSTOMER_MESSAGE_HELMI_PHONE = '6281999017895'/);
assert.match(customerMessagePolicy, /CUSTOMER_MESSAGE_KIND_NOTA/);
assert.match(customerMessagePolicy, /CUSTOMER_MESSAGE_KIND_REVIEW/);
assert.match(db, /ulasan_selesai_pelanggan/);
assert.match(db, /voucher_ulasan_pelanggan/);
assert.match(db, /companyVoucherSubsidy/);
assert.match(dashboard, /Voucher Ulasan Google/);
assert.match(dashboard, /Dapat Voucher Rp50rb/);
assert.match(dashboard, /Screenshot ulasan \*/);
assert.match(dashboard, /Nama akun Google pada screenshot/);
assert.match(dashboard, /pelanggan sudah pernah mendapat voucher/);
assert.match(dashboard, /reviewVoucherActionButton/);
assert.match(dashboard, /reviewVoucherMainActionButton/);
assert.match(dashboard, /🎟️ Gunakan Voucher/);
assert.match(dashboard, /redeemReviewVoucher\(\$\{Number\(voucher\.id\)\},\$\{Number\(job\.id\)\},false,this\)/);
assert.match(dashboard, /redeemReviewVoucher[\s\S]*?_jobDetailCache\.delete\(Number\(targetJobId\)\)[\s\S]*?openDetail\(targetJobId\)/, 'Detail Nota harus mengambil diskon terbaru setelah voucher dipakai.');
assert.match(voucherUi, /status === 'SELESAI'/);
assert.match(voucherUi, /type: 'earn'/);
assert.match(voucherUi, /type: 'earned'/);
assert.match(voucherUi, /type: 'use'/);
assert.match(voucherUi, /type: 'used'/);
for (const source of [jobsApi, assistantJobs, shop, shopLib, externalJobs]) {
  assert.doesNotMatch(source, /autoRedeemForJob/, 'Voucher tidak boleh terpakai otomatis sebelum tombol ditekan.');
}
assert.match(jobsApi, /attachAvailableVoucherSummaries\(\$rows\)/);
assert.ok((jobsApi.match(/releaseFromDeletedJob\(\$id, \$actor\)/g) || []).length >= 2, 'Hapus biasa dan kembali ke Penawaran wajib melepas voucher.');
assert.match(shop, /releaseFromDeletedJob\(\$jobId, 'Web Shop'\)/);
assert.doesNotMatch(db.match(/'voucher_ulasan_pelanggan'[\s\S]*?\],/)[0], /S&K/);

console.log('OK: kontrak alur selesai dan voucher ulasan Google lulus.');
