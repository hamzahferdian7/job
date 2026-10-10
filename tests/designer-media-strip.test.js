'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const portal = fs.readFileSync(path.join(__dirname, '..', 'desainer', 'index.html'), 'utf8');
const endpoint = fs.readFileSync(path.join(__dirname, '..', 'designer-jobs.php'), 'utf8');

// Caption: API portal harus mengirim sumber gambar referensi dari nota.
assert.match(endpoint, /jo\.desain_referensi/);
assert.doesNotMatch(endpoint, /jo\.design_file/);

// Caption: strip hanya membuat kartu Referensi dan desain yang benar-benar approved.
assert.match(portal, /function designerMediaSectionHtml\(job, submissions\)/);
assert.match(portal, /find\(item => Number\(item\.is_approved\) === 1\)/);
assert.match(portal, /designerMediaCard\(approved\.jpg_url, 'Desain Disetujui'\)/);
assert.match(portal, /designerReferenceCard\(references\)/);
assert.doesNotMatch(portal, /designerMediaSectionHtml[\s\S]{0,900}(Foto Siap Jemput|Foto Selesai)/);

// Caption: setiap URL gambar dipindahkan melalui dataset dan di-escape sebelum dirender.
assert.match(portal, /data-src="\$\{attrEsc\(src\)\}"/);
assert.match(portal, /data-images="\$\{attrEsc\(JSON\.stringify\(refs\)\)\}"/);

console.log('designer-media-strip: hanya Referensi dan Desain Disetujui yang tampil');
