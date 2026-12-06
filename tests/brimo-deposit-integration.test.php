<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentReconciliationException.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/BrimoNotificationParser.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/BrimoListenerRepository.php';
require_once dirname(__DIR__) . '/app/PaymentReconciliation/PaymentReconciliationService.php';

use App\PaymentReconciliation\PaymentReconciliationException;
use App\PaymentReconciliation\PaymentReconciliationService;
use App\PaymentReconciliation\WebhookInput;
use Mitra\Profile\SenderAccounts;

function verify(bool $check, string $message): void
{
    if (!$check) throw new RuntimeException($message);
}

/** Fixture sengaja menimpa nama tabel dalam satu koneksi saja. MySQL membuang tabel sementara saat koneksi ditutup. */
$pdo = getDB(false);
$serviceRoot = dirname(__DIR__) . '/app/PaymentReconciliation/';
$schema = (string)file_get_contents($serviceRoot . 'PaymentReconciliationService.php')
    . (string)file_get_contents($serviceRoot . 'MitraDepositRepository.php');
foreach (['BankTransactions', 'PaymentProofInbox', 'BrimoMitraDeposits'] as $table) {
    verify(preg_match('/CREATE TABLE IF NOT EXISTS ' . $table . ' \([\s\S]+?\nSQL/m', $schema, $matches) === 1, 'DDL fixture hilang.');
    $pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', substr($matches[0], 0, -4)));
}
$pdo->exec("CREATE TEMPORARY TABLE JobDetails (id INT PRIMARY KEY, status VARCHAR(50), is_paid INT, sales_name VARCHAR(100), total_price DECIMAL(15,2), diskon DECIMAL(15,2))");
$pdo->exec("CREATE TEMPORARY TABLE Payments (id INT PRIMARY KEY, job_id INT, amount DECIMAL(15,2))");
$pdo->exec("CREATE TEMPORARY TABLE mitra.users (id INT PRIMARY KEY, nama VARCHAR(120), is_active INT, role VARCHAR(30))");
$pdo->exec("CREATE TEMPORARY TABLE mitra.mitra_tables (user_id INT PRIMARY KEY, table_type VARCHAR(30))");
$pdo->exec("CREATE TEMPORARY TABLE mitra.pembayaran (
    id INT PRIMARY KEY AUTO_INCREMENT, user_id INT, garapan_id INT, jenis VARCHAR(15), tanggal DATE,
    jumlah DECIMAL(15,2), filename VARCHAR(255), catatan TEXT, source_channel VARCHAR(30),
    source_message_id VARCHAR(191) UNIQUE, source_transfer_time TIME
) ENGINE=InnoDB");
$mitraRoot = dirname(__DIR__, 2) . '/mitra';
require_once $mitraRoot . '/app/Profile/SenderAccounts.php';
$migration = (string)file_get_contents($mitraRoot . '/scripts/migrate-sender-accounts.php');
verify(preg_match('/CREATE TABLE IF NOT EXISTS sender_accounts \([\s\S]+?\nSQL/m', $migration, $matches) === 1, 'Skema rekening Mitra tidak ditemukan.');
$pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS sender_accounts', 'CREATE TEMPORARY TABLE mitra.sender_accounts', substr($matches[0], 0, -4)));

$pdo->exec("INSERT INTO mitra.users VALUES (2,'Mitra Uji',1,'mitra'),(3,'Pelanggan Uji',1,'customer')");
$pdo->exec("INSERT INTO mitra.mitra_tables VALUES (2,'standard'),(3,'standard')");
$pdo->exec("INSERT INTO JobDetails VALUES (1,'SIAP_JEMPUT',0,'Sales Uji',600250,250)");
$pdo->exec(<<<'SQL'
INSERT INTO BankTransactions
    (id,source,listener_id,listener_sales_key,fingerprint,amount,transaction_type,transaction_at,raw_text) VALUES
    (1,'brimo',2,'salesuji','fixture-1',4351000,'CR','2026-01-15 17:22:18','Dana pelanggan'),
    (2,'brimo',2,'salesuji','fixture-2',1000000,'CR','2026-01-15 18:00:00','Deposit Mitra'),
    (3,'brimo',2,'salesuji','fixture-3',2000000,'DB','2026-01-15 18:01:00','Dana keluar'),
    (4,'brimo',2,'salesuji','fixture-4',570000,'CR','2026-01-15 19:00:00','Deposit atau pelanggan'),
    (5,'brimo',2,'salesuji','fixture-5',1000000,'CR','2026-01-15 18:00:15','Notifikasi deposit ulang')
SQL);
$pdo->exec(<<<'SQL'
INSERT INTO PaymentProofInbox
    (id,provider,fingerprint,sender_phone,message_type,message_at,match_at,ocr_amount,target_type,target_id,target_sales_key)
VALUES
    (1,'test','proof-1','628000000001','IMAGE','2026-01-15 17:22:18','2026-01-15 17:22:18',4351000,'JOB',1,'salesuji'),
    (2,'test','proof-2','628000000001','IMAGE','2026-01-15 19:00:00','2026-01-15 19:00:00',570000,'JOB',1,'salesuji')
SQL);

