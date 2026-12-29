<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/db.php';

use App\WhatsApp\JobStageUndo;

function verifyUndo(mixed $actual, mixed $expected, string $reason): void
{
    if ($actual !== $expected) throw new RuntimeException($reason . ': ' . var_export($actual,true));
}

$pdo = getDB(false);
$store = new JobStageUndo($pdo);
// Caption: tabel sementara menutupi tabel produksi hanya di koneksi tes; seluruh Nota dan ID WA berikut sintetis.
$pdo->exec('CREATE TEMPORARY TABLE JobDetails (id INT PRIMARY KEY, order_number VARCHAR(40), status VARCHAR(32), updatedAt DATETIME NULL, approved_submission_id INT NULL, foto_approved VARCHAR(500) NULL)');
$pdo->exec('CREATE TEMPORARY TABLE JobOrderHistories (id INT AUTO_INCREMENT PRIMARY KEY, job_order_id INT, from_status VARCHAR(32), to_status VARCHAR(32), changed_by VARCHAR(255), note VARCHAR(255), createdAt DATETIME)');
$pdo->exec('CREATE TEMPORARY TABLE DraftSizeAccessLinks (job_id INT PRIMARY KEY, access_code VARCHAR(40), invalidated_at DATETIME NULL, invalidated_reason VARCHAR(50))');
$pdo->exec('CREATE TEMPORARY TABLE DesignSubmissions (id INT PRIMARY KEY,job_order_id INT,customer_delivery_state VARCHAR(24), customer_delivered_at DATETIME, customer_delivery_session VARCHAR(64))');
$pdo->exec('CREATE TEMPORARY TABLE WaPendingMessages (id INT PRIMARY KEY, status VARCHAR(24), last_error VARCHAR(250))');
$store->install(true);
verifyUndo($store->health(), ['ok'=>true], 'Health bridge memeriksa tabel tanpa mengambil pekerjaan');

function fixture(PDO $pdo, int $id, string $status = 'DP_MASUK'): void
{
    $pdo->prepare('INSERT INTO JobDetails (id,status) VALUES (?,?)')->execute([$id,$status]);
    $pdo->prepare('INSERT INTO JobOrderHistories (job_order_id,to_status,changed_by) VALUES (?,?,?)')->execute([$id,$status,'Simulasi']);
}

function packagePart(JobStageUndo $store, int $stage, string $part, string $peer, string $session, string $id, bool $essential = true): string
{
    $token = $store->track($stage,$part,['number'=>$peer],$essential)['_job_wa_token'];
    verifyUndo($store->claim($token,$session,$peer)['state'],'claimed','Gateway berhak mengirim tujuan ini');
    $store->sent($token,$session,$id,1);
    return $token;
}

function jobState(PDO $pdo, int $id): string
{
    return $pdo->query("SELECT status FROM JobDetails WHERE id={$id}")->fetchColumn();
}

function partState(PDO $pdo, string $token): string
{
    $q = $pdo->prepare('SELECT state FROM JobWaStageMessages WHERE token=?');
    $q->execute([$token]);
    return $q->fetchColumn();
}

$group = '999-321@g.us';
$joko = '620001';
fixture($pdo,1);
$pdo->exec("INSERT INTO DraftSizeAccessLinks (job_id,access_code) VALUES (1,'sintetis')");
$draft = $store->open(1,'PROSES_DESAIN');
$groupWaId = 'true_999-321@g.us_FAKEGROUP';
$jokoWaId = 'true_620001@c.us_FAKEJOKO';
$groupToken = packagePart($store,$draft,'draft_grup',$group,'main',$groupWaId);
verifyUndo($store->enter($draft,'Admin','Uji draft'),true,'Masuk Proses Desain');
verifyUndo($store->open(1,'PROSES_DESAIN',additional:true),$draft,'Joko dan grup memakai siklus yang sama');
$jokoToken = packagePart($store,$draft,'draft_direct',$joko,'sales1',$jokoWaId);
verifyUndo($store->claim($groupToken,'sales1',$group)['messageId'],$groupWaId,'Retry tidak menduplikasi pesan di sesi berbeda');
$pending = $store->track($draft,'draft_sales_handoff',['number'=>'620002'],false)['_job_wa_token'];
verifyUndo($store->demote(1,'PROSES_DESAIN','DP_MASUK','Admin')['status'],'DP_MASUK','Dashboard mundur satu tahap');
verifyUndo($store->claim($pending,'main','620002')['state'],'blocked','Antrean titipan batal sebelum send');
verifyUndo(partState($pdo,$pending),'cancelled','Jejak pembatalan tetap ada');
$work = array_column($store->pull(),'session_id','wa_id');
verifyUndo($work[$groupWaId],'main','Tarik grup dengan pengirim yang benar');
verifyUndo($work[$jokoWaId],'sales1','Tarik Joko dengan pengirim yang benar');
$store->retractResult($groupToken,'revoked','');
$store->retractResult($jokoToken,'failed','Batas waktu');
verifyUndo(partState($pdo,$groupToken),'revoked','Konfirmasi revoke tersimpan');
verifyUndo(count(array_filter($store->publicRows(1), static fn(array $row): bool => $row['state'] === 'revoked')),1,'Riwayat Nota tetap memuat pesan yang ditarik');
verifyUndo(partState($pdo,$jokoToken),'failed','Penolakan WA terlihat');
verifyUndo($pdo->query('SELECT access_code FROM DraftSizeAccessLinks WHERE job_id=1')->fetchColumn(),null,'Link draft lama dicabut');

