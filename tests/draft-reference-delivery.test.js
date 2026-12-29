'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const sender = fs.readFileSync(path.join(root, 'send-draft.php'), 'utf8');
const groupDelivery = fs.readFileSync(path.join(root, 'app', 'Design', 'DesignDraftDeliveryService.php'), 'utf8');
const collage = fs.readFileSync(path.join(root, 'app', 'WhatsApp', 'DraftReferenceMedia.php'), 'utf8');
const repairTool = fs.readFileSync(path.join(root, 'tools', 'resend-missed-design-drafts.php'), 'utf8');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const mobileNota = fs.readFileSync(path.join(root, 'nota-mobile.php'), 'utf8');

// Caption: backend membaca ulang referensi dan menggabungkan media dengan
// rincian job menjadi satu chat untuk tujuan personal maupun grup desain.
assert.match(sender, /SELECT desain_referensi FROM JobDetails WHERE id=\? LIMIT 1/);
assert.match(sender, /QuotationMalReference::filterReferenceGallery\(\$designImages, \$job\['ukuran_items'\]/);
assert.match(sender, /\$recipient\['requires_reference'\] && !\$availableReferences[\s\S]{0,120}Gambar referensi belum dicantumkan/);
assert.match(sender, /DraftReferenceMedia::prepare\(/);
assert.match(sender, /\$sendEndpoint = \$referenceMedia \? '\/send-media' : '\/send-message'/);
assert.match(sender, /'mediaUrl'\s*=>\s*\$referenceMedia\['media_url'\]/);
assert.match(sender, /'caption'\s*=>\s*\$outgoingText/);
assert.match(sender, /'number'\s*=>\s*\$deliveryTarget/);
assert.match(sender, /'reference_sent' => \$referenceSent/);
assert.match(groupDelivery, /DraftReferenceMedia::prepare\(/);
assert.match(groupDelivery, /'caption' => \$message/);
assert.doesNotMatch(groupDelivery, /foreach \(\$mediaUrls/);
assert.match(repairTool, /DraftReferenceMedia::prepare\(/);
assert.match(repairTool, /'part' => 'collage_with_details'/);
assert.match(collage, /detectPlainBorderCrop/);
assert.match(collage, /drawTrimmedImage/);
assert.match(collage, /self::planScore\(\$left, \$sources\)/);
assert.match(collage, /MIN_COMPACT_ROW_HEIGHT/);

// Caption: penyimpanan form menunggu upload dan konfirmasi memperingatkan referensi kosong.
assert.match(dashboard, /const formImageUploadTasks = new Set\(\)/);
assert.match(dashboard, /await waitForFormImageUploads\(\)/);
assert.match(dashboard, /function jobDesignSendState\(job\)/);
assert.match(dashboard, /Gambar referensi belum dicantumkan/);
assert.match(dashboard, /if \(!sendState\.enabled\)/);
assert.match(dashboard, /disabled aria-disabled="true" title="\$\{designSendState\.reason\}"/);
assert.match(dashboard, /canEditJob\(j\) && canSeeFinance\(\)[\s\S]{0,220}openEdit\(\$\{j\.id\},\{focusReference:true\}\)"[^>]*>Masukkan referensi<\/button>/);
assert.match(dashboard, /if \(focusReference\) document\.querySelector\('#fImageInput \+ button'\)\?\.focus\(\)/);
assert.match(dashboard, /Referensi: \$\{Number\(data\.reference_sent/);
assert.match(dashboard, /function withoutMalDraftReferences\(references, items\)/);
assert.doesNotMatch(
  dashboard.slice(dashboard.indexOf('async function uploadPerspectiveReference'), dashboard.indexOf('function openPerspectiveReference')),
  /images\.push\(url\)/
);
assert.doesNotMatch(
  mobileNota.slice(mobileNota.indexOf('async function saveMobilePerspectiveReference'), mobileNota.indexOf('function openMobilePerspectiveReference')),
  /mImages\.push\(data\.url\)/
);

console.log('draft-reference-delivery: upload, kirim media, dan pelaporan referensi terjaga');
