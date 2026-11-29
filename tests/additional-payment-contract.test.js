'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const paymentsApi = fs.readFileSync(path.join(root, 'japi', 'payments.php'), 'utf8');
const proofLibrary = fs.readFileSync(path.join(root, 'payment-proof-lib.php'), 'utf8');

// Caption OCR: DP awal dan pembayaran lanjutan wajib memakai pembaca nominal yang sama.
assert.match(dashboard, /async function readPaymentNominalFromImage[\s\S]{0,1400}ocrWithTesseract[\s\S]{0,1400}ocrDPWithOpenRouter/);
assert.match(dashboard, /async function scanDP[\s\S]{0,3200}readPaymentNominalFromImage\(dataUrl, 'dpStatus'\)/);
assert.match(dashboard, /async function scanAdditionalPayment[\s\S]{0,2200}readPaymentNominalFromImage\(dataUrl, 'additionalPaymentOcrStatus'\)/);
assert.match(dashboard, /const amountInput = document\.getElementById\('payAmount'\)[\s\S]{0,2200}amountInput\.value = nominal\.toLocaleString\('id-ID'\)/);
assert.match(dashboard, /id="payProofFile"[^>]*accept="image\/\*,application\/pdf"[^>]*onchange="scanAdditionalPayment\(this\)"/);
assert.doesNotMatch(dashboard, /id="payProof(?:Gallery|Camera)"/);
assert.match(dashboard, /Transfer dibaca otomatis\. Nominal tetap dapat dikoreksi\./);

// Caption ledger: hasil OCR hanya mengisi form, sedangkan commit tetap melalui endpoint idempoten.
assert.match(dashboard, /async function submitPayment[\s\S]{0,900}fd\.append\('proof', proofFile\)[\s\S]{0,700}Idempotency-Key/);
assert.match(paymentsApi, /recordPaymentWithAllocation\([\s\S]{0,900}enqueueJobIntegrationSync/);
assert.match(proofLibrary, /storeJobPaymentProof[\s\S]{0,2600}jobStampImageTimestamp/);

console.log('additional-payment-contract: OCR, ledger, dan bukti pembayaran terlindungi');
