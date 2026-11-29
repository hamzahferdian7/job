'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const dashboard = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const jobsApi = fs.readFileSync(path.join(root, 'japi', 'jobs.php'), 'utf8');
const draftSender = fs.readFileSync(path.join(root, 'send-draft.php'), 'utf8');
const waSettings = fs.readFileSync(path.join(root, 'wa-settings.php'), 'utf8');
const fallbackService = fs.readFileSync(path.join(root, 'app', 'WhatsApp', 'DesignerDeliveryFallback.php'), 'utf8');
const groupFallbackService = fs.readFileSync(path.join(root, 'app', 'WhatsApp', 'GroupDeliveryFallback.php'), 'utf8');
const groupDeliveryService = fs.readFileSync(path.join(root, 'app', 'Design', 'DesignDraftDeliveryService.php'), 'utf8');
const fallbackDocs = fs.readFileSync(path.join(root, 'docs', 'WHATSAPP-FALLBACK.md'), 'utf8');
const agentMemory = fs.readFileSync(path.join(root, 'AGENTS.md'), 'utf8');
const submitDesign = fs.readFileSync(path.join(root, 'submit-design.php'), 'utf8');
const waSender = fs.readFileSync(path.join(root, 'db.php'), 'utf8');

/**
 * Caption: mengambil isi fungsi UI secara terbatas agar tes dapat memastikan
 * aksi kartu normal dan bypass khusus super admin dapat diuji secara terpisah.
 */
function functionBody(source, name) {
  const start = source.indexOf(`function ${name}(`);
  assert.notEqual(start, -1, `Fungsi ${name} harus tersedia.`);
  const nextFunction = source.indexOf('\nfunction ', start + 1);
  return source.slice(start, nextFunction === -1 ? source.length : nextFunction);
}

const dpAdvance = functionBody(dashboard, 'naikkanDpMasuk');
assert.match(dpAdvance, /Kirim ke Joko\?/);
assert.match(dpAdvance, /Pengaturan WA Desainer BCM/);
assert.match(dpAdvance, /WA sales\/admin pemilik nota/);
assert.match(dpAdvance, /advanceDpMasukWithoutJoko\(\$\{id\},this\)/);
assert.match(dpAdvance, /kirimKeJoko\(\$\{id\},this\)/);
assert.doesNotMatch(dashboard, /naikkanClicks/);

