'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const desktop = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const mobile = fs.readFileSync(path.join(root, 'nota-mobile.php'), 'utf8');
const sendNota = fs.readFileSync(path.join(root, 'send-nota.php'), 'utf8');
const readyTemplate = fs.readFileSync(path.join(root, 'templates/nota-siap-jemput.php'), 'utf8');
const readyWorker = fs.readFileSync(path.join(root, 'tools', 'send-ready-pickup-nota.php'), 'utf8');
const qcUpload = fs.readFileSync(path.join(root, 'upload-qc-photo.php'), 'utf8');
const standaloneNota = fs.readFileSync(path.join(root, 'nota-print.php'), 'utf8');
const pdfNota = fs.readFileSync(path.join(root, 'nota-pdf.php'), 'utf8');

// Caption: formatter cetak diuji langsung terhadap angka geometri panjang yang pernah bocor ke Nota.
const formatterSource = desktop.match(/function printDimensionValue\(value\) \{[\s\S]*?^\}/m)?.[0];
assert.ok(formatterSource, 'formatter ukuran cetak harus tersedia');
const printDimensionValue = Function(`${formatterSource}; return printDimensionValue;`)();
assert.equal(printDimensionValue(59.18159), '59,2');
assert.equal(printDimensionValue(59.9186), '59,9');
assert.equal(printDimensionValue(67.9754), '68');
assert.equal(printDimensionValue(76.9093), '76,9');
assert.equal(printDimensionValue(97), '97');
assert.equal((desktop.match(/const fn = printDimensionValue;/g) || []).length, 2, 'RAB dan Nota premium memakai formatter yang sama');

