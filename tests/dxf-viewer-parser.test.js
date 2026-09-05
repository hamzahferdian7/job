'use strict';

const assert = require('node:assert/strict');
const VectorDesign = require('../assets/js/vector-design.js');
const DxfViewerParser = require('../assets/js/dxf-viewer-parser.js');

// Caption: DXF generator aplikasi harus langsung dapat dibuka oleh fallback viewer.
const generated = VectorDesign.toDxf([
  { panjang: 160, lebar: 50, qty: 3 },
  { panjang: 80, lebar: 120, qty: 1 },
]);
const generatedView = DxfViewerParser.parse(generated);
assert.equal(generatedView.cmds.length, 34);
assert.equal(generatedView.cmds.filter(command => command.t === 'P').length, 2, 'dua polyline adalah bentuk potong');
assert.equal(generatedView.cmds.filter(command => command.t === 'L').length, 32, 'dua ukuran memiliki 32 garis dimensi dan panah');
assert.equal(generatedView.unit, 'mm');
assert.equal(generatedView.bounds.maxX >= 1600, true);

// Caption: entitas DXF laser-cut umum tetap terpetakan ke perintah canvas.
const mixed = `0\nSECTION\n2\nHEADER\n9\n$INSUNITS\n70\n4\n0\nENDSEC\n0\nSECTION\n2\nENTITIES\n0\nLINE\n10\n0\n20\n0\n11\n100\n21\n0\n0\nCIRCLE\n10\n50\n20\n50\n40\n25\n0\nARC\n10\n100\n20\n100\n40\n20\n50\n0\n51\n90\n0\nLWPOLYLINE\n70\n1\n10\n0\n20\n0\n10\n20\n20\n0\n10\n20\n20\n20\n0\nENDSEC\n0\nEOF\n`;
const mixedView = DxfViewerParser.parse(mixed);
assert.deepEqual(mixedView.cmds.map(command => command.t), ['L', 'C', 'A', 'P']);
assert.equal(mixedView.cmds[3].closed, true);
assert.throws(() => DxfViewerParser.parse(''), /kosong/i);

console.log('dxf-viewer-parser: semua pengujian lulus');