$service = new PaymentReconciliationService($pdo);
// Fixture memakai DDL asli dan tidak menjalankan migrasi tabel permanen.
(new ReflectionProperty($service, 'schemaReady'))->setValue($service, true);

$group = ['is_group' => true, 'direction' => 'in', 'message_type' => 'IMAGE', 'sender_phone' => '628000000001'];
verify($service->whatsappEligibility($group)['eligible'] === false, 'Preflight grup harus berhenti sebelum OCR.');
$ignored = $service->receiveWhatsapp($group);
verify($ignored['accepted'] === false && !isset($ignored['reply_text']), 'Pesan grup harus senyap.');

$result = $service->reconcileBank(1);
verify($result['matched'] === false && $result['ambiguous'] === true, 'Kelebihan pembayaran pada fixture harus ditahan.');
verify($pdo->query('SELECT status FROM BankTransactions WHERE id=1')->fetchColumn() === 'AMBIGUOUS', 'Mutasi belum ditahan.');
verify($pdo->query('SELECT target_id FROM PaymentProofInbox WHERE id=1')->fetchColumn() === null, 'Pilihan otomatis harus dilepas.');
verify((int)$pdo->query('SELECT COUNT(*) FROM Payments')->fetchColumn() === 0, 'Ledger Nota berubah saat pemeriksaan.');

$blocked = static function (int $bankId, int $partnerId) use ($service): void {
    try {
        $service->assignMitraDeposit($bankId, $partnerId, 'admin-uji');
    } catch (PaymentReconciliationException $error) {
        verify($error->httpStatus === 409, 'Alasan penolakan harus terkait keadaan transaksi.');
        return;
    }
    throw new RuntimeException('Mutasi yang tidak sah membentuk deposit.');
};

$blocked(1, 2);
$blocked(2, 3);
$blocked(3, 2);
$blocked(4, 2);
$deposit = $service->assignMitraDeposit(2, 2, 'admin-uji');
verify($deposit['status'] === 'MATCHED' && $deposit['mitra_name'] === 'Mitra Uji', 'Deposit sah gagal dicatat.');
$blocked(2, 2);
$blocked(5, 2);
$ledger = $pdo->query('SELECT user_id, jumlah, source_channel, source_message_id FROM mitra.pembayaran')->fetchAll();
verify(count($ledger) === 1 && (int)$ledger[0]['user_id'] === 2 && (float)$ledger[0]['jumlah'] === 1000000.0, 'Saldo Mitra harus masuk satu kali sesuai bank.');
verify($ledger[0]['source_channel'] === 'brimo' && $ledger[0]['source_message_id'] === 'brimo:2', 'Asal ledger harus dapat diaudit.');
verify((int)$pdo->query('SELECT mitra_payment_id FROM BrimoMitraDeposits WHERE bank_transaction_id=2')->fetchColumn() === $deposit['mitra_payment_id'], 'ID tautan deposit tidak konsisten.');
verify($pdo->query("SELECT status FROM BankTransactions WHERE id=5")->fetchColumn() === 'UNMATCHED', 'Penolakan duplikat harus meninggalkan mutasi dapat diaudit.');

