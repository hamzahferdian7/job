'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const dashboard = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');

/** Caption kontrak GET: request baca identik harus berbagi Promise dan selalu melepas kunci. */
assert.match(dashboard, /const _inflightApiReads = new Map\(\)/);
assert.match(dashboard, /if \(readKey && _inflightApiReads\.has\(readKey\)\)[\s\S]{0,100}return _inflightApiReads\.get\(readKey\)/);
assert.match(dashboard, /_inflightApiReads\.set\(readKey, task\)/);
assert.match(dashboard, /finally[\s\S]{0,250}_inflightApiReads\.delete\(readKey\)/);
assert.match(dashboard, /const readKey = method === 'GET'[^\n]+\$\{responseType\}/);
assert.match(dashboard, /waPendingMediaBlob\([\s\S]{0,240}apiFetch\(url, \{ cache: 'no-store', responseType: 'blob' \}\)/);
assert.match(dashboard, /function checkVoice\(\)[\s\S]{0,220}_voiceCheckInFlight/);

/** Caption kontrak SSE: event utama hanya menjadwalkan loader gabungan, bukan memanggil query paralel langsung. */
assert.match(dashboard, /function scheduleRealtimeRefresh\(flags = \[\]\)/);
assert.match(dashboard, /setTimeout\(flushRealtimeRefresh, 180\)/);
assert.match(dashboard, /addEventListener\('job_changed',[\s\S]{0,500}scheduleRealtimeRefresh\(\['jobs', 'stats'\]\)/);
assert.match(dashboard, /addEventListener\('customer_request_changed',[^\n]+scheduleRealtimeRefresh\(\['customer', 'stats'\]\)/);
assert.doesNotMatch(dashboard, /addEventListener\('job_changed'[\s\S]{0,180}Promise\.all\(\[loadJobs\(\), loadStats\(\)\]\)/);
assert.match(dashboard, /function closeSSE\(\)[\s\S]{0,350}_realtimeRefreshFlags\.clear\(\)/);

console.log('dashboard request coordinator contract tests: OK');
