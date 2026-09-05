'use strict';

const assert = require('node:assert/strict');
const VectorDesign = require('../assets/js/vector-design.js');

function count(text, pattern) {
  return (text.match(pattern) || []).length;
}

function assertClose(actual, expected, message) {
  assert.equal(Math.abs(actual - expected) < 0.0001, true, `${message}: ${actual} ≠ ${expected}`);
}

function decimal(value) {
  return Number(value.toFixed(4)).toString();
}

// Caption: nama UI tidak boleh menghidupkan kembali titik H yang sudah diganti T2.
assert.equal(VectorDesign.stairFieldLabel('dh'), 'DIAGONAL');
assert.equal(VectorDesign.stairFieldLabel('ch'), 'T2');
assert.equal(VectorDesign.stairFieldLabel('at', true), 'AT');
assert.equal(VectorDesign.stairFieldLabel('dt', true), 'DT');
assert.deepEqual(VectorDesign.STAIR_CUSTOM_EDIT_FIELDS, ['cd', 'da', 'ch']);

function dxfEntityBlocks(text, entityType) {
  return String(text).split(/\r\n0\r\n(?=[A-Z])/).filter(block => block.startsWith(`${entityType}\r\n`));
}

function dxfGroupValue(entityBlock, groupCode) {
  const rows = String(entityBlock).split('\r\n');
  for (let index = 1; index < rows.length - 1; index += 2) {
    if (rows[index] === String(groupCode)) return rows[index + 1];
  }
  return undefined;
}

// Caption: contoh persis dari kebutuhan pengguna harus menghasilkan 18 kotak.
const exampleItems = [
  { panjang: 160, lebar: 50, qty: 5 },
  { panjang: 80, lebar: 120, qty: 10 },
  { panjang: 120, lebar: 30, qty: 3 },
];

const exampleLayout = VectorDesign.layoutPieces(exampleItems);
assert.equal(exampleLayout.pieceCount, 18);
assert.equal(exampleLayout.placements[0].widthMm, 1600);
assert.equal(exampleLayout.placements[0].heightMm, 500);
assertClose(VectorDesign.LAYOUT_GAP_RATIO, 1 / 6, 'rasio gap layout');
assertClose(VectorDesign.ANNOTATION_HEIGHT_RATIO, 1 / 8, 'rasio tinggi anotasi');
assertClose(VectorDesign.DXF_MAX_COLUMN_HEIGHT_RATIO, 1.5, 'rasio batas tinggi kolom DXF');
const weightedSvgAverageHeight = ((500 * 5) + (1200 * 10) + (300 * 3)) / 18;
assertClose(exampleLayout.averageHeightMm, weightedSvgAverageHeight, 'tinggi rata-rata SVG');
assertClose(exampleLayout.gapMm, weightedSvgAverageHeight / 6, 'gap SVG harus 1/6 tinggi rata-rata');
exampleLayout.placements.forEach((piece, index) => {
  exampleLayout.placements.slice(index + 1).forEach(other => {
    const overlaps = piece.x < other.x + other.widthMm
      && piece.x + piece.widthMm > other.x
      && piece.y < other.y + other.heightMm
      && piece.y + piece.heightMm > other.y;
    assert.equal(overlaps, false, `bentuk ${index + 1} tidak boleh tumpang tindih`);
  });
});

