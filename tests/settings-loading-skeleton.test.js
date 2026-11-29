'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const skeleton = require('../assets/js/settings-skeleton.js');

const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const announcements = fs.readFileSync(path.join(root, 'assets/js/tv-announcements.js'), 'utf8');
const css = fs.readFileSync(path.join(root, 'assets/css/settings-skeleton.css'), 'utf8');

/** Caption kontrak: renderer harus menghasilkan status aksesibel tanpa menampilkan label sebagai teks biasa. */
const container = { innerHTML: '' };
assert.equal(skeleton.render(container, { variant: 'table', label: 'Memuat <Daftar>' }), true);
assert.match(container.innerHTML, /settings-skeleton--table/);
assert.match(container.innerHTML, /role="status"/);
assert.match(container.innerHTML, /aria-busy="true"/);
assert.match(container.innerHTML, /Memuat &lt;Daftar&gt;/);
assert.doesNotMatch(container.innerHTML, /<p[^>]*>Memuat/);
assert.match(skeleton.markup({ variant: 'tidak-ada' }), /settings-skeleton--cards/);

/** Caption cakupan: semua request lama di Pengaturan wajib masuk renderer bersama, termasuk modul Pengumuman. */
const requiredLoadingLabels = [
  'Memuat Trash',
  'Memuat data Shop',
  'Memuat Daftar Harga',
  'Memuat Simulasi Harga',
  'Memuat template pesan otomatis',
  'Memuat daftar user',
  'Memuat jadwal dan hari libur',
  'Memuat pengaturan komisi',
  'Memuat laporan komisi',
  'Memuat status backup',
  'Memuat pengaturan WhatsApp',
  'Memuat pengaturan Buffer',
  'Memuat sesi WA Sales',
];
for (const label of requiredLoadingLabels) {
  assert(dashboard.includes(`label: '${label}'`), `Skeleton Pengaturan hilang: ${label}`);
}
assert.match(announcements, /BcmSettingsSkeleton\?\.render[\s\S]{0,180}Memuat jadwal pengumuman/);
assert.match(dashboard, /assets\/css\/settings-skeleton\.css\?v=/);
assert.match(dashboard, /assets\/js\/settings-skeleton\.js\?v=/);

/** Caption responsif: skeleton wajib diam pada reduced motion dan menyusun ulang kartu di layar sempit. */
assert.match(css, /@media \(prefers-reduced-motion: reduce\)[\s\S]*animation: none/);
assert.match(css, /@media \(max-width: 640px\)[\s\S]*settings-skeleton__cards[\s\S]*grid-template-columns: minmax\(0, 1fr\)/);
assert.match(css, /settings-skeleton-shimmer/);

console.log('settings-loading-skeleton: seluruh loading Pengaturan memakai skeleton bersama');
