'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const cropper = require('../assets/js/image-cropper.js');

const root = path.join(__dirname, '..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');
const source = read('assets/js/image-cropper.js');
const styles = read('assets/css/image-cropper.css');
const dashboard = read('index.html');
const mobile = read('nota-mobile.php');
const assistant = read('asisten/index.html');
const customer = read('form-pelanggan/index.html');

/** Caption geometri: koordinat crop harus tetap di dalam gambar dan tidak boleh menjadi garis nol piksel. */
assert.deepEqual(
  cropper.normalizeSelection({x:-2,y:.95,width:.5,height:.2}),
  {x:0,y:.8,width:.5,height:.2},
);
assert.deepEqual(
  cropper.selectionToPixels({x:.25,y:.1,width:.5,height:.75}, 1200, 800),
  {x:300,y:80,width:600,height:600},
);
assert.equal(cropper.OVERLAY_ALPHA, 0.7);

/** Caption teks: nilai dari gesture dibatasi agar teks tetap terlihat dan tidak menutup seluruh gambar. */
assert.deepEqual(
  cropper.normalizeTextOverlay({text:'  Ukuran 120 cm  ',x:2,y:-1,size:5}),
  {text:'Ukuran 120 cm',x:1,y:0,size:cropper.MAX_TEXT_SIZE},
);
assert.equal(cropper.normalizeTextOverlay({text:'   ',x:.5,y:.5,size:.1}), null);

/** Caption visual: gambar digambar utuh lebih dahulu, lalu hanya empat sisi luar menerima overlay 70%. */
assert.match(source, /context\.drawImage\(loadedImage, 0, 0, frame\.width, frame\.height\)/);
assert.match(source, /context\.fillStyle = `rgba\(0, 0, 0, \$\{OVERLAY_ALPHA\}\)`/);
assert.equal((source.match(/context\.fillRect\(/g) || []).length >= 5, true);
assert.match(source, /Area terang akan disimpan\. Area gelap 70% akan dibuang\./);
assert.match(source, /canvas\.addEventListener\('pointerdown'/);
assert.match(source, /canvas\.addEventListener\('keydown'/);
assert.match(source, /dialog\.addEventListener\('cancel'/);
assert.match(source, /Pakai gambar penuh/);

/** Caption anotasi: teks punya kontrol nyata, drag, pinch dua jari, fallback keyboard, dan ikut diekspor. */
assert.match(source, /class="image-cropper-text-add"/);
assert.match(source, /class="image-cropper-text-size"/);
assert.match(source, /class="image-cropper-text-delete"/);
assert.match(source, /activePointers\.size === 2/);
assert.match(source, /pinch\.textOverlay\.size \* \(distance \/ pinch\.distance\)/);
assert.match(source, /drag\.action === 'text'/);
assert.match(source, /createCroppedFile\(file, loadedImage, selection, textOverlay\)/);
assert.match(source, /context\.strokeText\(safe\.text/);

/** Caption kursor: kelas modal mematikan pointer hias yang tidak dapat masuk ke top layer dialog. */
assert.match(source, /classList\.add\('image-cropper-open'\)/);
assert.match(source, /classList\.toggle\([\s\S]{0,80}'image-cropper-open'/);
assert.match(styles, /html\.image-cropper-open \.bcm-kursor\s*\{[\s\S]{0,80}display:\s*none !important/);
assert.match(styles, /html\.bcm-kursor-ready\.image-cropper-open \.image-cropper-canvas/);

/** Caption integrasi: semua pintu referensi memuat editor bersama sebelum request upload dijalankan. */
for (const page of [dashboard, mobile, assistant, customer]) {
  assert.match(page, /assets\/css\/image-cropper\.css\?v=1\.1\.0/);
  assert.match(page, /assets\/js\/image-cropper\.js\?v=1\.1\.0/);
}
assert.match(dashboard, /async function handleImageUpload[\s\S]{0,700}await cropReferenceFiles\(selectedFiles\)[\s\S]{0,1300}fetch\('\/upload-design-ref\.php'/);
assert.match(dashboard, /async function addQtRefImages[\s\S]{0,500}await cropReferenceFiles\(selectedFiles[\s\S]{0,900}fetch\('\/japi\/upload-sq-ref\.php'/);
assert.match(mobile, /async function handleImgs[\s\S]{0,1800}ImageCropper\.cropFiles[\s\S]{0,1500}fetch\('\/upload-design-ref\.php'/);
assert.match(assistant, /async function onRefFileSelect[\s\S]{0,700}ImageCropper\.cropFiles[\s\S]{0,300}uploadRefImage/);
assert.match(customer, /async function addCustomerReferenceImages[\s\S]{0,1300}ImageCropper\.cropFiles[\s\S]{0,400}uploadCustomerReferenceFiles/);
assert.match(customer, /async function captureCustomerReferencePhoto[\s\S]{0,1500}ImageCropper\.open[\s\S]{0,500}uploadCustomerReferenceFile/);

/** Caption mobile: dialog tidak meluber, tombol sentuh cukup besar, dan fokus keyboard tetap terlihat. */
assert.match(styles, /min-height:\s*44px/);
assert.match(styles, /\.image-cropper-canvas:focus-visible/);
assert.match(styles, /@media \(max-width: 680px\)/);
assert.match(styles, /max-height:\s*100dvh/);
assert.match(styles, /\.image-cropper-text-settings\[hidden\]/);
assert.match(styles, /@media \(prefers-reduced-motion: reduce\)/);

console.log('image-cropper: crop, teks pinch, kursor modal, keyboard, mobile, dan lima alur referensi terjaga');
