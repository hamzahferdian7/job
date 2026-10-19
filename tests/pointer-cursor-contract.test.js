const assert = require('assert');
const fs = require('fs');
const path = require('path');

const projectRoot = path.resolve(__dirname, '..');
const scriptPath = path.join(projectRoot, 'assets/js/pointer-cursor.js');
const stylePath = path.join(projectRoot, 'assets/css/ui-polish.css');
const script = fs.readFileSync(scriptPath, 'utf8');
const css = fs.readFileSync(stylePath, 'utf8');

/** Caption kontrak perangkat: efek wajib terbatas pada pointer presisi dan menghormati preferensi pengguna. */
assert(script.includes('(hover: hover) and (pointer: fine)'), 'Pointer khusus wajib dibatasi ke mouse atau trackpad');
assert(script.includes('(prefers-reduced-motion: reduce)'), 'Pointer khusus wajib membaca preferensi reduced motion');
assert(script.includes('(forced-colors: active)'), 'Pointer khusus wajib menjaga fallback forced colors');
assert(/event\.pointerType\s*!==\s*['"]mouse['"]/.test(script), 'Event sentuh tidak boleh menggerakkan pointer khusus');

/** Caption kontrak interaksi: layer dekoratif tidak boleh mengambil klik atau mengganggu bidang presisi. */
assert(/pointer-events:\s*none/.test(css), 'Layer pointer wajib melewatkan seluruh event klik');
assert(/setAttribute\(['"]aria-hidden['"],\s*['"]true['"]\)/.test(script), 'Layer dekoratif wajib disembunyikan dari pembaca layar');
for (const nativeControl of ['input', 'textarea', 'canvas', 'iframe', 'video', '.leaflet-container', '[data-native-cursor]']) {
  assert(script.includes(nativeControl), `Fallback kursor native hilang untuk ${nativeControl}`);
}
assert(!/animation(?:-[a-z-]+)?:[^;]*infinite/i.test(css), 'Pointer tidak boleh memakai animasi tanpa akhir');
assert(/requestAnimationFrame\(drawRing\)/.test(script), 'Ring wajib bergerak lewat animation frame');
assert(/Math\.abs\(pointerX - ringX\) > 0\.1/.test(script), 'Animation frame wajib berhenti saat ring stabil');

/** Caption cakupan: portal aktif memakai aset lokal, sementara aplikasi Nota dan legacy tetap terpisah. */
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
  const scriptIndex = source.indexOf('/assets/js/pointer-cursor.js?v=2.31.5');
  assert(stylesheetIndex >= 0, `${relativePath} belum memuat gaya pointer bersama`);
  assert(scriptIndex > stylesheetIndex, `${relativePath} wajib memuat pointer lokal setelah stylesheet`);
  assert(!/https?:\/\/[^"']*kursor/i.test(source), `${relativePath} tidak boleh bergantung pada CDN Kursor`);
}

for (const relativePath of ['nota-mobile.php', 'v1/index.html']) {
  const source = fs.readFileSync(path.join(projectRoot, relativePath), 'utf8');
  assert(!source.includes('/assets/js/pointer-cursor.js'), `${relativePath} berada di luar cakupan pointer`);
}

console.log(`Pointer cursor contract passed for ${activeSurfaces.length} active surfaces.`);
