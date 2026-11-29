'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const jobsApi = fs.readFileSync(path.join(root, 'japi', 'jobs.php'), 'utf8');
const db = fs.readFileSync(path.join(root, 'db.php'), 'utf8');
const shop = fs.readFileSync(path.join(root, 'shop', 'index.html'), 'utf8');

// Caption ledger: pilihan Lunas harus masuk melalui helper transaksi, bukan update flag mentah.
assert.match(jobsApi, /settleJobRemainingPayment\([\s\S]{0,180}\$settlementMethod/);
assert.doesNotMatch(jobsApi, /'diskon','dp_amount','is_paid',[\s\S]{0,120}'catatan_desainer'/);
assert.match(db, /function settleJobRemainingPayment\([\s\S]{0,700}FOR UPDATE[\s\S]{0,1500}'Pelunasan dari Edit Nota'/);

// Caption UI: diskon terkunci hanya pada status selesai dan hasil edit tampil langsung.
assert.match(dashboard, /!j\.id \|\| j\.status !== 'SELESAI'/);
assert.match(dashboard, /async function saveEdit\(id, sourceButton = null\)[\s\S]{0,900}applySavedJob\(saved\);[\s\S]{0,180}toast\('Job berhasil diperbarui!'/);
assert.match(dashboard, /async function saveEdit[\s\S]{0,260}claimActionLock\(lockKey[\s\S]{0,520}'Idempotency-Key'/);
assert.match(dashboard, /Sisa tagihan otomatis masuk ke \+ Pembayaran\./);
assert.match(jobsApi, /\$dpPaymentTouched \|\| \$totalChanged \|\| \$diskonChanged[\s\S]{0,120}recalcJobPayment\(\$pdo, \$id\)/, 'Perubahan harga atau diskon harus menghitung ulang status pembayaran Nota.');

// Caption metode Nota: form dan API manual hanya menerima Tunai/Transfer tanpa menghapus QRIS khusus Toko.
const settlementSelect = dashboard.match(/<select id="fSettlementMethod">([\s\S]*?)<\/select>/)?.[1] || '';
assert.match(settlementSelect, /value="tunai">Tunai/);
assert.match(settlementSelect, /value="transfer">Transfer/);
assert.doesNotMatch(settlementSelect, /qris/i);
assert.match(jobsApi, /function manualJobPaymentMethodFrom\([\s\S]{0,260}\['transfer', 'tunai'\][\s\S]{0,220}InvalidArgumentException/);
assert.equal((jobsApi.match(/manualJobPaymentMethodFrom\(\$body\['settlement_method'\]/g) || []).length, 2, 'Buat dan Edit Nota wajib memvalidasi metode pelunasan manual.');
assert.match(shop, /checkoutUsesAutoQris/);
assert.match(jobsApi, /\['transfer', 'tunai', 'qris', 'tempo'\]/, 'Pembacaan metode lama tetap mempertahankan histori QRIS.');

console.log('payment-edit-contract: alur lunas dan diskon terlindungi');
