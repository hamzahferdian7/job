'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const read = relativePath => fs.readFileSync(path.join(root, relativePath), 'utf8');
const dashboard = read('index.html');
const assistant = read('asisten/index.html');
const customerForm = read('form-pelanggan/index.html');
const mobile = read('nota-mobile.php');
const shop = read('shop/index.html');
const perspective = read('assets/js/perspective-corrector.js');
const remnants = read('assets/js/material-remnants.js');
const qcUpload = read('upload-qc-photo.php');
const sqReferenceUpload = read('japi/upload-sq-ref.php');
const designReferenceUpload = read('upload-design-ref.php');

/** Caption chooser: alur gambar umum memakai MIME campuran, satu input, dan tidak memaksa kamera. */
for (const id of [
  'ocrImage',
  'fImageInput',
  'payProofFile',
  'fotoQCInput',
  'buktiPelunasanInput',
  'qtOcrImage',
  'qtRefImages',
  'shopProdUpload',
]) {
  assert.match(dashboard, new RegExp(`id="${id}"[^>]*accept="image/\\*,application/pdf"`), `${id} belum memakai chooser sistem`);
  assert.doesNotMatch(dashboard, new RegExp(`id="${id}"[^>]*\\bcapture=`), `${id} masih memaksa kamera`);
}
assert.match(dashboard, /id="agendaFiles"[^>]*accept="image\/\*,application\/pdf,[^"]+"/);
assert.match(dashboard, /id="payProofFile"[\s\S]{0,450}document\.getElementById\('payProofFile'\)\.click\(\)/);
assert.match(dashboard, /id="qtRefImages"[\s\S]{0,420}document\.getElementById\('qtRefImages'\)\.click\(\)/);
/** Caption posisi: tombol pemilih tetap satu dan berada di baris yang sama dengan thumbnail terakhir. */
assert.equal((dashboard.match(/id="qtRefImages"/g) || []).length, 1);
assert.match(dashboard, /id="qtRefImages"[^>]*\bmultiple\b[^>]*\bhidden\b/);
assert.match(dashboard, /id="qtRefPreview"[^>]*>\s*<div class="qt-reference-tail">\s*<button type="button"[^>]*aria-label="Tambah gambar referensi"/);
assert.match(dashboard, /\(index === _sqRefImages\.length - 1 \? addButton : tail\)\.before\(tile\)/);
assert.doesNotMatch(dashboard, /id="fotoQCPreview"[^>]*onclick=/);
assert.doesNotMatch(dashboard, /id="(?:agendaCamera|ocrCamera|ocrGaleri|payProofGallery|payProofCamera|buktiPelunasanCamera|qtOcrCamera|qtOcrGaleri|qtRefCamera|qtRefGaleri)"/);

/** Caption pengecualian: kamera langsung hanya bertahan pada bukti operasional yang memang harus dipotret saat kejadian. */
assert.match(dashboard, /id="dpCamera"[^>]*capture="environment"/);
assert.match(dashboard, /id="fotoJemputInput"[^>]*capture="environment"/);
assert.equal((dashboard.match(/\bcapture="environment"/g) || []).length, 2);

/** Caption subaplikasi: Asisten, Nota Mobile, Shop, Mal, dan Sisa Bahan memakai kontrak chooser yang sama. */
assert.match(assistant, /id="jrProof"[^>]*accept="image\/\*,application\/pdf"/);
assert.match(assistant, /id="ocrImage"[^>]*accept="image\/\*,application\/pdf"/);
assert.match(assistant, /id="assistantRefImages"[^>]*accept="image\/\*,application\/pdf"[^>]*multiple/);
assert.match(assistant, /document\.getElementById\('assistantRefImages'\)\.click\(\)/);
assert.doesNotMatch(assistant, /id="ocr(?:Camera|Galeri)"|\bcapture=/);
assert.match(customerForm, /id="referenceImageInput"[^>]*accept="image\/\*,application\/pdf"[^>]*multiple/);
assert.match(customerForm, /onclick="openCustomerReferencePicker\(\)"/);
assert.doesNotMatch(customerForm, /onclick="openCustomerReference(?:Camera|Gallery)\(\)"/);
assert.match(mobile, /id="imgInput"[^>]*accept="image\/\*,application\/pdf"[^>]*multiple/);
assert.match(mobile, /<button type="button" class="img-upload-btn"[^>]*document\.getElementById\('imgInput'\)\.click\(\)/);
assert.match(shop, /const RASTER_IMAGE_ACCEPT = 'image\/\*,application\/pdf'/);
assert.match(shop, /id="checkoutPaymentProof"[^>]*accept="\$\{RASTER_IMAGE_ACCEPT\}"/);
assert.match(shop, /document\.getElementById\('checkoutPaymentProof'\)\.click\(\)/);
assert.match(shop, /checkoutItemFileLabel\$\{i\}" class="checkout-file-label" onclick="document\.getElementById\('checkoutItemFiles\$\{i\}'\)\.click\(\)"/);
assert.match(shop, /Maksimal 5 logo atau gambar referensi per item/);
assert.doesNotMatch(shop, /filterRasterImageInput\(document\.getElementById\('checkoutItemFiles' \+ i\)\)\.slice\(0, 5\)/);
assert.match(perspective, /class="perspective-photo-input" type="file" accept="image\/\*,application\/pdf"/);
assert.match(remnants, /id="remnantPreviewFile"[^>]*accept="image\/\*,application\/pdf"/);
assert.doesNotMatch(remnants, /id="remnantPreviewFile"[^>]*\bmultiple\b/);

/** Caption fail-visible: PDF hanya memunculkan chooser dan ditolak sebelum preview atau upload. */
assert.match(dashboard, /function getPickerImageFiles[\s\S]{0,900}harus berupa JPG, PNG, atau WebP/);
assert.match(assistant, /function assistantPickerImages[\s\S]{0,700}harus berupa JPG, PNG, atau WebP/);
assert.match(mobile, /Gambar referensi harus berupa JPG, PNG, WebP, atau GIF/);
assert.match(shop, /function filterRasterImageInput[\s\S]{0,700}Hanya file JPG, PNG, atau WEBP/);

/** Caption backend: endpoint yang tersentuh memeriksa byte, MIME isi, dan hasil decode sebelum menyimpan. */
for (const source of [qcUpload, sqReferenceUpload]) {
  assert.match(source, /12 \* 1024 \* 1024/);
  assert.match(source, /finfo_file/);
  assert.match(source, /getimagesize/);
}
assert.match(designReferenceUpload, /12 \* 1024 \* 1024/);
assert.match(designReferenceUpload, /finfo_file/);
assert.match(designReferenceUpload, /getimagesize/);

console.log('system-image-picker-contract: chooser native, pengecualian kamera, dan validasi gambar terlindungi');

// Caption konsumsi: kontrak tombol bukti baru ikut gerbang chooser sistem utama.
require('./consumption-reminder-contract.test.js');
