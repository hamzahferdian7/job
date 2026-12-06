'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const dashboard = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');

function sourceBlock(startMarker, endMarker) {
  const start = dashboard.indexOf(startMarker);
  const end = dashboard.indexOf(endMarker, start);
  assert.ok(start >= 0 && end > start, `Blok ${startMarker} tidak ditemukan.`);
  return dashboard.slice(start, end);
}

const statusSource = sourceBlock('const STATUSES = [', 'const PRIORITIES = [');
const sqStatusSource = sourceBlock('const SQ_STATUSES = [', 'let sqList = [];');
const donutSource = sourceBlock('function drawDonut(', '// ───────────────────────────────────────────────────────────────────────\n// Panel File Nyasar');

/** Caption: kontrak perilaku menjalankan pembuat legenda asli tanpa membuka API atau browser produksi. */
function renderLegend(role, breakdown, total) {
  const elements = {
    donutChart: {
      style: {},
      getContext: () => ({
        scale() {}, clearRect() {}, beginPath() {}, arc() {}, stroke() {},
        set strokeStyle(value) {}, set lineWidth(value) {}, set lineCap(value) {},
      }),
    },
    donutTotal: { textContent: '' },
    chartLegend: { innerHTML: '' },
  };
  const context = {
    console,
    Date,
    document: {
      documentElement: {},
      getElementById: id => elements[id],
    },
    window: { devicePixelRatio: 1 },
    getComputedStyle: () => ({ getPropertyValue: () => '#334155' }),
    getJobRole: () => role,
    cncJobs: [],
    _fiberData: { unmatched: [] },
    _filterNyasarByRange: rows => rows,
    clearInterval() {},
    setInterval: () => 1,
  };
  vm.createContext(context);
  vm.runInContext(`
    ${statusSource}
    ${sqStatusSource}
    const ROLE_STATUSES = { job_admin: STATUSES.map(status => status.id), job_finance: STATUSES.map(status => status.id) };
    let _sqSummaryState = { pending: [], errors: [] };
    let lastBreakdown = {};
    let lastTotal = 0;
    let _nyasarFlip = false;
    let _nyasarTimer = null;
    ${donutSource}
    drawDonut(${JSON.stringify(breakdown)}, ${Number(total)});
  `, context);
  return elements.chartLegend.innerHTML;
}

const adminEmptyLegend = renderLegend('job_admin', { DALAM_PENGANTARAN: 0 }, 0);
for (const label of [
  'DP Masuk', 'Proses Desain', 'Ditinjau Pelanggan', 'Convert SVG → DXF',
  'Antri Cutting', 'Proses Cutting', 'Finishing', 'Quality Control',
  'Siap Jemput / Antar', 'Selesai', 'File Nyasar',
]) {
  assert.ok(adminEmptyLegend.includes(label), `${label} wajib tetap tampil saat nol.`);
}
assert.doesNotMatch(adminEmptyLegend, /Dalam Pengantaran/);
assert.equal((adminEmptyLegend.match(/<span class="legend-count"[^>]*>0<\/span>/g) || []).length, 11);
assert.match(adminEmptyLegend, /data-status="DP_MASUK" role="button" tabindex="0" aria-label="Buka DP Masuk"/);
assert.match(adminEmptyLegend, /role="button" tabindex="0" aria-label="Buka File Nyasar"/);

const financeEmptyLegend = renderLegend('job_finance', {}, 0);
assert.ok(financeEmptyLegend.includes('Selesai'));
assert.ok(!financeEmptyLegend.includes('File Nyasar'), 'Role tanpa akses tidak boleh melihat File Nyasar.');
assert.doesNotMatch(financeEmptyLegend, /Dalam Pengantaran/);
assert.equal((financeEmptyLegend.match(/<span class="legend-count"[^>]*>0<\/span>/g) || []).length, 10);

const mixedLegend = renderLegend('job_admin', { PROSES_DESAIN: 2, DALAM_PENGANTARAN: 1, SELESAI: 0 }, 3);
assert.match(mixedLegend, /data-status="PROSES_DESAIN"[\s\S]*?<span class="legend-count"[^>]*>2<\/span>/);
assert.match(mixedLegend, /data-status="DALAM_PENGANTARAN"[^>]*>(?:(?!data-status=)[\s\S])*?<span class="legend-count"[^>]*>1<\/span>/);
assert.match(mixedLegend, /data-status="SELESAI"[\s\S]*?<span class="legend-count"[^>]*>0<\/span>/);

console.log('Legenda donat: Dalam Pengantaran hanya tampil saat ada job, status JO lain tetap tampil saat nol.');
