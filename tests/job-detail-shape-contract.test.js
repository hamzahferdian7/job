'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const detail = fs.readFileSync(path.join(root, 'job-detail.php'), 'utf8');

/** Caption: JavaScript inline halaman publik wajib tetap dapat diparse setelah perubahan viewer. */
const normalized = detail
  .replace(/<\?=[\s\S]*?\?>/g, '0')
  .replace(/<\?php[\s\S]*?\?>/g, '');
const inlineScripts = [...normalized.matchAll(/<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/gi)]
  .filter(match => !/type="application\/json"/i.test(match[0]))
  .map(match => match[1])
  .filter(code => code.trim());
inlineScripts.forEach((code, index) => assert.doesNotThrow(
  () => new Function(code),
  `job-detail.php script inline ${index + 1} harus valid`,
));

// Caption: halaman publik memakai mesin vektor yang sama dengan editor Nota dan SQ.
assert.match(detail, /assets\/css\/vector-design\.css/);
assert.match(detail, /assets\/js\/vector-design\.js/);
assert.match(detail, /VectorDesign\.hydrateStairDetails\(publicShapeItems/);
assert.match(detail, /function\s+hydratePublicStairItems\b/);
assert.match(detail, /VectorDesign\.stairPreviewSvg\(item/);
assert.match(detail, /VectorDesign\.polygonPreviewSvg\(item/);

// Caption: Tangga dan Poligon memiliki tombol detail serta dialog besar yang dapat diperbesar.
assert.match(detail, /function\s+openShapeDetail\b/);
assert.match(detail, /id="shapeDetailDialog"/);
assert.match(detail, /Lihat detail bentuk/);
assert.match(detail, /function\s+changeShapeZoom\b/);
assert.match(detail, /Ukuran profil/);
assert.match(detail, /Ukuran setiap sisi/);
assert.match(detail, /Kebutuhan bahan/);

// Caption: payload JavaScript publik harus disaring dan tidak membawa rincian harga per item.
const publicShapeItemBody = detail.match(/function\s+publicShapeItem\([^)]*\)\s*\{([\s\S]*?)\n\}/)?.[1] || '';
assert.match(publicShapeItemBody, /array_intersect_key/);
assert.match(publicShapeItemBody, /polygon_points/);
assert.match(publicShapeItemBody, /stair_manual_fields/);
assert.doesNotMatch(publicShapeItemBody, /harga_m2|harga_pcs|['"]total['"]/);
assert.match(detail, /JSON_HEX_TAG/);

console.log('job-detail-shape-contract: semua pengujian lulus');
