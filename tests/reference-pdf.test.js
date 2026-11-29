'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const VectorDesign = require('../assets/js/vector-design.js');
const ReferencePdf = require('../assets/js/reference-pdf.js');

function assertClose(actual, expected, label, tolerance = 0.001) {
  assert.ok(Math.abs(actual - expected) <= tolerance, `${label}: ${actual} bukan ${expected}`);
}

/** Caption: ukuran koma desimal harus menjadi ukuran halaman fisik yang sama dalam milimeter. */
const rectangle = {
  panjang: '252,3',
  lebar: 100,
  perspective_reference_width_cm: '252,3',
  perspective_reference_height_cm: 100,
  perspective_reference_url: '/designs/referensi-kotak.jpg',
};
const rectanglePlan = ReferencePdf.referencePagePlan(rectangle, 0, VectorDesign);
assert.equal(rectanglePlan.kind, 'rectangle');
assert.equal(rectanglePlan.widthMm, 2523);
assert.equal(rectanglePlan.heightMm, 1000);

/** Caption: halaman Polygon memuat seluruh foto dan tetap menempatkan empat titik pada ukuran produksi. */
const polygon = {
  jenis: 'polygon',
  perspective_reference_url: '/designs/referensi-polygon.jpg',
  reference_transform: 'photo-polygon-v5-clean-full-frame',
  polygon_measurement_mode: 'photo-diagonal',
  polygon_points: [[0,0],[200,0],[200,100],[0,100]],
  polygon_photo_reference_points: [[.1,.1],[.9,.1],[.9,.9],[.1,.9]],
  polygon_side_lengths: [200,100,200,100],
  polygon_distance_constraints: [{ from:0, to:2, length:Math.hypot(200,100) }],
};
const polygonPlan = ReferencePdf.referencePagePlan(polygon, 1, VectorDesign);
assert.equal(polygonPlan.kind, 'polygon');
assert.equal(polygonPlan.repairLegacyOverlay, false, 'referensi bersih harus langsung ditanam tanpa olah piksel');
assertClose(polygonPlan.widthMm, 2500, 'lebar penuh foto Polygon');
assertClose(polygonPlan.heightMm, 1250, 'tinggi penuh foto Polygon');
assert.ok(polygonPlan.triangles.length > 100, 'mesh perlu cukup rapat untuk mendekati homografi');
[[25,12.5],[225,12.5],[225,112.5],[25,112.5]].forEach((expected, index) => {
  assertClose(polygonPlan.outlinePointsCm[index][0], expected[0], `outline x ${index + 1}`);
  assertClose(polygonPlan.outlinePointsCm[index][1], expected[1], `outline y ${index + 1}`);
});
assert.deepEqual(polygonPlan.diagonalGuides, [{ from:0, to:2 }], 'diagonal terkunci ikut menjadi panduan vector');
const polygonRaster = ReferencePdf.polygonRasterSize(polygonPlan, 960, 1280);
assertClose(polygonRaster.width / polygonRaster.height, polygonPlan.widthMm / polygonPlan.heightMm, 'rasio raster scanner', 0.002);
assert.ok((polygonRaster.width * polygonRaster.height) <= ReferencePdf.MAX_RASTER_PIXELS, 'raster tidak boleh membebani memori browser');
const polygonNodes = polygonPlan.sourceNodes.map((source, index) => ({ source, destination: polygonPlan.destinationNodesCm[index] }));
polygon.polygon_photo_reference_points.forEach((reference, index) => {
  const node = polygonNodes.find(candidate => Math.hypot(candidate.source[0] - reference[0], candidate.source[1] - reference[1]) < 1e-8);
  assert.ok(node, `titik foto ${index + 1} wajib ada dalam mesh`);
  assertClose(node.destination[0], polygon.polygon_points[index][0] + 25, `koordinat x titik ${index + 1}`);
  assertClose(node.destination[1], polygon.polygon_points[index][1] + 12.5, `koordinat y titik ${index + 1}`);
});

/** Caption: Polygon belum lengkap tetap ditolak, sedangkan referensi lama dipulihkan saat PDF dibuat. */
assert.equal(ReferencePdf.hasExportableReferences([{ ...polygon, polygon_side_lengths: [] }], VectorDesign), false);
const legacyPolygon = { ...polygon, reference_transform:'photo-polygon-v4-full-frame' };
const legacyPlan = ReferencePdf.referencePagePlan(legacyPolygon, 1, VectorDesign);
assert.equal(ReferencePdf.hasExportableReferences([legacyPolygon], VectorDesign), true, 'Penawaran lama harus tetap menawarkan PDF');
assert.equal(legacyPlan.repairLegacyOverlay, true, 'foto lama harus dibersihkan sebelum masuk PDF');
assert.equal(ReferencePdf.hasExportableReferences([rectangle, polygon], VectorDesign), true);