foreach (['grup'=>[$group,'main'],'joko'=>[$joko,'sales1']] as $index => [$peer,$session]) {
    $job = $index === 'grup' ? 2 : 3;
    fixture($pdo,$job);
    $draft = $store->open($job,'PROSES_DESAIN');
    $id = 'true_' . $peer . '_FAKE' . $index;
    $token = packagePart($store,$draft,'draft_'.$index,$peer,$session,$id);
    $store->enter($draft,'Sales','Uji draft');
    verifyUndo($store->receipt('sesi-salah',$id),[],'Salinan sesi lain tidak memicu undo');
    verifyUndo(jobState($pdo,$job),'PROSES_DESAIN','Nota masih tahap semula');
    verifyUndo($store->receipt($session,$id)['status'],'DP_MASUK','Cabut di HP mengembalikan status');
    verifyUndo($store->receipt($session,$id),[],'Event revoke ganda tidak mengulang status');
    verifyUndo(partState($pdo,$token),'revoked','Penarikan dari HP tercatat');
}

fixture($pdo,4);
$draft = $store->open(4,'PROSES_DESAIN');
$token = $store->track($draft,'draft_grup',['number'=>$group])['_job_wa_token'];
verifyUndo($store->claim($token,'main','999-322@g.us')['state'],'blocked','Token tidak dapat pindah chat');
$store->claim($token,'main',$group);
$store->enter($draft,'Sales','Uji draft');
$store->demote(4,'PROSES_DESAIN','DP_MASUK','Admin');
$store->sent($token,'main','true_999-321@g.us_LATE',1);
verifyUndo(partState($pdo,$token),'retract','Kiriman yang keluar setelah demote ikut ditarik');

fixture($pdo,5);
$draft = $store->open(5,'PROSES_DESAIN');
$token = $store->track($draft,'draft_grup',['number'=>$group])['_job_wa_token'];
$store->claim($token,'main',$group);
$store->receipt('main','true_999-321@g.us_EARLY');
$store->sent($token,'main','true_999-321@g.us_EARLY',1);
verifyUndo($store->enter($draft,'Sales','Uji draft'),false,'Pesan yang sudah ditarik tidak bisa memajukan status');
verifyUndo(jobState($pdo,5),'DP_MASUK','Status awal aman jika paket ditarik saat masih dibuka');

echo "wa-stage-undo: Draft Desain dua arah untuk grup dan Joko lulus.\n";

