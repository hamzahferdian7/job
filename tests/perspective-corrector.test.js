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

/** Caption: bentuk bebas menerima bidang cekung dan memakai skala sketsa netral tanpa ukuran A-B. */
const concave = [
  { x: .1, y: .1 },
  { x: .9, y: .1 },
  { x: .55, y: .48 },
  { x: .9, y: .9 },
  { x: .1, y: .9 },
];
assert.equal(PerspectiveCorrector.validatePolygon(concave).valid, true);
assert.equal(PerspectiveCorrector.validatePolygon([
  { x: .1, y: .1 },
  { x: .9, y: .9 },
  { x: .1, y: .9 },
  { x: .9, y: .1 },
]).valid, false);
const polygonGeometry = PerspectiveCorrector.polygonGeometryFromPhoto(concave, 1001, 501);
assert.equal(polygonGeometry.polygonPointsCm.length, 5);
assert.equal(polygonGeometry.referenceSideCm, undefined);
assert.equal(polygonGeometry.measurementMode, 'photo-diagonal');
assert.equal(polygonGeometry.referencePointsNormalized.length, concave.length);
assert.ok(polygonGeometry.referencePointsNormalized.every(point => point[0] > 0 && point[0] < 1 && point[1] > 0 && point[1] < 1), 'titik tekstur menyimpan ruang crop di sekeliling mal');
assert.ok(Math.abs(polygonGeometry.sideLengthsCm[0] - 100) < .001, 'bentang foto dipakai sebagai skala sketsa sementara');
assert.equal(polygonGeometry.widthCm, 100);
assert.equal(polygonGeometry.heightCm, 50);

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
assert.match(desktop, /perspective-corrector\.js\?v=2\.33\.0/);
assert.match(mobile, /perspective-corrector\.js\?v=2\.33\.0/);
assert.match(desktop, /openPerspectiveReference\('nota'\)/);
assert.match(desktop, /openPerspectiveReference\('sq'\)/);
assert.match(desktop, /onclick="openPerspectiveReference\('nota'\)"[^>]*>\+ Mal<\/button>/);
assert.match(desktop, /onclick="openPerspectiveReference\('sq'\);[^\"]*"[^>]*>\+ Mal<\/button>/);
assert.match(desktop, /perspective_reference_url/);
assert.match(desktop, /reference_transform = customShape \? 'photo-polygon-v3' : 'perspective-v1'/);
assert.match(desktop, /polygon_measurement_mode = 'photo-diagonal'/);
assert.match(desktop, /polygon_side_lengths = geometry\.polygonPointsCm\.map\(\(\) => null\)/);
assert.match(desktop, /setTimeout\(\(\) => openPolygonDetailEditor\(target, index\), 0\)/);
assert.match(mobile, /openMobilePerspectiveReference\(\)/);
assert.match(mobile, /onclick="openMobilePerspectiveReference\(\)"[^>]*>＋ Mal<\/button>/);
assert.match(mobile, /reference_transform=customShape\?'photo-polygon-v3':'perspective-v1'/);
assert.match(mobile, /polygon_measurement_mode: 'photo-diagonal'/);
assert.match(mobile, /setTimeout\(\(\) => openMobilePolygonDetail\(index\), 0\)/);
assert.match(styles, /\.perspective-editor-overlay/);
assert.match(styles, /\.perspective-magnifier/);
assert.match(styles, /\.perspective-nudge/);
assert.match(fs.readFileSync(path.join(root, 'assets/js/perspective-corrector.js'), 'utf8'), /Titik \$\{pointLabel\(index\)\} · 4×/);
assert.match(fs.readFileSync(path.join(root, 'assets/js/perspective-corrector.js'), 'utf8'), /class="perspective-point-select"/);
assert.match(fs.readFileSync(path.join(root, 'assets/js/perspective-corrector.js'), 'utf8'), /data-shape-mode="polygon"/);
assert.match(fs.readFileSync(path.join(root, 'assets/js/perspective-corrector.js'), 'utf8'), /class="perspective-add-point"/);
assert.match(fs.readFileSync(path.join(root, 'assets/js/perspective-corrector.js'), 'utf8'), /class="perspective-remove-point"/);
assert.doesNotMatch(fs.readFileSync(path.join(root, 'assets/js/perspective-corrector.js'), 'utf8'), /Panjang rusuk A-B/);
assert.match(fs.readFileSync(path.join(root, 'assets/js/perspective-corrector.js'), 'utf8'), /widthField\.hidden = nextMode === 'polygon'/);
assert.match(desktop, />\$\{distanceMode \? 'Selesai Pilih Titik' : 'Ukur Diagonal'\}<\/button>/);
assert.match(mobile, />\$\{distanceMode\?'Selesai Pilih':'Ukur Diagonal'\}<\/button>/);
assert.match(styles, /\.perspective-mode-switch/);
assert.match(styles, /\.perspective-width-field\[hidden\]/);
assert.match(styles, /min-height:\s*44px/);

console.log('perspective-corrector: proyeksi, ukuran referensi, dan integrasi UI lulus');
