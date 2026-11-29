'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');
const mobileNota = fs.readFileSync(path.join(__dirname, '..', 'nota-mobile.php'), 'utf8');
const externalApi = fs.readFileSync(path.join(__dirname, '..', 'japi', 'external-job-api.php'), 'utf8');
const jobsApi = fs.readFileSync(path.join(__dirname, '..', 'japi', 'jobs.php'), 'utf8');
const db = fs.readFileSync(path.join(__dirname, '..', 'db.php'), 'utf8');
const reviewVoucher = fs.readFileSync(path.join(__dirname, '..', 'app', 'ReviewVoucher', 'ReviewVoucherService.php'), 'utf8');
const versionApi = fs.readFileSync(path.join(__dirname, '..', 'version.php'), 'utf8');
const designUploadApi = fs.readFileSync(path.join(__dirname, '..', 'upload-design-ref.php'), 'utf8');
const sqUploadApi = fs.readFileSync(path.join(__dirname, '..', 'japi', 'upload-sq-ref.php'), 'utf8');

// Caption: token kedaluwarsa harus memutus semua polling, termasuk fetch langsung.
assert.match(source, /res\.status === 401 && requestUsesDashboardToken\(args\[0\], args\[1\]\)/);
assert.match(source, /function handleDashboardUnauthorized\(\)[\s\S]{0,220}logout\('Sesi habis/);
assert.match(source, /function logout\(message = ''\)[\s\S]{0,900}clearInterval\(_pollTimer\)/);
assert.match(source, /function logout\(message = ''\)[\s\S]{0,1200}clearInterval\(_gdSyncPollTimer\)/);

// Caption: fallback SSE dan pemindai banyak tab dibatasi di browser serta server.
assert.doesNotMatch(source, /_rangePollTimer = setInterval[\s\S]{0,500}, 1_000\)/);
assert.match(source, /forceParam = opts\.force \? '&force=1' : ''/);
assert.match(externalApi, /LOCK_EX \| LOCK_NB/);
assert.match(externalApi, /HELMI_SCAN_COOLDOWN_SECONDS/);
assert.match(externalApi, /hash_equals\([\s\S]{0,260}\$rows\[\] = \(int\)\$latest\['id'\]/);
assert.match(externalApi, /DxfLengthCalculator::calculateCm\(\$path\)/);

// Caption performa: polling ringan tidak boleh memicu migrasi atau membaca ulang index 1 MB.
assert.match(db, /function getDB\(bool \$ensureSchema = true\): PDO/);
assert.match(versionApi, /getDB\(false\)/);
assert.doesNotMatch(versionApi, /md5_file\(/);
assert.match(designUploadApi, /getDB\(false\)/);
assert.match(sqUploadApi, /getDB\(false\)/);
// Caption draft Mal: hanya unggahan + Mal boleh melewati cap waktu; referensi biasa tetap dicap.
assert.match(source, /payload\.append\('purpose', 'mal-draft'\)/);
assert.match(mobileNota, /payload\.append\('purpose', 'mal-draft'\)/);
assert.match(designUploadApi, /\$isMalDraft[\s\S]{0,180}if \(!\$isMalDraft\) jobStampImageTimestamp\(\$dest, 'Referensi Job'\)/);
assert.match(sqUploadApi, /\$isMalDraft[\s\S]{0,180}if \(!\$isMalDraft\) jobStampImageTimestamp\(\$fpath, 'Referensi SQ'\)/);
assert.match(reviewVoucher, /SHOW TABLES LIKE 'ReviewVouchers'[\s\S]{0,180}if \(!\$tableExists\)[\s\S]{0,180}CREATE TABLE ReviewVouchers/);
assert.match(externalApi, /dbHasTable\(\$pdo, 'ExternalJobSources'\)[\s\S]{0,100}CREATE TABLE ExternalJobSources/);

// Caption respons klik: preview lokal dan hasil simpan tampil sebelum refresh data penuh.
assert.match(source, /URL\.createObjectURL\(file\)/);
assert.match(source, /applySavedJob\(res\);[\s\S]{0,180}closeModal\(\);[\s\S]{0,180}toast\('Job baru berhasil ditambahkan!'/);
assert.doesNotMatch(source, /function _createFiberFolder\(/);
assert.match(mobileNota, /const mobileImageUploadTasks = new Set\(\)/);
assert.match(mobileNota, /URL\.createObjectURL\(file\)[\s\S]{0,900}upload-design-ref\.php/);
assert.match(mobileNota, /await waitForMobileImageUploads\(\)/);
assert.match(jobsApi, /function finishJsonForClient\(array \$payload\): void[\s\S]{0,260}fastcgi_finish_request\(\)/);
assert.match(jobsApi, /enqueueJobIntegrationSync\(\$pdo, \$newId, true, true\);[\s\S]{0,420}completeMutationIdempotency[\s\S]{0,260}\$pdo->commit\(\)/);
assert.doesNotMatch(jobsApi, /syncCashflowJobPaymentsForJob\(/);

console.log('dashboard-runtime-guard: auth polling dan scan Helmi terlindungi');