// Caption: presentasi dokumen diuji sebagai fungsi agar Polygon benar-benar menerima warna dan badge ungu.
const presentationSource = desktop.match(/function printItemPresentation\(item, index = 0\) \{[\s\S]*?^\}/m)?.[0];
assert.ok(presentationSource, 'presentasi item cetak harus tersedia');
const printItemPresentation = Function(
  'isStairItem',
  'isPolygonItem',
  `${presentationSource}; return printItemPresentation;`,
)(item => item?.jenis === 'tangga', item => item?.jenis === 'polygon');
const polygonPresentation = printItemPresentation({ jenis: 'polygon' }, 0);
assert.equal(polygonPresentation.background, '#faf5ff');
assert.match(polygonPresentation.numberAccent, /#a855f7/);
assert.match(polygonPresentation.badgeHtml, />Polygon<\/span>/);

// Caption: Tangga cyan dan Polygon ungu tetap dikenali melalui badge serta aksen kiri yang aman dicetak.
assert.match(desktop, /function printItemPresentation\(item, index = 0\)/);
assert.match(desktop, /border-left:4px solid #06b6d4/);
assert.match(desktop, /border-left:4px solid #a855f7/);
assert.match(desktop, />Tangga<\/span>/);
assert.match(desktop, />Polygon<\/span>/);
assert.match(readyTemplate, /class=\"stair-badge\">Tangga/);
assert.match(readyTemplate, /class=\"polygon-badge\">Polygon/);
assert.match(readyTemplate, /items tr\.is-stair td:first-child\{border-left:4px solid #06b6d4/);
assert.match(readyTemplate, /items tr\.is-polygon td:first-child\{border-left:4px solid #a855f7/);
assert.match(readyTemplate, /round\(\(float\)\$value, 1\)/);
assert.match(desktop, /function shapeDisplayDimensions\(item, materialSource = 'perusahaan'\)/);
assert.match(desktop, /item\.panjang = Math\.round\(profile\.widthCm \* 10\) \/ 10/);
assert.match(mobile, /item\.panjang = Math\.round\(profile\.widthCm \* 10\) \/ 10/);
assert.equal((desktop.match(/const detailShape = shapeDisplayDimensions\(it,/g) || []).length, 2, 'detail Nota dan SQ memakai formatter bentuk yang sama');

// Caption: total SQ bukan table footer agar browser tidak mengulangnya sebelum semua item selesai dicetak.
const premiumSq = desktop.slice(desktop.indexOf("id: 'sq_rab_premium'"), desktop.indexOf("id: 'nota_default'"));
assert.match(premiumSq, /<tbody class="sq-summary-rows">/);
assert.match(premiumSq, /\.sq-summary-rows\{break-inside:avoid;page-break-inside:avoid\}/);
assert.doesNotMatch(premiumSq, /<tfoot>/);
assert.match(premiumSq, /Total Qty<\/td><td[^>]*>\$\{qtyTotal\}<\/td><td[^>]*>Sub Total/);
assert.equal((premiumSq.match(/>Total Qty<\/td>/g) || []).length, 1, 'Total Qty hanya muncul sekali pada baris Sub Total');

// Caption: biaya tambahan pada seluruh Nota menjadi baris rincian dengan Qty dan Harga/PCS kosong, bukan ringkasan di bawah subtotal.
const premiumNota = desktop.slice(desktop.indexOf("id: 'nota_premium'"), desktop.indexOf("id: 'gt_default'"));
assert.match(premiumNota, />Deskripsi<\/th>/);
assert.doesNotMatch(premiumNota, /Deskripsi Ukuran/);
assert.match(premiumNota, /data-nota-extra-charge="true"/);
assert.doesNotMatch(premiumNota, /Subtotal Ukuran/);
assert.match(readyTemplate, />Deskripsi<\/th>/);
assert.match(readyTemplate, /class="extra-charge"/);
assert.doesNotMatch(readyTemplate, /Subtotal ukuran/i);
assert.match(standaloneNota, />Deskripsi<\/th>/);
assert.match(standaloneNota, /class="extra-charge"/);
assert.doesNotMatch(standaloneNota, /Subtotal Ukuran/);
assert.match(pdfNota, /\$headers = \['No', 'Deskripsi'/);
assert.match(pdfNota, /kolom Qty dan Harga\/PCS sengaja kosong/);
assert.doesNotMatch(pdfNota, /Subtotal Ukuran/);
// Tinggi gambar mengikuti seluruh lembar, termasuk biaya tambahan, catatan dan QRIS.
assert.match(readyWorker, /sheet\.screenshot\(\{type:'png'\}\)/);
assert.match(readyWorker, /readyNotaRender\(readyNotaHtml\(\$jobId\), \$imagePath\)/);
assert.doesNotMatch(readyWorker, /127\.0\.0\.1:3003|\/home\/barokah/);
assert.match(readyWorker, /offline:true/);
assert.match(readyWorker, /root\.querySelector\('\[data-job-qris\] img'\)/);
// Nota manual, otomatis dan antrean lama mencegah dua kiriman pada konfirmasi yang sama.
assert.ok(readyWorker.indexOf('flock($lock') < readyWorker.indexOf('$existingImage = readyNotaExistingImage'));
assert.match(readyWorker, /nota_already_published[\s\S]+nota_already_queued[\s\S]+stage_not_pending[\s\S]+sendWaToGrup/);
assert.match(readyWorker, /'_strict_session' => true/);
assert.match(sendNota, /\$publishLock = acquireNotaPublishLock\(\$jobId\);[\s\S]*?if \(\$onlyIfUnsent\)/);
assert.match(qcUpload, /'qc_nota'[\s\S]*?\$notaAutoScheduled = \$notaExit === 0/);

// Caption: editor membedakan subtotal barang dari grand total setelah biaya tambahan dan diskon.
assert.match(desktop, /Sub Total: <span id="qtSubTotal"/);
assert.match(desktop, /Grand Total: <span id="qtGrandTotal"/);
assert.match(desktop, /const subTotal = itemSubtotal\(qtItems\)/);
assert.match(desktop, /subTotalEl\.textContent = formatCurrency\(subTotal\)/);
// Caption: kontrol ukuran SQ ringkas; satu chooser Foto Ukuran AI berada di kepala tabel, sedangkan bentuk ada dalam satu menu.
const quotationEditor = desktop.slice(desktop.indexOf('function openQuotationModal('), desktop.indexOf('async function _sqPasteFallbackRef'));
assert.match(quotationEditor, /Ukuran & Harga[\s\S]*Foto Ukuran AI[\s\S]*Daftar Harga/);
assert.doesNotMatch(quotationEditor, /qtOcr(?:Camera|Galeri)/);
assert.match(quotationEditor, /id="qtSizeMenu"[\s\S]*>\+ Ukuran<\/summary>/);
assert.match(quotationEditor, />\+ Kotak<\/button>/);
assert.match(quotationEditor, />\+ Tangga<\/button>/);
assert.match(quotationEditor, />\+ Polygon<\/button>/);
assert.match(quotationEditor, />\+ Mal<\/button>/);
assert.doesNotMatch(quotationEditor, />\+ Tambah Baris<\/button>/);
assert.doesNotMatch(quotationEditor, />\+ Tambah Tangga<\/button>/);
const defaultSq = desktop.slice(desktop.indexOf("id: 'sq_default'"), desktop.indexOf("id: 'sq_rab_premium'"));
assert.equal((defaultSq.match(/>Total Qty<\/td>/g) || []).length, 1, 'SQ Default juga memakai satu baris ringkasan');
assert.match(defaultSq, /Total Qty<\/td><td[^>]*>\$\{qtyTotal\}<\/td>[\s\S]*Sub Total/);

// Caption: tombol, handler browser, endpoint, dan Nota otomatis sama-sama menolak baris tanpa harga.
assert.match(desktop, /function jobMissingPriceRows\(job\)/);
assert.match(desktop, /function ensureJobHasPrices\(job, action = 'mencetak atau mengirim Nota'\)/);
assert.match(desktop, /Cetak · Harga belum lengkap/);
assert.match(desktop, /Kirim Nota · Harga belum lengkap/);
assert.match(desktop, /if \(!ensureJobHasPrices\(j, 'mengirim Nota'\)\) return null;/);
assert.match(desktop, /if \(!ensureJobHasPrices\(job, 'mencetak dokumen'\)\) return;/);
assert.match(desktop, /role === 'job_finishing'[\s\S]+?job\?\.status === 'SELESAI'[\s\S]+?add\('nota'\)/);
assert.match(sendNota, /NotaPriceGuard::missingPriceRows/);
assert.match(sendNota, /Lengkapi harga sebelum mengirim Nota/);
assert.match(readyTemplate, /NotaPriceGuard::missingPriceRows/);

// Caption: asal kiriman harus konsisten dari tombol sampai antrean langsung dan titipan sales.
assert.match(desktop, /if \(automatic\) fd.append\('onlyIfUnsent', '1'\)/);
assert.match(sendNota, /\$notaKind = \$onlyIfUnsent \? CUSTOMER_MESSAGE_KIND_NOTA : CUSTOMER_MESSAGE_KIND_NOTA_MANUAL;/);
assert.match(sendNota, /if \(!customerMessageAllowed\(\$job, \$notaKind\)\)/);
assert.equal((sendNota.match(/'_customer_message_kind' => \$notaKind,/g) || []).length, 4);
assert.match(readyWorker, /customerMessageAllowed\(\$job, CUSTOMER_MESSAGE_KIND_NOTA\)/);
assert.match(qcUpload, /\$notaAutoSkipped = !customerMessageAllowed\(\$job, CUSTOMER_MESSAGE_KIND_NOTA\)/);

console.log('nota-print-contract: pembulatan, baris biaya, penanda bentuk, dan wajib harga lulus');