// Caption: data uji memakai bank dan nomor fiktif, termasuk keterangan yang menyamar sebagai kolom rekening sumber.
$pdo->exec("ALTER TABLE mitra.users ADD phone VARCHAR(30) NULL");
$pdo->exec("INSERT INTO mitra.users VALUES (4,'Mitra Kedua',1,'mitra',NULL),(5,'Mitra Nonaktif',0,'mitra',NULL)");
$pdo->exec("INSERT INTO mitra.mitra_tables VALUES (4,'standard'),(5,'standard')");
$jobDb = '`' . str_replace('`', '``', $pdo->query('SELECT DATABASE()')->fetchColumn()) . '`';
$pdo->exec('USE mitra');
$profiles = new SenderAccounts($pdo);
$profiles->saveContact(4, '+62 812-0012-4433');
verify($profiles->profile(4)['phone'] === '+6281200124433', 'Kontak WA tidak tersimpan.');
$profiles->verify(4, 91, '014', '012-345-6789', 'Nama Pengirim');
$profiles->verify(4, 91, '008', '0123456789', 'Nama Pengirim');
$profiles->verify(4, 91, '014', '0123456790', 'Nama Kedua');
verify(count($profiles->list(4)) === 3 && $profiles->list(4)[0]['last4'] === '6790', 'Beberapa rekening atau nomor tersamarkan tidak tersedia.');
try {
    $profiles->verify(2, 91, '014', '0123456789', 'Nama Pengirim');
    throw new RuntimeException('Rekening aktif terduplikasi antar Mitra.');
} catch (DomainException $error) {
    verify(str_contains($error->getMessage(), 'sudah aktif'), 'Pesan rekening ganda keliru.');
}
$pdo->exec("UPDATE sender_accounts SET verified_at='2026-01-15 00:00:00' WHERE account_number='0123456789'");
$pdo->exec("INSERT INTO sender_accounts (user_id, bank_code, account_number, account_holder, verified_by, verified_at) VALUES (5,'014','0123456791','Nama Pengirim',91,'2026-01-15 00:00:00')");
$pdo->exec('USE ' . $jobDb);

$amount = 310000;
$receiverNotice = 'Judul : Dana Masuk| Isi : Sobat BRI! Dana Rp310.000 masuk ke rekening 9990009004 pada 15/01/2026 20:00:00';
$verifiedFields = ' | Bank Pengirim: BCA | Rekening Pengirim: 0123456789 | Nama Pengirim: Nama Pengirim';
$insertBank = $pdo->prepare(<<<'SQL'
INSERT INTO BankTransactions
    (id,source,listener_id,listener_sales_key,bank_account_last4,fingerprint,amount,transaction_type,transaction_at,raw_text,parse_method)
VALUES (?,'brimo',2,'salesuji',?,?,?, 'CR','2026-01-15 20:00:00',?,'REGEX')
SQL);
$seed = static function (int $id, string $body, string $last4 = '9004') use ($insertBank, $receiverNotice, $amount): void {
    $insertBank->execute([$id, $last4, 'sender-fixture-' . $id, $amount, $receiverNotice . $body]);
};
$seed(10, ' KET.: BFST123456789444NAMA PENGIRIM:REFERENSI');
$seed(11, ' KET.: memo' . $verifiedFields);
$seed(12, str_replace('0123456789', '******6789', $verifiedFields));
$seed(13, $verifiedFields, '0000');
$seed(14, str_replace('0123456789', '0123456790', $verifiedFields));
$seed(15, str_replace('0123456789', '0123456791', $verifiedFields));
$seed(16, str_replace('Nama Pengirim: Nama Pengirim', 'Nama Pengirim: Nama Berbeda', $verifiedFields));
$seed(17, ' KET.: memo| Lengkap : ' . $receiverNotice . $verifiedFields);
$seed(18, $verifiedFields . ' | Rekening Pengirim: 0999999999');
$seed(19, $verifiedFields . ' KET.: Referensi bank | Lengkap : isi panjang');

foreach ([10, 11, 12, 13, 14, 15, 16, 17, 18] as $id) {
    verify($service->reconcileBank($id)['matched'] === false, 'Mutasi tanpa identitas sumber yang dapat dipercaya tercatat pada #' . $id);
}
verify($pdo->query('SELECT status FROM BankTransactions WHERE id=16')->fetchColumn() === 'AMBIGUOUS', 'Nama bertentangan perlu pemeriksaan.');
verify((int)$pdo->query('SELECT COUNT(*) FROM mitra.pembayaran')->fetchColumn() === 1, 'Bukti sumber lemah mengubah ledger.');

