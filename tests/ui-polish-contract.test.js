const assert = require('assert');
const fs = require('fs');
const path = require('path');

const projectRoot = path.resolve(__dirname, '..');
const polishPath = path.join(projectRoot, 'assets/css/ui-polish.css');
const css = fs.readFileSync(polishPath, 'utf8');

/** Caption kontrak: sepuluh teknik referensi wajib tetap tersedia dari satu stylesheet bersama. */
const requiredTechniques = {
  'center dengan flexbox': /display:\s*flex[\s\S]{0,180}align-items:\s*center[\s\S]{0,180}justify-content:\s*center/,
  'smooth scroll': /scroll-behavior:\s*smooth/,
  'text ellipsis': /text-overflow:\s*ellipsis/,
  'box shadow bertingkat': /--ui-shadow-dialog:/,
  'hover transition': /transition:[\s\S]{0,240}transform/,
  'aspect ratio': /aspect-ratio:\s*(?:1\s*\/\s*1|4\s*\/\s*3)/,
  'custom scrollbar': /::-webkit-scrollbar-thumb/,
  'gradient text': /background-clip:\s*text/,
  'sticky header': /position:\s*sticky/,
  'clamp font size': /font-size:\s*clamp\(/,
};

for (const [label, pattern] of Object.entries(requiredTechniques)) {
  assert(pattern.test(css), `Teknik CSS hilang: ${label}`);
}

assert(/@media\s*\(prefers-reduced-motion:\s*reduce\)/.test(css), 'Motion wajib memiliki reduced-motion fallback');
assert(!/animation(?:-[a-z-]+)?:[^;]*infinite/i.test(css), 'Polish bersama tidak boleh memakai animasi tanpa akhir');
assert(/\.ui-header-static\s*\{\s*position:\s*static;\s*z-index:\s*auto/.test(css), 'Header tracking wajib tetap statis agar kartu tidak tertutup');

/** Caption cakupan: hanya antarmuka aktif yang memuat polish, sedangkan Nota dan legacy invoice tetap terpisah. */
const activeSurfaces = [
  'index.html',
  'desainer/index.html',
  'asisten/index.html',
  'driver/index.html',
  'shop/index.html',
  'pelanggan/index.html',
  'form-pelanggan/index.html',
  'tracking.php',
  'job-detail.php',
];

for (const relativePath of activeSurfaces) {
  const source = fs.readFileSync(path.join(projectRoot, relativePath), 'utf8');
  const stylesheetIndex = source.indexOf('/assets/css/ui-polish.css?v=2.31.5');
  assert(stylesheetIndex >= 0, `${relativePath} belum memuat ui-polish.css`);
  assert(source.indexOf('ui-gradient-text') >= 0, `${relativePath} belum memiliki aksen judul identitas`);
  assert(stylesheetIndex > source.lastIndexOf('</style>', stylesheetIndex), `${relativePath} harus memuat polish setelah style lokal`);
}

for (const relativePath of ['nota-mobile.php', 'v1/index.html']) {
  const source = fs.readFileSync(path.join(projectRoot, relativePath), 'utf8');
  assert(!source.includes('/assets/css/ui-polish.css'), `${relativePath} berada di luar cakupan polish`);
}

const tracking = fs.readFileSync(path.join(projectRoot, 'tracking.php'), 'utf8');
assert(/class="header ui-header-static"/.test(tracking), 'Tracking wajib memakai pengecualian header statis');

console.log(`UI polish contract passed for ${activeSurfaces.length} active surfaces.`);