/** Caption: pembersih hanya menghapus garis dan penanda di lokasi Polygon, bukan warna serupa di luar bentuk. */
const repairWidth = 100;
const repairHeight = 100;
const repairPixels = new Uint8ClampedArray(repairWidth * repairHeight * 4);
for (let offset = 0; offset < repairPixels.length; offset += 4) {
  repairPixels[offset] = 90;
  repairPixels[offset + 1] = 100;
  repairPixels[offset + 2] = 110;
  repairPixels[offset + 3] = 255;
}
const paintPixel = (x, y, color) => {
  const offset = ((y * repairWidth) + x) * 4;
  [repairPixels[offset], repairPixels[offset + 1], repairPixels[offset + 2]] = color;
};
for (let x = 20; x <= 80; x += 1) paintPixel(x, 20, [250, 204, 21]);
for (let y = 15; y <= 25; y += 1) for (let x = 15; x <= 25; x += 1) paintPixel(x, y, [239, 68, 68]);
paintPixel(5, 5, [250, 204, 21]);
const repairedCount = ReferencePdf.repairLegacyOverlayPixels(repairPixels, repairWidth, repairHeight, [[.2,.2],[.8,.2],[.8,.8],[.2,.8]]);
assert.ok(repairedCount > 100, 'garis dan penanda lama harus diperbaiki');
assert.deepEqual(Array.from(repairPixels.slice(((20 * repairWidth) + 50) * 4, (((20 * repairWidth) + 50) * 4) + 3)), [90,100,110]);
assert.deepEqual(Array.from(repairPixels.slice(((20 * repairWidth) + 20) * 4, (((20 * repairWidth) + 20) * 4) + 3)), [90,100,110]);
assert.deepEqual(Array.from(repairPixels.slice(((5 * repairWidth) + 5) * 4, (((5 * repairWidth) + 5) * 4) + 3)), [250,204,21]);

/** Caption: perataan browser menggambar seluruh mesh ke satu kanvas sebelum JPEG tunggal dibuat. */
const previousDocument = global.document;
let rasterDrawCount = 0;
const rasterContext = {
  fillRect() {}, save() {}, beginPath() {}, moveTo() {}, lineTo() {}, closePath() {}, clip() {}, setTransform() {}, restore() {},
  drawImage() { rasterDrawCount += 1; },
};
global.document = { createElement: () => ({ width:0, height:0, getContext:() => rasterContext }) };
const flattenedCanvas = ReferencePdf.rasterizePolygonCanvas({ width:960, height:1280 }, polygonPlan, VectorDesign);
assert.equal(rasterDrawCount, polygonPlan.triangles.length);
assert.deepEqual({ width:flattenedCanvas.width, height:flattenedCanvas.height }, polygonRaster);
if (previousDocument === undefined) delete global.document;
else global.document = previousDocument;

/** Caption: objek PDF menyimpan MediaBox tepat dan tabel offset menunjuk lokasi xref sebenarnya. */
const image = {
  bytes: new Uint8Array([0xff,0xd8,0xff,0xd9]),
  width: 1,
  height: 1,
  components: 3,
  colorSpace: '/DeviceRGB',
};
const pdfBytes = ReferencePdf.buildPdf([{ plan: rectanglePlan, image }], VectorDesign);
const pdfText = Buffer.from(pdfBytes).toString('latin1');
assert.match(pdfText, /^%PDF-1\.7/);
const mediaBox = pdfText.match(/\/MediaBox \[0 0 ([\d.]+) ([\d.]+)\]/);
assert.ok(mediaBox, 'MediaBox wajib tertulis dalam PDF');
assertClose(Number(mediaBox[1]), 2523 * ReferencePdf.POINTS_PER_MM, 'lebar MediaBox', 0.00001);
assertClose(Number(mediaBox[2]), 1000 * ReferencePdf.POINTS_PER_MM, 'tinggi MediaBox', 0.00001);
const imageMatrix = pdfText.match(/\n([\d.]+) 0 0 ([\d.]+) 0 ([\d.]+) cm/);
assert.ok(imageMatrix, 'matriks gambar wajib tersedia agar foto memenuhi halaman');
assertClose(Number(imageMatrix[2]), 1000 * ReferencePdf.POINTS_PER_MM, 'tinggi gambar tegak', 0.00001);
assertClose(Number(imageMatrix[3]), 0, 'posisi dasar gambar tegak', 0.00001);
const xrefOffset = Number(pdfText.match(/startxref\n(\d+)/)?.[1]);
assert.equal(pdfText.slice(xrefOffset, xrefOffset + 4), 'xref');
assert.doesNotMatch(pdfText, /facc15|setLineDash|garis bantu/i);

