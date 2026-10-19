'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const jobsApi = fs.readFileSync(path.join(root, 'japi', 'jobs.php'), 'utf8');
const quotationsApi = fs.readFileSync(path.join(root, 'japi', 'sq.php'), 'utf8');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');

// Caption filter: status DELETE boleh dibaca Trash tanpa masuk ke alur produksi normal.
assert.match(jobsApi, /\$statusFilter !== 'DELETE' && !in_array\(\$statusFilter, STATUSES, true\)/);
assert.match(jobsApi, /if \(\$statusFilter === 'DELETE'\)[\s\S]{0,500}status = 'DELETE'/);

// Caption SQ: Trash hanya dapat dibuka dan dipulihkan admin, serta menyertakan data DP terakhir.
assert.match(quotationsApi, /if \(\$statusFilter === 'DELETE'\)[\s\S]{0,300}job_admin/);
assert.match(quotationsApi, /request_dp_amount[\s\S]{0,800}AssistantJobRequests/);
assert.match(quotationsApi, /\$action === 'restore'[\s\S]{0,500}status='PENAWARAN'/);
assert.match(quotationsApi, /ledger pengajuan DP yang sudah tersimpan/);

// Caption tampilan: satu tab menampilkan SQ dan Nota serta menyediakan pemulihan SQ.
assert.match(dashboard, /Promise\.all\(\[[\s\S]{0,220}status=DELETE[\s\S]{0,220}API_SQ[\s\S]{0,100}status=DELETE/);
assert.match(dashboard, /Trash Nota &amp; SQ/);
assert.match(dashboard, /async function restoreTrashSQ[\s\S]{0,500}action=restore/);

console.log('trash-contract: Trash Nota dan SQ dapat dibaca serta dipulihkan dengan aman');
