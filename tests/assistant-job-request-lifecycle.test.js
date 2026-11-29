'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const requestsApi = fs.readFileSync(path.join(root, 'japi', 'assistant-job-requests.php'), 'utf8');
const quotationsApi = fs.readFileSync(path.join(root, 'japi', 'sq.php'), 'utf8');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const assistantDashboard = fs.readFileSync(path.join(root, 'asisten', 'index.html'), 'utf8');

// Caption antrean: request basi tidak dihitung sebagai pekerjaan yang masih dapat di-ACC.
assert.match(requestsApi, /if \(\$status === 'PENDING'\) \$where\[\] = "sq\.status = 'PENAWARAN'"/);
assert.match(requestsApi, /function requestSqConflictMessage[\s\S]{0,900}'DELETE'[\s\S]{0,300}'EXPIRED'[\s\S]{0,300}'DEAL'/);
assert.match(requestsApi, /requestSqConflictMessage\([\s\S]{0,180}, 409\)/);
assert.match(requestsApi, /QuotationMalReference::filterReferenceGallery\([\s\S]{0,180}\$row\['referensi_motif'\][\s\S]{0,180}\$row\['ukuran_items'\]/);

// Caption perlindungan DP: penghapusan mengunci dan menolak SQ yang masih memiliki request pembayaran aktif.
assert.match(quotationsApi, /if \(\$method === 'DELETE'\)[\s\S]{0,700}beginTransaction\(\)[\s\S]{0,600}FOR UPDATE/);
assert.match(quotationsApi, /AssistantJobRequests[\s\S]{0,260}status IN \('PENDING','APPROVED'\)[\s\S]{0,500}DomainException[\s\S]{0,180}409/);
assert.doesNotMatch(quotationsApi, /UPDATE AssistantJobRequests[\s\S]{0,260}status='REJECTED'/);
assert.match(assistantDashboard, /isPenawaran && !isAdminMode && !request[\s\S]{0,220}deleteSQ/);
assert.match(assistantDashboard, /SQ terkunci karena sudah ada pengajuan DP/);

// Caption tampilan: konflik bisnis memakai peringatan, sedangkan error server tetap merah.
assert.match(dashboard, /const isStateConflict = e\.status === 409 \|\| e\.status === 422/);
assert.match(dashboard, /isStateConflict \? 'warning' : 'error'/);

console.log('assistant-job-request-lifecycle: request basi dan penghapusan SQ terlindungi');
