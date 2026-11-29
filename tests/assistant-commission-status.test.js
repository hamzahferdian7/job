'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const status = require(path.join(root, 'assets', 'js', 'assistant-sales-status.js'));
const assistantHtml = fs.readFileSync(path.join(root, 'asisten', 'index.html'), 'utf8');
const commissionsApi = fs.readFileSync(path.join(root, 'japi', 'commissions.php'), 'utf8');

// Caption status bisnis: paid dan earned wajib diterjemahkan tanpa menebak status estimasi.
assert.deepEqual(status.commissionState({ status: 'paid' }), {
  key: 'paid', label: 'Sudah Cair', description: 'Komisi sudah dicairkan',
});
assert.deepEqual(status.commissionState({ status: 'earned' }), {
  key: 'unpaid', label: 'Belum Cair', description: 'Komisi sudah tercatat dan belum dicairkan',
});
assert.equal(status.commissionState({ status: 'cancelled' }), null);
assert.equal(status.commissionState(null), null);

// Caption identitas asisten: Joko merah, Rifki hijau, dan nama lain tetap stabil.
assert.equal(status.assistantToneClass('Joko'), 'assistant-tone-joko');
assert.equal(status.assistantToneClass(' JOKO '), 'assistant-tone-joko');
assert.equal(status.assistantToneClass('Rifki'), 'assistant-tone-rifki');
assert.equal(status.assistantToneClass('Hamzah Ferdian'), status.assistantToneClass(' hamzah ferdian '));
assert.equal(status.assistantToneClass(''), 'assistant-tone-unassigned');
assert.equal(
  status.resolveTargetSalesName({ assist_for_sales: 'Hamzah', sales_name: 'Rifki' }, { target_sales_name: 'Joko' }),
  'Hamzah'
);
assert.equal(status.resolveTargetSalesName({ sales_name: 'Rifki' }, null), '');
assert.equal(status.resolveTargetSalesName({}, { target_sales_name: 'Joko' }), 'Joko');
assert.equal(status.resolveAssistantName({ assistant_name: 'Ayu', sales_name: 'Rifki' }), 'Ayu');
assert.equal(status.resolveAssistantName({ sales_name: 'Rifki' }), 'Rifki');

// Caption tampilan: kartu membedakan asisten dan sales tujuan tanpa menebak data lama.
assert.match(assistantHtml, /assistant-sales-status\.js/);
assert.match(assistantHtml, /class="sq-card \$\{assistantTone\}" role="button" tabindex="0"/);
assert.match(assistantHtml, /onkeydown="openSQCardFromKey\(event,\$\{sq\.id\}\)"/);
assert.match(assistantHtml, /class="sq-assistant-name">Asisten \$\{esc\(assistantName \|\| 'belum dicatat'\)\}/);
assert.match(assistantHtml, /Sales tujuan belum dicatat/);
assert.match(assistantHtml, /assistantToneClass\(assistantName\)/);
assert.match(assistantHtml, /\.assistant-tone-joko\{--assistant-color:#fb7185;--assistant-color-light:#be123c\}/);
assert.match(assistantHtml, /\.assistant-tone-rifki\{--assistant-color:#4ade80;--assistant-color-light:#166534\}/);
assert.doesNotMatch(assistantHtml, /asisten untuk \$\{esc\(targetSales\)\}/);
assert.match(assistantHtml, /\$\{targetSales \? 'Edit' : 'Isi Sales Tujuan'\}/);
assert.match(assistantHtml, /Caption pemulihan data lama: edit SQ meminta sales tujuan jika kolomnya masih kosong/);
assert.match(assistantHtml, /Sales tujuan: <b>\$\{esc\(_selectedAssistForSales\)\}<\/b>/);

// Caption pencairan: label eksplisit, keyboard, serta state muat dan gagal harus tersedia.
assert.match(assistantHtml, /commission-status-\$\{state\.key\}/);
assert.match(assistantHtml, /Menunggu Lunas · Estimasi/);
assert.match(assistantHtml, /Status pencairan gagal dimuat/);
assert.match(assistantHtml, /if \(sqListData\.length\) applyFilters\(\)/);

// Caption akses: Asisten boleh membaca komisinya sendiri, tetapi mutasi dan data global tetap khusus Admin.
assert.match(commissionsApi, /\$isAssistant = commissionAuthHas\(\$auth, 'job_asisten_sales'\) && !\$isAdmin/);
assert.match(commissionsApi, /if \(\$method !== 'GET' && !\$isAdmin\) jsonErr\('Hanya admin yang dapat mengubah komisi', 403\)/);
assert.match(commissionsApi, /if \(!\$isAdmin\) \{[\s\S]{0,180}\$configSql \.= ' WHERE cc\.user_id = \?'/);
assert.match(commissionsApi, /if \(!\$isAdmin\) \{[\s\S]{0,120}\$where \.= " AND user_id = \?";[\s\S]{0,100}\$vals\[\] = \$actorUserId/);
assert.match(commissionsApi, /if \(isset\(\$_GET\['export'\]\)\) \{[\s\S]{0,100}if \(!\$isAdmin\) jsonErr\('Hanya admin', 403\)/);

console.log('assistant-commission-status: status cair, garis asisten, dan scope akses terkunci');
