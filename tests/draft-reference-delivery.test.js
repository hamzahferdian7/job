'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const sender = fs.readFileSync(path.join(root, 'send-draft.php'), 'utf8');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');

// Caption: backend membaca ulang referensi, mempertahankan syarat grup, dan
// tetap mengirim semua media yang tersedia ke tujuan personal.
assert.match(sender, /SELECT desain_referensi FROM JobDetails WHERE id=\? LIMIT 1/);
assert.match(sender, /\$recipient\['requires_reference'\] && !\$availableReferences[\s\S]{0,120}Gambar referensi belum dicantumkan/);
assert.match(sender, /\$referenceResult = sendWaToGrup/);
assert.match(sender, /'number'\s*=>\s*\$deliveryTarget/);
assert.match(sender, /if \(\$referenceFailures\)/);
assert.match(sender, /'reference_sent' => \$referenceSent/);

// Caption: penyimpanan form menunggu upload dan konfirmasi memperingatkan referensi kosong.
assert.match(dashboard, /const formImageUploadTasks = new Set\(\)/);
assert.match(dashboard, /await waitForFormImageUploads\(\)/);
assert.match(dashboard, /function jobDesignSendState\(job\)/);
assert.match(dashboard, /Gambar referensi belum dicantumkan/);
assert.match(dashboard, /if \(!sendState\.enabled\)/);
assert.match(dashboard, /disabled aria-disabled="true" title="\$\{designSendState\.reason\}"/);
assert.match(dashboard, /disabled aria-disabled="true" title="Gambar referensi belum dicantumkan"/);
assert.match(dashboard, /Referensi: \$\{Number\(data\.reference_sent/);

console.log('draft-reference-delivery: upload, kirim media, dan pelaporan referensi terjaga');