// Caption: periksa tabrakan dengan bukti WA ketika masing-masing jalur memegang lock lebih dulu.
$pdo->exec(<<<'SQL'
INSERT INTO PaymentProofInbox
    (id,provider,fingerprint,sender_phone,message_type,message_at,match_at,ocr_amount,target_type,target_id,target_sales_key)
VALUES (19,'test','proof-19','628000000001','IMAGE','2026-01-15 20:00:00','2026-01-15 20:00:00',310000,'JOB',1,'salesuji')
SQL);
verify($service->reconcileBank(19)['ambiguous'] === true, 'Deposit menimpa bukti pelanggan yang menunggu.');
$pdo->exec("UPDATE BankTransactions SET status='DELETED' WHERE id BETWEEN 10 AND 19");
$pdo->exec(<<<'SQL'
UPDATE PaymentProofInbox SET status='WAITING_BANK', target_id=1, target_type='JOB',
    candidate_snapshot_json='[{"target_type":"JOB","id":1,"target_sales_key":"salesuji","reference":"JO-UJI-1"}]'
WHERE id=19
SQL);
$seed(20, $verifiedFields);
verify($service->reconcileProof(19)['ambiguous'] === true, 'Bukti pelanggan memakai mutasi dengan rekening sumber Mitra.');
$heldProof = $pdo->query('SELECT * FROM PaymentProofInbox WHERE id=19')->fetch();
verify($heldProof['target_id'] === null, 'Admin tidak bisa memilih ulang target dari bukti yang ditahan.');
verify(!isset((new ReflectionMethod($service, 'withAmbiguityReply'))->invoke($service, $heldProof)['reply_text']), 'Konflik Mitra tidak boleh diputuskan lewat balasan WA.');
$heldProof['candidate_snapshot'] = json_decode($heldProof['candidate_snapshot_json'], true);
$reviewRows = [$pdo->query('SELECT * FROM BankTransactions WHERE id=20')->fetch()];
$reviewArguments = [&$reviewRows, [$heldProof]];
(new ReflectionMethod($service, 'attachManualBankCandidates'))->invokeArgs($service, $reviewArguments);
verify((int)$reviewRows[0]['manual_candidates'][0]['proof_id'] === 19, 'Pilihan pelanggan tidak tersedia bagi admin.');
$pdo->exec("UPDATE BankTransactions SET status='DELETED' WHERE id=20");
$pdo->exec("UPDATE PaymentProofInbox SET status='IGNORED' WHERE id=19");
$listener = ['id' => 2, 'listener_key' => 'listener-uji', 'sales_identity_key' => 'salesuji', 'bank_name' => 'BRI', 'bank_account_last4' => '9004'];
$webhook = WebhookInput::brimo([
    'source' => 'brimo', 'event_id' => 'event-uji', 'timestamp' => '2026-01-15T20:00:45+07:00',
    'raw_text' => $receiverNotice . $verifiedFields . ' KET.: Referensi bank | Lengkap : isi panjang',
]);
$automatic = $service->receiveBrimo($webhook, $listener);
verify($automatic['new_match'] === true && (int)$automatic['id'] === 21, 'Jalur webhook tidak mencatat rekening terverifikasi.');
verify($service->receiveBrimo($webhook, $listener)['duplicate'] === true, 'Retry webhook mencatat deposit lagi.');
$seed(22, $verifiedFields);
verify($service->reconcileBank(22)['ambiguous'] === true, 'Notifikasi senilai dan sewaktu perlu diperiksa.');
$row = $pdo->query("SELECT d.recorded_by, p.user_id, p.jumlah, t.match_note FROM BrimoMitraDeposits d JOIN mitra.pembayaran p ON d.mitra_payment_id=p.id JOIN BankTransactions t ON t.id=d.bank_transaction_id WHERE t.id=21")->fetch();
verify($row['recorded_by'] === 'Otomatis BRImo' && (int)$row['user_id'] === 4 && (float)$row['jumlah'] === 310000.0, 'Ledger otomatis menyimpan asal dan Mitra yang keliru.');
verify(str_contains($row['match_note'], 'verifikasi #') && !str_contains($row['match_note'], '0123456789'), 'Catatan mutasi perlu jejak verifikasi tanpa nomor lengkap.');

$pdo->exec('USE mitra');
$verified = array_values(array_filter($profiles->list(4), static fn(array $row): bool => $row['bank_code'] === '014' && $row['last4'] === '6789'))[0];
$profiles->revoke(4, 91, (int)$verified['id']);
$pdo->exec('USE ' . $jobDb);
$seed(23, $verifiedFields);
verify($service->reconcileBank(23)['matched'] === false, 'Rekening yang dicabut masih mencatat deposit baru.');
verify((int)$pdo->query('SELECT COUNT(*) FROM mitra.pembayaran')->fetchColumn() === 2, 'Ledger akhir berisi deposit ganda.');
echo "BRImo: pencatatan otomatis, pemeriksaan konflik, pencabutan, dan ledger satu kali lulus.\n";
