'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const desktop = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const mobile = fs.readFileSync(path.join(root, 'nota-mobile.php'), 'utf8');
const styles = fs.readFileSync(path.join(root, 'assets/css/vector-design.css'), 'utf8');
const database = fs.readFileSync(path.join(root, 'db.php'), 'utf8');
const jobsApi = fs.readFileSync(path.join(root, 'japi/jobs.php'), 'utf8');
const sqApi = fs.readFileSync(path.join(root, 'japi/sq.php'), 'utf8');

/** Caption: semua blok JavaScript inline harus tetap dapat diparse setelah perubahan modal. */
function assertInlineScriptsParse(source, filename) {
  const normalized = source.replace(/<\?=[\s\S]*?\?>/g, '/japi');
  const scripts = [...normalized.matchAll(/<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/gi)]
    .map(match => match[1])
    .filter(code => code.trim());
  scripts.forEach((code, index) => assert.doesNotThrow(
    () => new Function(code),
    `${filename} script inline ${index + 1} harus valid`,
  ));
}

assertInlineScriptsParse(desktop, 'index.html');
assertInlineScriptsParse(mobile, 'nota-mobile.php');

// Caption: tabel utama tidak boleh lagi menyisipkan editor tangga inline.
assert.doesNotMatch(desktop, /function\s+stairDesignEditorHtml\b/);
assert.doesNotMatch(desktop, /class="stair-design-row"/);
assert.doesNotMatch(mobile, /class="mobile-stair-editor"/);
assert.match(desktop, /function\s+openStairDetailEditor\b/);
assert.match(desktop, /Simpan Detail Tangga/);
assert.match(desktop, /function\s+openStairDetailViewer\b/);
assert.match(desktop, /stairDetailEditorHtml\(item, \{ readOnly: true, materialSource: _stairDetailViewMaterialSource \}\)/);
assert.doesNotMatch(desktop, /function\s+stairItemSummary\b/);
assert.doesNotMatch(desktop, /class="item-kind-badge"/);
assert.match(desktop, /stairDetailViewButton\(i\)/);
assert.match(mobile, /function\s+openMobileStairDetail\b/);
assert.match(mobile, /Simpan Detail/);

// Caption: Nota, SQ, mobile, preview, dan cetak memakai satu resolver penagihan berbasis sumber bahan.
assert.match(desktop, /function\s+stairMaterialSource\b/);
assert.match(desktop, /syncStairProfileTotals\(item, bahan\)/);
assert.match(desktop, /stairBillingMetrics\(item, materialSource/);
assert.match(desktop, /stairPreviewSvg\(item, \{ materialSource \}\)/);
assert.match(mobile, /function\s+mobileStairMaterialSource\b/);
assert.match(mobile, /syncMobileStairTotals\(item, materialSource\)/);
assert.match(mobile, /stairBillingMetrics\(item, materialSource/);
assert.match(mobile, /onMobileBahanChange\(\)/);

// Caption: Nota saja mendapat lampiran yang disisipkan sesudah template bawaan atau kustom dirender.
assert.match(desktop, /if \(type !== 'nota'/);
assert.match(desktop, /appendPrintBodyHtml\(html, stairPrintAppendixHtml\(type, data\)\)/);
assert.match(desktop, /Lampiran Preview Tangga/);
assert.match(desktop, /break-inside:avoid/);

// Caption: empat field utama selalu tampil, sedangkan editor custom hanya menawarkan CD/DA/T2.
assert.match(styles, /\.stair-field-caption\s*\{\s*display:\s*none/);
assert.match(styles, /\.btn-stair-detail/);
assert.match(desktop, /STAIR_PRIMARY_FIELDS\.map\(input\)/);
assert.match(desktop, /customEditFields\.map\(customToggle\)/);
assert.doesNotMatch(desktop, /STAIR_CUSTOM_FIELDS\.map\(customToggle\)/);
assert.match(mobile, /STAIR_PRIMARY_FIELDS\.map\(input\)/);
assert.match(mobile, /customEditFields\.map\(toggle\)/);
assert.doesNotMatch(mobile, /STAIR_CUSTOM_FIELDS\.map\(toggle\)/);
assert.match(desktop, /toggleStairDetailCustom/);
assert.match(mobile, /toggleMobileStairCustom/);
assert.match(desktop, /VectorDesign\.stairFieldLabel\(code\)/);
assert.match(mobile, /VectorDesign\.stairFieldLabel\(code\)/);
assert.doesNotMatch(desktop, /· Tagihan \$\{VectorDesign\.stairDisplayValue\(profile\.widthCm\)\}/);

// Caption: nomor baris tidak memuat badge TANGGA; warna baris menjadi penandanya.
assert.doesNotMatch(desktop, /\$\{i\+1\}\$\{stair \? '<span class="item-kind-badge">TANGGA/);
assert.doesNotMatch(mobile, /class="item-kind">TANGGA/);
assert.match(styles, /tr\[data-item-type="tangga"\]\s*\{\s*background:/);
assert.match(mobile, /item-card \$\{stair \? 'is-stair'/);

// Caption: klik backdrop tidak membatalkan draft, dan detail disalin ke kolom JSON khusus pada Nota/SQ.
assert.doesNotMatch(desktop, /overlay\.addEventListener\('click',[^\n]*closeStairDetailEditor/);
assert.doesNotMatch(mobile, /overlay\.addEventListener\('click',[^\n]*closeMobileStairDetail/);
assert.match(desktop, /stair_details:\s*window\.VectorDesign \? VectorDesign\.stairDetailsJson\(formItems\)/);
assert.match(desktop, /stair_details:\s*window\.VectorDesign \? VectorDesign\.stairDetailsJson\(qtItems\)/);
assert.match(mobile, /stair_details:\s*window\.VectorDesign \? VectorDesign\.stairDetailsJson\(mItems\)/);
assert.match(database, /ADD COLUMN `stair_details` JSON NULL/);
assert.match(jobsApi, /'stair_details'/);
assert.match(sqApi, /'stair_details'/);

console.log('stair-ui-contract: semua pengujian lulus');
