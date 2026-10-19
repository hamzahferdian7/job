'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const sop = require('../assets/js/sop-settings.js');

const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const assistantPortal = fs.readFileSync(path.join(root, 'asisten', 'index.html'), 'utf8');
const moduleSource = fs.readFileSync(path.join(root, 'assets', 'js', 'sop-settings.js'), 'utf8');
const styles = fs.readFileSync(path.join(root, 'assets', 'css', 'sop-settings.css'), 'utf8');
const runbook = fs.readFileSync(path.join(root, 'docs', 'SOP-OPERASIONAL.md'), 'utf8');

/** Caption akses role: Admin memperoleh semua dokumen, pengguna lain hanya dokumen tugasnya. */
assert.deepEqual(sop.allowedDocumentIds('job_admin'), ['admin', 'sales', 'asisten_sales', 'produksi', 'finishing']);
assert.deepEqual(sop.allowedDocumentIds('job_finance'), ['sales']);
assert.deepEqual(sop.allowedDocumentIds('job_asisten_sales'), ['asisten_sales']);
assert.deepEqual(sop.allowedDocumentIds('job_produksi'), ['produksi']);
assert.deepEqual(sop.allowedDocumentIds('job_finishing'), ['finishing']);
assert.deepEqual(sop.allowedDocumentIds('job_driver'), []);

