'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const status = require(path.join(root, 'assets', 'js', 'assistant-sales-status.js'));
const assistantHtml = fs.readFileSync(path.join(root, 'asisten', 'index.html'), 'utf8');
const commissionsApi = fs.readFileSync(path.join(root, 'japi', 'commissions.php'), 'utf8');
const backfillTool = fs.readFileSync(path.join(root, 'tools', 'backfill-assistant-commissions.php'), 'utf8');

// Caption status bisnis: paid dan earned wajib diterjemahkan tanpa menebak status estimasi.
assert.deepEqual(status.commissionState({ status: 'paid' }), {
  key: 'paid', label: 'Sudah Cair', description: 'Komisi sudah dicairkan',
});
assert.deepEqual(status.commissionState({ status: 'earned' }), {
  key: 'unpaid', label: 'Belum Cair', description: 'Komisi sudah tercatat dan belum dicairkan',
});
assert.equal(status.commissionState({ status: 'cancelled' }), null);
assert.equal(status.commissionState(null), null);

// Caption rekap Kerjo: bulan tertutup dan nominal per asisten dihitung dari tanggal komisi aktual.
assert.deepEqual(status.closedCommissionMonth(new Date(2026, 11, 3, 14, 0, 0)), {
  key: '2026-11', label: 'November 2026',
});
assert.deepEqual(status.commissionMonthSummary([
  { userName: 'JOKO', earnedAt: '2026-11-03 10:00:00', status: 'earned', amount: 15000 },
  { userName: 'JOKO', earnedAt: '2026-11-04 10:00:00', status: 'paid', amount: 12000 },
  { userName: 'Rifki', earnedAt: '2026-11-05 10:00:00', status: 'earned', amount: 15000 },
  { userName: 'Rifki', earnedAt: '2026-12-02 10:00:00', status: 'earned', amount: 15000 },
], '2026-11'), [
  { userName: 'JOKO', pendingAmount: 15000, pendingCount: 1, paidAmount: 12000, paidCount: 1 },
  { userName: 'Rifki', pendingAmount: 15000, pendingCount: 1, paidAmount: 0, paidCount: 0 },
]);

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

// Caption pencairan: ikon punya nama aksesibel dan filter tetap menandai pilihan keyboard.
assert.match(assistantHtml, /commission-status-\$\{state\.key\}/);
assert.match(assistantHtml, /data-commission-filter aria-pressed="false" aria-label="Komisi belum cair"/);
assert.match(assistantHtml, /data-commission-filter aria-pressed="false" aria-label="Komisi sudah cair"/);
assert.match(assistantHtml, /class="commission-status-icon" role="img" aria-label="\$\{label\}"/);
assert.doesNotMatch(assistantHtml, />\s*(?:Belum Cair|Sudah Cair)\s*</i);
assert.doesNotMatch(assistantHtml, /<strong>\$\{state(?:\.label|Label)\}<\/strong>/);
assert.match(assistantHtml, /Menunggu Lunas · Estimasi/);
assert.match(assistantHtml, /Status pencairan gagal dimuat/);
assert.match(assistantHtml, /if \(sqListData\.length\) applyFilters\(\)/);
assert.match(assistantHtml, /class="assistant-workspace"/);
assert.match(assistantHtml, /id="closedCommissionSummary"/);
assert.match(assistantHtml, /commissionStatusIcon\('unpaid'\)/);
assert.match(assistantHtml, /M6 3h12M6 21h12/);
assert.match(assistantHtml, /grid-template-columns:minmax\(0,1fr\) minmax\(310px,370px\)/);
assert.match(assistantHtml, /@media\(max-width:1120px\)[\s\S]{0,240}grid-template-columns:1fr/);
assert.match(assistantHtml, /isAdminMode[\s\S]{0,90}'\/japi\/commissions\.php\?assistant_only=1'/);

// Caption akses: Asisten boleh membaca komisinya sendiri, tetapi mutasi dan data global tetap khusus Admin.
assert.match(commissionsApi, /\$isAssistant = commissionAuthHas\(\$auth, 'job_asisten_sales'\) && !\$isAdmin/);
assert.match(commissionsApi, /if \(\$method !== 'GET' && !\$isAdmin\) jsonErr\('Hanya admin yang dapat mengubah komisi', 403\)/);
assert.match(commissionsApi, /if \(!\$isAdmin\) \{[\s\S]{0,180}\$configSql \.= ' WHERE cc\.user_id = \?'/);
assert.match(commissionsApi, /if \(!\$isAdmin\) \{[\s\S]{0,120}\$where \.= " AND user_id = \?";[\s\S]{0,100}\$vals\[\] = \$actorUserId/);
assert.match(commissionsApi, /if \(isset\(\$_GET\['export'\]\)\) \{[\s\S]{0,100}if \(!\$isAdmin\) jsonErr\('Hanya admin', 403\)/);
assert.match(commissionsApi, /isset\(\$_GET\['assistant_only'\]\)[\s\S]{0,520}job_asisten_sales/);

// Caption pemulihan: backfill wajib pratinjau dulu, idempoten, dan memakai waktu pelunasan asli.
assert.match(backfillTool, /--apply/);
assert.match(backfillTool, /LEFT JOIN Commissions c ON c\.job_id = j\.id AND c\.user_id = du\.id/);
assert.match(backfillTool, /MAX\(p\.created_at\)/);
assert.match(backfillTool, /calculateCommission\(\$pdo, \(int\)\$row\['job_id'\]\)/);
assert.match(backfillTool, /status = 'paid'/);

console.log('assistant-commission-status: status cair, garis asisten, dan scope akses terkunci');
