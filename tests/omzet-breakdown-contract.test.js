'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const statsApi = fs.readFileSync(path.join(root, 'japi', 'stats.php'), 'utf8');

// Caption: modal wajib meminta breakdown dengan rentang yang sama seperti kartu omzet.
assert.match(dashboard, /new URLSearchParams\(\{ breakdown: '1' \}\)/);
assert.match(dashboard, /query\.set\('from', fromParam\)/);
assert.doesNotMatch(dashboard, /const eligible = jobs\.filter\(j => j\.status !== 'DELETE'\)/);
assert.match(dashboard, /Periode:[\s\S]{0,160}omzet setelah diskon/);

// Caption: status komisi dibedakan eksplisit dan komisi batal tidak masuk agregat.
assert.match(dashboard, /Belum dibayar/);
assert.match(dashboard, /Sudah dibayar/);
assert.match(statsApi, /c\.status IN \('earned', 'paid'\)/);
assert.match(statsApi, /j\.createdAt >= \?/);
assert.match(statsApi, /INNER JOIN JobDetails j ON j\.id = c\.job_id/);

// Caption: omzet per sales memakai rumus bersih yang identik dengan total kartu.
const netFormula = /GREATEST\(0, COALESCE\(total_price, 0\) - COALESCE\(diskon, 0\)\)/g;
assert.ok((statsApi.match(netFormula) || []).length >= 2, 'Rumus omzet bersih harus dipakai untuk sales dan pelanggan.');
assert.match(dashboard, /function rangeDateParam\(date\)/);
assert.match(dashboard, /if \(rangeId === 'all'\) return '1970-01-01'/);

console.log('omzet-breakdown-contract: periode, omzet bersih, dan status komisi terjaga');
