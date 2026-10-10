'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const quality = require('../assets/js/designer-image-quality.js');

const designerPortal = fs.readFileSync(path.join(__dirname, '..', 'desainer', 'index.html'), 'utf8');
const submitEndpoint = fs.readFileSync(path.join(__dirname, '..', 'submit-design.php'), 'utf8');

// Caption: mode Normal merupakan kontrak lama yang tidak boleh berubah diam-diam.
assert.equal(quality.MODES.normal.maxWidth, 1200);
assert.equal(quality.MODES.normal.sourceQuality, 0.85);
assert.equal(quality.MODES.normal.outputQuality, 0.88);

// Caption: HD memakai sekitar delapan kali piksel Normal tanpa mengubah rasio gambar.
const normalSize = quality.fitWithinMode(4000, 2000, 'normal');
const hdSize = quality.fitWithinMode(4000, 2000, 'hd');
assert.deepEqual(normalSize, { width: 1200, height: 600 });
assert.deepEqual(hdSize, { width: 3400, height: 1700 });
const pixelRatio = (hdSize.width * hdSize.height) / (normalSize.width * normalSize.height);
assert.ok(Math.abs(pixelRatio - 8) < 0.05, `rasio piksel HD harus sekitar 8x, aktual ${pixelRatio}`);
assert.equal(quality.MODES.hd.detailMultiplier, 8);
assert.equal(quality.MODES.hd.sourceQuality, 0.98);
assert.equal(quality.MODES.hd.outputQuality, 0.96);

// Caption: gambar kecil tidak di-upscale karena pembesaran tidak menambah detail asli.
assert.deepEqual(quality.fitWithinMode(900, 450, 'hd'), { width: 900, height: 450 });
assert.equal(quality.getMode('mode-rusak'), quality.MODES.normal);

// Caption: portal wajib menyediakan tombol HD dan memproses ulang file asli saat mode berubah.
assert.match(designerPortal, /id="designHdToggle"[\s\S]{0,220}onclick="toggleDesignHdMode\(\)"/);
assert.match(designerPortal, /function toggleDesignHdMode\(\)[\s\S]{0,600}processJpgFile\(jpgOriginalFile\)/);
assert.match(designerPortal, /DesignerImageQuality\.fitWithinMode/);
assert.match(designerPortal, /qualityMode: qualityMode\.key/);
assert.match(submitEndpoint, /\$qualityMode === 'hd' \? 3400 : 1200/);

console.log('designer-image-quality: Normal tetap 1200px dan HD memberi sekitar 8x piksel');