const svg = VectorDesign.toSvg(exampleItems, { documentNumber: 'JO-TEST-001' });
assert.equal(count(svg, /<rect\b/g), 18);
assert.match(svg, /width="1600" height="500"/);
assert.match(svg, /width="[0-9.]+mm" height="[0-9.]+mm"/);
assert.match(svg, /<g id="dimensions" aria-label="Dimensi dalam sentimeter">/);
assert.equal(count(svg, /<line id="dimension-line-/g), 48);
assert.equal(count(svg, /<text id="dimension-(?:width|height)-/g), 6);
assert.match(svg, />160 cm<\/text>/);
assert.match(svg, />50 cm<\/text>/);
assert.match(svg, /transform="rotate\(-90 /);
assert.match(svg, /<g id="dimension-lines" fill="none" stroke="#0000ff"/);
assert.match(svg, /<g id="dimension-text" fill="#000000"/);

const dxf = VectorDesign.toDxf(exampleItems, { documentNumber: 'JO-TEST-001' });
const dxfLayout = VectorDesign.layoutDxfItems(exampleItems);
assert.equal(dxfLayout.shapeCount, 3);
assert.equal(dxfLayout.pieceCount, 18);
assert.equal(count(dxf, /\r\nPOLYLINE\r\n/g), 3);
assert.equal(count(dxf, /\r\nVERTEX\r\n/g), 12);
assert.equal(count(dxf, /\r\nTEXT\r\n/g), 9);
assert.equal(count(dxf, /\r\nLINE\r\n/g), 48);
assert.match(dxf, /\r\n1\r\n5X\r\n/);
assert.match(dxf, /\r\n1\r\n10X\r\n/);
assert.match(dxf, /\r\n1\r\n3X\r\n/);
assert.match(dxf, /\$INSUNITS\r\n70\r\n4/);
assert.match(dxf, /\r\nSTYLE\r\n2\r\nARIAL_BLACK\r\n/);
assert.match(dxf, /\r\n3\r\nariblk\.ttf\r\n/);
assert.match(dxf, /\r\nLAYER\r\n2\r\nDIMENSI_CM\r\n70\r\n0\r\n62\r\n5\r\n/);
assert.match(dxf, /\r\nLAYER\r\n2\r\nDIMENSI_TEXT_CM\r\n70\r\n0\r\n62\r\n7\r\n/);
assert.equal(count(dxf, /\r\nTEXT\r\n8\r\nDIMENSI_TEXT_CM\r\n/g), 6);
assert.equal(count(dxf, /\r\nLINE\r\n8\r\nDIMENSI_CM\r\n/g), 48);
assert.equal(count(dxf, /\r\nLINE\r\n8\r\nDIMENSI_CM\r\n62\r\n5\r\n/g), 48);
const dimensionTextBlocks = dxfEntityBlocks(dxf, 'TEXT').filter(block => block.startsWith('TEXT\r\n8\r\nDIMENSI_TEXT_CM\r\n'));
assert.equal(dimensionTextBlocks.length, 6);
assert.equal(dimensionTextBlocks.every(block => block.includes('\r\n62\r\n7\r\n')), true);
assert.equal(dimensionTextBlocks.every(block => block.includes('\r\n7\r\nARIAL_BLACK\r\n72\r\n1\r\n11\r\n')), true);
assert.equal(dimensionTextBlocks.every(block => block.includes('\r\n31\r\n0\r\n73\r\n2')), true);
assert.equal(dimensionTextBlocks.every(block => (
  block.indexOf('\r\n1\r\n') < block.indexOf('\r\n7\r\nARIAL_BLACK\r\n')
  && block.indexOf('\r\n7\r\nARIAL_BLACK\r\n') < block.indexOf('\r\n72\r\n1\r\n')
  && block.indexOf('\r\n72\r\n1\r\n') < block.indexOf('\r\n11\r\n')
)), true, 'urutan TEXT dimensi harus kompatibel dengan DXF R12');
assert.match(dxf, /\r\n1\r\n160 cm\r\n/);
assert.match(dxf, /\r\n1\r\n50 cm\r\n/);
assert.match(dxf, /\r\n50\r\n90\r\n/);
assert.equal(count(dxf, /\r\n7\r\nARIAL_BLACK\r\n/g), 9, 'qty dan angka dimensi memakai Arial Black');
assert.match(dxf, /\r\n40\r\n62\.5\r\n1\r\n5X\r\n/);
assert.match(dxf, /\r\n40\r\n150\r\n1\r\n10X\r\n/);
assert.match(dxf, /\r\n40\r\n37\.5\r\n1\r\n3X\r\n/);
const dxfAverageHeight = (500 + 1200 + 300) / 3;
assertClose(dxfLayout.averageHeightMm, dxfAverageHeight, 'tinggi rata-rata DXF');
assertClose(dxfLayout.gapMm, dxfAverageHeight / 6, 'gap DXF harus 1/6 tinggi rata-rata');
assertClose(dxfLayout.longestWidthMm, 1600, 'panjang terpanjang DXF');
assertClose(dxfLayout.maxColumnHeightMm, 2400, 'batas kolom harus 150% panjang terpanjang');
assert.equal(dxfLayout.columnCount, 1, 'tiga ukuran contoh harus tetap satu kolom');
assertClose(
  dxfLayout.placements[2].y + dxfLayout.placements[2].heightMm - dxfLayout.marginMm,
  500 + (dxfAverageHeight / 6) + 1200 + (dxfAverageHeight / 6) + 300,
  'tinggi visual tiga ukuran harus memasukkan dua gap',
);
dxfLayout.placements.forEach((item, index) => {
  const oneEighthHeight = item.heightMm / 8;
  assertClose(item.textHeightMm, oneEighthHeight, 'tinggi teks qty harus 1/8 tinggi ukuran');
  assertClose(item.labelX - (item.x + item.widthMm), oneEighthHeight, 'jarak qty di kanan harus 1/8 tinggi ukuran');
  assert.equal(item.columnIndex, 0, 'tiga ukuran contoh berada di kolom pertama');
  if (index === 0) return;
  const previous = dxfLayout.placements[index - 1];
  assert.equal(item.x, previous.x, 'setiap ukuran DXF harus rata kiri');
  assertClose(item.y - (previous.y + previous.heightMm), dxfAverageHeight / 6, 'jarak vertikal harus 1/6 tinggi rata-rata');
});

// Caption: dimensi memakai cm dan seluruh anotasinya tetap berada dalam ruang gap, bukan layer potong.
const firstDimension = VectorDesign.itemDimensionLayout(dxfLayout.placements[0], dxfLayout.gapMm);
assert.equal(firstDimension.horizontal.label, '160 cm');
assert.equal(firstDimension.vertical.label, '50 cm');
assert.equal(firstDimension.segments.length, 16);
assert.equal(firstDimension.horizontal.lineY < dxfLayout.placements[0].y, true);
assert.equal(firstDimension.vertical.lineX < dxfLayout.placements[0].x, true);
assert.equal(firstDimension.horizontal.usesArrows, true);
assert.equal(firstDimension.vertical.usesArrows, true);
assertClose(firstDimension.textPaddingMm, firstDimension.textHeightMm * 0.6, 'padding label dimensi');
assertClose(firstDimension.horizontal.clearanceWidthMm, firstDimension.horizontal.textWidthMm * 1.4, 'zona aman label panjang');
assertClose(firstDimension.vertical.clearanceWidthMm, firstDimension.vertical.textWidthMm * 1.4, 'zona aman label tinggi');
assertClose(firstDimension.horizontal.labelYDown, firstDimension.horizontal.lineY, 'angka panjang harus berada di tengah garis');
assertClose(firstDimension.vertical.labelX, firstDimension.vertical.lineX, 'angka tinggi harus berada di tengah garis');
assertClose(
  Number(dxfGroupValue(dimensionTextBlocks[0], 10)),
  firstDimension.horizontal.labelX - (firstDimension.horizontal.textWidthMm / 2),
  'titik fallback kiri angka panjang',
);
assertClose(
  Number(dxfGroupValue(dimensionTextBlocks[0], 11)),
  firstDimension.horizontal.labelX,
  'titik alignment angka panjang harus tepat di pusat garis',
);
assertClose(
  Number(dxfGroupValue(dimensionTextBlocks[1], 11)),
  firstDimension.vertical.labelX,
  'titik alignment angka tinggi harus tepat di pusat garis',
);
assertClose(
  firstDimension.horizontal.gapStart,
  firstDimension.horizontal.labelX - (firstDimension.horizontal.clearanceWidthMm / 2) - firstDimension.textPaddingMm,
  'ruang kiri angka panjang',
);
assertClose(
  firstDimension.horizontal.gapEnd,
  firstDimension.horizontal.labelX + (firstDimension.horizontal.clearanceWidthMm / 2) + firstDimension.textPaddingMm,
  'ruang kanan angka panjang',
);
const horizontalStraightSegments = firstDimension.segments.filter(segment => (
  Math.abs(segment.y1 - firstDimension.horizontal.lineY) < 0.0001
  && Math.abs(segment.y2 - firstDimension.horizontal.lineY) < 0.0001
));
assert.equal(horizontalStraightSegments.every(segment => (
  Math.max(segment.x1, segment.x2) <= firstDimension.horizontal.gapStart + 0.0001
  || Math.min(segment.x1, segment.x2) >= firstDimension.horizontal.gapEnd - 0.0001
)), true, 'garis horizontal tidak boleh melintasi angka');
const verticalStraightSegments = firstDimension.segments.filter(segment => (
  Math.abs(segment.x1 - firstDimension.vertical.lineX) < 0.0001
  && Math.abs(segment.x2 - firstDimension.vertical.lineX) < 0.0001
));
assert.equal(verticalStraightSegments.every(segment => (
  Math.max(segment.y1, segment.y2) <= firstDimension.vertical.gapStart + 0.0001
  || Math.min(segment.y1, segment.y2) >= firstDimension.vertical.gapEnd - 0.0001
)), true, 'garis vertikal tidak boleh melintasi angka maupun satuan cm');
assert.equal(
  dxfLayout.placements[0].y - firstDimension.bounds.minY < dxfLayout.gapMm,
  true,
  'dimensi atas harus muat di dalam gap',
);
assert.equal(
  dxfLayout.placements[0].x - firstDimension.bounds.minX < dxfLayout.gapMm,
  true,
  'dimensi kiri harus muat di dalam gap',
);

// Caption: ukuran sangat sempit memakai tanda miring agar kepala panah tidak berdesakan.
const crampedLayout = VectorDesign.layoutDxfItems([{ panjang: 0.2, lebar: 0.2, qty: 1 }]);
const crampedDimension = VectorDesign.itemDimensionLayout(crampedLayout.placements[0], crampedLayout.gapMm);
assert.equal(crampedDimension.horizontal.usesArrows, false);
assert.equal(crampedDimension.vertical.usesArrows, false);
assert.equal(crampedDimension.segments.length, 12);
assert.equal(crampedDimension.horizontal.gapStart < crampedDimension.horizontal.gapEnd, true);

// Caption: baris keempat harus pindah ke kanan saat tinggi berikut gap melewati 150% panjang terpanjang.
const multiColumnItems = [
  ...exampleItems,
  { panjang: 100, lebar: 40, qty: 1 },
];
const multiColumnLayout = VectorDesign.layoutDxfItems(multiColumnItems);
assertClose(multiColumnLayout.averageHeightMm, 600, 'tinggi rata-rata empat ukuran');
assertClose(multiColumnLayout.gapMm, 100, 'gap empat ukuran harus 1/6 dari 600 mm');
assertClose(multiColumnLayout.maxColumnHeightMm, 2400, 'batas kolom empat ukuran');
assert.equal(multiColumnLayout.columnCount, 2, 'ukuran keempat harus membuat kolom kedua');
assert.deepEqual(multiColumnLayout.placements.map(item => item.columnIndex), [0, 0, 0, 1]);
assertClose(
  multiColumnLayout.placements[2].y + multiColumnLayout.placements[2].heightMm - multiColumnLayout.marginMm,
  2200,
  'tiga ukuran pertama harus mencapai tinggi visual 2200 mm',
);
const fourthPlacement = multiColumnLayout.placements[3];
assertClose(fourthPlacement.y, multiColumnLayout.marginMm, 'kolom kedua harus dimulai dari atas');

// Caption: lebar label qty dipertimbangkan sebelum menaruh kolom berikutnya agar tidak bertabrakan.
const firstColumnContentRight = Math.max(...multiColumnLayout.placements
  .filter(item => item.columnIndex === 0)
  .map(item => Math.max(
    item.x + item.widthMm,
    item.quantityLabel ? item.labelX + (item.quantityLabel.length * item.textHeightMm * 0.85) : item.x + item.widthMm,
  )));
assertClose(fourthPlacement.x - firstColumnContentRight, multiColumnLayout.gapMm, 'jarak kolom harus dihitung setelah qty');
multiColumnLayout.placements.forEach((piece, index) => {
  multiColumnLayout.placements.slice(index + 1).forEach(other => {
    const overlaps = piece.x < other.x + other.widthMm
      && piece.x + piece.widthMm > other.x
      && piece.y < other.y + other.heightMm
      && piece.y + piece.heightMm > other.y;
    assert.equal(overlaps, false, `bentuk DXF ${index + 1} tidak boleh tumpang tindih`);
  });
});

// Caption: satu ukuran yang lebih tinggi dari batas tetap utuh, lalu ukuran berikutnya membuka kolom baru.
const oversizedLayout = VectorDesign.layoutDxfItems([
  { panjang: 10, lebar: 40, qty: 1 },
  { panjang: 20, lebar: 5, qty: 1 },
]);
assertClose(oversizedLayout.maxColumnHeightMm, 300, 'batas contoh ukuran tinggi');
assert.equal(oversizedLayout.placements[0].heightMm > oversizedLayout.maxColumnHeightMm, true);
assert.deepEqual(oversizedLayout.placements.map(item => item.columnIndex), [0, 1]);

// Caption: bentuk yang muat di samping memakai gap horizontal yang sama dan tetap rata baris.
const sideLayout = VectorDesign.layoutPieces([
  { panjang: 10, lebar: 40, qty: 1 },
  { panjang: 12, lebar: 40, qty: 1 },
], { rowWidthMm: 1000 });
assertClose(sideLayout.gapMm, 400 / 6, 'gap samping harus 1/6 dari tinggi rata-rata 400 mm');
assertClose(sideLayout.placements[1].x - (sideLayout.placements[0].x + sideLayout.placements[0].widthMm), 400 / 6, 'jarak horizontal antar kotak');
assert.equal(sideLayout.placements[1].y, sideLayout.placements[0].y, 'kotak samping harus rata pada baris yang sama');

// Caption: catatan per baris harus dibungkus, dipusatkan, dan selalu berada di dalam kotak.
const notedItem = {
  panjang: 12,
  lebar: 4,
  qty: 2,
  catatan: 'Sisi kiri jangan dipotong, lubang mengikuti contoh pelanggan',
};
const notedDxfLayout = VectorDesign.layoutDxfItems([notedItem]);
const notedPlacement = notedDxfLayout.placements[0];
const noteLayout = VectorDesign.itemNoteLayout(notedPlacement);
assert.ok(noteLayout);
assert.equal(noteLayout.truncated, false);
assertClose(noteLayout.textHeightMm, notedPlacement.heightMm / 8, 'tinggi catatan harus diawali dari 1/8 tinggi ukuran');
assert.equal(noteLayout.lines.length > 1, true, 'catatan panjang harus wrap');
assert.equal(noteLayout.positions.every(position => (
  VectorDesign.estimateNoteTextWidth(position.line, noteLayout.textHeightMm) <= noteLayout.innerWidthMm + 0.0001
)), true, 'setiap baris catatan harus muat secara horizontal');
assert.equal(noteLayout.blockHeightMm <= noteLayout.innerHeightMm + 0.0001, true, 'blok catatan harus muat secara vertikal');
noteLayout.positions.forEach(position => {
  const halfWidth = VectorDesign.estimateNoteTextWidth(position.line, noteLayout.textHeightMm) / 2;
  assert.equal(position.x - halfWidth >= noteLayout.region.x + noteLayout.paddingMm - 0.0001, true);
  assert.equal(position.x + halfWidth <= noteLayout.region.x + noteLayout.region.widthMm - noteLayout.paddingMm + 0.0001, true);
  assert.equal(position.yDown - (noteLayout.textHeightMm / 2) >= noteLayout.region.y + noteLayout.paddingMm - 0.0001, true);
  assert.equal(position.yDown + (noteLayout.textHeightMm / 2) <= noteLayout.region.y + noteLayout.region.heightMm - noteLayout.paddingMm + 0.0001, true);
});

const notedDxf = VectorDesign.toDxf([notedItem]);
assert.match(notedDxf, /\r\nLAYER\r\n2\r\nCATATAN\r\n/);
assert.match(notedDxf, /\r\nSTYLE\r\n2\r\nARIAL_NOTE\r\n/);
assert.match(notedDxf, /\r\n3\r\narial\.ttf\r\n/);
assert.equal(count(notedDxf, /\r\n8\r\nCATATAN\r\n/g), noteLayout.lines.length);
assert.equal(noteLayout.lines.every(line => notedDxf.includes(`\r\n1\r\n${line}\r\n`)), true);
assert.equal(noteLayout.lines.every(line => notedDxf.includes(`\r\n40\r\n${noteLayout.textHeightMm}\r\n1\r\n${line}\r\n`)), true);
const noteTextBlocks = dxfEntityBlocks(notedDxf, 'TEXT').filter(block => block.startsWith('TEXT\r\n8\r\nCATATAN\r\n'));
assert.equal(noteTextBlocks.every(block => !block.includes('\r\n72\r\n')), true);

// Caption: koordinat TEXT DXF harus berupa titik kiri eksplisit dan seluruh estimasi teks tetap di bidang aman.
noteLayout.positions.forEach(position => {
  const dxfText = VectorDesign.dxfNoteTextPlacement(position, noteLayout, notedDxfLayout.heightMm);
  const safeLeft = noteLayout.region.x + noteLayout.paddingMm;
  const safeRight = noteLayout.region.x + noteLayout.region.widthMm - noteLayout.paddingMm;
  assert.equal(dxfText.x < position.x, true, 'titik DXF harus bergeser dari pusat ke sisi kiri teks');
  assert.equal(dxfText.x >= safeLeft - 0.0001, true, 'awal teks harus berada di dalam bidang aman');
  assert.equal(dxfText.x + dxfText.estimatedWidthMm <= safeRight + 0.0001, true, 'akhir teks harus berada di dalam bidang aman');
  assert.equal(notedDxf.includes(
    `\r\n10\r\n${decimal(dxfText.x)}\r\n20\r\n${decimal(dxfText.y)}\r\n30\r\n0\r\n40\r\n${noteLayout.textHeightMm}\r\n1\r\n${position.line}\r\n`,
  ), true, 'DXF harus menyimpan koordinat kiri/baseline hasil perhitungan');
});

const notedSvg = VectorDesign.toSvg([notedItem]);
assert.match(notedSvg, /<g id="item-notes" fill="#ff0000"/);
assert.equal(count(notedSvg, /<text id="note-/g), noteLayout.lines.length * notedItem.qty);
assert.equal(VectorDesign.normalizeItem({ panjang: 10, lebar: 5, notes: ' Catatan lama ' }, 0).note, 'Catatan lama');

// Caption: catatan tangga memakai setengah bidang bawah yang pasti berada di dalam poligon.
const notedStairPlacement = VectorDesign.layoutDxfItems([{
  jenis: 'tangga', panjang: 200, lebar: 100, qty: 1, jumlah_anak_tangga: 5, arah_tangga: 'kanan', catatan: 'Posisi tangga kanan',
}]).placements[0];
const stairNoteLayout = VectorDesign.itemNoteLayout(notedStairPlacement);
assert.equal(stairNoteLayout.region.x, notedStairPlacement.x + (notedStairPlacement.widthMm / 2));
assert.equal(stairNoteLayout.region.y, notedStairPlacement.y + (notedStairPlacement.heightMm / 2));

// Caption: catatan ekstrem pada kotak kecil boleh diperkecil/dipotong, tetapi tidak boleh overflow.
const extremePlacement = VectorDesign.layoutDxfItems([{
  panjang: 2, lebar: 1, qty: 1, catatan: 'CATATAN SANGAT PANJANG '.repeat(200),
}]).placements[0];
const extremeNoteLayout = VectorDesign.itemNoteLayout(extremePlacement);
assert.ok(extremeNoteLayout);
assert.equal(extremeNoteLayout.blockHeightMm <= extremeNoteLayout.innerHeightMm + 0.0001, true);
assert.equal(extremeNoteLayout.lines.every(line => (
  VectorDesign.estimateNoteTextWidth(line, extremeNoteLayout.textHeightMm) <= extremeNoteLayout.innerWidthMm + 0.0001
)), true);

// Caption: bentuk tangga harus menutup bidang dan tetap tepat pada bounding box.
const stair = { jenis: 'tangga', panjang: 200, lebar: 100, qty: 2, jumlah_anak_tangga: 5, arah_tangga: 'kanan' };
const stairPoints = VectorDesign.staircasePoints(2000, 1000, 5, 'kanan');
assert.equal(Math.min(...stairPoints.map(point => point[0])), 0);
assert.equal(Math.max(...stairPoints.map(point => point[0])), 2000);
assert.equal(Math.min(...stairPoints.map(point => point[1])), 0);
assert.equal(Math.max(...stairPoints.map(point => point[1])), 1000);
assert.equal(VectorDesign.layoutPieces([stair]).pieceCount, 2);
assert.equal(count(VectorDesign.toSvg([stair]), /<path\b/g), 2);
assert.equal(count(VectorDesign.toDxf([stair]), /\r\nPOLYLINE\r\n/g), 1);
assert.equal(count(VectorDesign.toDxf([stair]), /\r\nVERTEX\r\n/g), stairPoints.length);
assert.match(VectorDesign.toDxf([stair]), /\r\n1\r\n2X\r\n/);

// Caption: profil lapangan AB-BC-AT dengan CD opsional menjadi empat titik dan menghitung DA otomatis.
const stairProfileItem = {
  jenis: 'tangga', qty: 1, jumlah_anak_tangga: 5, arah_tangga: 'kanan',
  stair_ab: 300, stair_bc: 120, stair_cd: 320, stair_at: 100,
};
const stairProfile = VectorDesign.stairProfileMetrics(stairProfileItem);
assert.equal(stairProfile.valid, true);
assert.equal(decimal(stairProfile.bcRunCm), '66.3325');
assert.equal(decimal(stairProfile.daCm), '132.1109');
assert.equal(decimal(stairProfile.widthCm), '386.3325');
// Caption: bidang harga berganti menurut sumber bahan, tetapi profil produksinya tidak berubah.
const companyBilling = VectorDesign.stairBillingMetrics(stairProfileItem, 'perusahaan', stairProfile);
assert.equal(companyBilling.mode, 'bounding_box');
assertClose(companyBilling.widthCm, stairProfile.widthCm, 'bahan perusahaan memakai lebar bounding box');
assertClose(companyBilling.heightCm, stairProfile.heightCm, 'bahan perusahaan memakai tinggi bounding box');
const customerBilling = VectorDesign.stairBillingMetrics(stairProfileItem, 'pelanggan', stairProfile);
assert.equal(customerBilling.mode, 'ab_at');
assert.equal(customerBilling.widthCm, 300);
assert.equal(customerBilling.heightCm, 100);
assert.equal(VectorDesign.stairBillingMetrics({ ...stairProfileItem, opsi: 'jasa' }, 'campuran').mode, 'ab_at');
assert.equal(VectorDesign.stairBillingMetrics({ ...stairProfileItem, opsi: 'bahan' }, 'campuran').mode, 'bounding_box');
const billingExample = { jenis: 'tangga', stair_ab: 240, stair_at: 60, stair_bc: 70 };
assertClose(VectorDesign.stairBillingMetrics(billingExample, 'pelanggan').widthCm, 240, 'contoh pelanggan memakai AB');
assertClose(VectorDesign.stairBillingMetrics(billingExample, 'pelanggan').heightCm, 60, 'contoh pelanggan memakai AT');
assertClose(VectorDesign.stairBillingMetrics(billingExample, 'perusahaan').widthCm, 240 + Math.sqrt((70 ** 2) - (60 ** 2)), 'contoh perusahaan memakai garis putus-putus');
const profilePoints = VectorDesign.stairProfilePoints(stairProfileItem);
assertClose(profilePoints[0][0], 863.32495807108, 'koordinat A profil');
assertClose(profilePoints[1][0], 3863.32495807108, 'koordinat B profil');
assert.deepEqual(profilePoints.slice(2), [[3200, 1000], [0, 1000]]);
const normalizedStairProfile = VectorDesign.normalizeItem(stairProfileItem, 0);
assert.equal(normalizedStairProfile.geometryMode, 'profil');
assert.equal(normalizedStairProfile.widthMm, stairProfile.widthCm * 10);
assert.equal(normalizedStairProfile.heightMm, 1000);
assert.equal(count(VectorDesign.toDxf([stairProfileItem]), /\r\nVERTEX\r\n/g), 4);
assert.match(VectorDesign.stairPreviewSvg(stairProfileItem), /stair-measure-ab[^>]*>[\s\S]*?<tspan[^>]*>300 cm/);
assert.match(VectorDesign.stairPreviewSvg(stairProfileItem), /stair-measure-bc[^>]*>[\s\S]*?<tspan[^>]*>120 cm/);
assert.match(VectorDesign.stairPreviewSvg(stairProfileItem), /stair-measure-at[^>]*>[\s\S]*?<tspan[^>]*>100 cm/);

// Caption: tanpa CD, sisi bawah mengikuti AB dan profil menjadi jajar genjang seperti contoh.
const standardStairProfile = { jenis: 'tangga', stair_ab: 300, stair_bc: 120, stair_at: 100 };
const afterAbOnly = VectorDesign.resolveStairProfileDimensions({
  jenis: 'tangga', stair_ab: 300, stair_manual_fields: ['ab'],
});
assert.equal(afterAbOnly.values.cd, 300);
assert.deepEqual(afterAbOnly.autoFields, ['cd']);
const standardMetrics = VectorDesign.stairProfileMetrics(standardStairProfile);
assert.equal(standardMetrics.valid, true);
assert.equal(standardMetrics.cdCm, 300);
assertClose(standardMetrics.dtCm, Math.sqrt((120 ** 2) - (100 ** 2)), 'DT otomatis profil standar');
assertClose(standardMetrics.daCm, 120, 'DA profil standar harus sama dengan BC');
assert.deepEqual(standardMetrics.manualFields, ['ab', 'bc', 'at']);
assert.deepEqual(standardMetrics.autoFields, ['dt', 'cd', 'da', 'dh', 'ch']);
assert.doesNotMatch(VectorDesign.stairPreviewSvg(standardStairProfile), /stair-measure-cd/);
assert.match(VectorDesign.stairPreviewSvg(standardStairProfile), /stair-value-manual[^>]*>300 cm/);
assert.match(VectorDesign.stairPreviewSvg(standardStairProfile), /stair-value-auto[^>]*>66\.3 cm/);
assert.equal(Math.abs(stairProfile.daCm - stairProfile.bcCm) > 0.01, true, 'CD manual boleh membuat DA berbeda dari BC');

// Caption: empat input manual menghitung field kelima dan mempertahankan sumber warna input/otomatis.
const resolvedDt = VectorDesign.resolveStairProfileDimensions({
  ...stairProfileItem,
  stair_manual_fields: ['ab', 'bc', 'cd', 'at'],
});
assert.equal(resolvedDt.valid, true);
assert.deepEqual(resolvedDt.autoFields, ['dt', 'da', 'dh', 'ch']);
assertClose(resolvedDt.values.dt, stairProfile.dtCm, 'DT hasil empat input');
const resolvedCd = VectorDesign.resolveStairProfileDimensions({
  jenis: 'tangga', stair_ab: 300, stair_bc: 120, stair_at: 100, stair_dt: 70,
  stair_manual_fields: ['ab', 'bc', 'at', 'dt'],
});
assert.equal(resolvedCd.valid, true);
assert.deepEqual(resolvedCd.autoFields, ['cd', 'da', 'dh', 'ch']);
assertClose(resolvedCd.values.cd, 303.667504192892, 'CD hasil empat input');

// Caption: DT terakhir menjadi pengendali sudut dan mengubah BC/DA menjadi hasil otomatis abu-abu.
const linkedStair = {
  jenis: 'tangga', arah_tangga: 'kanan',
  stair_ab: 300, stair_at: 100, stair_bc: 120,
  stair_link_ab_cd: true, stair_link_bc_da: true,
  stair_manual_fields: ['ab', 'at', 'bc'],
};
VectorDesign.persistResolvedStairProfile(linkedStair, VectorDesign.resolveStairProfileDimensions(linkedStair));
const editedDt = VectorDesign.applyStairProfileEdit(linkedStair, 'dt', 80);
assert.equal(editedDt.valid, true);
assert.deepEqual(editedDt.manualFields, ['ab', 'at', 'dt']);
assertClose(editedDt.values.bc, Math.hypot(100, 80), 'BC mengikuti DT');
assertClose(editedDt.values.da, Math.hypot(100, 80), 'DA mengikuti DT');
assert.equal(editedDt.values.cd, 300);
const editedBc = VectorDesign.applyStairProfileEdit(linkedStair, 'bc', 130);
assert.deepEqual(editedBc.manualFields, ['ab', 'at', 'bc']);
assertClose(editedBc.values.dt, Math.sqrt((130 ** 2) - (100 ** 2)), 'DT kembali otomatis setelah BC diedit');

// Caption: dua link dapat dibuka sendiri lalu konflik geometrinya melepas pasangan lain otomatis.
VectorDesign.applyStairProfileLink(linkedStair, 'ab_cd', false);
const asymmetricBottom = VectorDesign.applyStairProfileEdit(linkedStair, 'cd', 340);
assert.deepEqual(asymmetricBottom.releasedLinks, ['bc_da']);
assert.deepEqual(asymmetricBottom.links, { abCd: false, bcDa: false });
assert.equal(asymmetricBottom.valid, true);
assert.equal(Math.abs(asymmetricBottom.values.bc - asymmetricBottom.values.da) > 0.01, true);
const separatelyUnlocked = {
  jenis: 'tangga', stair_ab: 300, stair_at: 100, stair_bc: 130,
  stair_link_ab_cd: true, stair_link_bc_da: true, stair_manual_fields: ['ab', 'at', 'bc'],
};
VectorDesign.persistResolvedStairProfile(separatelyUnlocked, VectorDesign.resolveStairProfileDimensions(separatelyUnlocked));
VectorDesign.applyStairProfileLink(separatelyUnlocked, 'bc_da', false);
const asymmetricSides = VectorDesign.applyStairProfileEdit(separatelyUnlocked, 'da', 150);
assert.deepEqual(asymmetricSides.releasedLinks, ['ab_cd']);
assert.equal(asymmetricSides.valid, true);
assert.deepEqual(asymmetricSides.manualFields, ['ab', 'at', 'bc', 'da']);
assertClose(asymmetricSides.values.dt, Math.sqrt((150 ** 2) - (100 ** 2)), 'DA manual menghitung DT');

// Caption: DA mempunyai validasi trigonometri sendiri dan sumber warna manual tampil pada preview.
const invalidDa = {
  ...separatelyUnlocked, stair_da: 80, stair_link_ab_cd: false, stair_link_bc_da: false,
  stair_manual_fields: ['ab', 'at', 'bc', 'da'],
};
assert.equal(VectorDesign.resolveStairProfileDimensions(invalidDa).valid, false);
assert.match(VectorDesign.resolveStairProfileDimensions(invalidDa).errors.join(' '), /DA tidak boleh lebih kecil dari AT/);
assert.match(VectorDesign.stairPreviewSvg(asymmetricSides.values ? separatelyUnlocked : linkedStair), /stair-measure-da[^>]*>[\s\S]*?<tspan/);

// Caption: preview memakai skala X/Y yang sama sehingga rasio visual identik dengan rasio ukuran nyata.
const scaledPreview = VectorDesign.stairPreviewSvg(stairProfileItem);
const cutPathMatch = scaledPreview.match(/class="stair-profile-cut" d="([^"]+)"/);
assert.ok(cutPathMatch);
assert.match(scaledPreview, /class="stair-billing-box"[^>]*stroke="#ef4444"[^>]*stroke-dasharray="6 6"/);
assert.equal(count(scaledPreview, /<line\b/g), 2);
assert.match(scaledPreview, /class="stair-at-guide"[^>]*stroke-width="0\.6"[^>]*stroke-dasharray="4 4"[^>]*opacity="0\.5"/);
assert.match(scaledPreview, /class="stair-ch-guide"[^>]*stroke-width="0\.6"[^>]*stroke-dasharray="4 4"[^>]*opacity="0\.5"/);
assert.doesNotMatch(scaledPreview, />(?:AB|BC|CD|AT|DT|DA|DH|CH)\s/);
assert.match(scaledPreview, /<title>Kebutuhan Bahan 386\.3 cm × 100 cm<\/title>/);
const customerBillingPreview = VectorDesign.stairPreviewSvg(stairProfileItem, { materialSource: 'pelanggan' });
assert.match(customerBillingPreview, /class="stair-billing-box" data-billing-mode="ab_at"/);
assert.match(customerBillingPreview, /<title>Penagihan AB × AT 300 cm × 100 cm<\/title>/);
const renderedPairs = [...cutPathMatch[1].matchAll(/[ML] ([\d.]+) ([\d.]+)/g)].map(match => [Number(match[1]), Number(match[2])]);
const renderedRatio = (Math.max(...renderedPairs.map(point => point[0])) - Math.min(...renderedPairs.map(point => point[0])))
  / (Math.max(...renderedPairs.map(point => point[1])) - Math.min(...renderedPairs.map(point => point[1])));
assertClose(renderedRatio, stairProfile.widthCm / stairProfile.heightCm, 'rasio preview harus sesuai geometri', 0.001);
const bcRotation = scaledPreview.match(/class="stair-measure-label stair-measure-bc"[^>]*transform="rotate\((-?[\d.]+)/);
const customSidePreview = VectorDesign.stairPreviewSvg({ ...stairProfileItem, stair_custom_fields: ['cd', 'da'] });
const daRotation = customSidePreview.match(/class="stair-measure-label stair-measure-da"[^>]*transform="rotate\((-?[\d.]+)/);
assert.ok(bcRotation && Math.abs(Number(bcRotation[1])) > 1, 'angka BC harus mengikuti kemiringan sisi');
assert.ok(daRotation && Math.abs(Number(daRotation[1])) > 1, 'angka DA harus mengikuti kemiringan sisi');

// Caption: angka AT berada di dalam profil dan angka DT dirapatkan ke bawah ruas D-T.
const atGuideX = Number(scaledPreview.match(/class="stair-at-guide" x1="([\d.]+)"/)[1]);
const atLabelX = Number(scaledPreview.match(/class="stair-measure-label stair-measure-at" x="([\d.]+)"/)[1]);
const dtLabelY = Number(scaledPreview.match(/class="stair-measure-label stair-measure-dt"[^>]*y="([\d.]+)"/)[1]);
const renderedBottomY = Math.max(...renderedPairs.map(point => point[1]));
assert.equal(atLabelX > atGuideX, true, 'AT naik kanan harus berada di kanan garis A-T');
assert.equal(dtLabelY > renderedBottomY && dtLabelY - renderedBottomY <= 21, true, 'DT harus rapat di bawah ruas D-T');
const mirroredPreview = VectorDesign.stairPreviewSvg({ ...stairProfileItem, arah_tangga: 'kiri' });
const mirroredAtGuideX = Number(mirroredPreview.match(/class="stair-at-guide" x1="([\d.]+)"/)[1]);
const mirroredAtLabelX = Number(mirroredPreview.match(/class="stair-measure-label stair-measure-at" x="([\d.]+)"/)[1]);
assert.equal(mirroredAtLabelX < mirroredAtGuideX, true, 'AT naik kiri harus tetap berada di dalam profil');

// Caption: mode standar memakai T di dalam bidang dan tidak menampilkan H/T2.
const pointLabels = Object.fromEntries([...scaledPreview.matchAll(/class="stair-point-label stair-point-([abcdht])" x="([\d.]+)" y="([\d.]+)"[^>]*fill="#ef4444">([ABCDHT])<\/text>/g)]
  .map(match => [match[4], [Number(match[2]), Number(match[3])]]));
assert.deepEqual(Object.keys(pointLabels).sort(), ['A', 'B', 'C', 'D', 'T']);
assert.equal(pointLabels.A[0] < renderedPairs[0][0] && pointLabels.A[1] < renderedPairs[0][1], true);
assert.equal(pointLabels.B[0] > renderedPairs[1][0] && pointLabels.B[1] < renderedPairs[1][1], true);
assert.equal(pointLabels.C[0] > renderedPairs[2][0] && pointLabels.C[1] > renderedPairs[2][1], true);
assert.equal(pointLabels.D[0] < renderedPairs[3][0] && pointLabels.D[1] > renderedPairs[3][1], true);
assert.equal(renderedPairs[3][0] - pointLabels.D[0] <= 10, true, 'D harus rapat pada pojok kiri bawah');
assertClose(pointLabels.T[0], atGuideX, 'T harus berada tepat di bawah garis A-T');
assert.equal(pointLabels.T[1] > renderedPairs[3][1], true, 'T harus berada di bawah bidang');
assert.doesNotMatch(scaledPreview, /stair-point-(?:h|t2)/);

// Caption: T2 custom membuat tinggi kanan berbeda dan koordinat internal dipakai bersama preview/DXF.
const unevenStair = {
  jenis: 'tangga', stair_ab: 300, stair_at: 100, stair_bc: 160, stair_ch: 130,
  stair_manual_fields: ['ab', 'at', 'bc', 'ch'], stair_custom_fields: ['ch'],
  stair_link_ab_cd: true, stair_link_bc_da: false,
};
const unevenMetrics = VectorDesign.stairProfileMetrics(unevenStair);
assert.equal(unevenMetrics.valid, true);
assert.equal(unevenMetrics.heightCm, 130);
assertClose(unevenMetrics.namedPointsCm.H[0], unevenMetrics.namedPointsCm.C[0], 'H harus tepat vertikal di atas C');
assert.equal(unevenMetrics.namedPointsCm.H[1], 0);
assert.equal(unevenMetrics.namedPointsCm.C[1], 130);
assert.equal(unevenMetrics.namedPointsCm.D[1], 100);
assertClose(unevenMetrics.cdCm, 300, 'CD otomatis mengikuti AB saat belum custom');
assert.match(VectorDesign.stairPreviewSvg(unevenStair), /stair-measure-ch[^>]*>[\s\S]*?130 cm/);
assert.match(VectorDesign.stairPreviewSvg(unevenStair), /stair-point-t[^>]*>T<\/text>/);
assert.match(VectorDesign.stairPreviewSvg(unevenStair), /stair-point-t2[^>]*>T2<\/text>/);
assert.doesNotMatch(VectorDesign.stairPreviewSvg(unevenStair), /stair-point-(?:h|t1)/);
const unevenCdPreview = VectorDesign.stairPreviewSvg({ ...unevenStair, stair_custom_fields: ['ch', 'cd'] });
const unevenCdRotation = unevenCdPreview.match(/class="stair-measure-label stair-measure-cd"[^>]*transform="rotate\((-?[\d.]+)/);
assert.ok(unevenCdRotation && Math.abs(Number(unevenCdRotation[1])) > 1, 'angka CD harus mengikuti kemiringan sisi bawah');

// Caption: data diagonal lama tetap dihitung, tetapi tidak lagi ditampilkan pada editor/preview.
VectorDesign.persistResolvedStairProfile(unevenStair, VectorDesign.resolveStairProfileDimensions(unevenStair));
VectorDesign.applyStairProfileCustomField(unevenStair, 'dh', true);
const editedDh = VectorDesign.applyStairProfileEdit(unevenStair, 'dh', '340,28');
assert.equal(editedDh.valid, true);
assertClose(editedDh.values.dh, 340.2, 'diagonal lama satu desimal');
assert.equal(editedDh.manualFields.includes('dh'), true);
assert.equal(Math.abs(editedDh.values.cd - 300) > 0.1, true);
assert.doesNotMatch(VectorDesign.stairPreviewSvg(unevenStair), /stair-measure-dh/);
assert.equal(VectorDesign.stairInputValue('12,345'), '12.3');
assert.equal(VectorDesign.stairDisplayValue(66.33249), '66.3');

// Caption: memilih ukuran custom langsung membuka kedua link dan JSON khusus memulihkan seluruh statusnya.
const customUnlocked = {
  jenis: 'tangga', arah_tangga: 'kanan', stair_ab: 300, stair_at: 100, stair_bc: 120,
  stair_manual_fields: ['ab', 'at', 'bc'], stair_custom_fields: [],
  stair_link_ab_cd: true, stair_link_bc_da: true,
};
VectorDesign.persistResolvedStairProfile(customUnlocked, VectorDesign.resolveStairProfileDimensions(customUnlocked));
const afterCustomCd = VectorDesign.applyStairProfileCustomField(customUnlocked, 'cd', true);
assert.deepEqual(afterCustomCd.links, { abCd: false, bcDa: false });
assert.deepEqual(afterCustomCd.customFields, ['cd']);
const freeCd = VectorDesign.applyStairProfileEdit(customUnlocked, 'cd', 340);
assert.equal(freeCd.valid, true);
assert.equal(Math.abs(freeCd.values.bc - freeCd.values.da) > 0.1, true, 'BC dan DA harus bebas saat mode custom aktif');
const stairDetailsJson = VectorDesign.stairDetailsJson([{}, customUnlocked]);
const hydratedItems = [{}, { jenis: 'tangga' }];
VectorDesign.hydrateStairDetails(hydratedItems, stairDetailsJson);
assert.deepEqual(hydratedItems[1].stair_custom_fields, ['cd']);
assert.deepEqual(hydratedItems[1].stair_manual_fields, customUnlocked.stair_manual_fields);
assert.equal(hydratedItems[1].stair_link_ab_cd, false);
assert.equal(hydratedItems[1].stair_link_bc_da, false);
assert.equal(hydratedItems[1].stair_bc, customUnlocked.stair_bc);

// Caption: kasus desain 240/70/399 menghitung sisi kiri 173,7; DA=80 ditolak dan tidak boleh digambar palsu.
const parallelDesign = {
  jenis: 'tangga', stair_ab: 240, stair_bc: 70, stair_cd: 399,
  stair_manual_fields: ['ab', 'bc', 'cd'], stair_custom_fields: ['cd', 'da'],
  stair_link_ab_cd: false, stair_link_bc_da: false,
};
const parallelMetrics = VectorDesign.stairProfileMetrics(parallelDesign);
assert.equal(parallelMetrics.valid, true);
assert.equal(parallelMetrics.atCm, 70);
assert.equal(parallelMetrics.dtCm, 159);
assertClose(parallelMetrics.daCm, Math.hypot(159, 70), 'DA desain trapesium');
assert.deepEqual(parallelMetrics.namedPointsCm.B, parallelMetrics.namedPointsCm.H);
assert.deepEqual(VectorDesign.stairProfilePoints(parallelDesign), [[1590, 0], [3990, 0], [3990, 700], [0, 700]]);
const impossibleParallel = {
  ...parallelDesign, stair_da: 80, stair_manual_fields: ['ab', 'bc', 'cd', 'da'],
};
const impossibleMetrics = VectorDesign.stairProfileMetrics(impossibleParallel);
assert.equal(impossibleMetrics.valid, false);
assert.match(impossibleMetrics.errors.join(' '), /DA harus 173\.7 cm/);
assert.doesNotMatch(VectorDesign.stairPreviewSvg(impossibleParallel), /stair-profile-cut/);
assert.match(VectorDesign.stairPreviewSvg(impossibleParallel), /Panduan titik/);
assert.doesNotMatch(VectorDesign.stairPreviewSvg(impossibleParallel), /Lengkapi ukuran yang masih kosong/);
assert.match(VectorDesign.stairPreviewSvg(impossibleParallel), /stair-point-a/);
assert.match(VectorDesign.stairPreviewSvg(impossibleParallel), /stair-point-b/);
const emptyStairPreview = VectorDesign.stairPreviewSvg({ jenis: 'tangga' });
['a', 'b', 'c', 'd', 't'].forEach(point => assert.match(emptyStairPreview, new RegExp(`stair-point-${point}`)));
assert.doesNotMatch(emptyStairPreview, /stair-point-(?:h|t1|t2)/);
const partialReferencePreview = VectorDesign.stairPreviewSvg({
  jenis: 'tangga', stair_ab: 240, stair_manual_fields: ['ab'], stair_custom_fields: [],
});
assert.match(partialReferencePreview, /stair-measure-ab[^>]*>[\s\S]*?stair-value-manual[^>]*>240 cm/);
const customChReferencePreview = VectorDesign.stairPreviewSvg({
  jenis: 'tangga', stair_ab: 240, stair_ch: 80,
  stair_manual_fields: ['ab', 'ch'], stair_custom_fields: ['ch'],
});
assert.match(customChReferencePreview, /stair-point-t[^>]*>T<\/text>/);
assert.match(customChReferencePreview, /stair-point-t2[^>]*>T2<\/text>/);
assert.doesNotMatch(customChReferencePreview, /stair-point-(?:h|t1)/);

// Caption: arah kiri mencerminkan profil, sedangkan ukuran BC yang lebih pendek dari AT ditolak.
const leftProfilePoints = VectorDesign.stairProfilePoints(stairProfileItem, 'kiri');
assert.equal(leftProfilePoints[0][0], normalizedStairProfile.widthMm - VectorDesign.stairProfilePoints(stairProfileItem)[0][0]);
const invalidStairProfile = { ...stairProfileItem, stair_bc: 80 };
assert.equal(VectorDesign.stairProfileMetrics(invalidStairProfile).valid, false);
assert.equal(VectorDesign.normalizeItems([invalidStairProfile]).length, 0);
assert.throws(() => VectorDesign.toDxf([invalidStairProfile]), /Belum ada ukuran lengkap/);

// Caption: vertex DXF memakai titik geometri yang sama persis dengan preview/profil, hanya ditambah posisi layout.
const exactDxfItem = { ...linkedStair, qty: 1 };
const exactLayout = VectorDesign.layoutDxfItems([exactDxfItem]);
const exactPlacement = exactLayout.placements[0];
const exactExpectedPoints = VectorDesign.placementPoints(exactPlacement);
const exactVertexBlocks = dxfEntityBlocks(VectorDesign.toDxf([exactDxfItem]), 'VERTEX');
assert.equal(exactVertexBlocks.length, exactExpectedPoints.length);
exactVertexBlocks.forEach((block, index) => {
  assertClose(Number(dxfGroupValue(block, 10)), exactExpectedPoints[index][0], `DXF X vertex ${index + 1}`);
  assertClose(Number(dxfGroupValue(block, 20)), exactLayout.heightMm - exactExpectedPoints[index][1], `DXF Y vertex ${index + 1}`);
});

// Caption: qty satu tidak membutuhkan teks jumlah tambahan pada DXF.
const singleDxf = VectorDesign.toDxf([{ panjang: 100, lebar: 50, qty: 1 }]);
assert.equal(count(singleDxf, /\r\nPOLYLINE\r\n/g), 1);
assert.equal(count(singleDxf, /\r\nTEXT\r\n8\r\nJUMLAH\r\n/g), 0);
assert.equal(count(singleDxf, /\r\nTEXT\r\n8\r\nDIMENSI_TEXT_CM\r\n/g), 2);
const singleDxfWithoutDimensions = VectorDesign.toDxf(
  [{ panjang: 100, lebar: 50, qty: 1 }],
  {},
  { includeDimensions: false },
);
assert.doesNotMatch(singleDxfWithoutDimensions, /\r\nTEXT\r\n/);

// Caption: input desimal Indonesia tetap dipahami tanpa mengubah skala.
assert.equal(VectorDesign.normalizeItem({ panjang: '160,5', lebar: '50,25', qty: '2' }, 0).widthMm, 1605);
assert.equal(VectorDesign.normalizeItem({ panjang: 10, lebar: 20 }, 0).qty, 1);
assert.equal(
  VectorDesign.sizeVectorFilename(
    { customerName: 'PT Barokah Madura', documentNumber: 'JO-20260901-002' },
    '',
    'dxf',
  ),
  'ukuran-PT-Barokah-Madura-JO-20260901-002.dxf',
);
assert.throws(() => VectorDesign.layoutPieces([{ panjang: 0, lebar: 10, qty: 1 }]), /Belum ada ukuran lengkap/);

console.log('vector-design: semua pengujian lulus');