fixture($pdo,6,'PROSES_DESAIN');
$pdo->exec("INSERT INTO DesignSubmissions VALUES (61,6,'SENT',NOW(),'sales1'), (62,6,'SENT',NOW(),'sales1')");
$preview = $store->open(6,'REVIEW_DESAIN',61);
$oldPreview = 'true_620001@c.us_PREVIEW61';
packagePart($store,$preview,'preview_pelanggan',$joko,'sales1',$oldPreview);
verifyUndo($store->enter($preview,'Sales','Preview 61'),true,'Preview pertama masuk peninjauan');
$revision = $store->open(6,'REVIEW_DESAIN',62,newRevision:true);
$customer = 'true_620001@c.us_PREVIEW62';
$previewToken = packagePart($store,$revision,'preview_pelanggan',$joko,'sales1',$customer);
$handoffToken = packagePart($store,$revision,'preview_titipan','620002','main','true_620002@c.us_HANDOFF',false);
verifyUndo($store->enter($revision,'Sales','Preview 62'),true,'Revisi terbaru memperoleh pengikat baru');
verifyUndo($store->receipt('sales1',$oldPreview),[],'Penarikan revisi lama tidak memundurkan Nota');
verifyUndo(jobState($pdo,6),'REVIEW_DESAIN','Preview terbaru masih aktif');
verifyUndo($store->receipt('sales1',$customer)['status'],'PROSES_DESAIN','Tarik preview terbaru dari HP memundurkan Nota');
verifyUndo(partState($pdo,$handoffToken),'retract','Salinan titipan preview ikut ditarik');
verifyUndo(partState($pdo,$previewToken),'revoked','Preview dari HP ditandai ditarik');
verifyUndo((int)$pdo->query("SELECT COUNT(*) FROM DesignSubmissions WHERE job_order_id=6 AND customer_delivery_state='SENT'")->fetchColumn(),0,'Preview lama tidak boleh menghidupkan kembali persetujuan');

fixture($pdo,7,'REVIEW_DESAIN');
$production = $store->open(7,'SVG_TO_DXF',71);
$instruction = packagePart($store,$production,'produksi_instruksi',$group,'main','true_999-321@g.us_WORK');
$svg = 'true_999-321@g.us_SVG';
$svgToken = packagePart($store,$production,'produksi_svg',$group,'main',$svg);
$pdo->exec("UPDATE JobDetails SET approved_submission_id=71,foto_approved='/designs/fixture.png' WHERE id=7");
$store->enter($production,'Sales','Produksi uji');
$replyId = 'true_620001@c.us_CUTTING';
packagePart($store,$production,'balasan_persetujuan',$joko,'main',$replyId,false);
verifyUndo($store->receipt('main',$replyId),[],'Tarik balasan cutting saja tidak membatalkan produksi');
verifyUndo(jobState($pdo,7),'SVG_TO_DXF','Nota tetap di tahap Convert SVG ke DXF');
$pendingReply = $store->track($production,'balasan_persetujuan',['number'=>'620002'],false)['_job_wa_token'];
verifyUndo($store->receipt('main',$svg)['status'],'REVIEW_DESAIN','Tarik SVG wajib dari HP membatalkan produksi');
verifyUndo(partState($pdo,$pendingReply),'cancelled','Balasan cutting tertunda batal bersama tahap produksi');
verifyUndo(partState($pdo,$instruction),'retract','Instruksi terkait ikut ditarik');
verifyUndo(partState($pdo,$svgToken),'revoked','Lampiran produksi sudah ditarik');
verifyUndo($pdo->query('SELECT approved_submission_id FROM JobDetails WHERE id=7')->fetchColumn(),null,'Penunjuk produksi aktif dibersihkan');

fixture($pdo,8,'QC');
$qc = $store->open(8,'SIAP_JEMPUT');
$store->enter($qc,'Admin','QC uji');
$qcPhoto = packagePart($store,$qc,'qc_grup',$group,'main','true_999-321@g.us_QC');
$qcCustomer = $store->track($qc,'qc_pelanggan',['number'=>$joko])['_job_wa_token'];
$notaDelayed = $store->track($qc,'qc_nota',['number'=>$joko],false)['_job_wa_token'];
$pdo->exec("INSERT INTO WaPendingMessages VALUES (81,'pending',NULL)");
$store->attachPending($qcCustomer,81);
verifyUndo($store->demote(8,'SIAP_JEMPUT','QC','Admin')['status'],'QC','Siap Jemput kembali ke QC');
verifyUndo(partState($pdo,$qcPhoto),'retract','Foto grup QC ikut ditarik');
verifyUndo(partState($pdo,$notaDelayed),'cancelled','Jadwal Nota dibatalkan sebelum keluar');
verifyUndo($pdo->query('SELECT status FROM WaPendingMessages WHERE id=81')->fetchColumn(),'failed','Antrean lama tidak muncul sebagai masih tertunda');
$newQc = $store->open(8,'SIAP_JEMPUT');
$store->enter($newQc,'Admin','QC ulang');
verifyUndo($store->claim($notaDelayed,'sales1',$joko)['state'],'blocked','Worker lama tidak dapat menempel pada siklus QC baru');
$newPhoto = 'true_999-321@g.us_QC2';
packagePart($store,$newQc,'qc_grup',$group,'main',$newPhoto);
verifyUndo($store->receipt('main',$newPhoto)['status'],'QC','Penarikan QC dari HP juga mundur satu tahap');

