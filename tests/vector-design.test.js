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
assert.deepEqual(VectorDesign.STAIR_DIAGONAL_INPUT_FIELDS, ['ab', 'bc', 'cd', 'da', 'ac', 'bd']);
assert.equal(VectorDesign.stairMeasurementMethod({}), 'dt');
assert.equal(VectorDesign.stairMeasurementMethod({ stair_measurement_method: 'diagonal' }), 'diagonal');

// Caption: tombol Tangga hanya boleh memakai ulang baris bawaan yang benar-benar belum berisi data bisnis.
assert.equal(VectorDesign.isBlankSizeItem({ panjang: '', lebar: '', tebal: '', qty: 1, opsi: 'bahan', harga_m2: '', total: 0 }), true);
assert.equal(VectorDesign.isBlankSizeItem({ jenis: 'tangga', stair_measurement_method: 'dt', qty: 1 }), true);
assert.equal(VectorDesign.isBlankSizeItem({ jenis: 'polygon', polygon_points: [[0, 0], [10, 0], [5, 5]], qty: 1 }), false);
assert.equal(VectorDesign.isBlankSizeItem({ panjang: 10, qty: 1 }), false);
assert.equal(VectorDesign.isBlankSizeItem({ tebal: 2, qty: 1 }), false);
assert.equal(VectorDesign.isBlankSizeItem({ harga_m2: 1000, qty: 1 }), false);
assert.equal(VectorDesign.isBlankSizeItem({ catatan: 'jangan diganti', qty: 1 }), false);
assert.equal(VectorDesign.isBlankSizeItem({ qty: 2 }), false);
assert.equal(VectorDesign.firstBlankSizeItemIndex([{ panjang: 20 }, { qty: 1 }, { panjang: '' }]), 1);
const rowsWithBlankFirst = [{ panjang: '', lebar: '', qty: 1 }];
assert.equal(VectorDesign.placeSizeItemAtFirstBlank(rowsWithBlankFirst, { jenis: 'tangga' }), 0);
assert.deepEqual(rowsWithBlankFirst, [{ jenis: 'tangga' }]);
const rowsWithoutBlank = [{ panjang: 20, lebar: 10, qty: 1 }];
assert.equal(VectorDesign.placeSizeItemAtFirstBlank(rowsWithoutBlank, { jenis: 'tangga' }), 1);
assert.deepEqual(rowsWithoutBlank, [{ panjang: 20, lebar: 10, qty: 1 }, { jenis: 'tangga' }]);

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

