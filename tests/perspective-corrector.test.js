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
assert.deepEqual(polygonGeometry.referencePointsNormalized, concave.map(point => [point.x, point.y]), 'titik Polygon wajib tetap mengacu ke koordinat foto asli');
assert.ok(Math.abs(polygonGeometry.sideLengthsCm[0] - 100) < .001, 'bentang foto dipakai sebagai skala sketsa sementara');
assert.equal(polygonGeometry.widthCm, 100);
assert.equal(polygonGeometry.heightCm, 50);

/** Caption: penyimpanan referensi Polygon mempertahankan seluruh bingkai foto tanpa autocrop. */
const polygonFrame = PerspectiveCorrector.polygonReferenceFrame(concave, 1001, 501);
assert.equal(polygonFrame.left, 0);
assert.equal(polygonFrame.top, 0);
assert.equal(polygonFrame.cropWidth, 1001);
assert.equal(polygonFrame.cropHeight, 501);
assert.equal(polygonFrame.outputWidth / polygonFrame.outputHeight, 1001 / 501);
assert.deepEqual(polygonFrame.referencePointsNormalized, concave.map(point => [point.x, point.y]));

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

/** Caption: mouse dan keyboard mendapat satu detik tambahan tanpa mengubah tempo layar sentuh. */
assert.equal(PerspectiveCorrector.magnifierHideDelay('mouse', 650), 1650);
assert.equal(PerspectiveCorrector.magnifierHideDelay('keyboard', 850), 1850);
assert.equal(PerspectiveCorrector.magnifierHideDelay('touch', 650), 650);
assert.equal(PerspectiveCorrector.magnifierHideDelay('pen', 850), 850);

/** Caption: bidikan pembesar harus cukup tipis dan transparan agar sambungan foto tetap terlihat. */
assert.deepEqual(PerspectiveCorrector.MAGNIFIER_AIM_STYLE, {
  shadow: 'rgba(0,0,0,.32)',
  shadowWidth: 2,
  cross: 'rgba(250,204,21,.58)',
  crossWidth: 1,
  ring: 'rgba(34,211,238,.62)',
  ringWidth: 1.25,
});

