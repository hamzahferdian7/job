'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const jobsApi = fs.readFileSync(path.join(root, 'japi', 'jobs.php'), 'utf8');
const sqApi = fs.readFileSync(path.join(root, 'japi', 'sq.php'), 'utf8');
const statsApi = fs.readFileSync(path.join(root, 'japi', 'stats.php'), 'utf8');
const deadlinePolicy = fs.readFileSync(path.join(root, 'app', 'Order', 'JobDeadlinePolicy.php'), 'utf8');
const database = fs.readFileSync(path.join(root, 'db.php'), 'utf8');

/** Caption kontrak startup: splash hanya menunggu state rentang dan angka ringkas. */
const init = dashboard.match(/async function init\(\)[\s\S]+?\n}\n\n\/\/ ===== RENDER =====/)?.[0] || '';
const hidePosition = init.indexOf("document.getElementById('loadingOverlay').style.display = 'none'");
assert.ok(hidePosition > 0, 'Startup harus menutup splash setelah ringkasan siap.');
assert.ok(init.indexOf('await loadAdminRange()') < hidePosition, 'State rentang DB harus dibaca sebelum splash ditutup.');
assert.ok(init.indexOf('await loadStats()') < hidePosition, 'Ringkasan harus siap sebelum splash ditutup.');
assert.doesNotMatch(init.slice(0, hidePosition), /await[^;\n]*loadJobs\(|fetchDashboardJobSlice\(/);

/** Caption kontrak cache status: snapshot lokal tampil dahulu, lalu server merevalidasi tanpa panel kosong. */
const statusList = dashboard.match(/async function renderStatusJobList\(statusId[\s\S]+?\n}\n\n\/\/ Show jobs by calendar date/)?.[0] || '';
assert.ok(statusList.indexOf('getJobsForStatus(statusId, filterMine)') < statusList.indexOf('await fetchDashboardJobSlice({ status: statusId, limit:'), 'Daftar lokal harus dirender sebelum revalidasi jaringan.');
assert.match(statusList, /warmDashboardJobDetails\(matchedJobs\)/);
assert.match(dashboard, /function dashboardJobQuery[\s\S]+?new URLSearchParams\(\{ limit: String\(filters\.limit \|\| 500\), view }\)/);
assert.match(dashboard, /if \(fromParam && !filters\.deadline\) query\.set\('from', fromParam\)/);
assert.match(dashboard, /function jobCreatedInRange[\s\S]+?j\.status !== 'SELESAI'\) return true/);
assert.match(dashboard, /status: statusId, limit: statusId === 'SELESAI' \? 1000 : 500/);
assert.match(dashboard, /JOB_LIST_SEARCH_THRESHOLD = 10/);
assert.match(dashboard, /totalItems > JOB_LIST_SEARCH_THRESHOLD/);
assert.match(dashboard, /function filterJobList[\s\S]+?data-job-search/);
// Caption pencarian: nama beraksen dan nomor Nota harus masuk indeks dengan bentuk yang konsisten.
const normalizeSearchSource = dashboard.match(/function normalizeJobListSearch\(value\) \{[\s\S]*?^\}/m)?.[0] || '';
assert.ok(normalizeSearchSource, 'Normalizer pencarian daftar harus tersedia.');
const normalizeJobListSearch = Function(`${normalizeSearchSource}; return normalizeJobListSearch;`)();
assert.equal(normalizeJobListSearch('  José JO-2026-001  '), 'jose jo-2026-001');
const filterSearchSource = dashboard.match(/function filterJobList\(input\) \{[\s\S]*?^\}/m)?.[0] || '';
assert.ok(filterSearchSource, 'Filter pencarian daftar harus tersedia.');
const searchContext = {};
const filterJobList = Function('normalizeJobListSearch', 'activeJobListContext', `${filterSearchSource}; return filterJobList;`)(normalizeJobListSearch, searchContext);
const searchRows = [
  { dataset: { jobSearch: 'jose jo-2026-001 stainless' }, hidden: false },
  { dataset: { jobSearch: 'budi jo-2026-002 galvanis' }, hidden: false },
];
const searchStatus = { textContent: '' };
const searchEmpty = { hidden: true };
const searchPanel = {
  querySelectorAll: () => searchRows,
  querySelector: selector => selector === '.job-list-search-status' ? searchStatus : searchEmpty,
};
filterJobList({ value: 'José 001', closest: () => searchPanel });
assert.deepEqual(searchRows.map(row => row.hidden), [false, true]);
assert.equal(searchStatus.textContent, '1 dari 2');
assert.equal(searchEmpty.hidden, true);
assert.equal(searchContext.searchQuery, 'José 001');
assert.match(dashboard, /\.job-list-search-input \{[^}]*min-height:44px/);
assert.match(dashboard, /@media \(max-width: 600px\) \{[\s\S]+?\.job-list-tools \{ flex-basis:100%; \}/);

/** Caption kontrak SQ: klik status harus membedakan proses memuat, kosong, dan gagal. */
const sqStatusList = dashboard.match(/async function showSQByStatus\(sqStatusId[\s\S]+?\n}\n\nfunction assistantJobRequestCard/)?.[0] || '';
assert.ok(sqStatusList.indexOf('renderJobListLoading(') < sqStatusList.indexOf('await loadSQStatusList('), 'Loading SQ harus terlihat sebelum request jaringan.');
assert.match(sqStatusList, /Gagal memuat daftar[\s\S]+?Coba lagi/);
assert.match(dashboard, /function renderSQStatusList[\s\S]+?rows\.length === 0[\s\S]+?Tidak ada \$\{sqSt\.label}/);
assert.match(dashboard, /function loadSQStatusList[\s\S]+?status: sqStatus\.dbId[\s\S]+?view: 'list'/);
assert.doesNotMatch(init, /loadSQList\(\)/, 'Startup tidak boleh mengunduh seluruh detail SQ.');
assert.match(dashboard, /const legendAction = \(label, action\) => `role="button" tabindex="0"[\s\S]+?event\.key==='Enter'[\s\S]+?event\.key===' '/);

/** Caption kontrak ringkasan SQ: refresh lambat tidak boleh mengganti angka valid dengan nol palsu. */
assert.match(dashboard, /previousSummaryValues[\s\S]+?_sqSummaryState[\s\S]+?pending: SQ_STATUSES\.map/);
assert.match(dashboard, /if \(!hasItems && !isPending && !hasError\) return;/);
assert.match(dashboard, /const countText = hasItems \? String\(count\) : \(hasError \? '!' : '&hellip;'\)/);
assert.match(dashboard, /if \(customerStats\)[\s\S]+?else summaryErrors\.push\('SQ_CUSTOMER_REQUEST'\)/);
assert.match(dashboard, /API_CUSTOMER_REQUESTS\}\?stats=1`\)/, 'Badge Form Pelanggan aktif tidak boleh dipotong rentang histori.');

/** Caption kontrak warm-up: pemanasan dimulai setelah splash dan detail memakai satu request batch. */
assert.ok(init.indexOf('scheduleDashboardDataWarmup(activeRows)') > hidePosition, 'Warm-up tidak boleh menahan tampilan awal.');
assert.ok(
  init.indexOf("fetchDashboardJobSlice({ scope: 'active' })") < init.indexOf('scheduleDashboardBackgroundTask(() => Promise.allSettled(['),
  'Snapshot Nota aktif harus masuk antrean sebelum master data pendukung.'
);
assert.match(dashboard, /function warmDashboardJobDetails[\s\S]+?dashboardJobQuery\(\{ ids, limit: ids\.length }, 'warm'\)/);
assert.match(jobsApi, /\$warmView[\s\S]+?JobOrderHistories WHERE job_order_id IN/);

/** Caption kontrak backend: status/tanggal benar-benar masuk WHERE dan detail besar tidak ikut view list. */
assert.match(jobsApi, /\$where\[\] = 'jd\.status = \?'/);
assert.match(jobsApi, /\$where\[\] = 'jd\.deadline = \?'/);
assert.match(jobsApi, /\$listView[\s\S]+?jd\.ukuran_items[\s\S]+?: 'jd\.\*'/);
// Caption identitas: daftar ringkas tetap wajib membawa satu paket nama, HP, dan alamat untuk kirim/edit Nota.
assert.match(jobsApi, /jd\.customer_name, jd\.customer_phone, jd\.customer_email, jd\.customer_address/);
assert.match(jobsApi, /jd\.createdAt >= \? OR jd\.status != 'SELESAI'/);
assert.match(jobsApi, /\$statusFilter === 'SELESAI'[\s\S]+?jd\.updatedAt DESC, jd\.id DESC/);
assert.match(sqApi, /\$where\[\] = 'status = \?'/);
assert.match(sqApi, /\$where\[\] = 'createdAt >= \?'/);
assert.match(sqApi, /\$listView[\s\S]+?id, quote_number, customer_name[\s\S]+?: '\*'/);
assert.match(statsApi, /calendarBreakdown/);
assert.match(statsApi, /createdAt >= \? OR status != 'SELESAI'/);

/** Caption kontrak keterlambatan: kartu dan panel wajib memakai satu definisi backend. */
assert.match(jobsApi, /JobDeadlinePolicy::overdueSql\('jd'\)/);
assert.match(statsApi, /JobDeadlinePolicy::overdueSql\('jd'\)/);
assert.match(deadlinePolicy, /status IN \('SIAP_JEMPUT','DALAM_PENGANTARAN'\)/);
assert.match(deadlinePolicy, /SELECT MIN\(overdue_history\.createdAt\)[\s\S]+?to_status = 'SIAP_JEMPUT'/);
assert.match(deadlinePolicy, /> CONCAT\(\{\$job\}\.deadline, ' 23:59:59'\)/);

/** Caption kontrak kalender: titik bulan tidak boleh ikut filter periode dashboard. */
assert.match(dashboard, /function getCalendarMonthWindow[\s\S]+?calendar_from:[\s\S]+?calendar_to:/);
assert.match(dashboard, /function calNav[\s\S]+?loadCalendarMonthBreakdown\(\)/);
assert.match(dashboard, /calendar_only: '1'/);
assert.match(dashboard, /_calendarMonthCache\.get\(calendarWindow\.key\)/);
assert.match(dashboard, /role="button" tabindex="0" aria-label="Buka rincian/);
assert.match(dashboard, /event\.key==='Enter'\|\|event\.key===' '/);
assert.match(dashboard, /setCalendarMonthLoadState\('loading', 'Memuat titik\.\.\.'\)/);
assert.match(dashboard, /setCalendarMonthLoadState\('error', 'Gagal memuat'\)/);
assert.match(statsApi, /function calendarBreakdownForWindow[\s\S]+?deadline BETWEEN \? AND \?/);
assert.match(statsApi, /isset\(\$_GET\['calendar_only'\]\)[\s\S]+?calendarBreakdownForWindow/);

/** Caption kontrak indeks: pertumbuhan histori tidak boleh mengubah filter menjadi full table scan. */
assert.match(database, /idx_job_status_created/);
assert.match(database, /idx_job_deadline_status/);
assert.match(database, /idx_sq_status_created/);

/** Caption kontrak realtime: event tidak boleh memuat ulang 500 Nota tanpa panel aktif. */
const realtime = dashboard.match(/async function flushRealtimeRefresh\(\)[\s\S]+?return null;\n}/)?.[0] || '';
assert.doesNotMatch(realtime, /tasks\.push\(loadJobs\(\)\)/);
assert.match(realtime, /invalidateJobSliceCache\(\)/);

console.log('dashboard lazy loading contract tests: OK');
