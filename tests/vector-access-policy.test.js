'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const policy = require('../assets/js/vector-access-policy.js');

// Caption: hanya tiga posisi operasional yang boleh menerima file ukuran.
assert.equal(policy.canRoleDownload({ activeRole: 'job_admin' }), true);
assert.equal(policy.canRoleDownload({ activeRole: 'job_produksi' }), true);
assert.equal(policy.canRoleDownload({ accountRole: 'desainer' }), true);
assert.equal(policy.canRoleDownload({ permissions: '["job_desainer"]' }), true);
assert.equal(policy.canRoleDownload({ activeRole: 'job_finance' }), false);
assert.equal(policy.canRoleDownload({ activeRole: 'job_finishing' }), false);

// Caption: Proses Cutting menjadi batas inklusif sampai status akhir Selesai.
['DP_MASUK', 'PROSES_DESAIN', 'REVIEW_DESAIN', 'SVG_TO_DXF', 'ANTRI_CUTTING', ''].forEach(status => {
  assert.equal(policy.isStatusDownloadable(status), true, `${status || '(kosong)'} seharusnya boleh`);
});
['PROSES_CUTTING', 'FINISHING', 'QC', 'SIAP_JEMPUT', 'DALAM_PENGANTARAN', 'SELESAI'].forEach(status => {
  assert.equal(policy.isStatusDownloadable(status), false, `${status} seharusnya dikunci`);
});

// Caption: frontend ukuran menawarkan DXF dan PDF foto 1:1; tautan SVG desain lain tidak ikut disentuh.
const adminSource = fs.readFileSync(path.join(__dirname, '..', 'index.html'), 'utf8');
const designerSource = fs.readFileSync(path.join(__dirname, '..', 'desainer', 'index.html'), 'utf8');
assert.doesNotMatch(adminSource, /downloadSizeVector\([^)]*['"]svg['"]/);
assert.doesNotMatch(designerSource, /downloadDesignerSizeVector\(['"]svg['"]\)/);
assert.match(adminSource, /onclick="downloadSizeVector\('[^']+',\$\{id\}\)"[^>]*>⬇ DXF<\/button>/);
assert.match(designerSource, /onclick="downloadDesignerSizeVector\(\)"[^>]*>⬇ DXF<\/button>/);
assert.match(adminSource, /onclick="downloadReferencePdf\('[^']+',\$\{id\},this\)"[^>]*>⬇ PDF Foto 1:1<\/button>/);
assert.match(designerSource, /onclick="downloadDesignerReferencePdf\(this\)"[^>]*>⬇ PDF Foto 1:1<\/button>/);

console.log('vector-access-policy: semua pengujian lulus');
