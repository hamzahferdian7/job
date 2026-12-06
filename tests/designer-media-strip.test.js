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

// Daftar memakai ID persetujuan atau path persetujuan lama dari nota yang sama.
assert.match(endpoint, /LEFT JOIN DesignSubmissions approved ON approved\.job_order_id = jo\.id/);
assert.match(endpoint, /COALESCE\(NULLIF\(\{\$approvedId\}, 0\),/);
assert.match(endpoint, /candidate\.job_order_id = jo\.id\s+AND NULLIF\(jo\.foto_approved, ''\) IN/);
assert.match(endpoint, /\['approved_thumb_url'\] = designImageUrl\(/);
assert.match(endpoint, /galleryThumbUrl\(\$path, 320\)/);

// Gambar daftar dipilih oleh picture hanya pada lebar desktop.
const cardPreviews = portal.slice(portal.indexOf('function designerJobPreviews('), portal.indexOf('function jobCardHtml('));
assert.match(cardPreviews, /\[job\.approved_thumb_url, 'Desain Disetujui'\]/);
assert.match(cardPreviews, /<source media="\(min-width: 1180px\)" srcset=/);
assert.match(cardPreviews, /<img alt="" loading="lazy"/);
assert.doesNotMatch(cardPreviews, /<img[^>]*\ssrc=/);
assert.match(portal, /\$\{designerJobPreviews\(j\)\}/);

console.log('designer-media-strip: thumbnail Referensi dan Desain Disetujui hanya dimuat di desktop');