/** Caption isi Admin: kontrol alur, keuangan, akses, layanan, dan backup harus tetap menjadi satu tanggung jawab. */
const adminText = JSON.stringify(sop.SOP_DOCUMENTS.admin);
for (const requiredText of [
  'Pengajuan Job Asisten Sales',
  'Form Pelanggan',
  'override',
  'riwayat pembayaran',
  'permission minimum',
  'Status merah',
  'Jangan nyatakan backup berhasil',
  'logout dari perangkat bersama',
]) {
  assert.match(adminText, new RegExp(requiredText.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i'));
}

/** Caption isi Sales: pelanggan, SQ, DP, desain, pembayaran, dan serah-terima dilindungi sebagai satu alur. */
const salesText = JSON.stringify(sop.SOP_DOCUMENTS.sales);
for (const requiredText of [
  'Form Pelanggan',
  'Surat Penawaran',
  'Jadikan Nota',
  'Pengajuan dari Asisten Sales',
  'kirim ke Joko',
  'Kirim Tracking',
  'Tanya Sales',
  'Konfirmasi Pembayaran',
]) {
  assert.match(salesText, new RegExp(requiredText.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i'));
}

/** Caption isi Asisten Sales: pilihan pemilik, penawaran, bukti DP, ACC, dan batas akses wajib jelas. */
const assistantText = JSON.stringify(sop.SOP_DOCUMENTS.asisten_sales);
for (const requiredText of [
  'Sekarang kamu jadi asisten sales siapa',
  'Kamera AI',
  'Cetak RAB',
  'Ajukan Job',
  'bukti DP',
  'Menunggu ACC',
  'Tidak mengirim WhatsApp pelanggan',
  'komisi',
]) {
  assert.match(assistantText, new RegExp(requiredText.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i'));
}

/** Caption isi Produksi: cek diagonal, status kerja, dan alur error harus selalu tersedia. */
const productionText = JSON.stringify(sop.SOP_DOCUMENTS.produksi);
for (const requiredText of [
  'SVG_TO_DXF',
  'ANTRI_CUTTING',
  'PROSES_CUTTING',
  'Cek diagonal wajib',
  'setiap memasang, mengganti, atau menggeser lembar material',
  'diagonal A-C',
  'toleransi kerja yang sudah ditetapkan kepala produksi',
  'emergency stop',
  'lockout atau tagout',
  'Alarm chiller atau suhu',
  'Head collision atau touch plate',
  'Reset bukan perbaikan',
]) {
  assert.match(productionText, new RegExp(requiredText.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i'));
}
assert.match(productionText, /Nilai toleransi tidak boleh ditebak/);
assert.match(productionText, /Dilarang memaksa jog melewati limit/);

/** Caption isi Finishing: penerimaan, QC, pembayaran, packing, dan serah-terima dilindungi sebagai satu alur. */
const finishingText = JSON.stringify(sop.SOP_DOCUMENTS.finishing);
for (const requiredText of [
  'FINISHING',
  'QC',
  'SIAP_JEMPUT',
  'SELESAI',
  'QC Lembar',
  'Tanya Sales',
  'HOLD',
  'Foto Selesai',
  'Packing',
  'aplikasi Driver',
]) {
  assert.match(finishingText, new RegExp(requiredText.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'i'));
}

/** Caption renderer: tombol cetak tidak pernah masuk HTML role dan hanya Admin melihat SOP lengkap. */
const adminContainer = { innerHTML: '' };
sop.render({ container: adminContainer, role: 'job_admin', isAdmin: true, canPrint: true, scope: 'all' });
assert.match(adminContainer.innerHTML, /data-sop-role="admin"/);
assert.match(adminContainer.innerHTML, /data-sop-role="sales"/);
assert.match(adminContainer.innerHTML, /data-sop-role="asisten_sales"/);
assert.match(adminContainer.innerHTML, /data-sop-role="produksi"/);
assert.match(adminContainer.innerHTML, /data-sop-role="finishing"/);
assert.match(adminContainer.innerHTML, /Cetak semua/);
assert.match(adminContainer.innerHTML, />Asisten Sales<\/button>/);

sop.showScope('sales');
assert.match(adminContainer.innerHTML, /data-sop-role="sales"/);
assert.doesNotMatch(adminContainer.innerHTML, /data-sop-role="admin"/);
assert.doesNotMatch(adminContainer.innerHTML, /data-sop-role="produksi"/);
assert.match(adminContainer.innerHTML, /Cetak Sales/);

const salesContainer = { innerHTML: '' };
sop.render({ container: salesContainer, role: 'job_finance', isAdmin: false, canPrint: false });
assert.match(salesContainer.innerHTML, /data-sop-role="sales"/);
assert.doesNotMatch(salesContainer.innerHTML, /Cetak semua|Cetak Sales/);

const assistantContainer = { innerHTML: '' };
sop.render({ container: assistantContainer, role: 'job_asisten_sales', isAdmin: false, canPrint: false });
assert.match(assistantContainer.innerHTML, /data-sop-role="asisten_sales"/);
assert.doesNotMatch(assistantContainer.innerHTML, /data-sop-role="sales"/);
assert.doesNotMatch(assistantContainer.innerHTML, /Cetak semua/);

const productionContainer = { innerHTML: '' };
sop.render({ container: productionContainer, role: 'job_produksi', isAdmin: false, canPrint: false });
assert.match(productionContainer.innerHTML, /data-sop-role="produksi"/);
assert.doesNotMatch(productionContainer.innerHTML, /data-sop-role="finishing"/);
assert.doesNotMatch(productionContainer.innerHTML, /Cetak semua|Cetak Produksi|Cetak Finishing/);

const finishingContainer = { innerHTML: '' };
sop.render({ container: finishingContainer, role: 'job_finishing', isAdmin: false, canPrint: false });
assert.match(finishingContainer.innerHTML, /data-sop-role="finishing"/);
assert.doesNotMatch(finishingContainer.innerHTML, /data-sop-role="produksi"/);

const deniedContainer = { innerHTML: '' };
sop.render({ container: deniedContainer, role: 'job_driver', isAdmin: false, canPrint: false });
assert.match(deniedContainer.innerHTML, /role="alert"/);

/** Caption cetak: satu dokumen mandiri membawa semua role, revisi, checklist, dan aturan cetakan lama. */
const printDocument = sop.buildPrintDocument('all');
assert.match(printDocument, /SOP Admin Dashboard dan Pengendalian Operasional/);
assert.match(printDocument, /SOP Sales dari Pelanggan sampai Serah Terima/);
assert.match(printDocument, /SOP Asisten Sales dan Pengajuan Job/);
assert.match(printDocument, /SOP Tim Produksi dan Operator Mesin/);
assert.match(printDocument, /SOP Tim Finishing dan Quality Control/);
assert.match(printDocument, new RegExp(sop.SOP_REVISION));
assert.match(printDocument, /Cetakan tanpa kontrol revisi/);
assert.match(printDocument, /class="sop-check"/);
assert.match(printDocument, /@page\{size:A4/);
const salesPrintDocument = sop.buildPrintDocument('sales');
assert.match(salesPrintDocument, /SOP Sales dari Pelanggan sampai Serah Terima/);
assert.doesNotMatch(salesPrintDocument, /SOP Tim Produksi dan Operator Mesin/);

/** Caption integrasi: tab, aset, role, portal Asisten, state gagal, dan larangan cetak View-As harus terpasang. */
assert.match(dashboard, /assets\/css\/sop-settings\.css\?v=/);
assert.match(dashboard, /assets\/js\/sop-settings\.js\?v=/);
assert.match(dashboard, /const canSeeSop = \['job_admin', 'job_finance', 'job_produksi', 'job_finishing'\]\.includes\(jobRole\)/);
assert.match(dashboard, /id="tabSop"[\s\S]{0,140}switchSettingsTab\(\\'sop\\'\)/);
assert.match(dashboard, /else if \(tab === 'sop'\) renderSopTab\(\)/);
assert.match(dashboard, /canPrint: isAdmin && !_isViewAsMode/);
assert.match(dashboard, /Modul SOP gagal dimuat/);
assert.match(moduleSource, /const popup = root\.open\?\.\('', '_blank'\)/);
assert.match(moduleSource, /popup\.opener = null/);
assert.match(assistantPortal, /assets\/css\/sop-settings\.css\?v=/);
assert.match(assistantPortal, /assets\/js\/sop-settings\.js\?v=/);
assert.match(assistantPortal, /onclick="showSop\(\)"/);
assert.match(assistantPortal, /role: 'job_asisten_sales'/);
assert.match(assistantPortal, /canPrint: false/);
assert.match(assistantPortal, /event\.key === 'Escape'/);

/** Caption aksesibilitas: fokus, target sentuh, reflow HP, dan reduced motion wajib tetap tersedia. */
assert.match(styles, /\.sop-filter,[\s\S]{0,120}min-height: 44px/);
assert.match(styles, /\.sop-section > summary:focus-visible/);
assert.match(styles, /body\.light \.sop-section > summary:focus-visible \{ outline-color: #1d4ed8; \}/);
assert.match(styles, /@media \(max-width: 560px\)/);
assert.match(styles, /\.sop-safety-key \{ flex: 0 0 auto; width: 100%; max-width: 100%; \}/);
assert.match(styles, /\.sop-settings li \{ overflow-wrap: anywhere; \}/);
assert.match(styles, /@media \(prefers-reduced-motion: reduce\)/);
assert.match(styles, /grid-template-columns: 15px minmax\(0, 1fr\)/);

/** Caption dokumentasi: sumber data, aturan revisi, dan prioritas manual pabrikan harus mudah ditemukan. */
assert.match(runbook, /Pengaturan > SOP/);
assert.match(runbook, /assets\/js\/sop-settings\.js/);
assert.match(runbook, /Asisten Sales/);
assert.match(runbook, /manual (?:mesin|pabrikan)/);
assert.match(runbook, /toleransi diagonal/);
assert.match(runbook, /ENERGY 2, RHYTHM 2, MOTION 2/);

// Caption copy: teks baru tidak memakai em dash agar gaya bahasa tetap langsung.
assert.doesNotMatch(moduleSource, /—/);

console.log('sop-settings-contract: lima role, akses portal, cetak Admin, mesin, QC, dan mobile terlindungi');