// Caption: empat sisi dan dua diagonal merekonstruksi profil tanpa mengukur AT maupun DT di lapangan.
const diagonalStair = {
  jenis: 'tangga', arah_tangga: 'kanan', stair_measurement_method: 'diagonal',
  stair_ab: 300, stair_bc: 120, stair_cd: 300, stair_da: 120,
  stair_ac: 254.2, stair_bd: 379.7,
};
const diagonalMetrics = VectorDesign.stairProfileMetrics(diagonalStair);
assert.equal(diagonalMetrics.valid, true);
assert.equal(diagonalMetrics.measurementMethod, 'diagonal');
assert.deepEqual(diagonalMetrics.manualFields, ['ab', 'bc', 'cd', 'da', 'ac', 'bd']);
assertClose(diagonalMetrics.dtCm, 66.28681666666667, 'DT hasil diagonal BD');
assertClose(diagonalMetrics.atCm, 100.0302850950637, 'AT hasil diagonal BD');
assert.equal(Math.abs(diagonalMetrics.closure.expectedCd - 300) < diagonalMetrics.closure.toleranceCm, true);
assert.equal(VectorDesign.stairProfilePoints(diagonalStair).length, 4);
assert.equal(count(VectorDesign.toDxf([diagonalStair]), /\r\nVERTEX\r\n/g), 4);
const diagonalPreview = VectorDesign.stairPreviewSvg(diagonalStair);
assert.equal(count(diagonalPreview, /class="stair-diagonal-guide/g), 2);
assert.match(diagonalPreview, /stair-measure-ac[^>]*>[\s\S]*?254\.2 cm/);
assert.match(diagonalPreview, /stair-measure-bd[^>]*>[\s\S]*?379\.7 cm/);
assert.doesNotMatch(diagonalPreview, /stair-measure-(?:at|dt)/);

// Caption: tepat dua angka sudah mengubah panduan menjadi preview sementara dengan rasio ukuran nyata.
const twoInputDiagonal = {
  jenis: 'tangga', arah_tangga: 'kiri', stair_measurement_method: 'diagonal',
  stair_ab: 97, stair_da: 67,
};
const twoInputDiagonalPoints = VectorDesign.stairPartialPreviewPoints(twoInputDiagonal);
assert.ok(twoInputDiagonalPoints);
const previewDistance = (first, second) => Math.hypot(first[0] - second[0], first[1] - second[1]);
assertClose(
  previewDistance(twoInputDiagonalPoints.A, twoInputDiagonalPoints.B) / previewDistance(twoInputDiagonalPoints.D, twoInputDiagonalPoints.A),
  97 / 67,
  'rasio AB/DA preview dua input',
);
const twoInputDiagonalSvg = VectorDesign.stairPreviewSvg(twoInputDiagonal);
assert.match(twoInputDiagonalSvg, /Preview skala sementara/);
assert.match(twoInputDiagonalSvg, /data-preview-scale="partial"/);
assert.match(twoInputDiagonalSvg, /stair-measure-ab[^>]*>[\s\S]*?97 cm/);
assert.match(twoInputDiagonalSvg, /stair-measure-da[^>]*>[\s\S]*?67 cm/);
const referencedPartial = { ...twoInputDiagonal, stair_bd: 140.5 };
const referencedPartialPoints = VectorDesign.stairPartialPreviewPoints(referencedPartial);
assertClose(
  previewDistance(referencedPartialPoints.B, referencedPartialPoints.D) / previewDistance(referencedPartialPoints.D, referencedPartialPoints.A),
  140.5 / 67,
  'rasio BD/DA dari contoh gambar',
);

// Caption: dua input metode siku juga langsung memakai skala seragam AB terhadap AT.
const twoInputDt = {
  jenis: 'tangga', stair_ab: 200, stair_at: 50,
  stair_manual_fields: ['ab', 'at'], stair_custom_fields: [],
  stair_link_ab_cd: true, stair_link_bc_da: true,
};
const twoInputDtPoints = VectorDesign.stairPartialPreviewPoints(twoInputDt);
assert.ok(twoInputDtPoints);
assertClose(
  previewDistance(twoInputDtPoints.A, twoInputDtPoints.B) / previewDistance(twoInputDtPoints.A, twoInputDtPoints.T),
  4,
  'rasio AB/AT preview dua input',
);
assert.match(VectorDesign.stairPreviewSvg(twoInputDt), /data-preview-scale="partial"/);
const oneInputPreview = VectorDesign.stairPreviewSvg({ jenis: 'tangga', stair_ab: 200, stair_manual_fields: ['ab'] });
assert.match(oneInputPreview, /data-preview-scale="guide"/);
assert.doesNotMatch(oneInputPreview, /Preview skala sementara/);

// Caption: CD mengaudit penutupan, sedangkan segitiga mustahil harus berhenti sebelum membuat DXF.
const diagonalNotClosed = { ...diagonalStair, stair_cd: 310 };
assert.equal(VectorDesign.stairProfileMetrics(diagonalNotClosed).valid, false);
assert.match(VectorDesign.stairProfileMetrics(diagonalNotClosed).errors.join(' '), /Bidang tidak menutup/);
assert.equal(VectorDesign.normalizeItems([diagonalNotClosed]).length, 0);
const diagonalBadTriangle = { ...diagonalStair, stair_ac: 500 };
assert.equal(VectorDesign.stairProfileMetrics(diagonalBadTriangle).valid, false);
assert.match(VectorDesign.stairProfileMetrics(diagonalBadTriangle).errors.join(' '), /tidak dapat membentuk segitiga/);

// Caption: tombol metode dapat mengonversi profil valid dua arah tanpa mengubah titik potongnya.
const switchableStair = {
  jenis: 'tangga', stair_ab: 300, stair_bc: 120, stair_at: 100,
  stair_manual_fields: ['ab', 'bc', 'at'], stair_custom_fields: [],
  stair_link_ab_cd: true, stair_link_bc_da: true,
};
const beforeSwitchPoints = VectorDesign.stairProfilePoints(switchableStair);
const switchedToDiagonal = VectorDesign.applyStairMeasurementMethod(switchableStair, 'diagonal');
assert.equal(switchedToDiagonal.valid, true);
assert.equal(switchableStair.stair_measurement_method, 'diagonal');
assert.deepEqual(switchedToDiagonal.manualFields, ['ab', 'bc', 'cd', 'da', 'ac', 'bd']);
VectorDesign.stairProfilePoints(switchableStair).forEach((point, index) => point.forEach((value, axis) => {
  assert.equal(Math.abs(value - beforeSwitchPoints[index][axis]) < 0.001, true, 'konversi diagonal tidak boleh menggeser titik produksi secara berarti');
}));
const switchedBackToDt = VectorDesign.applyStairMeasurementMethod(switchableStair, 'dt');
assert.equal(switchedBackToDt.valid, true);
assert.equal(switchableStair.stair_measurement_method, 'dt');
VectorDesign.stairProfilePoints(switchableStair).forEach((point, index) => point.forEach((value, axis) => {
  assert.equal(Math.abs(value - beforeSwitchPoints[index][axis]) < 0.001, true, 'konversi kembali ke DT tidak boleh menggeser titik produksi secara berarti');
}));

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
assert.equal(VectorDesign.stairInputValue('12,345'), '12,3');
assert.equal(VectorDesign.stairInputValue('252,'), '252,');
assert.equal(VectorDesign.stairInputValue('252.34'), '252.3');
assert.equal(VectorDesign.stairInputDisplayValue(252.3), '252,3');
assert.equal(VectorDesign.stairDisplayValue(66.33249), '66.3');

// Caption: riwayat Polygon memulihkan seluruh item dan membuang cabang Redo setelah koreksi baru.
const historyItem = {
  jenis:'polygon',
  polygon_points:[[0,0],[100,0],[100,50],[0,50]],
  polygon_side_lengths:[100,50,100,50],
  polygon_distance_constraints:[{from:0,to:2,length:111.8}],
};
const polygonHistory = VectorDesign.createPolygonHistory(2);
const firstHistorySnapshot = VectorDesign.polygonHistorySnapshot(historyItem);
historyItem.polygon_points[1][0] = 120;
historyItem.polygon_side_lengths[0] = 120;
assert.equal(VectorDesign.recordPolygonHistory(polygonHistory, firstHistorySnapshot, historyItem), true);
const secondHistorySnapshot = VectorDesign.polygonHistorySnapshot(historyItem);
historyItem.polygon_distance_constraints[0].length = 130;
VectorDesign.recordPolygonHistory(polygonHistory, secondHistorySnapshot, historyItem);
const undoHistory = VectorDesign.stepPolygonHistory(polygonHistory, historyItem, 'undo');
assert.equal(undoHistory.changed, true);
assert.equal(undoHistory.item.polygon_distance_constraints[0].length, 111.8);
const undoHistoryAgain = VectorDesign.stepPolygonHistory(polygonHistory, undoHistory.item, 'undo');
assert.deepEqual(undoHistoryAgain.item.polygon_points, [[0,0],[100,0],[100,50],[0,50]]);
const redoHistory = VectorDesign.stepPolygonHistory(polygonHistory, undoHistoryAgain.item, 'redo');
assert.equal(redoHistory.item.polygon_points[1][0], 120);
const branchSnapshot = VectorDesign.polygonHistorySnapshot(redoHistory.item);
redoHistory.item.polygon_points[2][1] = 60;
VectorDesign.recordPolygonHistory(polygonHistory, branchSnapshot, redoHistory.item);
assert.equal(polygonHistory.redo.length, 0, 'perubahan baru setelah Undo wajib membuang cabang Redo');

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
const diagonalDetailsJson = VectorDesign.stairDetailsJson([diagonalStair]);
const hydratedDiagonalItems = [{ jenis: 'tangga' }];
VectorDesign.hydrateStairDetails(hydratedDiagonalItems, diagonalDetailsJson);
assert.equal(JSON.parse(diagonalDetailsJson).version, 2);
assert.equal(hydratedDiagonalItems[0].stair_measurement_method, 'diagonal');
assert.equal(hydratedDiagonalItems[0].stair_ac, 254.2);
assert.equal(hydratedDiagonalItems[0].stair_bd, 379.7);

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
const editableDtPreview = VectorDesign.stairPreviewSvg(
  { jenis:'tangga', stair_measurement_method:'dt' },
  { editable:true, inputHandler:'editStairDetailDraft' },
);
assert.equal(count(editableDtPreview, /class="stair-inline-control/g), 4);
assert.match(editableDtPreview, /onchange="editStairDetailDraft\('ab',this\.value\)"/);
const editableDiagonalPreview = VectorDesign.stairPreviewSvg(
  { jenis:'tangga', stair_measurement_method:'diagonal' },
  { editable:true, inputHandler:'editStairDetailDraft' },
);
assert.equal(count(editableDiagonalPreview, /class="stair-inline-control/g), 6);
assert.equal(count(editableDiagonalPreview, /height="20"/g), 6, 'outline enam input diagonal dibuat satu baris ringkas');
['bc', 'da', 'ac', 'bd'].forEach(field => {
  assert.match(
    editableDiagonalPreview,
    new RegExp(`data-stair-inline-holder="${field}"[^>]+transform="rotate\\((?!0 )`),
    `input ${field.toUpperCase()} harus sejajar dengan garis miringnya`,
  );
});
const diagonalControlX = field => Number(editableDiagonalPreview.match(new RegExp(`data-stair-inline-holder="${field}" x="([^"]+)"`))?.[1]);
assert.ok(Math.abs(diagonalControlX('ac') - diagonalControlX('bd')) >= 68, 'input AC dan BD bergeser agar tidak bertumpuk');
const editableValidDiagonalPreview = VectorDesign.stairPreviewSvg(
  diagonalStair,
  { editable:true, inputHandler:'editStairDetailDraft' },
);
assert.equal(count(editableValidDiagonalPreview, /height="20"/g), 6, 'profil diagonal valid tetap memakai kontrol ringkas');
['bc', 'da', 'ac', 'bd'].forEach(field => {
  assert.match(editableValidDiagonalPreview, new RegExp(`data-stair-inline-holder="${field}"[^>]+transform="rotate\\((?!0 )`));
});
const validDiagonalControlX = field => Number(editableValidDiagonalPreview.match(new RegExp(`data-stair-inline-holder="${field}" x="([^"]+)"`))?.[1]);
assert.ok(Math.abs(validDiagonalControlX('ac') - validDiagonalControlX('bd')) >= 68, 'AC dan BD profil valid juga tidak bertumpuk');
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

// Caption: Polygon dimulai dari tiga titik, dapat ditambah/dihapus, dan tetap memakai koordinat sentimeter nyata.
const polygonItem = { jenis: 'polygon', polygon_points: VectorDesign.defaultPolygonPoints(), qty: 2 };
assert.equal(VectorDesign.itemType(polygonItem), 'polygon');
assert.equal(VectorDesign.POLYGON_MIN_POINTS, 3);
const polygonProfile = VectorDesign.polygonMetrics(polygonItem);
assert.equal(polygonProfile.valid, true);
assert.equal(polygonProfile.rawPointsCm.length, 3);
assertClose(polygonProfile.widthCm, 120, 'lebar bounding box Polygon');
assertClose(polygonProfile.heightCm, 90, 'tinggi bounding box Polygon');
assertClose(polygonProfile.areaCm2, 5400, 'luas segitiga awal Polygon');

// Caption: sketsa foto belum dapat ditagih sampai semua rusuk dan diagonal lapangan terukur.
const photoPolygonDraft = {
  jenis: 'polygon',
  polygon_measurement_mode: 'photo-diagonal',
  polygon_points: [[0,0],[100,0],[100,50],[0,50]],
  polygon_side_lengths: [null,null,null,null],
  polygon_distance_constraints: [],
};
assert.deepEqual(VectorDesign.polygonMeasurementProgress(photoPolygonDraft), {
  required: true,
  calibrated: false,
  complete: false,
  pointCount: 4,
  lockedSideCount: 0,
  missingSideCount: 4,
  lockedDiagonalCount: 0,
  requiredDiagonalCount: 1,
  missingDiagonalCount: 1,
});
photoPolygonDraft.polygon_side_lengths = [100,50,100,50];
photoPolygonDraft.polygon_distance_constraints = [{ from:0, to:2, length:Math.hypot(100,50) }];
assert.equal(VectorDesign.polygonMeasurementProgress(photoPolygonDraft).complete, true);
assert.equal(VectorDesign.polygonMeasurementProgress(photoPolygonDraft).calibrated, true);
assert.equal(VectorDesign.polygonMeasurementProgress(polygonItem).complete, true, 'Polygon manual tidak dipaksa memakai alur foto');

// Caption: ukuran pertama menskalakan mal foto satu kali; setiap ukuran berikutnya mengoreksi bentuk dengan kunci lama tetap aktif.
const stablePhotoOutline = {
  jenis: 'polygon',
  polygon_measurement_mode: 'photo-diagonal',
  polygon_points: [[0,0],[100,5],[98,70],[0,60]],
  polygon_side_lengths: [null,null,null,null],
  polygon_distance_constraints: [],
  polygon_photo_reference_points: [[.14,.12],[.84,.16],[.82,.86],[.12,.82]],
  perspective_reference_url: '/designs/mal-foto.jpg',
};
const stablePhotoBefore = VectorDesign.polygonRawPoints(stablePhotoOutline);
const stablePhotoFirst = VectorDesign.applyPolygonSideLength(stablePhotoOutline, 0, 200);
assert.equal(stablePhotoFirst.photoScaleApplied, true);
assert.equal(stablePhotoOutline.polygon_photo_scale_calibrated, true);
assertClose(stablePhotoFirst.sideLengthsCm[0], 200, 'ukuran pertama menjadi skala mal foto');
stablePhotoFirst.sideLengthsCm.forEach((length, index) => {
  const beforeLength = Math.hypot(
    stablePhotoBefore[(index + 1) % stablePhotoBefore.length][0] - stablePhotoBefore[index][0],
    stablePhotoBefore[(index + 1) % stablePhotoBefore.length][1] - stablePhotoBefore[index][1],
  );
  assertClose(length / beforeLength, stablePhotoOutline.polygon_photo_calibration.scale, `skala proporsional sisi ${index}`);
});
const stablePhotoAfterFirst = VectorDesign.polygonRawPoints(stablePhotoOutline);
const stablePhotoReference = stablePhotoOutline.polygon_photo_reference_points.map(point => [...point]);
const stablePhotoSecond = VectorDesign.applyPolygonSideLength(stablePhotoOutline, 1, 123);
assert.equal(stablePhotoSecond.photoScaleApplied, false);
assert.notDeepEqual(VectorDesign.polygonRawPoints(stablePhotoOutline), stablePhotoAfterFirst, 'ukuran sisi kedua wajib mengoreksi outline foto');
assertClose(stablePhotoSecond.sideLengthsCm[0], 200, 'koreksi kedua mempertahankan sisi pertama');
assertClose(stablePhotoSecond.sideLengthsCm[1], 123, 'koreksi kedua mencapai ukuran sisi baru');
assert.deepEqual(stablePhotoOutline.polygon_photo_reference_points, stablePhotoReference, 'titik tekstur sumber tidak ikut berubah bersama geometri');
assert.equal(VectorDesign.polygonSideConstraints(stablePhotoOutline)[1], 123);
const stablePhotoAfterSecond = VectorDesign.polygonRawPoints(stablePhotoOutline);
const stablePhotoDiagonal = VectorDesign.applyPolygonDistanceConstraint(stablePhotoOutline, 0, 2, 275);
assert.equal(stablePhotoDiagonal.photoScaleApplied, false);
assert.notDeepEqual(VectorDesign.polygonRawPoints(stablePhotoOutline), stablePhotoAfterSecond, 'ukuran diagonal wajib mengoreksi sudut outline foto');
assertClose(stablePhotoDiagonal.sideLengthsCm[0], 200, 'diagonal mempertahankan sisi pertama');
assertClose(stablePhotoDiagonal.sideLengthsCm[1], 123, 'diagonal mempertahankan sisi kedua');
assertClose(Math.hypot(stablePhotoDiagonal.rawPointsCm[2][0], stablePhotoDiagonal.rawPointsCm[2][1]), 275, 'diagonal mencapai ukuran lapangan');
assert.equal(stablePhotoDiagonal.valid, true, 'semua ukuran lapangan yang konsisten menghasilkan polygon valid');
const warpedPhotoOptions = { editable:true, inputHandler:'editSide', selectedSide:1 };
const warpedPhotoPreview = VectorDesign.polygonPreviewSvg(stablePhotoOutline, warpedPhotoOptions);
assert.match(warpedPhotoPreview, /role="group" aria-label="Editor Polygon 4 titik dengan foto referensi"/, 'kontrol keyboard tidak boleh disembunyikan oleh role img');
assert.match(warpedPhotoPreview, /value="123"/);
assert.match(warpedPhotoPreview, /class="polygon-photo-reference\s/);
assert.match(warpedPhotoPreview, /polygon-photo-projective/);
assert.match(warpedPhotoPreview, /polygon-photo-reference-full/);
assert.match(warpedPhotoPreview, /data-photo-coverage="full"/);
assert.match(warpedPhotoPreview, /data-reference-role="adjusted-photo"/);
assert.match(warpedPhotoPreview, /class="polygon-photo-projective-image"/);
assert.match(warpedPhotoPreview, /transform:matrix3d\(/);
assert.doesNotMatch(warpedPhotoPreview, /clip-path:polygon\(/, 'foto empat titik tidak boleh dipotong pada garis Polygon');
assert.match(warpedPhotoPreview, /class="polygon-reference-label"/);
assert.match(warpedPhotoPreview, /class="polygon-reference-label-backdrop"/);
assert.match(warpedPhotoPreview, /class="polygon-reference-title is-photo-reference"[^>]*>REFERENSI<\/text>/);
assert.ok(
  warpedPhotoPreview.indexOf('polygon-photo-reference polygon-photo-reference-full')
    < warpedPhotoPreview.indexOf('polygon-reference-title is-photo-reference'),
  'watermark referensi wajib dilukis di atas foto',
);
assert.ok(
  warpedPhotoPreview.indexOf('polygon-reference-title is-photo-reference')
    < warpedPhotoPreview.indexOf('polygon-cut-path'),
  'garis produksi wajib tetap berada di atas watermark referensi',
);
assert.match(warpedPhotoPreview, /oninput="this\.value=VectorDesign\.stairInputValue\(this\.value\)"/, 'ketikan hanya dinormalisasi sebelum Enter');
assert.doesNotMatch(warpedPhotoPreview, /previewSide|onchange=/, 'ketikan belum boleh mengubah geometri');
assert.match(warpedPhotoPreview, /onkeydown="if\(event\.key==='Enter'\)\{event\.preventDefault\(\);editSide\(1,this\.value\)\}"/, 'Enter menerapkan panjang sisi');

// Caption: matriks yang tertanam pada markup browser wajib memetakan keempat sudut foto tepat ke titik polygon aktif.
const embeddedMatrixMatch = warpedPhotoPreview.match(/transform:matrix3d\(([^)]+)\)/);
assert.ok(embeddedMatrixMatch, 'markup foto harus memiliki matriks perspektif');
const embeddedMatrix = embeddedMatrixMatch[1].split(',').map(Number);
assert.equal(embeddedMatrix.length, 16);
const warpedPhotoLayout = VectorDesign.polygonPreviewLayout(stablePhotoOutline, warpedPhotoOptions);
assert.equal(warpedPhotoLayout.photoScreenCorners.length, 4);
assert.ok(warpedPhotoLayout.photoScreenCorners.every(point => (
  point[0] >= 0 && point[0] <= warpedPhotoLayout.viewWidth
  && point[1] >= 0 && point[1] <= warpedPhotoLayout.viewHeight
)), 'keempat sudut foto penuh wajib mendapat ruang di kanvas preview');
const photoXs = warpedPhotoLayout.photoScreenCorners.map(point => point[0]);
const photoYs = warpedPhotoLayout.photoScreenCorners.map(point => point[1]);
const polygonXs = warpedPhotoLayout.screenPoints.map(point => point[0]);
const polygonYs = warpedPhotoLayout.screenPoints.map(point => point[1]);
assert.ok(Math.min(...photoXs) < Math.min(...polygonXs) && Math.max(...photoXs) > Math.max(...polygonXs), 'sisa foto kiri dan kanan garis Polygon wajib terlihat');
assert.ok(Math.min(...photoYs) < Math.min(...polygonYs) && Math.max(...photoYs) > Math.max(...polygonYs), 'sisa foto atas dan bawah garis Polygon wajib terlihat');
const warpedPhotoWideLayout = VectorDesign.polygonPreviewLayout(stablePhotoOutline, { ...warpedPhotoOptions, layout:'wide' });
assert.ok(warpedPhotoWideLayout.photoScreenCorners.every(point => (
  point[0] >= 0 && point[0] <= warpedPhotoWideLayout.viewWidth
  && point[1] >= 0 && point[1] <= warpedPhotoWideLayout.viewHeight
)), 'foto penuh juga wajib muat pada editor desktop lebar');
stablePhotoOutline.polygon_photo_reference_points.forEach((point,index)=>{
  const x=point[0]*1024;
  const y=point[1]*1024;
  const denominator=(embeddedMatrix[3]*x)+(embeddedMatrix[7]*y)+embeddedMatrix[15];
  const mappedX=((embeddedMatrix[0]*x)+(embeddedMatrix[4]*y)+embeddedMatrix[12])/denominator;
  const mappedY=((embeddedMatrix[1]*x)+(embeddedMatrix[5]*y)+embeddedMatrix[13])/denominator;
  assertClose(mappedX,warpedPhotoLayout.screenPoints[index][0],`markup perspektif x titik ${index}`);
  assertClose(mappedY,warpedPhotoLayout.screenPoints[index][1],`markup perspektif y titik ${index}`);
});
const stablePhotoBeforeCorrection = VectorDesign.polygonRawPoints(stablePhotoOutline);
const stablePhotoCorrection = VectorDesign.applyPolygonSideLength(stablePhotoOutline,0,205);
assert.notDeepEqual(VectorDesign.polygonRawPoints(stablePhotoOutline),stablePhotoBeforeCorrection,'koreksi ukuran terkunci wajib mengubah titik lagi');
assertClose(stablePhotoCorrection.sideLengthsCm[0],205,'koreksi sisi lama memakai angka terbaru');
assertClose(stablePhotoCorrection.sideLengthsCm[1],123,'koreksi sisi lama mempertahankan sisi lain');
assertClose(Math.hypot(stablePhotoCorrection.rawPointsCm[2][0],stablePhotoCorrection.rawPointsCm[2][1]),275,'koreksi sisi lama mempertahankan diagonal');

// Caption: ukuran yang mustahil ditolak utuh agar bentuk dan seluruh angka valid sebelumnya tidak rusak.
const stablePhotoBeforeImpossible = VectorDesign.polygonRawPoints(stablePhotoOutline);
const stableConstraintsBeforeImpossible = VectorDesign.polygonDistanceConstraints(stablePhotoOutline);
const stablePhotoImpossible = VectorDesign.applyPolygonDistanceConstraint(stablePhotoOutline,0,2,400);
assert.match(stablePhotoImpossible.constraintError,/tidak dapat dikunci/);
assert.deepEqual(VectorDesign.polygonRawPoints(stablePhotoOutline),stablePhotoBeforeImpossible);
assert.deepEqual(VectorDesign.polygonDistanceConstraints(stablePhotoOutline),stableConstraintsBeforeImpossible);
const affineSource = [[.1,.2],[.8,.15],[.7,.9]];
const affineDestination = [[20,30],[210,18],[188,260]];
const affine = VectorDesign.polygonTriangleAffineMatrix(affineSource, affineDestination);
affineSource.forEach((point,index)=>{
  assertClose((affine[0]*point[0])+(affine[2]*point[1])+affine[4],affineDestination[index][0],`warp x titik ${index}`);
  assertClose((affine[1]*point[0])+(affine[3]*point[1])+affine[5],affineDestination[index][1],`warp y titik ${index}`);
});
const projectiveSource = [[120,40],[760,55],[900,960],[250,980]];
const projectiveDestination = [[80,30],[330,45],[360,510],[95,490]];
const projective = VectorDesign.polygonProjectiveMatrix(projectiveSource,projectiveDestination);
projectiveSource.forEach((point,index)=>{
  const mapped=VectorDesign.polygonMapProjectivePoint(projective,point);
  assertClose(mapped[0],projectiveDestination[index][0],`homografi x titik ${index}`);
  assertClose(mapped[1],projectiveDestination[index][1],`homografi y titik ${index}`);
});
const projectiveExtraSource = [520,430];
const projectiveExtraDestination = VectorDesign.polygonMapProjectivePoint(projective, projectiveExtraSource);
const fittedProjective = VectorDesign.polygonProjectiveFitMatrix(
  [...projectiveSource, projectiveExtraSource],
  [...projectiveDestination, projectiveExtraDestination],
);
[...projectiveSource, projectiveExtraSource].forEach((point,index)=>{
  const mapped=VectorDesign.polygonMapProjectivePoint(fittedProjective,point);
  const target=[...projectiveDestination,projectiveExtraDestination][index];
  assertClose(mapped[0],target[0],`homografi umum x titik ${index}`);
  assertClose(mapped[1],target[1],`homografi umum y titik ${index}`);
});
const multiPointPhotoPreview = VectorDesign.polygonPreviewSvg({
  jenis:'polygon',polygon_measurement_mode:'photo-diagonal',perspective_reference_url:'/designs/mal-lima-titik.jpg',
  polygon_points:[[0,0],[80,0],[100,50],[50,100],[0,50]],polygon_side_lengths:[null,null,null,null,null],polygon_distance_constraints:[],
  polygon_photo_reference_points:[[.1,.1],[.75,.08],[.92,.5],[.5,.92],[.08,.5]],
});
assert.match(multiPointPhotoPreview,/role="img" aria-label="Polygon 5 titik dengan foto referensi"/);
assert.match(multiPointPhotoPreview,/class="polygon-photo-reference-piece"/,'lebih dari empat titik memakai fallback triangulasi');
assert.match(multiPointPhotoPreview,/polygon-photo-reference-mesh/);
assert.match(multiPointPhotoPreview,/data-photo-coverage="full"/);
assert.doesNotMatch(multiPointPhotoPreview,/polygon-photo-reference-outline/,'mesh foto tidak boleh dicrop pada outline Polygon');
assert.ok(count(multiPointPhotoPreview,/class="polygon-photo-reference-piece"/g) > 5, 'mesh wajib menutup area luar Polygon, bukan hanya bidang potong');
const fullPhotoTriangles = VectorDesign.polygonDelaunayTriangles([
  [0,0],[1024,0],[1024,1024],[0,1024],
  [102,102],[768,82],[942,512],[512,942],[82,512],
]);
const coveredPhotoNodes = new Set(fullPhotoTriangles.flat());
[0,1,2,3].forEach(index => assert.equal(coveredPhotoNodes.has(index), true, `sudut foto ${index} wajib masuk mesh`));

// Caption: kalibrasi hanya dapat diulang setelah seluruh ukuran dilepas secara eksplisit.
VectorDesign.removePolygonDistanceConstraint(stablePhotoOutline,0,2);
VectorDesign.removePolygonDistanceConstraint(stablePhotoOutline,1,2);
VectorDesign.removePolygonDistanceConstraint(stablePhotoOutline,0,1);
assert.equal(stablePhotoOutline.polygon_photo_scale_calibrated,undefined);
const stablePhotoRecalibrated = VectorDesign.applyPolygonSideLength(stablePhotoOutline,0,210);
assert.equal(stablePhotoRecalibrated.photoScaleApplied,true);

// Caption: diagonal juga dapat menjadi angka pertama tanpa mengubah proporsi sketsa foto.
const diagonalFirstPhoto = {
  jenis:'polygon',
  polygon_measurement_mode:'photo-diagonal',
  polygon_points:[[0,0],[80,0],[80,40],[0,40]],
  polygon_side_lengths:[null,null,null,null],
  polygon_distance_constraints:[],
};
const diagonalFirstRatio = Math.hypot(80,40);
const diagonalFirstTarget = 134.1;
const diagonalFirstScale = diagonalFirstTarget / diagonalFirstRatio;
const diagonalFirstResult = VectorDesign.applyPolygonDistanceConstraint(diagonalFirstPhoto,0,2,diagonalFirstTarget);
assert.equal(diagonalFirstResult.photoScaleApplied,true);
assertClose(diagonalFirstResult.widthCm,80*diagonalFirstScale,'diagonal pertama menskalakan lebar');
assertClose(diagonalFirstResult.heightCm,40*diagonalFirstScale,'diagonal pertama menskalakan tinggi');

const addedPolygon = VectorDesign.addPolygonPoint(polygonItem);
assert.equal(addedPolygon.rawPointsCm.length, 4);
assert.equal(Number.isInteger(addedPolygon.insertedIndex), true);
const reducedPolygon = VectorDesign.removePolygonPoint(polygonItem, addedPolygon.insertedIndex);
assert.equal(reducedPolygon.rawPointsCm.length, 3);
VectorDesign.removePolygonPoint(polygonItem, 0);
assert.equal(VectorDesign.polygonRawPoints(polygonItem).length, 3, 'titik tidak boleh kurang dari tiga');
for (let index = 0; index < 30; index += 1) VectorDesign.addPolygonPoint(polygonItem);
assert.equal(VectorDesign.polygonRawPoints(polygonItem).length, VectorDesign.POLYGON_MAX_POINTS, 'jumlah titik dibatasi agar editor tetap ringan');

// Caption: panjang sisi yang pernah diketik tetap terkunci saat titik ditarik; hanya sisi bebas yang berubah.
const sideEditedPolygon = { jenis: 'polygon', polygon_points: [[0, 0], [100, 0], [50, 80]], qty: 1 };
VectorDesign.applyPolygonSideLength(sideEditedPolygon, 0, '150');
assertClose(VectorDesign.polygonMetrics(sideEditedPolygon).sideLengthsCm[0], 150, 'input sisi AB');
assert.deepEqual(VectorDesign.polygonRawPoints(sideEditedPolygon)[1], [150, 0]);
assert.deepEqual(VectorDesign.polygonSideConstraints(sideEditedPolygon), [150, 0, 0]);
const oldAdjacentLength = VectorDesign.polygonMetrics(sideEditedPolygon).sideLengthsCm[1];
VectorDesign.applyPolygonPoint(sideEditedPolygon, 1, 140, 20);
assertClose(VectorDesign.polygonMetrics(sideEditedPolygon).sideLengthsCm[0], 150, 'drag mempertahankan sisi AB terkunci', 0.02);
assert.notEqual(VectorDesign.polygonMetrics(sideEditedPolygon).sideLengthsCm[1], oldAdjacentLength);
assert.deepEqual(VectorDesign.polygonSideConstraints(sideEditedPolygon), [150, 0, 0], 'drag tidak boleh melepas kunci sisi');

// Caption: dua titik non-berurutan dapat dikunci sebagai diagonal dan tetap sama saat salah satunya digeser.
const distanceLockedPolygon = { jenis:'polygon', polygon_points:[[0,0],[100,0],[100,100],[0,100]], polygon_side_lengths:[] };
VectorDesign.applyPolygonDistanceConstraint(distanceLockedPolygon, 0, 2, 150);
let distanceLockedMetrics = VectorDesign.polygonMetrics(distanceLockedPolygon);
assert.deepEqual(distanceLockedMetrics.distanceConstraintsCm, [{ from:0, to:2, length:150 }]);
assertClose(Math.hypot(
  distanceLockedMetrics.rawPointsCm[2][0] - distanceLockedMetrics.rawPointsCm[0][0],
  distanceLockedMetrics.rawPointsCm[2][1] - distanceLockedMetrics.rawPointsCm[0][1],
), 150, 'input diagonal AC', 0.02);
VectorDesign.applyPolygonPoint(distanceLockedPolygon, 2, 80, 130);
distanceLockedMetrics = VectorDesign.polygonMetrics(distanceLockedPolygon);
assertClose(Math.hypot(
  distanceLockedMetrics.rawPointsCm[2][0] - distanceLockedMetrics.rawPointsCm[0][0],
  distanceLockedMetrics.rawPointsCm[2][1] - distanceLockedMetrics.rawPointsCm[0][1],
), 150, 'drag mempertahankan diagonal AC', 0.02);
assert.equal(VectorDesign.polygonConstraintBetween(distanceLockedPolygon, 2, 0)?.length, 150);
VectorDesign.removePolygonDistanceConstraint(distanceLockedPolygon, 0, 2);
assert.deepEqual(VectorDesign.polygonDistanceConstraints(distanceLockedPolygon), [], 'kunci diagonal hanya hilang lewat aksi lepas');

// Caption: dua diagonal ujung-ke-ujung dapat dikunci bersama agar sudut bentuk enam titik mengikuti ukuran lapangan.
const doubleDiagonalPoints = [[0,130],[0,0],[100,2],[112,4],[114,134],[104,130]];
const doubleDiagonalPolygon = {
  jenis:'polygon',
  polygon_points:doubleDiagonalPoints,
  polygon_side_lengths:doubleDiagonalPoints.map((point,index,points)=>{
    const next=points[(index+1)%points.length];
    return Math.hypot(next[0]-point[0],next[1]-point[1]);
  }),
};
const firstDiagonalResult=VectorDesign.applyPolygonDistanceConstraint(doubleDiagonalPolygon,0,2,162.4);
const secondDiagonalResult=VectorDesign.applyPolygonDistanceConstraint(doubleDiagonalPolygon,1,5,166.4);
assert.equal(firstDiagonalResult.constraintError,undefined);
assert.equal(secondDiagonalResult.constraintError,undefined);
assert.equal(VectorDesign.polygonDistanceConstraints(doubleDiagonalPolygon).length,2);
assert.equal(secondDiagonalResult.lockedConstraints.length,8,'enam sisi dan dua diagonal sama-sama terkunci');

// Caption: kunci arah pertama tetap berupa rotasi kaku sehingga seluruh ukuran lapangan tidak berubah.
const orientationAngle=27*Math.PI/180;
const orientationBase=[[0,0],[100,0],[100,50],[0,50]];
const orientationPoints=orientationBase.map(([x,y])=>[
  (x*Math.cos(orientationAngle))-(y*Math.sin(orientationAngle)),
  (x*Math.sin(orientationAngle))+(y*Math.cos(orientationAngle)),
]);
const orientationPolygon={
  jenis:'polygon',
  polygon_points:orientationPoints,
  polygon_side_lengths:[100,50,100,50],
  polygon_distance_constraints:[{from:0,to:2,length:Math.hypot(100,50)}],
};
const orientationBefore=VectorDesign.polygonMetrics(orientationPolygon);
const horizontalResult=VectorDesign.alignPolygonPair(orientationPolygon,0,1,'horizontal');
assertClose(horizontalResult.rawPointsCm[1][1]-horizontalResult.rawPointsCm[0][1],0,'garis AB horizontal');
assertClose(horizontalResult.widthCm,100,'lebar setelah horizontal');
assertClose(horizontalResult.heightCm,50,'tinggi setelah horizontal');
assert.equal(horizontalResult.valid,true);
assert.deepEqual(horizontalResult.axisConstraints,[{from:0,to:1,orientation:'horizontal'}]);
horizontalResult.lockedConstraints.forEach((constraint,index)=>{
  assertClose(constraint.length,orientationBefore.lockedConstraints[index].length,`kunci orientasi ${index+1}`);
});

// Caption: kunci BC horizontal lalu CA vertikal membentuk siku di C tanpa melepas atau memiringkan BC.
const rightAnglePolygon={
  jenis:'polygon',
  polygon_points:[[40,-70],[110,10],[0,30]],
  polygon_side_lengths:[null,Math.hypot(110,20),Math.hypot(40,100)],
};
const lockedBcLength=rightAnglePolygon.polygon_side_lengths[1];
const lockedCaLength=rightAnglePolygon.polygon_side_lengths[2];
const lockedHorizontal=VectorDesign.alignPolygonPair(rightAnglePolygon,1,2,'horizontal');
assert.equal(lockedHorizontal.constraintError,undefined);
const lockedVertical=VectorDesign.alignPolygonPair(rightAnglePolygon,2,0,'vertical');
assert.equal(lockedVertical.constraintError,undefined);
assertClose(lockedVertical.rawPointsCm[2][1]-lockedVertical.rawPointsCm[1][1],0,'BC tetap horizontal setelah CA dikunci');
assertClose(lockedVertical.rawPointsCm[0][0]-lockedVertical.rawPointsCm[2][0],0,'CA vertikal membentuk siku di C');
assertClose(lockedVertical.sideLengthsCm[1],lockedBcLength,'panjang BC tetap terkunci');
assertClose(lockedVertical.sideLengthsCm[2],lockedCaLength,'panjang CA tetap terkunci');
assert.deepEqual(lockedVertical.axisConstraints,[
  {from:1,to:2,orientation:'horizontal'},
  {from:0,to:2,orientation:'vertical'},
]);
assert.match(VectorDesign.polygonPreviewSvg(rightAnglePolygon,{editable:true}),/class="polygon-axis-lock-guide"/);
VectorDesign.removePolygonAxisConstraint(rightAnglePolygon,1,2);
assert.deepEqual(VectorDesign.polygonAxisConstraints(rightAnglePolygon),[{from:0,to:2,orientation:'vertical'}]);

// Caption: bentuk cekung enam titik memakai D sebagai engsel karena D sudah terikat pada DE horizontal.
const anchoredCornerPoints=[[40,70],[0,40],[45,0],[230,55],[130,55],[60,48]];
const anchoredCornerLengths=anchoredCornerPoints.map((point,index,points)=>{
  const next=points[(index+1)%points.length];
  return Math.hypot(next[0]-point[0],next[1]-point[1]);
});
const anchoredCornerPolygon={
  jenis:'polygon',
  polygon_points:anchoredCornerPoints.map(point=>[...point]),
  polygon_side_lengths:[anchoredCornerLengths[0],null,anchoredCornerLengths[2],anchoredCornerLengths[3],null,null],
  polygon_axis_constraints:[{from:3,to:4,orientation:'horizontal'}],
};
const anchoredCornerResult=VectorDesign.alignPolygonPair(anchoredCornerPolygon,2,3,'vertical');
assert.equal(anchoredCornerResult.constraintError,undefined);
assert.equal(anchoredCornerResult.valid,true);
assert.equal(anchoredCornerResult.anchorIndex,3,'D harus menjadi engsel karena terhubung ke kunci DE lama');
assert.deepEqual(anchoredCornerResult.rawPointsCm[3],anchoredCornerPoints[3],'titik D tidak boleh bergeser');
assert.deepEqual(anchoredCornerResult.rawPointsCm[4],anchoredCornerPoints[4],'garis DE yang sudah mapan tidak boleh bergeser');
assertClose(anchoredCornerResult.rawPointsCm[2][0],anchoredCornerResult.rawPointsCm[3][0],'CD menjadi vertikal');
assertClose(anchoredCornerResult.rawPointsCm[3][1],anchoredCornerResult.rawPointsCm[4][1],'DE tetap horizontal');
assertClose(anchoredCornerResult.sideLengthsCm[2],anchoredCornerLengths[2],'panjang CD tetap terkunci');
assertClose(anchoredCornerResult.sideLengthsCm[3],anchoredCornerLengths[3],'panjang DE tetap terkunci');
assert.deepEqual(anchoredCornerResult.rawPointsCm.slice(0,2),anchoredCornerPoints.slice(0,2),'titik A dan B tidak perlu ikut bergerak');
assert.deepEqual(anchoredCornerResult.rawPointsCm[5],anchoredCornerPoints[5],'titik F tidak perlu ikut bergerak');

// Caption: viewport tidak boleh mengecil dari tampilan pas, tetap berporos pada kursor, dan pan dibatasi tepi kanvas.
const fittedViewport=VectorDesign.polygonViewportFrame({zoom:0},1040,560,10);
assert.equal(fittedViewport.zoom,1);
assert.deepEqual([fittedViewport.left,fittedViewport.top,fittedViewport.width,fittedViewport.height],[0,0,1040,560]);
const cursorZoomViewport=VectorDesign.polygonViewportZoomState(fittedViewport,2,260,140,.25,.25);
assert.equal(cursorZoomViewport.zoom,2);
assert.deepEqual([cursorZoomViewport.width,cursorZoomViewport.height],[520,280]);
assertClose((260-cursorZoomViewport.left)/cursorZoomViewport.width,.25,'zoom tetap berporos pada posisi horizontal kursor');
assertClose((140-cursorZoomViewport.top)/cursorZoomViewport.height,.25,'zoom tetap berporos pada posisi vertikal kursor');
const boundedViewport=VectorDesign.polygonViewportPanState(cursorZoomViewport,10000,10000);
assert.deepEqual([boundedViewport.left,boundedViewport.top],[0,0],'pan berhenti di tepi kiri atas kanvas');
assert.equal(VectorDesign.polygonViewportZoomState(fittedViewport,100).zoom,10,'zoom in dibatasi 1000 persen');
assert.equal(VectorDesign.polygonViewportZoomState(cursorZoomViewport,.1).zoom,1,'zoom out berhenti pada tampilan pas');

// Caption: controller browser menangani wheel, pan mouse, dan pinch sambil dapat membatalkan drag titik aktif.
const viewportListeners={};
const viewportClasses=new Set();
const fakeViewportSvg={
  dataset:{polygonViewWidth:'1040',polygonViewHeight:'560'},
  viewBox:{baseVal:{width:1040,height:560}},
  parentElement:{querySelector:()=>null,querySelectorAll:()=>[]},
  classList:{
    toggle:(name,enabled)=>enabled?viewportClasses.add(name):viewportClasses.delete(name),
    add:name=>viewportClasses.add(name), remove:name=>viewportClasses.delete(name),
  },
  addEventListener:(name,handler)=>{viewportListeners[name]=handler;},
  setAttribute:(name,value)=>{fakeViewportSvg[name]=value;},
  getScreenCTM:()=>({inverse:()=>({})}),
  createSVGPoint:()=>({x:0,y:0,matrixTransform(){return{x:this.x,y:this.y};}}),
  setPointerCapture:()=>{},hasPointerCapture:()=>false,releasePointerCapture:()=>{},
};
let cancelledViewportEdit=0;
const attachedViewportState={zoom:1};
const viewportController=VectorDesign.attachPolygonViewport(fakeViewportSvg,attachedViewportState,{cancelActiveEdit:()=>{cancelledViewportEdit+=1;}});
const blankViewportTarget={closest:()=>null};
viewportListeners.wheel({target:blankViewportTarget,deltaY:-120,clientX:520,clientY:280,preventDefault:()=>{}});
assert.equal(attachedViewportState.zoom>1,true,'wheel ke atas memperbesar kanvas');
const centerBeforePan=attachedViewportState.centerX;
viewportListeners.pointerdown({target:blankViewportTarget,pointerType:'mouse',pointerId:1,button:0,clientX:500,clientY:280,preventDefault:()=>{}});
viewportListeners.pointermove({pointerType:'mouse',pointerId:1,clientX:540,clientY:280,preventDefault:()=>{},stopPropagation:()=>{}});
viewportListeners.pointerup({pointerType:'mouse',pointerId:1});
assert.equal(attachedViewportState.centerX<centerBeforePan,true,'drag mouse menggeser kamera mengikuti tangan');
viewportController.reset();
viewportListeners.pointerdown({target:blankViewportTarget,pointerType:'touch',pointerId:11,button:0,clientX:400,clientY:280,preventDefault:()=>{},stopPropagation:()=>{}});
viewportListeners.pointerdown({target:blankViewportTarget,pointerType:'touch',pointerId:12,button:0,clientX:600,clientY:280,preventDefault:()=>{},stopPropagation:()=>{}});
viewportListeners.pointermove({pointerType:'touch',pointerId:12,clientX:700,clientY:280,preventDefault:()=>{},stopPropagation:()=>{}});
assert.equal(attachedViewportState.zoom>1,true,'jarak dua jari yang membesar menjalankan pinch zoom');
assert.equal(cancelledViewportEdit>0,true,'pinch membatalkan drag titik agar geometri tidak ikut berubah');

// Caption: Auto Rotate menyarankan kotak bahan minimum dan versi tertukar yang setara untuk dipilih dengan panah.
const autoRotatePolygon={jenis:'polygon',polygon_points:orientationPoints};
const orientationSuggestions=VectorDesign.polygonOrientationSuggestions(autoRotatePolygon);
assert.equal(orientationSuggestions.length,2);
assert.equal(orientationSuggestions[0].best,true);
assertClose(orientationSuggestions[0].areaCm2,5000,'luas kotak bahan minimum');
assert.deepEqual(
  orientationSuggestions.map(candidate=>[Math.round(candidate.widthCm),Math.round(candidate.heightCm)]),
  [[100,50],[50,100]],
);
const autoRotateBase=VectorDesign.polygonRawPoints(autoRotatePolygon);
const appliedSuggestion=VectorDesign.applyPolygonRotation(autoRotatePolygon,orientationSuggestions[1].rotationDeg,autoRotateBase);
assertClose(appliedSuggestion.widthCm,orientationSuggestions[1].widthCm,'lebar kandidat panah');
assertClose(appliedSuggestion.heightCm,orientationSuggestions[1].heightCm,'tinggi kandidat panah');
const concaveOrientationPolygon={jenis:'polygon',polygon_points:[[0,0],[100,0],[70,40],[120,100],[0,70]]};
const concaveHull=VectorDesign.polygonConvexHull(VectorDesign.polygonRawPoints(concaveOrientationPolygon));
assert.equal(concaveHull.length,4,'titik lekukan tidak menjadi sisi selubung luar');
const concaveHullAreas=concaveHull.map((point,index,hull)=>{
  const next=hull[(index+1)%hull.length];
  const angle=Math.atan2(next[1]-point[1],next[0]-point[0])*(180/Math.PI);
  return VectorDesign.polygonBoundingSize(VectorDesign.rotatePolygonPoints(VectorDesign.polygonRawPoints(concaveOrientationPolygon),-angle)).areaCm2;
});
assertClose(
  VectorDesign.polygonOrientationSuggestions(concaveOrientationPolygon,12)[0].areaCm2,
  Math.min(...concaveHullAreas),
  'minimum bentuk cekung berasal dari seluruh sisi hull',
);

// Caption: dua sisi terkunci yang bertemu membuat titik tetap pada perpotongan jarak, bukan merusak ukurannya.
const rigidCornerPolygon = { jenis:'polygon', polygon_points:[[0,0],[100,0],[100,100],[0,100]], polygon_side_lengths:[] };
VectorDesign.applyPolygonSideLength(rigidCornerPolygon, 0, 100);
VectorDesign.applyPolygonSideLength(rigidCornerPolygon, 1, 100);
VectorDesign.applyPolygonPoint(rigidCornerPolygon, 1, 70, 40);
assertClose(VectorDesign.polygonMetrics(rigidCornerPolygon).sideLengthsCm[0], 100, 'AB pada sudut kaku', 0.02);
assertClose(VectorDesign.polygonMetrics(rigidCornerPolygon).sideLengthsCm[1], 100, 'BC pada sudut kaku', 0.02);
const rigidShapePoints = [[0,0],[107.2,0],[74.87,36.15],[67.95,87.28],[108.39,136.37],[4.73,130.91]];
const rigidShapePolygon = {
  jenis:'polygon',
  polygon_points:rigidShapePoints,
  polygon_side_lengths:rigidShapePoints.map((point,index,points)=>{
    const next=points[(index+1)%points.length];
    return Math.hypot(next[0]-point[0],next[1]-point[1]);
  }),
};
VectorDesign.applyPolygonDistanceConstraint(rigidShapePolygon,1,3,Math.hypot(
  rigidShapePoints[3][0]-rigidShapePoints[1][0],
  rigidShapePoints[3][1]-rigidShapePoints[1][1],
));
const rigidShapeBefore=VectorDesign.polygonMetrics(rigidShapePolygon);
VectorDesign.applyPolygonPoint(rigidShapePolygon,1,30,50);
const rigidShapeAfter=VectorDesign.polygonMetrics(rigidShapePolygon);
assert.equal(rigidShapeAfter.valid,true,'bentuk kaku tetap valid setelah percobaan drag ekstrem');
rigidShapeAfter.lockedConstraints.forEach((constraint,index)=>{
  const first=rigidShapeAfter.rawPointsCm[constraint.from];
  const second=rigidShapeAfter.rawPointsCm[constraint.to];
  assertClose(Math.hypot(second[0]-first[0],second[1]-first[1]),constraint.length,`kunci bentuk kaku ${index+1}`,0.02);
});
assert.deepEqual(rigidShapeAfter.rawPointsCm[1],rigidShapeBefore.rawPointsCm[1],'drag yang melanggar bentuk kaku ditolak');

// Caption: perubahan topologi tidak boleh diam-diam membuang ukuran yang masih dapat dipertahankan.
const fullyLockedPolygon = {
  jenis:'polygon', polygon_points:[[0,0],[100,0],[100,100],[0,100]], polygon_side_lengths:[100,100,100,100],
};
assert.match(VectorDesign.addPolygonPoint(fullyLockedPolygon).blockedReason, /Semua sisi terkunci/);
assert.equal(VectorDesign.polygonRawPoints(fullyLockedPolygon).length, 4);
const remappedDistancePolygon = {
  jenis:'polygon', polygon_points:[[0,0],[100,0],[100,100],[0,100]], polygon_side_lengths:[],
  polygon_distance_constraints:[{from:0,to:2,length:Math.hypot(100,100)}],
};
VectorDesign.removePolygonPoint(remappedDistancePolygon, 1);
assertClose(VectorDesign.polygonSideConstraints(remappedDistancePolygon)[0], Math.hypot(100,100), 'diagonal menjadi sisi setelah titik dihapus');

// Caption: beberapa sisi yang diketik berurutan tetap terkunci, bukan saling menimpa hasil sebelumnya.
const constrainedTriangle = { jenis:'polygon', polygon_points:[[0,0],[100,0],[50,80]], polygon_side_lengths:[] };
[100, 90, 80].forEach((length, index) => VectorDesign.applyPolygonSideLength(constrainedTriangle, index, length));
const constrainedMetrics = VectorDesign.polygonMetrics(constrainedTriangle);
assert.equal(constrainedMetrics.valid, true);
[100, 90, 80].forEach((length, index) => assertClose(constrainedMetrics.sideLengthsCm[index], length, `constraint sisi ${index + 1}`, 0.02));
const impossibleTriangle = { jenis:'polygon', polygon_points:[[0,0],[100,0],[50,80]], polygon_side_lengths:[] };
VectorDesign.applyPolygonSideLength(impossibleTriangle, 0, 100);
VectorDesign.applyPolygonSideLength(impossibleTriangle, 1, 10);
const rejectedTriangleSide = VectorDesign.applyPolygonSideLength(impossibleTriangle, 2, 10);
assert.match(rejectedTriangleSide.constraintError, /tidak dapat dikunci/);
assert.equal(VectorDesign.polygonMetrics(impossibleTriangle).valid, true, 'input mustahil tidak merusak dua kunci lama');
assert.deepEqual(VectorDesign.polygonSideConstraints(impossibleTriangle), [100, 10, 0]);

// Caption: jalur menyilang ditolak sebelum ekspor, sedangkan Polygon valid masuk SVG dan layer DXF khusus.
const crossingPolygon = { jenis: 'polygon', polygon_points: [[0, 0], [100, 100], [0, 100], [100, 0]], qty: 1 };
assert.equal(VectorDesign.polygonMetrics(crossingPolygon).valid, false);
assert.match(VectorDesign.polygonMetrics(crossingPolygon).errors.join(' '), /menyilang/);
assert.equal(VectorDesign.normalizeItems([crossingPolygon]).length, 0);
const concavePolygon = { jenis: 'polygon', polygon_points: [[0, 0], [100, 0], [55, 45], [100, 100], [0, 100]], qty: 1 };
assert.equal(VectorDesign.polygonMetrics(concavePolygon).valid, true, 'bentuk cekung tanpa garis silang harus didukung');
const validPolygon = { jenis: 'polygon', polygon_points: [[0, 0], [100, 0], [120, 60], [40, 100], [-20, 50]], qty: 1 };
const normalizedPolygon = VectorDesign.normalizeItem(validPolygon, 0);
assert.equal(normalizedPolygon.geometryMode, 'polygon');
assert.equal(VectorDesign.placementPoints({ ...normalizedPolygon, x: 10, y: 20 }).length, 5);
assert.match(VectorDesign.toSvg([validPolygon]), /<path id="shape-1"/);
assert.match(VectorDesign.toDxf([validPolygon]), /\r\n8\r\nPOLYGON\r\n/);
const editablePolygonPreview = VectorDesign.polygonPreviewSvg(validPolygon, {
  editable: true,
  inputHandler: 'editPolygonSideLength',
  distanceInputHandler: 'editPolygonDistanceLength',
  pointHandler: 'beginPolygonPointDrag',
  sideHandler: 'selectPolygonSide',
});
assert.equal(count(editablePolygonPreview, /class="polygon-side-control/g), 0, 'angka sisi tersembunyi sebelum garis dipilih');
assert.equal(count(editablePolygonPreview, /class="polygon-side-hit/g), 5, 'semua garis tetap dapat dipilih');
assert.equal(count(editablePolygonPreview, /data-polygon-point-index=/g), 5);
assert.match(editablePolygonPreview, /onpointerdown="selectPolygonSide\(event,0\)"/);
assert.match(editablePolygonPreview, /onpointerdown="beginPolygonPointDrag\(event,0\)"/);
const selectedPolygonSidePreview = VectorDesign.polygonPreviewSvg(validPolygon, {
  editable: true,
  inputHandler: 'editPolygonSideLength',
  pointHandler: 'beginPolygonPointDrag',
  sideHandler: 'selectPolygonSide',
  selectedSide: 2,
  layout: 'wide',
});
assert.equal(count(selectedPolygonSidePreview, /class="polygon-side-control/g), 1, 'hanya sisi terpilih yang menampilkan angka');
assert.match(selectedPolygonSidePreview, /data-polygon-side-input="2"/);
assert.doesNotMatch(selectedPolygonSidePreview, /onchange=/);
assert.match(selectedPolygonSidePreview, /onblur="this\.value=this\.dataset\.polygonSideOriginal"/);
assert.match(selectedPolygonSidePreview, /onkeydown="if\(event\.key==='Enter'\)\{event\.preventDefault\(\);editPolygonSideLength\(2,this\.value\)\}"/);
assert.match(selectedPolygonSidePreview, /aria-label="Panjang sisi CD dalam sentimeter, tekan Enter untuk menerapkan"/);
assert.match(selectedPolygonSidePreview, /viewBox="0 0 1040 560"/, 'editor desktop memakai kanvas lebar');
const unlockedPointPairPreview = VectorDesign.polygonPreviewSvg(validPolygon, {
  editable:true,
  distanceInputHandler:'editPolygonDistanceLength',
  selectedPoints:[0,2],
  layout:'wide',
});
assert.match(unlockedPointPairPreview, /class="polygon-distance-constraint is-selected "/, 'pasangan baru tampil sebagai garis aktif yang belum terkunci');
assert.match(unlockedPointPairPreview, /class="polygon-distance-control is-active "/);
assert.doesNotMatch(unlockedPointPairPreview, /is-locked/);
assert.match(unlockedPointPairPreview, /data-polygon-distance-input="0:2"/);
const pointPairPreview = VectorDesign.polygonPreviewSvg({
  ...validPolygon,
  polygon_distance_constraints: [{ from: 0, to: 2, length: Math.hypot(120, 60) }],
}, {
  editable: true,
  inputHandler: 'editPolygonSideLength',
  distanceInputHandler: 'editPolygonDistanceLength',
  pointHandler: 'beginPolygonPointDrag',
  sideHandler: 'selectPolygonSide',
  selectedPoints: [0, 2],
  layout: 'wide',
});
assert.equal(count(pointPairPreview, /is-pair-selected/g), 2, 'dua titik pilihan diberi sorotan yang sama');
assert.match(pointPairPreview, /class="polygon-distance-constraint is-selected is-locked"/);
assert.match(pointPairPreview, /data-polygon-distance="0:2"/);
assert.match(pointPairPreview, /class="polygon-distance-control is-active is-locked"/, 'diagonal terpilih membuka input langsung pada garis');
assert.match(pointPairPreview, /data-polygon-distance-input="0:2"/);
assert.doesNotMatch(pointPairPreview, /onchange=/);
assert.match(pointPairPreview, /onblur="this\.value=this\.dataset\.polygonDistanceOriginal"/);
assert.match(pointPairPreview, /onkeydown="if\(event\.key==='Enter'\)\{event\.preventDefault\(\);editPolygonDistanceLength\(0,2,this\.value\)\}"/);
assert.match(pointPairPreview, /aria-label="Jarak titik AC dalam sentimeter, tekan Enter untuk menerapkan"/);
assert.match(pointPairPreview, /data-polygon-distance-control="0:2"[^>]+transform="rotate\(/, 'input diagonal mengikuti kemiringan garis');
const quietDistancePreview = VectorDesign.polygonPreviewSvg({
  ...validPolygon,
  polygon_distance_constraints: [{ from:0, to:2, length:Math.hypot(120,60) }],
}, { editable:true, inputHandler:'editPolygonSideLength' });
assert.equal(count(quietDistancePreview, /class="polygon-distance-label"/g), 0, 'angka diagonal lain disembunyikan sampai pasangan dipilih');
const lockedSidePreview = VectorDesign.polygonPreviewSvg(rigidCornerPolygon, { editable:true, inputHandler:'editPolygonSideLength' });
assert.equal(count(lockedSidePreview, /class="polygon-locked-side-guide"/g), 2, 'garis terkunci ditandai tanpa menambah angka penghalang');
// Caption: tulisan ukuran mengikuti arah sisi dan sudut dinormalisasi agar tidak pernah terbalik.
const verticalPolygon = { jenis: 'polygon', polygon_points: [[0, 0], [100, 0], [100, 100], [0, 100]] };
const verticalSidePreview = VectorDesign.polygonPreviewSvg(verticalPolygon, {
  editable: true,
  inputHandler: 'editPolygonSideLength',
  pointHandler: 'beginPolygonPointDrag',
  sideHandler: 'selectPolygonSide',
  selectedSide: 1,
  layout: 'wide',
});
assert.match(verticalSidePreview, /data-polygon-side="1"[^>]+transform="rotate\(90 /, 'input sisi tegak ikut diputar 90 derajat');
const readablePolygonPreview = VectorDesign.polygonPreviewSvg(verticalPolygon);
assert.equal(count(readablePolygonPreview, /class="polygon-side-label"[^>]+transform="rotate\(/g), 4, 'semua label baca-saja sejajar garis');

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
