const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');

const store = read('app/Http/MutationIdempotencyStore.php');
assert.match(store, /UNIQUE KEY uq_mutation_idempotency \(scope, idempotency_key\)/);
assert.match(store, /request_hash/);
assert.match(store, /status='completed'/);
assert.match(store, /Permintaan yang sama masih diproses|processing/);

// Caption kontrak Nota: create/edit menerima kunci dan menyimpan respons replay.
const jobs = read('japi/jobs.php');
assert.match(jobs, /Access-Control-Allow-Headers: Authorization, Content-Type, Idempotency-Key/);
assert.match(jobs, /beginMutationIdempotency\(\$pdo, 'jobs:create'/);
assert.match(jobs, /beginMutationIdempotency\(\$pdo, 'jobs:update:' \.[^\n]*\$id/);
assert.match(jobs, /completeMutationIdempotency\(\$pdo, \$idempotencyClaim, \$jobResponse\)/);

// Caption kontrak pembayaran: ledger, outbox, dan respons idempotensi satu transaksi.
const payments = read('japi/payments.php');
assert.match(payments, /beginPaymentIdempotency\(\$pdo, 'payments:create:'/);
assert.match(payments, /beginPaymentIdempotency\(\$pdo, 'payments:redistribute:'/);
assert.match(payments, /beginPaymentIdempotency\(\$pdo, 'payments:delete:'/);
assert.match(payments, /completeMutationIdempotency\(\$pdo, \$idempotencyClaim, \$responsePayload\)/);

// Caption kontrak UI: tombol utama langsung terkunci dan retry memakai kunci yang sama.
const ui = read('index.html');
assert.match(ui, /function claimActionLock[\s\S]*button\.disabled = true[\s\S]*button\.setAttribute\('aria-busy', 'true'\)/);
assert.match(ui, /async function saveEdit[\s\S]*claimActionLock\(lockKey[\s\S]*Idempotency-Key/);
assert.match(ui, /async function submitPayment[\s\S]*claimActionLock\(lockKey[\s\S]*Idempotency-Key/);
assert.match(ui, /const _mutationRetryKeys = new Map\(\)/);
assert.match(ui, /finally \{ releaseActionLock\(lockKey\); \}/);

console.log('mutation idempotency contract tests: OK');
