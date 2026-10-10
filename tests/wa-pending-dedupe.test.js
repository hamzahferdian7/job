'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname, '..', 'db.php'), 'utf8');
const api = fs.readFileSync(path.join(__dirname, '..', 'japi', 'wa-pending.php'), 'utf8');
const dashboard = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');
const start = source.indexOf('function sendWaToGrup(');
const end = source.indexOf('function retryPendingWa(', start);
assert.notEqual(start, -1, 'Helper pengiriman WA harus tersedia');
assert.notEqual(end, -1, 'Batas helper pengiriman WA harus tersedia');
const sender = source.slice(start, end);
const retry = source.slice(end);

// Caption: antrean baru dibuat setelah semua sesi gagal, lalu payload identik diperiksa di bawah lock.
const failureMarker = sender.indexOf('// Semua session gagal');
const lockMarker = sender.indexOf('SELECT GET_LOCK');
const duplicateMarker = sender.indexOf("status='pending'");
const insertMarker = sender.indexOf('INSERT INTO WaPendingMessages');
assert.ok(failureMarker >= 0 && failureMarker < lockMarker);
assert.ok(lockMarker < duplicateMarker && duplicateMarker < insertMarker);
assert.match(sender, /endpoint=\? AND context <=> \? AND status='pending'/);
assert.match(sender, /\$pendingPayload == \$bufferPayload/);
assert.match(sender, /'deduplicated' => true/);
assert.match(sender, /'deduplicated' => false/);
assert.match(sender, /Antrean WA sedang diproses; silakan coba lagi/);

// Caption: retry membatalkan Nota/promo Helmi sebelum membuka koneksi ke WA bot.
const exclusionMarker = retry.indexOf('customerMessagePendingBlocked');
const sessionMarker = retry.indexOf('foreach ($sessions as $sid)');
assert.ok(exclusionMarker >= 0 && exclusionMarker < sessionMarker);
assert.match(retry, /'reason' => 'customer_excluded'/);

// Caption: sales mendapat antrean sesi sendiri saja; pengecekan yang sama wajib berlaku untuk list, retry, retry-all, dan hapus.
assert.match(api, /\$isSales = in_array\('job_finance', \$perms, true\)/);
assert.match(api, /findWaSessionForSales\(\$pdo, \$actorName\)/);
assert.match(api, /function waPendingCanAccess\(/);
assert.match(api, /hash_equals\(\$salesSession, waPendingPayloadSession\(\$row\)\)/);
assert.match(api, /waPendingRequireOwned\(\$pdo, \$id, \$isAdmin, \$salesSession\)/);
assert.match(api, /waPendingRowsForActor\(\$pdo, \$isAdmin, \$salesSession\)/);
assert.match(dashboard, /\['job_admin','job_finance'\]\.includes\(permission\)/);
assert.match(dashboard, /_btnWaPending\.style\.display = \(isAdmin \|\| isSales\)/);

console.log('wa-pending-dedupe: kegagalan nyata ditampung sekali tanpa menggandakan pesan');