/** Caption: renderer bidikan harus menggambar dua silang transparan dan satu ring pada pusat yang sama. */
const aimStrokes = [];
const aimContext = {
  strokeStyle: '', lineWidth: 0,
  save() {}, restore() {}, beginPath() {}, moveTo() {}, lineTo() {}, arc() {},
  stroke() { aimStrokes.push({ strokeStyle:this.strokeStyle, lineWidth:this.lineWidth }); },
};
PerspectiveCorrector.drawMagnifierAim(aimContext, 90, 90);
assert.deepEqual(aimStrokes, [
  { strokeStyle:'rgba(0,0,0,.32)', lineWidth:2 },
  { strokeStyle:'rgba(250,204,21,.58)', lineWidth:1 },
  { strokeStyle:'rgba(34,211,238,.62)', lineWidth:1.25 },
]);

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
const script = fs.readFileSync(path.join(root, 'assets/js/perspective-corrector.js'), 'utf8');
assert.match(desktop, /perspective-corrector\.js\?v=2\.34\.14/);
assert.match(mobile, /perspective-corrector\.js\?v=2\.34\.14/);
assert.match(desktop, /openPerspectiveReference\('nota'\)/);
assert.match(desktop, /openPerspectiveReference\('sq'\)/);
assert.match(desktop, /onclick="openPerspectiveReference\('nota'\)"[^>]*>\+ Mal<\/button>/);
assert.match(desktop, /onclick="openPerspectiveReference\('sq'\);[^\"]*"[^>]*>\+ Mal<\/button>/);
assert.match(desktop, /perspective_reference_url/);
assert.match(desktop, /reference_transform = customShape \? 'photo-polygon-v5-clean-full-frame' : 'perspective-v1'/);
assert.match(desktop, /polygon_measurement_mode = 'photo-diagonal'/);
assert.match(desktop, /polygon_side_lengths = geometry\.polygonPointsCm\.map\(\(\) => null\)/);
assert.match(desktop, /setTimeout\(\(\) => openPolygonDetailEditor\(target, index\), 0\)/);
assert.match(mobile, /openMobilePerspectiveReference\(\)/);
assert.match(mobile, /onclick="openMobilePerspectiveReference\(\)"[^>]*>＋ Mal<\/button>/);
assert.match(mobile, /reference_transform=customShape\?'photo-polygon-v5-clean-full-frame':'perspective-v1'/);
assert.match(mobile, /polygon_measurement_mode: 'photo-diagonal'/);
assert.match(mobile, /setTimeout\(\(\) => openMobilePolygonDetail\(index\), 0\)/);
assert.match(styles, /\.perspective-editor-overlay/);
assert.match(styles, /\.perspective-magnifier/);
assert.match(styles, /\.perspective-nudge/);
assert.match(script, /Titik \$\{pointLabel\(index\)\} · 4×/);
assert.match(script, /hideMagnifier\(magnifierHideDelay\(event\.pointerType, 650\)\)/);
assert.match(script, /drawMagnifierAim\(magnifierContext, centerX, centerY\)/);
assert.doesNotMatch(script, /rgba\(0,0,0,\.88\)|lineWidth = 5/, 'bidikan tebal lama tidak boleh kembali');
assert.match(script, /class="perspective-point-select"/);
assert.match(script, /data-shape-mode="polygon"/);
assert.match(script, /class="perspective-add-point"/);
assert.match(script, /class="perspective-remove-point"/);
/** Caption picker: satu tombol meneruskan gesture langsung ke chooser sistem tanpa identifier lama. */
assert.match(script, /class="perspective-photo-input" type="file" accept="image\/\*,application\/pdf"/);
assert.match(script, /class="perspective-photo-picker">Pilih foto<\/button>/);
assert.match(script, /perspective-photo-picker'\)\.addEventListener\('click', \(\) => photoInput\.click\(\)\)/);
assert.match(script, /finally \{[\s\S]{0,180}photoInput\.value = ''/);
assert.doesNotMatch(script, /perspective-(?:camera-input|gallery-input)|cameraInput|galleryInput/);
assert.doesNotMatch(script, /Panjang rusuk A-B/);
assert.match(script, /widthField\.hidden = nextMode === 'polygon'/);
assert.match(script, /context\.drawImage\(sourceCanvas, 0, 0, sourceCanvas\.width, sourceCanvas\.height, 0, 0, output\.width, output\.height\)/);
const savedPolygonPhoto = script.match(/function polygonReferenceCanvas[\s\S]*?\n  }\n\n  function canvasToBlob/)?.[0] || '';
const calibrationOverlay = script.match(/function drawCalibration\(\)[\s\S]*?\n    }\n\n    function drawResult/)?.[0] || '';
assert.doesNotMatch(savedPolygonPhoto, /setLineDash|#facc15|fillText|context\.arc/, 'JPEG tersimpan harus bersih dari overlay editor');
assert.match(calibrationOverlay, /setLineDash/);
assert.match(calibrationOverlay, /#facc15/);
assert.match(script, /Seluruh foto/);
assert.match(desktop, />\$\{distanceMode \? 'Selesai Pilih Titik' : 'Ukur Diagonal'\}<\/button>/);
assert.match(mobile, />\$\{distanceMode\?'Selesai Pilih':'Ukur Diagonal'\}<\/button>/);
assert.match(styles, /\.perspective-mode-switch/);
assert.match(styles, /\.perspective-width-field\[hidden\]/);
assert.match(styles, /min-height:\s*44px/);

console.log('perspective-corrector: proyeksi, ukuran referensi, dan integrasi UI lulus');