/** Caption: beberapa foto harus berada pada satu lembar dengan koordinat berbeda agar importer tidak menumpuknya. */
const secondRectanglePlan = ReferencePdf.referencePagePlan({
  panjang: 120,
  lebar: 80,
  perspective_reference_width_cm: 120,
  perspective_reference_height_cm: 80,
  perspective_reference_url: '/designs/referensi-kotak-2.jpg',
}, 1, VectorDesign);
const multiLayout = ReferencePdf.sheetLayout([rectanglePlan, secondRectanglePlan]);
assert.equal(multiLayout.placements.length, 2);
assert.ok(multiLayout.widthMm <= ReferencePdf.MAX_PAGE_MM);
assert.ok(multiLayout.heightMm <= ReferencePdf.MAX_PAGE_MM);
const [firstPlacement, secondPlacement] = multiLayout.placements;
const placementsOverlap = firstPlacement.xMm < secondPlacement.xMm + secondPlacement.widthMm
  && firstPlacement.xMm + firstPlacement.widthMm > secondPlacement.xMm
  && firstPlacement.topMm < secondPlacement.topMm + secondPlacement.heightMm
  && firstPlacement.topMm + firstPlacement.heightMm > secondPlacement.topMm;
assert.equal(placementsOverlap, false, 'foto pada lembar gabungan tidak boleh saling menimpa');
const multiPdfText = Buffer.from(ReferencePdf.buildPdf([
  { plan: rectanglePlan, image },
  { plan: secondRectanglePlan, image },
], VectorDesign)).toString('latin1');
assert.equal((multiPdfText.match(/\/Type \/Page\b/g) || []).length, 1, 'PDF gabungan hanya memiliki satu halaman');
assert.equal((multiPdfText.match(/\/Subtype \/Image/g) || []).length, 2, 'setiap foto tetap menjadi objek gambar sendiri');
assert.match(multiPdfText, /\/Count 1 \/Kids \[3 0 R\]/);
assert.equal((multiPdfText.match(/\/Im0 Do/g) || []).length, 1);
assert.equal((multiPdfText.match(/\/Im1 Do/g) || []).length, 1);
const multiImageMatrices = [...multiPdfText.matchAll(/\n([\d.]+) 0 0 ([\d.]+) ([\d.]+) ([\d.]+) cm\n\/Im[01] Do/g)];
assert.equal(multiImageMatrices.length, 2, 'dua foto harus memiliki matriks penempatan sendiri');
assert.notDeepEqual(
  [multiImageMatrices[0][3], multiImageMatrices[0][4]],
  [multiImageMatrices[1][3], multiImageMatrices[1][4]],
  'koordinat PDF tiap foto tidak boleh kembali ke titik yang sama',
);
assert.notDeepEqual(
  [firstPlacement.xMm, firstPlacement.topMm],
  [secondPlacement.xMm, secondPlacement.topMm],
  'setiap foto wajib memiliki titik awal unik',
);

/** Caption: empat foto tinggi boleh mengurangi konteks luar tanpa memotong outline Mal atau mengubah skala. */
const crowdedDimensions = [
  [1811.1,3296.2,80.4,256],
  [1853.8,3347.5,90.1,256],
  [1783.3,3218.6,79.4,259.8],
  [2098.7,2823.2,93,252.2],
];
const crowdedPlans = crowdedDimensions.map(([widthMm,heightMm,outlineWidthCm,outlineHeightCm], index) => {
  const widthCm = widthMm / 10;
  const heightCm = heightMm / 10;
  const leftCm = (widthCm - outlineWidthCm) / 2;
  const topCm = (heightCm - outlineHeightCm) / 2;
  return {
    ...polygonPlan,
    itemIndex:index,
    widthMm,
    heightMm,
    widthCm,
    heightCm,
    outlinePointsCm:[
      [leftCm,topCm],
      [leftCm + outlineWidthCm,topCm],
      [leftCm + outlineWidthCm,topCm + outlineHeightCm],
      [leftCm,topCm + outlineHeightCm],
    ],
  };
});
assert.throws(() => ReferencePdf.sheetLayout(crowdedPlans), /tidak muat/);
const fittedCrowded = ReferencePdf.plansForSingleSheet(crowdedPlans);
assert.equal(fittedCrowded.contextCropped, true);
assert.ok(fittedCrowded.sheet.widthMm <= ReferencePdf.MAX_PAGE_MM);
assert.ok(fittedCrowded.sheet.heightMm <= ReferencePdf.MAX_PAGE_MM);
fittedCrowded.plans.forEach((plan, index) => {
  assert.equal(plan.contextCropped, true, `foto ${index + 1} harus memakai crop konteks`);
  assert.ok(plan.contextMarginCm > 0, `foto ${index + 1} tetap menyimpan konteks di luar Mal`);
  plan.outlinePointsCm.forEach(point => {
    assert.ok(point[0] >= -0.001 && point[0] <= plan.widthCm + 0.001, `outline x foto ${index + 1} tetap utuh`);
    assert.ok(point[1] >= -0.001 && point[1] <= plan.heightCm + 0.001, `outline y foto ${index + 1} tetap utuh`);
  });
});