// Caption: pilihan Tidak membawa keputusan eksplisit, sedangkan pilihan Ya
// memakai endpoint draft yang sama dengan grup dan hanya mengganti mode tujuan.
const skipJoko = functionBody(dashboard, 'advanceDpMasukWithoutJoko');
assert.match(skipJoko, /dp_designer_action: 'skip_joko'/);
assert.doesNotMatch(skipJoko, /send-draft\.php|kirimKeJoko|sendWa/);
const sharedSender = functionBody(dashboard, 'kirimDraftDesain');
assert.match(sharedSender, /recipient === 'group' && !sendState\.enabled/);
assert.match(sharedSender, /body: JSON\.stringify\(\{ jobOrderId: jobId, recipient \}\)/);
assert.match(draftSender, /draftDesignerRecipient\(\s*\(string\)\(\$body\['recipient'\]/);
assert.match(draftSender, /'number'\s*=>\s*\$deliveryTarget/);
assert.match(draftSender, /\$preferredSession = findWaSessionForSales\(\$pdo, \$salesName\)/);
assert.match(draftSender, /\$recipient\['mode'\] === 'joko' && !\$preferredSession/);
assert.match(draftSender, /draftDesignerResolveDelivery\(/);
assert.match(draftSender, /draftDesignerMessageForRoute\(/);
assert.match(draftSender, /DraftReferenceMedia::prepare\(/);
assert.match(draftSender, /'caption'\s*=>\s*\$outgoingText/);
assert.match(fallbackService, /'mode' => 'sales_handoff'[\s\S]{0,160}'session' => 'main'/);
assert.match(fallbackService, /'mode' => 'main_handoff'[\s\S]{0,160}'target_number' => \$mainPhone/);
assert.match(fallbackService, /mb_strimwidth\(\$text, 0, 72/);
assert.match(fallbackService, /wa_main_phone_cached/);
assert.match(groupFallbackService, /\[trim\(\(string\)\$ownerSession\), 'main'\]/);
assert.match(groupDeliveryService, /'_session_candidates'\s*=>\s*\$sessionCandidates/);
assert.match(groupDeliveryService, /draftGroupSessionCandidates\(\$preferredSession\)/);
assert.match(submitDesign, /'_session_candidates'\s*=>\s*\$groupSessionCandidates/);
assert.match(submitDesign, /draftGroupSessionCandidates\(\$sendSession \?: \$preferredSession\)/);
assert.match(waSender, /function waExplicitSessionCandidates\(/);
assert.match(waSender, /\$sessionCandidates \?: getWaSessionOrder\(\$preferredSession\)/);
assert.match(waSender, /unset\(\$payload\['_session_candidates'\]\)/);
assert.match(fallbackDocs, /sesi sales dan WA Utama sama-sama offline/);
assert.match(agentMemory, /Kontrak fallback WA berbasis identitas wajib/);
assert.match(dashboard, /id="waDesainerBcm"[\s\S]{0,500}testWaGroup\('bcm'\)/);
assert.match(dashboard, /desainer_bcm:\s+document\.getElementById\('waDesainerBcm'\)/);
assert.match(waSettings, /'desainer_bcm'\s*=>\s*BCM_DESIGNER_JOKO\['number'\]/);
assert.match(waSettings, /\$allowed = \[[^\]]*'desainer_bcm'/);

// Caption: bypass hanya ada pada segitiga kecil di sisi kanan daftar job;
// tombol setelah detail kartu dibuka tetap mengikuti prosedur normal.
const adminBypass = functionBody(dashboard, 'adminBypassStatus');
assert.match(adminBypass, /getJobRole\(\) !== 'job_admin'/);
assert.match(adminBypass, /admin_bypass: true/);
assert.doesNotMatch(adminBypass, /send-draft\.php|kirimKeDesainer|sendWa/);
const outsideListButtons = functionBody(dashboard, 'renderJobList');
assert.match(outsideListButtons, /segitiga kecil di sisi kanan daftar job/);
assert.match(outsideListButtons, /getJobRole\(\) === 'job_admin'[\s\S]{0,180}adminBypassStatus\(\$\{j\.id\},'advance'\)/);
const detailButtonsStart = dashboard.indexOf('// Caption: tombol status setelah kartu detail dibuka');
const detailButtons = dashboard.slice(detailButtonsStart, dashboard.indexOf('const missingPriceRows', detailButtonsStart));
assert.doesNotMatch(detailButtons, /adminBypassStatus/);
assert.match(detailButtons, /naikkanDpMasuk\(\$\{j\.id\},this\)/);
assert.match(detailButtons, /openPelunasanModal\(\$\{j\.id\}\)/);
assert.doesNotMatch(functionBody(dashboard, 'renderProduksiView'), /adminBypassStatus/);

// Caption: JWT super admin menjadi satu-satunya sumber hak bypass di backend.
assert.match(jobsApi, /\$adminBypass = \$isAdmin && !empty\(\$actionBody\['admin_bypass'\]\)/);
assert.match(
  jobsApi,
  /\$skipJoko = \$action === 'advance'[\s\S]{0,260}'skip_joko'/,
);
assert.match(
  jobsApi,
  /!\$adminBypass && !\$skipJoko && \$action === 'advance' && \$fromStatus === 'DP_MASUK'[\s\S]{0,240}Pilih kirim ke Joko/,
);
assert.match(
  jobsApi,
  /\(\$job\['status'\] \?\? ''\) === 'DP_MASUK'[\s\S]{0,300}array_key_exists\('status', \$body\)[\s\S]{0,300}Kirim job ke Grup Desain/,
);
assert.match(
  jobsApi,
  /if \(!\$adminBypass\) \{[\s\S]{0,180}shopNotifyWaGroupForJob/,
);

console.log('wa-draft-gate: tombol DP memilih kirim Joko atau naik tanpa WA, tujuan tetap dikunci server');
