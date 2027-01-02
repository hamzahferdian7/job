'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');
const service = read('app/PaymentReconciliation/PaymentReconciliationService.php');
const ambiguity = read('app/PaymentReconciliation/PaymentAmbiguity.php');
const parser = read('app/PaymentReconciliation/BrimoNotificationParser.php');
const listeners = read('app/PaymentReconciliation/BrimoListenerRepository.php');
const macroTemplateClass = read('app/PaymentReconciliation/MacroDroidTemplate.php');
const macroTemplate = read('templates/macrodroid-brimo-listener.mdr');
const identities = read('app/Identity/OperationalIdentityRegistry.php');
const brimo = read('api/webhooks/brimo/index.php');
const whatsapp = read('api/webhooks/whatsapp/index.php');
const brimoPublicRoute = read('japi/webhooks/brimo.php');
const whatsappPublicRoute = read('japi/webhooks/whatsapp.php');
const api = read('japi/payment-reconciliation.php');
const dashboard = read('payment-reconciliation/index.html');
const dashboardJs = read('assets/js/payment-reconciliation.js');
const dashboardCss = read('assets/css/payment-reconciliation.css');
const docs = read('docs/BRIMO-PAYMENT-RECONCILIATION.md');
const database = read('db.php');

// Caption keamanan: whitelist wajib mendahului penyimpanan media dan OCR.
const receiveWhatsapp = service.slice(service.indexOf('public function receiveWhatsapp'), service.indexOf('public function reconcileProof'));
const receiveBrimo = service.slice(service.indexOf('public function receiveBrimo'), service.indexOf('public function receiveWhatsapp'));
assert.ok(receiveBrimo.indexOf('findBankDuplicate') < receiveBrimo.indexOf('new BrimoNotificationParser'), 'Retry harus berhenti sebelum fallback AI.');
assert.ok(receiveWhatsapp.indexOf('$targets = $this->activeTargets($phone)') < receiveWhatsapp.indexOf('new PaymentProofStorage'));
assert.match(receiveWhatsapp, /if \(!\$targets\)[\s\S]{0,220}accepted' => false/);
assert.match(service, /public function whatsappEligibility[\s\S]{0,700}activeTargets\(\$phone\)/);
assert.match(service, /REGEXP_REPLACE\(COALESCE\(j\.customer_phone,''\), '\[\^0-9\]'/);
assert.doesNotMatch(service, /substr\(\$phone,\s*-\d+\)/);

// Caption race condition: kedua arah memakai nominal persis, jendela sama, lock, dan status ambigu.
assert.match(service, /candidateBanks[\s\S]{0,1300}status='UNMATCHED' AND amount=\?/);
assert.match(service, /candidateProofs[\s\S]{0,1300}status='WAITING_BANK' AND ocr_amount=\?/);
assert.match(service, /candidateBanks[\s\S]{0,1500}listener_sales_key=\?/);
assert.match(service, /candidateProofs[\s\S]{0,1500}target_sales_key=\?/);
assert.match(service, /Rekening BRImo tidak sama dengan pemilik sales pada Nota/);
assert.match(service, /PAYMENT_MATCH_WINDOW_MINUTES/);
assert.match(service, /match_at BETWEEN DATE_SUB/);
assert.match(service, /match_time_source/);
assert.match(service, /idx_payment_proof_sales_match[\s\S]{0,260}match_at/);
assert.match(service, /GET_LOCK\('dashboard-bcm-payment-reconciliation'/);
assert.match(service, /payment_reconciliation_schema_version/);
assert.match(service, /GET_LOCK\('dashboard-bcm-payment-schema'/);
assert.match(service, /markProofsAmbiguous/);
assert.match(service, /markBanksAmbiguous/);
assert.match(service, /resolveAmbiguousChoice/);
assert.match(service, /PaymentAmbiguity::choiceNumber/);
assert.match(service, /status='AMBIGUOUS' AND target_id IS NULL/);
assert.match(service, /received_at >= DATE_SUB\(NOW\(\), INTERVAL 24 HOUR\)/);
assert.match(service, /public function assignProofTarget/);
assert.match(service, /public function assignBankTarget/);
assert.match(service, /public function restoreBankTransaction/);
assert.match(service, /public function dismissProof/);
assert.match(service, /public function deleteProofPermanently/);
assert.match(service, /status='DELETED'[\s\S]{0,240}jejak audit/);
assert.match(service, /status<>'MATCHED'/);
assert.match(service, /CREATE TABLE IF NOT EXISTS PaymentProofDeliveries/);
assert.match(service, /findProofBusinessDuplicate/);
assert.match(service, /delivery_count/);
assert.match(service, /transfer_reference/);
assert.match(service, /attachManualBankCandidates/);
assert.match(ambiguity, /\*Balas angka saja:\*/);
assert.match(ambiguity, /sudah tercatat untuk/);
assert.match(ambiguity, /'PENAWARAN' => 40\.0/);
assert.match(ambiguity, /'SIAP_JEMPUT' => 35\.0/);
assert.match(whatsapp, /'reply_text' => \$result\['reply_text'\]/);

// Caption ledger: pasangan hanya boleh menghasilkan satu relasi bank dan bukti pada Payments lama.
assert.match(service, /CREATE UNIQUE INDEX uq_payments_transaction ON Payments \(transaction_id\)/);
assert.match(service, /CREATE UNIQUE INDEX uq_payments_proof_inbox ON Payments \(proof_inbox_id\)/);
assert.match(service, /recordPaymentWithAllocation\([\s\S]{0,700}'Rekonsiliasi BRImo'[\s\S]{0,300}false,[\s\S]{0,80}false/);
assert.match(service, /private function paymentPosition\([\s\S]{0,1200}'LEBIH_BAYAR'[\s\S]{0,400}'LUNAS'[\s\S]{0,200}'DP'/);
assert.match(service, /current_net_total[\s\S]{0,700}current_paid_total[\s\S]{0,900}paid_at_match/);
assert.match(service, /attachProofPaymentPosition/);
assert.match(service, /paymentSnapshotFromMatchNote/);
assert.match(dashboardJs, /Sisa sekarang/);
assert.match(dashboardJs, /Saat dicocokkan:/);
assert.match(dashboardJs, /Total Nota berubah/);
assert.match(service, /overpayment_amount/);
assert.match(service, /Status: Lebih bayar/);
assert.match(service, /SalesQuotations SET status='DEAL', converted_jo_id=\?/);
assert.match(service, /'DP_MASUK'/);
assert.match(service, /QuotationMalReference::filterReferenceGallery\([\s\S]{0,180}\$quote\['referensi_motif'\][\s\S]{0,180}\$quote\['ukuran_items'\]/);

// Caption endpoint: token mesin terpisah dan auth dashboard wajib ada.
assert.match(brimo, /resolveBrimoListener\(brimoWebhookToken\(\)\)/);
assert.match(brimo, /receiveBrimo\([\s\S]{0,180}\$listener\)/);
assert.ok(brimo.indexOf('resolveBrimoListener') < brimo.indexOf("$payload['dry_run']"), 'Mode uji tetap wajib memverifikasi token perangkat.');
assert.ok(brimo.indexOf("$payload['dry_run']") < brimo.indexOf('receiveBrimo'), 'Mode uji harus berhenti sebelum transaksi disimpan.');
assert.match(brimo, /status' => 'TEST_ONLY'/);
assert.match(brimo, /notifySSE\('payment_reconciliation_changed'/);
assert.match(whatsapp, /notifySSE\('payment_reconciliation_changed'/);
assert.match(whatsapp, /assertWebhookToken\(WHATSAPP_PAYMENT_WEBHOOK_TOKEN/);
assert.ok(whatsapp.indexOf('whatsappEligibility($input)') < whatsapp.indexOf('receiveWhatsapp('), 'Preflight harus berhenti sebelum penyimpanan dan OCR.');
assert.match(brimoPublicRoute, /api\/webhooks\/brimo\/index\.php/);
assert.match(whatsappPublicRoute, /api\/webhooks\/whatsapp\/index\.php/);
assert.match(api, /\['job_admin', 'job_finance'\]/);
assert.match(api, /Hanya superadmin yang dapat mengubah perangkat atau rekonsiliasi ulang/);
assert.match(api, /rotate_listener_token/);
assert.match(api, /download_listener_macro/);
assert.match(api, /Content-Disposition: attachment/);
assert.match(api, /assign_bank_target/);
assert.match(api, /restore_bank_transaction/);
assert.match(api, /delete_proof_permanently/);
assert.match(api, /\$salesScope = \$isAdmin \? null : salesIdentityKey/);
assert.match(listeners, /hash\('sha256', \$token\)/);
// Waktu transaksi berasal dari mutasi rekening sendiri di luar Trash.
assert.match(listeners, /MAX\(bt.transaction_at\) FROM BankTransactions bt\s+WHERE bt.listener_id = bl.id AND bt.source = 'brimo' AND bt.status <> 'DELETED'\) AS last_transaction_at/);
assert.doesNotMatch(listeners, /SET[^\n]+token\s*=/i);
assert.match(service, /createBrimoListenerMacro/);
assert.match(macroTemplateClass, /Templat MacroDroid masih memuat token perangkat/);
assert.match(api, /X-Content-Type-Options: nosniff/);
assert.equal((macroTemplate.match(/__BRIMO_WEBHOOK_TOKEN__/g) || []).length, 1, 'Templat harus memiliki satu placeholder token.');
assert.doesNotMatch(macroTemplate, /brimo_[a-f0-9]{64}/i);
assert.doesNotMatch(macroTemplate, /dry_run/);
assert.match(identities, /'role' => 'WA Utama'[\s\S]+?'phone_hint' => '877'/);
assert.match(identities, /'role' => 'Sales 1'[\s\S]+?'phone_hint' => '12285'/);
assert.doesNotMatch(identities, /'role' => 'Sales 1'[\s\S]{0,100}'phone_hint' => '877'/);
assert.match(database, /\['mhamzahferdian', 'mhamzahferdiann'\][\s\S]{0,80}return 'main'/);
assert.ok(
    service.indexOf('jobIntegrationOutbox($this->pdo)->ensureSchema()') < service.indexOf('$versionStatement'),
    'Skema outbox harus siap sebelum transaksi pencocokan dapat dimulai.'
);
assert.match(parser, /REGEX/);
assert.match(parser, /openRouter/);
assert.match(parser, /MIN_AI_CONFIDENCE/);
assert.match(parser, /setor\(\?:an\)\?\\s\+tunai\|cash\\s\+deposit/);
assert.ok(parser.indexOf('// Caption setor tunai') < parser.indexOf('in_array($providedType, $debitTypes'), 'Setor tunai harus diputuskan sebelum tipe payload kredit/debit.');
assert.match(parser, /transaksi\\s\+top\\s\*up\\s\+dana/);
assert.match(parser, /listener_bank_account_last4/);
assert.match(parser, /isOwnAccountOutgoingTransfer/);
assert.ok(parser.indexOf('// Caption pengeluaran') < parser.indexOf('in_array($providedType, $creditTypes'), 'Pengeluaran yang dikenal harus diputuskan sebelum payload kredit.');
assert.match(receiveBrimo, /parserInput\['listener_bank_account_last4'\]/);
assert.match(service, /private const SCHEMA_VERSION = '10'/);
assert.match(service, /if \(!empty\(\$input\['is_group'\]\)\) return/);
assert.match(service, /public function assignMitraDeposit[\s\S]+?acquireLock\(\)[\s\S]+?beginTransaction\(\)[\s\S]+?mitraDeposits->record[\s\S]+?commit\(\)/);
assert.match(api, /assign_mitra_deposit[\s\S]+?confirmed_source/);
assert.match(service, /display_amount/);
assert.match(service, /WebhookInput::amountFromText/);
assert.match(service, /LOWER\(raw_text\) LIKE '%top up dana%'/);
assert.match(service, /CONCAT\('%transfer dari%', bank_account_last4, '%dengan nomor rekening tujuan%'\)/);
assert.match(service, /matched_payment_id IS NULL[\s\S]{0,80}matched_job_id IS NULL/);
assert.match(service, /ENUM\('UNMATCHED','MATCHED','AMBIGUOUS','IGNORED','DELETED'\)/);
assert.match(service, /bt\.status<>'DELETED'/);
assert.match(service, /Dipindahkan otomatis ke Trash/);
assert.match(read('app/PaymentReconciliation/PaymentProofOcr.php'), /transaction_at[\s\S]+?Jangan menebak waktu/);
const proofOcr = read('app/PaymentReconciliation/PaymentProofOcr.php');
assert.match(proofOcr, /runTesseract[\s\S]+?parseLocalText/);
// Bukti WA harus diproses oleh Free LLM lokal. Keluaran model saja tidak boleh mengesahkan mutasi.
assert.match(proofOcr, /CURLOPT_UNIX_SOCKET_PATH.*bcm-job-ocr/);
assert.doesNotMatch(proofOcr, /openrouter\.ai|OPENROUTER_API_KEY/);
assert.match(service, /danaPair\(\$proof\)/);
assert.match(service, /DANA_REVIEW/);
assert.match(read('app/PaymentReconciliation/dana-webhook.php'), /reconcileDanaNotice/);
assert.doesNotMatch(proofOcr, /is_payment_proof'\s*=>\s*\$clearlyNotProof\s*\?\s*false/, 'OCR lokal tidak boleh menjadi penolak akhir gambar.');
assert.ok(receiveWhatsapp.indexOf("is_payment_proof'] ?? null") < receiveWhatsapp.indexOf('$amount = (float)'), 'Gambar biasa harus berhenti sebelum masuk antrean pencocokan.');
assert.match(receiveWhatsapp, /discard\(\$storedMedia\)/);
assert.match(read('app/PaymentReconciliation/PaymentProofStorage.php'), /managedRoot[\s\S]+?unlink/);

// Caption UI: data utama, mapping, ledger, state lengkap, keyboard, tema, dan reflow mobile tersedia.
assert.match(dashboard, /Mutasi BRImo dan DANA/);
assert.match(dashboard, /Bukti WhatsApp/);
assert.match(dashboard, /Riwayat pembayaran hasil rekonsiliasi/);
assert.match(dashboard, /Perangkat BRImo dan biodata rekening/);
assert.match(dashboard, /id="tokenDialog"/);
assert.match(dashboardJs, /function renderListeners/);
assert.match(dashboardJs, /rotate_listener_token/);
assert.match(dashboardJs, /download_listener_macro/);
assert.match(dashboardJs, /URL\.createObjectURL/);
assert.match(dashboardJs, /function setSectionState\(name, message, mode = 'loading'\)/);
assert.match(dashboardJs, /'empty'/);
assert.match(dashboardJs, /'error'/);
assert.match(dashboardJs, /loadPromise/);
assert.match(dashboardJs, /loadingStatus !== state\.status[\s\S]+?reloadQueued/);
assert.match(dashboardJs, /EventSource[\s\S]+?payment_reconciliation_changed/);
assert.match(dashboardJs, /realtimeTimer[\s\S]+?setTimeout[\s\S]+?250/);
assert.match(dashboardJs, /visibilitychange[\s\S]+?loadData\(\{ quiet: true \}\)/);
assert.match(dashboardJs, /Waktu transaksi dari bukti/);
assert.match(dashboardJs, /data-bank-action="choose"/);
assert.match(dashboardJs, /data-bank-action="restore"/);
assert.match(dashboardJs, /const PAGE_SIZE = 5/);
assert.match(dashboardJs, /function renderSalesFilter/);
assert.match(dashboardJs, /function changeSectionPage/);
assert.match(dashboardJs, /data-image-preview/);
assert.match(service, /bl\.sales_name END AS listener_sales_name/);
assert.doesNotMatch(dashboardJs, /data-proof-action="choose"/);
assert.match(dashboardJs, /data-proof-action="delete"/);
assert.match(dashboardJs, /assign_bank_target/);
assert.match(dashboardJs, /dismiss_proof/);
assert.match(dashboardJs, /delete_proof_permanently/);
assert.match(dashboardJs, /Dikirim \$\{deliveryCount\}x/);
assert.match(dashboardJs, /Sisa tagihan/);
assert.match(dashboardJs, /Saldo lebih/);
assert.match(dashboardJs, /addEventListener\('click'/);
assert.match(dashboardCss, /min-height:\s*44px/);
assert.match(dashboardCss, /@media \(max-width: 760px\)[\s\S]+?td::before/);
assert.match(dashboardCss, /:focus-visible/);
assert.match(dashboardCss, /prefers-reduced-motion/);
assert.match(dashboardCss, /owner-ferdian/);
assert.match(dashboardCss, /owner-marnoto/);
assert.match(dashboardCss, /state-matched/);
assert.match(dashboardCss, /state-unmatched/);
assert.match(dashboardCss, /state-neutral/);
assert.match(dashboardCss, /owner-ferdian > td:first-child/);
assert.match(dashboardCss, /inset 4px 0 0 var\(--owner-ferdian-line\)/);
assert.match(dashboardCss, /border-inline-start: 4px solid var\(--owner-marnoto-line\)/);
assert.match(dashboardCss, /owner-ferdian \.account-owner-name/);
assert.match(dashboardCss, /\.listener-card\.owner-ferdian/);
assert.match(dashboardCss, /\.listener-card\.owner-marnoto/);
assert.match(dashboardCss, /\.listener-card-chip/);
// Ketiga aksi mengikuti rekening dan hanya muncul saat menu kartu dibuka.
assert.match(dashboardJs, /<details class="listener-menu"[\s\S]*?data-listener-action="download"[\s\S]*?data-listener-action="rotate"[\s\S]*?data-listener-action="toggle"[\s\S]*?<\/details>/);
assert.match(dashboardCss, /\.listener-menu > summary[^}]+width: 44px/);
assert.match(dashboardJs, /listener-card \$\{listenerOwnerClass\}/);
assert.doesNotMatch(dashboardCss, /tr\.owner-ferdian[^\n{]*,[^\n{]*owner-ferdian > td[^\n{]*\{ background:/);
assert.match(dashboardJs, /reconciliationRowClass/);
assert.match(dashboardJs, /compactRawNotification/);
assert.match(dashboardJs, /row\.display_amount \?\? row\.amount/);
assert.match(dashboardCss, /attachment-thumbnail/);

// Caption operasional: dokumentasi membawa regex, payload, token, dan troubleshooting tanpa secret asli.
assert.match(docs, /MacroDroid untuk BRImo/);
assert.match(docs, /\(\?i\)\(\?:Rp\|IDR\)/);
assert.match(docs, /X-Webhook-Token/);
assert.match(docs, /AMBIGUOUS/);
assert.match(docs, /Setor Tunai[\s\S]+?Trash/);
assert.match(docs, /Top Up DANA[\s\S]+?IGNORED/);
assert.match(docs, /Transfer dari[\s\S]+?rekening listener[\s\S]+?IGNORED/);
assert.match(docs, /\/japi\/webhooks\/brimo\.php/);

console.log('payment-reconciliation-contract: webhook, race condition, ledger, dan dashboard terlindungi');

// Kedua urutan kedatangan harus memeriksa ulang seluruh pasangan sebelum mencatat uang.
const finalize = service.slice(service.indexOf('private function finalizeMatch'), service.indexOf('private function paymentPosition('));
assert.match(finalize, /if \(!\$adminSelection && !\$dana\)[\s\S]*candidateBanks\(\$proof, true\)[\s\S]*candidateProofs\(\$bank, true\)[\s\S]*markProofsAmbiguous[\s\S]*review_required[\s\S]*recordPaymentWithAllocation/);
// Nota DP lama dengan model harus menggunakan antrean desain yang sama saat dicicil.
assert.match(finalize, /'DP_MASUK'[\s\S]*filterReferenceGallery[\s\S]*DesignAutomationAttempts[\s\S]*payment_design_dispatch:/);

// DANA memeriksa kedua arah di dalam mutex sebelum mutasi dapat dipakai finalizeMatch.
const danaPair = service.slice(service.indexOf('private function danaPair'),service.indexOf('public function reconcileProof'));
assert.match(danaPair, /count\(\$banks\) !== 1/);
assert.match(danaPair, /\$others->fetchColumn\(\)/);
assert.match(danaPair, /count\(\$targets\) === 1/);
assert.match(danaPair, /attachment_sha256/);
assert.match(danaPair, /parse_method'\] !== 'NOTIF'/);
assert.match(finalize, /\$dana \? 'qris' : 'transfer'/);

// Konversi RAB menetapkan tanggal masuk dan deadline dalam INSERT yang sama.
assert.match(service, /INSERT INTO JobDetails[\s\S]{0,600}status, date_in, deadline,[\s\S]{0,400}'DP_MASUK', CURDATE\(\), DATE_ADD\(CURDATE\(\), INTERVAL 4 DAY\)/);

// DP dan pelunasan dapat bernominal sama. Bukti yang identik tetap diperiksa tanpa pengecualian.
assert.match(danaPair, /b\.matched_payment_id=p\.id[\s\S]*i\.matched_transaction_id=b\.id/);
assert.match(danaPair, /i\.attachment_sha256<>\?[\s\S]*i\.transfer_reference<>\?[\s\S]*i\.matched_at<\?/);
assert.match(danaPair, /attachment_sha256=\? OR [^\n]*transfer_reference=\?\)[\s\S]*ocr_amount=\? \{\$skipProof\}/);
assert.match(proofOcr, /if \(\$model === null && \$text !== ''\) \$model = self::freeLlm/);
