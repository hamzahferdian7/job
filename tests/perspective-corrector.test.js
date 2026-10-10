const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const PerspectiveCorrector = require('../assets/js/perspective-corrector.js');

/** Caption: sudut keluaran wajib tepat kembali ke empat sudut foto sumber. */
const quad = [
  { x: 10, y: 20 },
  { x: 210, y: 5 },
  { x: 240, y: 170 },
  { x: 0, y: 150 },
];
const matrix = PerspectiveCorrector.unitSquareToQuad(quad);
[[0, 0], [1, 0], [1, 1], [0, 1]].forEach(([u, v], index) => {
  const mapped = PerspectiveCorrector.mapNormalizedPoint(matrix, u, v);
  assert.ok(Math.abs(mapped.x - quad[index].x) < 1e-7, `x sudut ${index} harus tepat`);
  assert.ok(Math.abs(mapped.y - quad[index].y) < 1e-7, `y sudut ${index} harus tepat`);
});

/** Caption: bidang terlipat ditolak agar gambar hasil tidak menyilang. */
assert.equal(PerspectiveCorrector.validateQuad(quad).valid, true);
assert.equal(PerspectiveCorrector.validateQuad([quad[0], quad[2], quad[1], quad[3]]).valid, false);

/** Caption: panah halus wajib tepat satu piksel sumber dan tetap berada di dalam foto. */
const nudged = PerspectiveCorrector.nudgeNormalizedPoint({ x: .5, y: .5 }, 1, -1, 1001, 501);
assert.equal(nudged.x, .501);
assert.equal(nudged.y, .498);
assert.deepEqual(PerspectiveCorrector.nudgeNormalizedPoint({ x: 0, y: 1 }, -1, 1, 100, 100), { x: 0, y: 1 });

/** Caption: magnifier 4x menampilkan area sumber seperempat dari bentang layar yang sama. */
const lens = PerspectiveCorrector.magnifierSourceWindow(2400, 1200, 600, 300, { x: .5, y: .5 }, 140, 4);
assert.equal(lens.width, 140);
assert.equal(lens.height, 140);
assert.equal(lens.zoom, 4);

/** Caption: media 120x240 menghasilkan top view berasio 1:2 dan ukuran transaksi satu desimal. */
assert.equal(PerspectiveCorrector.referenceDimension('120,04'), 120);
assert.equal(PerspectiveCorrector.referenceDimension('76,96'), 77);
const portrait = PerspectiveCorrector.referenceOutputSize(120, 240);
assert.deepEqual(portrait, { width: 900, height: 1800, widthCm: 120, heightCm: 240 });
const wide = PerspectiveCorrector.referenceOutputSize(240, 120);
assert.equal(wide.width / wide.height, 2);
assert.ok((wide.width * wide.height) <= 2400000, 'resolusi output wajib aman untuk memori HP');

/** Caption: kontrak UI memastikan fitur tersedia pada Nota, Penawaran, dan halaman mobile. */
const root = path.join(__dirname, '..');
const desktop = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const mobile = fs.readFileSync(path.join(root, 'nota-mobile.php'), 'utf8');
const styles = fs.readFileSync(path.join(root, 'assets/css/perspective-corrector.css'), 'utf8');
assert.match(desktop, /perspective-corrector\.js\?v=1\.1\.0/);
assert.match(mobile, /perspective-corrector\.js\?v=1\.1\.0/);
assert.match(desktop, /openPerspectiveReference\('nota'\)/);
assert.match(desktop, /openPerspectiveReference\('sq'\)/);
assert.match(desktop, /onclick="openPerspectiveReference\('nota'\)"[^>]*>\+ Mal<\/button>/);
assert.match(desktop, /onclick="openPerspectiveReference\('sq'\);[^\"]*"[^>]*>\+ Mal<\/button>/);
assert.match(desktop, /perspective_reference_url/);
assert.match(desktop, /reference_transform = 'perspective-v1'/);
assert.match(mobile, /openMobilePerspectiveReference\(\)/);
assert.match(mobile, /onclick="openMobilePerspectiveReference\(\)"[^>]*>＋ Mal<\/button>/);
assert.match(mobile, /reference_transform: 'perspective-v1'/);
assert.match(styles, /\.perspective-editor-overlay/);
assert.match(styles, /\.perspective-magnifier/);
assert.match(styles, /\.perspective-nudge/);
assert.match(fs.readFileSync(path.join(root, 'assets/js/perspective-corrector.js'), 'utf8'), /Titik \$\{pointLabel\(index\)\} · 4×/);
assert.match(fs.readFileSync(path.join(root, 'assets/js/perspective-corrector.js'), 'utf8'), /class="perspective-point-select"/);

console.log('perspective-corrector: proyeksi, ukuran referensi, dan integrasi UI lulus');
