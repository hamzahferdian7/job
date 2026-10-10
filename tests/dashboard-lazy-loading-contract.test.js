'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const jobsApi = fs.readFileSync(path.join(root, 'japi', 'jobs.php'), 'utf8');
const statsApi = fs.readFileSync(path.join(root, 'japi', 'stats.php'), 'utf8');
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
assert.ok(statusList.indexOf('getJobsForStatus(statusId, filterMine)') < statusList.indexOf('await fetchDashboardJobSlice({ status: statusId }'), 'Daftar lokal harus dirender sebelum revalidasi jaringan.');
assert.match(statusList, /warmDashboardJobDetails\(matchedJobs\)/);
assert.match(dashboard, /function dashboardJobQuery[\s\S]+?new URLSearchParams\(\{ limit: String\(filters\.limit \|\| 500\), view }\)/);
assert.match(dashboard, /if \(fromParam\) query\.set\('from', fromParam\)/);
assert.match(dashboard, /function jobCreatedInRange[\s\S]+?j\.status !== 'SELESAI'\) return true/);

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
assert.match(statsApi, /calendarBreakdown/);
assert.match(statsApi, /createdAt >= \? OR status != 'SELESAI'/);

/** Caption kontrak indeks: pertumbuhan histori tidak boleh mengubah filter menjadi full table scan. */
assert.match(database, /idx_job_status_created/);
assert.match(database, /idx_job_deadline_status/);

/** Caption kontrak realtime: event tidak boleh memuat ulang 500 Nota tanpa panel aktif. */
const realtime = dashboard.match(/async function flushRealtimeRefresh\(\)[\s\S]+?return null;\n}/)?.[0] || '';
assert.doesNotMatch(realtime, /tasks\.push\(loadJobs\(\)\)/);
assert.match(realtime, /invalidateJobSliceCache\(\)/);

console.log('dashboard lazy loading contract tests: OK');
