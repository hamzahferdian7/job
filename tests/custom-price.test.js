'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const desktop = fs.readFileSync(path.join(root, 'index.html'), 'utf8');

/** Caption: ambil helper harga murni dari halaman agar tes menguji kode yang benar-benar dipakai browser. */
function loadPriceHelpers() {
  const start = desktop.indexOf('function parseShortPrice');
  const end = desktop.indexOf('function itemAreaM2', start);
  assert.ok(start >= 0 && end > start, 'blok helper harga harus tersedia');
  const source = desktop.slice(start, end);
  return new Function(`${source}; return { parseShortPrice, formatM2Display, readM2InputPrice };`)();
}

const { parseShortPrice, formatM2Display, readM2InputPrice } = loadPriceHelpers();

// Caption: juta hanya dipakai untuk kelipatan satu juta; nominal lain tidak boleh dibulatkan.
assert.equal(formatM2Display(1000000), '1jt');
assert.equal(formatM2Display(1030000), '1030k');
assert.equal(formatM2Display(1200000), '1200k');
assert.equal(formatM2Display(1030500), '1.030.500');
assert.equal(formatM2Display(10000000), '10jt');

// Caption: format Indonesia, format koma, serta singkatan k/jt harus menghasilkan nominal yang sama.
assert.equal(parseShortPrice('1.030.000'), 1030000);
assert.equal(parseShortPrice('1,030,000'), 1030000);
assert.equal(parseShortPrice('1030k'), 1030000);
assert.equal(parseShortPrice('1,03jt'), 1030000);

// Caption: setiap teks ringkas buatan aplikasi wajib dapat dikembalikan persis ke nilai awal.
[620000, 1000000, 1030000, 1200000, 1030500, 10000000].forEach(price => {
  assert.equal(parseShortPrice(formatM2Display(price)), price);
});

// Caption: proses save memprioritaskan nominal asli dan hanya memakai teks ketika pengguna mengubah field.
assert.equal(readM2InputPrice({ dataset: { price: '1030000' }, value: '1,0jt' }, 1030000), 1030000);
assert.equal(readM2InputPrice({ dataset: {}, value: '1.040.000' }, 1030000), 1040000);

console.log('custom-price: semua pengujian lulus');
