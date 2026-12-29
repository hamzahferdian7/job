'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const rankingPage = fs.readFileSync(path.join(root, 'pelanggan', 'index.html'), 'utf8');
const jobsApi = fs.readFileSync(path.join(root, 'japi', 'jobs.php'), 'utf8');
const customersApi = fs.readFileSync(path.join(root, 'japi', 'customers.php'), 'utf8');

/** Caption kontrak edit: form Nota tidak boleh dibuka dari payload daftar yang sengaja ringkas. */
const editFlow = dashboard.match(/async function openEdit\([^\n]*\)[\s\S]+?\n}\n\nasync function saveEdit/)?.[0] || '';
assert.match(editFlow, /if \(!Array\.isArray\(j\.history\)\)[\s\S]+?await fetchJobDetail\(id\)/);
assert.ok(
  editFlow.indexOf('await fetchJobDetail(id)') < editFlow.indexOf('formHtml(j)'),
  'Data lengkap Nota harus dimuat sebelum form Edit dirender.'
);
assert.match(dashboard, /function cacheDashboardJobDetail\(job\)[\s\S]+?mergeDashboardJobRows\(\[job\]\)/);

/** Caption kontrak konversi: SQ menjadi pagar terakhir bila browser mengirim identitas kosong. */
assert.match(
  jobsApi,
  /foreach \(\['customer_name','customer_phone','customer_address'] as \$field\)[\s\S]+?trim\(\(string\)\(\$body\[\$field\] \?\? ''\)\) === ''[\s\S]+?\$sourceSq\[\$field\]/
);

/** Caption identitas ranking: alias master menang tanpa menulis ulang nama pada Nota lama. */
assert.match(customersApi, /SELECT name, is_reseller[\s\S]+?FROM Clients[\s\S]+?status = 'ACTIVE'/);
assert.match(customersApi, /if \(\$masterName !== ''\) \$r\['name'\] = \$masterName/);

/** Di ponsel, hanya HP dan Nota hilang. Nama dan alamat berbagi ruang dalam satu sel. */
assert.match(rankingPage, /@media\s*\(max-width:600px\)[^{]*\{[\s\S]+?\.ranking-mobile-optional[^\n]*\{display:none\}/);
assert.match(rankingPage, /td\.ranking-amount\{white-space:normal\}/);
for (const heading of ['HP', 'Nota']) {
  assert.match(
    rankingPage,
    new RegExp(`<th class="ranking-mobile-optional"[^>]*>${heading}<\\/th>`),
    `Kolom ${heading} wajib disembunyikan di mobile.`
  );
}
assert.equal(
  (rankingPage.match(/<td class="ranking-mobile-optional"/g) || []).length,
  2,
  'Hanya isi HP dan Nota yang boleh hilang di mobile.'
);
assert.match(rankingPage, /<th id="ranking-address-heading" class="ranking-address-heading"[^>]*>Alamat<\/th>/);
assert.match(rankingPage, /<td class="ranking-mobile-customer" colspan="2" headers="ranking-customer-heading ranking-address-heading">/);
assert.match(rankingPage, /\.ranking-mobile-address\{\s*float:right;/);
assert.match(rankingPage, /<span class="ranking-mobile-address">\$\{address\}<\/span>\$\{customerName\}/);
assert.match(rankingPage, /\.ranking-mobile-flow,\.ranking-mobile-address\{[^}]*overflow-wrap:normal/);

/** Pencarian menggunakan baris sendiri agar rentang tanggal dan aksinya tetap berdekatan. */
assert.match(rankingPage, /\.filter-bar #searchInput\{flex:1 0 100%;min-width:0\}/);
assert.match(rankingPage, /id="searchInput"[\s\S]*?id="dateFrom"[\s\S]*?id="dateTo"[\s\S]*?>Filter<\/button>[\s\S]*?>Reset<\/button>/);

console.log('customer identity contract tests: OK');
