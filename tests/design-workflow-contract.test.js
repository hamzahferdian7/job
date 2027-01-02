'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');

const payment = read('app/PaymentReconciliation/PaymentReconciliationService.php');
const repository = read('app/Design/DesignWorkflowRepository.php');
const draft = read('app/Design/DesignDraftDeliveryService.php');
const production = read('app/Design/ProductionDeliveryService.php');
const sendDraft = read('send-draft.php');
const sendCustomer = read('kirim-pelanggan.php');
const sendProduction = read('kirim-produksi.php');
const submitDesign = read('submit-design.php');
const webhook = read('api/webhooks/whatsapp/index.php');
const endpoint = read('japi/design-notifications.php');
const dashboard = read('index.html');
const popupJs = read('assets/js/design-notifications.js');
const popupCss = read('assets/css/design-notifications.css');
const reconciliationUi = read('assets/js/payment-reconciliation.js');
const fallbackDocs = read('docs/WHATSAPP-FALLBACK.md');
const pending = read('japi/wa-pending.php');
const db = read('db.php');
const reconciliationDocs = read('docs/BRIMO-PAYMENT-RECONCILIATION.md');

// Caption rekonsiliasi: intent dibuat atomik, sedangkan kirim WA baru berjalan setelah commit.
assert.match(payment, /QUOTE_DESIGN_DISPATCH/);
assert.match(payment, /!empty\(\$conversion\['created'\]\) && !empty\(\$conversion\['has_references'\]\)/);
assert.ok(payment.indexOf('$this->pdo->commit();') < payment.indexOf('dispatchQueuedDesign'), 'Pengiriman desain wajib berada sesudah commit pembayaran.');
assert.match(payment, /dispatchQueuedDesign[\s\S]+?finishAttempt\(\$eventKey, false/);
assert.match(repository, /retryableAttemptKeys/);
assert.match(payment, /design_dispatch_checked/);
assert.match(reconciliationUi, /design_dispatch_accepted/);
assert.match(payment, /private const SCHEMA_VERSION = '10'/);
assert.match(draft, /status='PROSES_DESAIN'[\s\S]+?status='DP_MASUK'/);
assert.match(draft, /accepted\(\$mediaResult\)/);
assert.match(draft, /'mediaUrl'\s*=>\s*\$referenceMedia\['media_url'\]/);
assert.match(draft, /'caption'\s*=>\s*\$message/);
assert.match(draft, /reference_buffered/);
assert.match(sendDraft, /new DesignDraftDeliveryService/);

// Caption pelanggan: hanya revisi yang terkirim langsung boleh menjadi desain yang disetujui otomatis.
assert.match(repository, /customer_delivery_state='SENT'/);
assert.match(repository, /ORDER BY customer_delivered_at DESC, id DESC/);
assert.match(sendCustomer, /markCustomerDelivery\(\$submissionId, 'MANUAL_PENDING'/);
assert.match(sendCustomer, /markCustomerDelivery\(\$submissionId, 'SENT'/);
assert.ok(sendCustomer.indexOf("if ($r['code'] !== 200)") < sendCustomer.indexOf("markCustomerDelivery($submissionId, 'SENT'"));
assert.match(payment, /CustomerDesignApproval::parse/);
assert.ok(payment.indexOf('CustomerDesignApproval::parse') < payment.indexOf('$targets = $this->activeTargets($phone)'), 'Persetujuan harus diproses sebelum mesin bukti pembayaran.');
assert.match(payment, /\(\$approvalResult\['status'\] \?\? ''\) !== 'IGNORED'/);
assert.match(payment, /count\(\$targets\) > 1 && \$reference !== null/);
assert.match(payment, /latestDeliveredSubmission/);
assert.ok(payment.indexOf('if ($approvalOnly)') < payment.indexOf('$targets = $this->activeTargets($phone)'));
assert.match(payment, /\$input\['timestamp'\] < \(string\)\$submission\['customer_delivered_at'\]/);
assert.match(payment, /\$queued\['submission_id'\][\s\S]{0,180}APPROVAL_STALE/);
assert.match(webhook, /filter_var\(\$payload\['approval_only'\]/);
assert.match(production, /_strict_session/);
assert.match(production, /status='SVG_TO_DXF'[\s\S]+?status='REVIEW_DESAIN'/);
assert.match(production, /markApproved/);
// Balasan cutting menunggu perubahan status dan memakai rute identitas pemilik.
assert.ok(production.indexOf('if (!$advanced)') < production.indexOf('$this->sendApprovalReply('));
assert.match(production, /\$approvalReply = \$approvalExternalId\s*\? \$this->sendApprovalReply/);
assert.match(production, /sendApprovalReply[\s\S]+draftDesignerResolveDelivery[\s\S]+Baik, kami masukkan ke Antrian cutting/);
assert.match(production, /'message' => \$message,\s*'_strict_session' => true,[\s\S]+?'\/send-message', \$payload, "Balasan persetujuan desain/);
assert.match(production, /->track\(\$stageId, 'balasan_persetujuan', \$payload, false\)/);
// Tracking hanya menyusul balasan yang diterima dan tetap urut saat dicoba ulang.
assert.match(production, /if \(!\$this->accepted\(\$result\)\) throw [^\n]+\n\s+\$this->sendApprovalTracking\(/);
assert.match(production, /->track\(\$stageId, 'tracking_persetujuan', \$payload, false\)/);
assert.match(sendProduction, /->deliver\(\s*\$submissionId,\s*\(string\)\(\$user\['name'\] \?\? \$user\['username'\] \?\? 'system'\)\s*\)/);
assert.doesNotMatch(read('japi/jobs.php'), /sendApprovalTracking|ProductionDeliveryService/);
assert.match(db, /if \(!empty\(\$payload\['_after_wa_pending_id'\]\)\) \$sessions = \[\]/);
assert.match(db, /\$previousStatus === 'pending'[\s\S]+?\$previousStatus !== 'sent'[\s\S]+?unset\(\$payload\['_after_wa_pending_id'\]\)/);
assert.match(pending, /WHERE status = 'pending' ORDER BY created_at ASC, id ASC/);
assert.match(payment, /'approval_reply' => \$delivery\['approval_reply'\]/);
assert.match(webhook, /'approval_reply' => \$result\['approval_reply'\]/);
assert.match(sendProduction, /new ProductionDeliveryService/);
assert.match(webhook, /workflow'\] \?\? ''\) !== 'design_approval'/);

// Caption popup: notice persisten memiliki scope akun, state baca, SSE, keyboard, mobile, dan target sentuh.
assert.match(repository, /CREATE TABLE IF NOT EXISTS DesignSubmissionNotices/);
assert.match(repository, /CREATE TABLE IF NOT EXISTS DesignSubmissionNoticeReads/);
assert.match(repository, /design_workflow_schema_version/);
assert.match(repository, /dashboard_user_id/);
assert.match(repository, /LOWER\(TRIM\(COALESCE\(n\.sales_name/);
assert.match(submitDesign, /createSubmissionNotice/);
assert.match(submitDesign, /notifySSE\('design_submission_created'/);
assert.match(endpoint, /unreadNotices/);
assert.match(endpoint, /acknowledgeNotice/);
assert.match(endpoint, /\$previewSubmission\['id'\]\s*=\s*\$row\['submission_id'\]/);
assert.match(endpoint, /designImageUrl\(\$previewSubmission,\s*'',\s*900\)/);
assert.match(dashboard, /design-notifications\.css/);
assert.match(dashboard, /design-notifications\.js/);
assert.match(dashboard, /design_submission_created/);
assert.match(dashboard, /BcmDesignNotifications\?\.start/);
assert.match(popupJs, /if \(event\.key === 'Escape'/);
assert.match(popupJs, /trapFocus/);
assert.match(popupJs, /uiIsBusy/);
assert.match(popupJs, /state\.fetchPromise/);
assert.match(popupJs, /'loading'/);
assert.match(popupJs, /'empty'/);
assert.match(popupJs, /'error'/);
assert.match(popupCss, /min-height:\s*44px/);
assert.match(popupCss, /:focus-visible/);
assert.match(popupCss, /@media \(max-width: 760px\)/);
assert.match(popupCss, /@media \(max-width: 380px\)/);
assert.match(popupCss, /prefers-reduced-motion/);

assert.match(fallbackDocs, /rekonsiliasi/iu);
assert.match(reconciliationDocs, /referensi desain/iu);
assert.doesNotMatch(popupJs, /—/u);
assert.doesNotMatch(popupCss, /—/u);

console.log('design-workflow-contract: rekonsiliasi, approval, produksi, dan popup terkunci');
