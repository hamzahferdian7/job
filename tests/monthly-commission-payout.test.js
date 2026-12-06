const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const api = fs.readFileSync(path.join(root, 'japi', 'commissions.php'), 'utf8');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');

// Caption kontrak: rekap Kerjo memakai bulan kalender dan membawa ID komisi yang belum cair.
assert.match(api, /function commissionMonthRange\(string \$month\): array/);
assert.match(api, /earned_at >= \? AND earned_at < \?/);
assert.match(api, /pending_commission/);
assert.match(api, /pending_ids/);
assert.match(api, /'caption' => 'Komisi Penjualan'/);
assert.match(api, /if \(isset\(\$_GET\['paid_history'\]\)\)[\s\S]*?WHERE status = 'paid'/);
assert.match(api, /COUNT\(\*\) AS paid_history_count,[\s\S]*?SUM\(commission_amount\) AS paid_history_amount/);

// Caption idempotensi: status paid boleh diputar ulang, tetapi ID hilang atau cancelled wajib ditolak.
assert.match(api, /SELECT id, status FROM Commissions WHERE id IN \(\$placeholders\) FOR UPDATE/);
assert.match(api, /in_array\(\$row\['status'\], \['earned', 'paid'\], true\)/);
assert.match(api, /paid_at = COALESCE\(paid_at, NOW\(\)\)/);

// Caption UI: admin membaca laporan bulanan dan koreksi manual dibedakan dari alur Kerjo.
assert.match(dashboard, /id="commMonth" type="month"/);
assert.match(dashboard, /\?month=' \+ encodeURIComponent\(month\)/);
assert.match(dashboard, /Tombol bayar pada tabel dipakai hanya untuk koreksi manual/);
assert.match(dashboard, /Tandai Sudah Cair/);

console.log('monthly-commission-payout: periode bulanan dan pencairan idempoten terkunci');
