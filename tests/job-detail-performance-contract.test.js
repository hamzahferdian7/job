'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const dashboard = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');
const detail = dashboard.match(/async function openDetail\(id\)[\s\S]+?\n}\n\n\/\/ ===== PER-STATUS PROOF FUNCTIONS/)?.[0] || '';

/** Caption kontrak respons: kerangka tampil sebelum request detail sehingga klik selalu mendapat umpan balik. */
assert.match(detail, /openModal\([\s\S]{0,500}Memuat detail nota/);
assert.ok(
  detail.indexOf('Memuat detail nota') < detail.indexOf('await fetchJobDetail(id)'),
  'Kerangka detail harus tampil sebelum request jaringan.'
);
/** Caption kontrak cache: modal memakai helper single-flight yang dapat dipanaskan sebelum klik. */
assert.match(detail, /j = await fetchJobDetail\(id\)/);
assert.match(dashboard, /function fetchJobDetail\(jobId[\s\S]+?_jobDetailInflight/);
assert.match(dashboard, /function cacheDashboardJobDetail\(job\)[\s\S]+?mergeDashboardJobRows\(\[job\]\)/);
/** Caption kontrak jalur kritis: data opsional baru diminta setelah HTML utama dipasang. */
const renderPosition = detail.indexOf('detailOverlay.innerHTML = detailHtml');
assert.ok(renderPosition > 0, 'Kartu utama harus dipasang secara atomik.');
['hydrateDetailVoucherAction(j)', 'hydrateDetailProofs(j.id)', 'hydrateDetailFiberDxf(j)'].forEach(call => {
  assert.ok(detail.indexOf(call) > renderPosition, `${call} harus berjalan setelah kartu utama dirender.`);
});
assert.doesNotMatch(detail.slice(0, renderPosition), /await\s+(?:Promise\.all|ensureFiberDxfLoaded|fetch\('\/dp-proof\.php|apiFetch\(`\$\{API_REVIEW_VOUCHERS\})/);

/** Caption kontrak fiber: status desain awal tidak boleh memindai ribuan file dan hasil kosong harus dicache. */
assert.match(dashboard, /let _fiberSnapshotReady = false/);
assert.match(dashboard, /let _fiberLoadPromise = null/);
assert.match(dashboard, /function ensureFiberDxfLoaded\(\)/);
assert.match(dashboard, /function detailNeedsFiberDxf\(job\)/);
assert.doesNotMatch(detail, /if \(!_fiberByJob\[j\.id\]\) await loadFiberDxf\(\)/);
assert.match(dashboard, /function hydrateDetailFiberDxf\(job\)/);
assert.match(dashboard, /ensureFiberDxfLoaded\(\)[\s\S]{0,500}detailDxfTimelineHtml\(job\)/);

console.log('job detail performance contract tests: OK');