/** Caption: foto Polygon yang sudah diratakan ditempatkan sekali agar PDF ringan seperti hasil scanner. */
const polygonPdfText = Buffer.from(ReferencePdf.buildPdf([{ plan: polygonPlan, image: { ...image, flattenedPerspective:true } }], VectorDesign)).toString('latin1');
assert.equal((polygonPdfText.match(/\/Subtype \/Image/g) || []).length, 1);
assert.equal((polygonPdfText.match(/\/Im0 Do/g) || []).length, 1);
assert.match(polygonPdfText, /1 0\.62 0 RG/, 'outline kalibrasi memakai stroke amber');
assert.match(polygonPdfText, /\[8 5\] 0 d/, 'diagonal kalibrasi harus tetap berupa vector putus-putus');
assert.match(polygonPdfText, /h S\n\[8 5\] 0 d/, 'outline tertutup harus digambar sebelum diagonal');
assert.equal((polygonPdfText.match(/\/Im0 Do/g) || []).length, 1, 'garis vector tidak boleh menggandakan raster foto');

/** Caption: API create mengembalikan nama yang mudah dicari dan ringkasan halaman untuk toast UI. */
(async () => {
  const result = await ReferencePdf.create([rectangle, {
    panjang: 120,
    lebar: 80,
    perspective_reference_width_cm: 120,
    perspective_reference_height_cm: 80,
    perspective_reference_url: '/designs/referensi-kotak-2.jpg',
  }], { documentNumber: 'JO 252,3' }, {
    vectorDesign: VectorDesign,
    imageLoader: async () => image,
  });
  assert.equal(result.filename, 'foto-referensi-1x1-ringan-JO-252-3.pdf');
  assert.equal(result.pageCount, 1);
  assert.equal(result.imageCount, 2);
  assert.deepEqual(result.sheet, { widthMm:multiLayout.widthMm, heightMm:multiLayout.heightMm });
  assert.deepEqual(result.pages[0], { itemIndex:0, kind:'rectangle', widthMm:2523, heightMm:1000 });

  /** Caption: tombol PDF harus berada bersama DXF pada Dashboard dan portal Desainer. */
  const root = path.join(__dirname, '..');
  const admin = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
  const designer = fs.readFileSync(path.join(root, 'desainer', 'index.html'), 'utf8');
  const styles = fs.readFileSync(path.join(root, 'assets', 'css', 'vector-design.css'), 'utf8');
  assert.match(admin, /reference-pdf\.js\?v=2\.34\.14/);
  assert.match(designer, /reference-pdf\.js\?v=2\.34\.14/);
  assert.match(admin, /onclick="downloadReferencePdf\('\$\{sourceType\}',\$\{id\},this\)"/);
  assert.match(designer, /onclick="downloadDesignerReferencePdf\(this\)"/);
  assert.match(admin, />⬇ PDF Foto 1:1<\/button>/);
  assert.match(designer, />⬇ PDF Foto 1:1<\/button>/);
  assert.match(styles, /\.vector-inline-actions \.btn \{ min-height: 44px; \}/);
  assert.match(designer, /body\.light \.designer-vector-inline \.btn\{color:#0e7490;border-color:#0e7490\}/);
  assert.match(designer, /@media\(max-width:600px\)\{\.designer-vector-inline \.btn\{min-height:44px\}\}/);
  console.log('reference-pdf: skala halaman, raster scanner foto penuh, PDF, dan integrasi UI lulus');
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
