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

// Simulasikan perubahan tahap tanpa SSE, termasuk dua Nota dengan nama pelanggan sama.
async function testDetailStatus() {
  const source = dashboard.slice(dashboard.indexOf('function mergeDashboardJobRows('), dashboard.indexOf('function prefetchJobDetail('));
  const requests = [];
  const api = Function('apiFetch', `
    let jobs = [];
    const _jobDetailCache = new Map(), _jobDetailInflight = new Map(), JOB_DETAIL_CACHE_MS = 90000;
    const API = '/jobs', currentRange = '', getRangeFrom = () => '', sortDashboardJobs = rows => rows;
    ${source}
    return { mergeDashboardJobRows, cacheDashboardJobDetail, fetchJobDetail, warmDashboardJobDetails,
      replace: rows => jobs = rows, status: () => jobs[0].status };
  `)(url => new Promise(resolve => requests.push({ url, resolve })));
  const design = { id: 1, customer_name: 'Contoh', status: 'PROSES_DESAIN', updatedAt: '2026-12-29 10:00:00', history: [] };
  const review = { ...design, status: 'REVIEW_DESAIN' };
  const other = { ...design, id: 2 };
  api.cacheDashboardJobDetail(design);
  api.cacheDashboardJobDetail(other);
  api.mergeDashboardJobRows([review]);
  assert.equal(await api.fetchJobDetail(2), other);
  const clicks = [api.fetchJobDetail(1), api.fetchJobDetail(1)];
  assert.deepEqual(requests.map(r => r.url), ['/jobs/1']);
  requests.shift().resolve(review);
  assert.deepEqual(await Promise.all(clicks), [review, review]);

  // Status juga boleh mundur. Respons batch lama tidak boleh mengganti hasil daftar terbaru.
  api.replace([design]);
  const batch = api.warmDashboardJobDetails([design]);
  requests.shift().resolve({ data: [review] });
  await batch;
  assert.equal(api.status(), design.status);
  const pending = api.fetchJobDetail(1);
  api.replace([review]);
  requests.shift().resolve(design);
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(api.status(), review.status);
  requests.shift().resolve(review);
  assert.equal(await pending, review);
  assert.equal(requests.length, 0);
  console.log('Sinkronisasi status daftar dan detail Nota lulus.');
}
testDetailStatus().catch(error => { console.error(error); process.exitCode = 1; });
