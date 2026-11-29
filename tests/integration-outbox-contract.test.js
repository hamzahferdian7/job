const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');

// Caption kontrak: worker harus berdiri sendiri dan memakai executor integrasi lama.
const worker = read('tools/process-integration-outbox.php');
assert.match(worker, /claimNext\(\$workerId\)/);
assert.match(worker, /syncToMitra\(\$pdo, \$jobId, true\)/);
assert.match(worker, /syncCashflowJobPaymentsForJob/);
assert.match(worker, /\$outbox->fail\(\$row, \$error\)/);
assert.match(worker, /MutationIdempotencyStore\(\$pdo\)\)->ensureSchema\(\)/);

// Caption kontrak antrean: revisi baru saat worker aktif tidak boleh dianggap selesai.
const outbox = read('app/Integration/JobIntegrationOutbox.php');
assert.match(outbox, /enqueued_revision = enqueued_revision \+ 1/);
assert.match(outbox, /processed_revision=GREATEST\(processed_revision, \?\)/);
assert.match(outbox, /enqueued_revision > processed_revision/);
assert.match(outbox, /consecutive_failures=consecutive_failures\+1/);
assert.match(outbox, /information_schema\.tables/);
assert.match(outbox, /if \(\$this->pdo->inTransaction\(\)\)/);

// Caption kontrak endpoint: request web hanya enqueue, tidak mengeksekusi sinkronisasi berat.
const allowedDirectExecutors = new Set([
  'db.php',
  'tools/process-integration-outbox.php',
  'tools/backfill-cashflow-payments.php',
  'tools/recover-payment-proofs.php',
]);
function phpFiles(directory) {
  return fs.readdirSync(directory, { withFileTypes: true }).flatMap(entry => {
    const full = path.join(directory, entry.name);
    const relative = path.relative(root, full).replaceAll(path.sep, '/');
    if (entry.isDirectory()) {
      // Caption performa tes: dependency pihak ketiga bukan endpoint web aplikasi dan tidak boleh dipindai rekursif.
      if (['.git', 'node_modules', 'vendor', 'tests'].includes(entry.name)) return [];
      return phpFiles(full);
    }
    return entry.isFile() && entry.name.endsWith('.php') ? [relative] : [];
  });
}
const forbidden = /\b(?:syncToMitra|syncShopOrderToMitra|syncCashflowJobPaymentsForJob|syncCashflowJobPaymentsForJobs|deleteCashflowJobPayment)\s*\(/;
const offenders = phpFiles(root).filter(relative => {
  if (allowedDirectExecutors.has(relative)) return false;
  return forbidden.test(read(relative));
});
assert.deepStrictEqual(offenders, [], `Executor integrasi masih dipanggil endpoint web: ${offenders.join(', ')}`);

const db = read('db.php');
assert.match(db, /function enqueueJobIntegrationSync/);
assert.match(db, /jobIntegrationOutbox\(\$pdo\)->enqueue\(\$paymentId, 'cashflow_delete'\)/);

const jobs = read('japi/jobs.php');
assert.match(jobs, /enqueueJobIntegrationSync\(\$pdo, \$newId, true, true\)/);
assert.match(jobs, /enqueueJobIntegrationSync\(\$pdo, \$id, true, true/);

const service = read('systemd/dashboard-integration-outbox.service');
assert.match(service, /ExecStart=\/usr\/bin\/php .*process-integration-outbox\.php/);
assert.match(service, /Restart=always/);

console.log('integration outbox contract tests: OK');