// Caption: token foto grup melacak penerima titipan yang sebenarnya dan menahan perubahan setelah klaim gateway.
fixture($pdo,11,'QC');
$handoffQc = $store->open(11,'SIAP_JEMPUT');
$store->enter($handoffQc,'Admin','QC untuk titipan');
$handoff = $store->track($handoffQc,'qc_grup',['number'=>$group])['_job_wa_token'];
verifyUndo($store->selectQcRecipient($handoff,$joko),true,'Foto belum diklaim dapat memilih nomor titipan');
verifyUndo($store->track($handoffQc,'qc_grup',['number'=>$group])['_job_wa_token'],$handoff,'Paket yang dibuat ulang memakai token yang sama setelah perubahan tujuan');
verifyUndo($store->claim($handoff,'sales1',$group)['state'],'blocked','Rute langsung lama tidak dapat memakai token baru');
verifyUndo($store->claim($handoff,'main',$joko)['state'],'claimed','Gateway menerima tujuan titipan dan token asli');
verifyUndo($store->selectQcRecipient($handoff,$group),false,'Foto yang sedang dikirim tidak dapat mengubah tujuan');
$instruction = ['number'=>$joko,'message'=>'Teruskan ke grup produksi'];
verifyUndo($store->trackQcProductionInstruction($handoff,$instruction),null,'Chat instruksi menunggu foto dikonfirmasi');
$handoffId = 'true_620001@c.us_QC_HANDOFF';
$store->sent($handoff,'main',$handoffId,1);
$instructionToken = $store->trackQcProductionInstruction($handoff,$instruction)['_job_wa_token'];
verifyUndo($store->trackQcProductionInstruction($handoff,$instruction)['_job_wa_token'],$instructionToken,'Retry instruksi tetap memakai token yang sama');
$store->claim($instructionToken,'main',$joko);
$store->sent($instructionToken,'main','true_620001@c.us_QC_INSTRUCTION',1);
verifyUndo($store->demote(11,'SIAP_JEMPUT','QC','Admin')['status'],'QC','Paket titipan ikut saat status dikembalikan');
verifyUndo(partState($pdo,$handoff),'retract','Foto ditarik dari chat titipan dengan ID asli');
verifyUndo(partState($pdo,$instructionToken),'retract','Pesan instruksi terpisah ikut ditarik');

fixture($pdo,9,'PROSES_DESAIN');
$preview = $store->open(9,'REVIEW_DESAIN',91);
packagePart($store,$preview,'preview_pelanggan',$joko,'main','true_620001@c.us_PREVIEW91');
$store->enter($preview,'Sales','Preview 91');
$production = $store->open(9,'SVG_TO_DXF',91);
$partSent = packagePart($store,$production,'produksi_instruksi',$group,'main','true_999-321@g.us_PARTIAL');
$partPending = $store->track($production,'produksi_svg',['number'=>$group])['_job_wa_token'];
$store->demote(9,'REVIEW_DESAIN','PROSES_DESAIN','Admin');
verifyUndo(partState($pdo,$partSent),'retract','Instruksi dari paket produksi yang belum lengkap ikut ditarik');
verifyUndo(partState($pdo,$partPending),'cancelled','SVG dari paket produksi yang belum lengkap dibatalkan');

fixture($pdo,10);
$raceDraft = $store->open(10,'PROSES_DESAIN');
$race = $store->track($raceDraft,'draft_grup',['number'=>$group])['_job_wa_token'];
$store->claim($race,'main',$group);
$pdo->exec("UPDATE JobDetails SET status='PROSES_DESAIN' WHERE id=10");
$pdo->exec("INSERT INTO JobOrderHistories (job_order_id,from_status,to_status,changed_by) VALUES (10,'DP_MASUK','PROSES_DESAIN','Bypass')");
$store->sent($race,'main','true_999-321@g.us_ORPHAN',1);
verifyUndo(partState($pdo,$race),'retract','Bypass yang berlomba dengan kirim tidak meninggalkan draft terlepas');

echo "wa-stage-undo: Preview, produksi, Siap Jemput, revisi lama, dan jadwal tertunda lulus.\n";
