'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const quotation = require(path.join(root, 'assets', 'js', 'assistant-quotation.js'));
const assistantHtml = fs.readFileSync(path.join(root, 'asisten', 'index.html'), 'utf8');

// Caption kontrak hitung: hanya biaya aktif yang menambah subtotal ukuran.
const items = [
  { panjang: 10, lebar: 20, harga_cm2: 100, qty: 2 },
  { harga_pcs: 50000, qty: 1 },
];
const charges = [
  { name: 'Ongkir', amount: '25.000', included: true },
  { name: 'Bending', amount: 10000, included: false, note: 'Ditagih terpisah' },
];
assert.equal(quotation.itemSubtotal(items), 90000);
assert.equal(quotation.extraChargesTotal(charges), 25000);
assert.equal(quotation.quotationTotal(items, charges), 115000);
assert.deepEqual(quotation.parseExtraCharges('bukan-json'), []);

// Caption kontrak RAB: dokumen menampilkan nomor tersimpan, biaya, total, dan status info saja.
const rab = quotation.buildRabHtml({
  id: 17,
  quote_number: 'SQ-20260930-017',
  customer_name: '<Pelanggan>',
  customer_phone: '****1234',
  customer_address: 'Pamekasan',
  material_type: 'Stainless Steel',
  bahan_dari: 'perusahaan',
  ukuran_items: JSON.stringify({ items }),
  extra_charges: JSON.stringify(charges),
  total_price: 115000,
  assist_for_sales: 'Sales A',
  bank: { bank_name: 'BRI', bank_account: '123', bank_holder: 'Sales A' },
});
assert.match(rab, /SQ-20260930-017/);
assert.match(rab, /&lt;Pelanggan&gt;/);
assert.match(rab, /Ongkir/);
assert.match(rab, /Bending/);
assert.match(rab, /Info saja/);
assert.match(rab, /Rp\s*115\.000/);
assert.match(rab, /DP Minimal \(50%\)/);

// Caption kontrak antarmuka: editor, payload API, detail, dan tombol cetak harus tetap terhubung.
assert.match(assistantHtml, />\+ Biaya Tambahan<\/button>/);
assert.match(assistantHtml, /extra_charges: savedExtraCharges\.length \? JSON\.stringify\(savedExtraCharges\) : ''/);
assert.match(assistantHtml, /total_price: quotationGrandTotal\(\)/);
assert.match(assistantHtml, /onclick="printSQ\(\$\{sq\.id\}\)"/);
assert.match(assistantHtml, /AssistantQuotation\.buildRabHtml\(sq\)/);

console.log('assistant-quotation: biaya tambahan dan cetak RAB lulus');
