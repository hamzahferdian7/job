'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const dashboard = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');
const runbook = fs.readFileSync(path.join(__dirname, '..', 'docs', 'BACKUP-RECOVERY.md'), 'utf8');

// Caption: jalur produksi harus dibaca dari health backup, bukan ditebak dari kegagalan OAuth.
assert.match(dashboard, /const deliveryMode = backupHealth\.delivery\?\.mode \|\| ''/);
assert.match(dashboard, /const usesOfficeGateway = deliveryMode === 'office-gateway'/);
assert.doesNotMatch(dashboard, /usesOfficeGateway\s*=\s*!gdrive\.connected/);
assert.match(dashboard, /PC kantor mengambil backup dari server/);
assert.match(dashboard, /aria-label="Jalur backup aktif"/);
assert.match(dashboard, /usesOfficeGateway \? deliveryStatus === 'ok'/);
assert.match(dashboard, /filename\.endsWith\('\.zip'\) \|\| filename\.endsWith\('\.tar\.gz'\)/);
assert.match(dashboard, /Dicek tiap 5 menit/);

// Caption: ringkasan wajib berisi satu arsip terbaru untuk tiap kategori bisnis dalam urutan yang tetap.
assert.match(dashboard, /const latestBackupTypes = \['config', 'sql', 'source', 'integrations', 'media'\]/);
assert.match(dashboard, /localBackups\.find\(backup => backup\.type === type\)/);
assert.match(dashboard, /const orderedBackups = \[\.\.\.latestBackups, \.\.\.historyBackups\]/);
assert.match(dashboard, /is-history is-collapsed/);
assert.match(dashboard, /function toggleBackupArchiveRows\(button\)/);
assert.match(dashboard, /onclick="downloadBackup\('/);
assert.match(dashboard, /onclick="restoreBackup\('/);
assert.match(dashboard, /onclick="deleteBackup\('/);

// Caption: warna kategori dan aksi adalah informasi operasional, sedangkan motion wajib aman bagi reduced-motion.
for (const type of ['config', 'sql', 'source', 'integrations', 'media']) {
  assert.match(dashboard, new RegExp(`\\.backup-type--${type} \\{`));
}
assert.match(dashboard, /class="btn backup-download"/);
assert.match(dashboard, /class="btn backup-restore"/);
assert.match(dashboard, /class="btn backup-delete"/);
assert.match(dashboard, /@keyframes backupArchiveReveal/);
assert.match(dashboard, /@media \(prefers-reduced-motion:reduce\)[\s\S]{0,220}\.backup-archive-row,\.backup-scheduler-row \{ animation:none; \}/);

// Caption: blok lama diganti jadwal nyata per jenis tanpa menghapus endpoint fallback di backend.
const renderStart = dashboard.indexOf('async function renderBackupTab()');
const renderEnd = dashboard.indexOf('/** Caption: histori arsip lama', renderStart);
const backupRender = dashboard.slice(renderStart, renderEnd);
assert.match(backupRender, /fetchBackupJson\(API_BACKUP \+ '\?backup-schedules=1'/);
assert.match(backupRender, /const scheduleOrder = \['sql', 'config', 'source', 'integrations', 'media'\]/);
assert.match(backupRender, /data-backup-schedule="\$\{type\}"/);
assert.match(backupRender, /<h4 id="backupSchedulerTitle">Jadwal backup<\/h4>/);
assert.match(backupRender, /onclick="saveBackupTypeSchedules\(this\)"/);
assert.doesNotMatch(backupRender, /Opsi lanjutan dan fallback|Google Drive API langsung/);
assert.match(backupRender, /<h4 id="backupUsbTitle">Salinan USB<\/h4>/);
assert.match(backupRender, /onclick="detectUSB\(\)"/);

// Caption: warna dan motion scheduler harus melengkapi warna arsip, bukan menggantikannya.
for (const type of ['config', 'sql', 'source', 'integrations', 'media']) {
  assert.match(dashboard, new RegExp(`\\.backup-scheduler-row--${type} \\{`));
}
assert.match(dashboard, /@keyframes backupScheduleReveal/);
assert.match(dashboard, /@media \(prefers-reduced-motion:reduce\)[\s\S]{0,220}\.backup-archive-row,\.backup-scheduler-row \{ animation:none; \}/);
assert.match(dashboard, /\.backup-scheduler-row select \{[^}]*color:var\(--text\)!important;[^}]*color-scheme:dark/);
assert.match(dashboard, /html\.light \.backup-scheduler-row select \{ color-scheme:light; \}/);

// Caption: state gagal, fokus keyboard, dan tata letak HP wajib terlihat serta dapat dioperasikan.
assert.match(dashboard, /class="backup-load-error" role="alert"/);
assert.match(dashboard, /onclick="renderBackupTab\(\)"\>Coba lagi/);
assert.match(dashboard, /\.backup-disclosure > summary:focus-visible/);
assert.match(dashboard, /@media \(max-width:700px\)[\s\S]{0,2600}\.backup-actions \.btn \{ min-height:44px/);
assert.match(dashboard, /\.backup-scheduler-row select \{ min-height:44px; \}/);

// Caption: runbook menjelaskan arti status pending agar operator tidak menganggap cloud sudah selesai.
assert.match(runbook, /status kuning "Arsip lokal siap diambil PC kantor"/);
assert.match(runbook, /SQL, Config, Source, Integrasi, dan Media/);
assert.match(runbook, /Salinan USB tetap tersedia/);

console.log('backup-ui-contract: jadwal per jenis, warna, motion, dan jalur PC kantor terlindungi');
