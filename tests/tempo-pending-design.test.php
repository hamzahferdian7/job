<?php
declare(strict_types=1);
/** Uji MySQL terisolasi, tanpa akses data produksi. Arahkan MITRA_SOURCE ke checkout Mitra. */
if (PHP_SAPI!=='cli' || getenv('TEMPO_TEST_MYSQL')!=='1') exit;
require dirname(__DIR__).'/app/Order/MitraTempo.php';
require dirname(__DIR__).'/app/Order/TempoDesign.php';
require getenv('MITRA_SOURCE').'/config/job-sync.php';
function addHistory(...$args): void {}
function enqueueJobIntegrationSync(...$args): void {}
function checkDesign(bool $valid): void {
    if (!$valid) throw new RuntimeException('Periksa desain baris '.debug_backtrace()[0]['line']);
}
// Alihkan semua nama tabel Mitra ke skema uji acak yang sama.
class PendingTestDb extends PDO {
    public function prepare(string $query, array $options=[]): PDOStatement|false {
        return parent::prepare(str_replace(['mitra.','Dashboard_BCM.'],'',$query),$options);
    }
}
$db=new PendingTestDb('mysql:host=localhost;charset=utf8mb4',getenv('DB_USER') ?: 'root',getenv('DB_PASS') ?: '',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$schema='test_pending_'.bin2hex(random_bytes(8));
$db->exec("CREATE DATABASE $schema");
try {
    $db->exec("USE $schema");
    $db->exec("CREATE TABLE JobDetails(id INT PRIMARY KEY, order_number TEXT,customer_phone TEXT,status TEXT,date_in DATE,
        total_price DECIMAL(15,2),extra_charges TEXT,ukuran_items JSON,dp_amount INT DEFAULT 0,is_paid INT DEFAULT 0,
        diskon INT DEFAULT 0,updatedAt DATETIME)");
    $db->exec("CREATE TABLE helmi(id INT PRIMARY KEY AUTO_INCREMENT,user_id INT,job_id INT,order_number VARCHAR(60) UNIQUE,
        tanggal DATE,nama_items TEXT,items_json JSON,harga_total DECIMAL(15,2),harga_deal INT,status TEXT,job_status TEXT,
        source_type TEXT,last_synced DATETIME,dp_amount INT DEFAULT 0,is_paid INT DEFAULT 0,is_settled INT DEFAULT 0,
        panjang_cm INT,keterangan TEXT)");
    $db->exec('CREATE TABLE HelmiJobArchive(job_id INT,user_id INT,order_number TEXT,cutting_id INT,design_id INT,reference_total INT)');
    $db->exec('CREATE TABLE rekap_items(id INT,source_id INT,source_table TEXT)');
    [$alter,$trigger]=explode('DELIMITER //',file_get_contents(dirname(__DIR__).'/tools/tempo-pending-design.sql'));
    $db->exec($alter);
    $db->exec(explode('END//',$trigger)[0].'END');
    $db->prepare("INSERT INTO JobDetails(id,order_number,customer_phone,status,date_in) VALUES(1,'TEST',?,'SELESAI','2026-12-01')")
       ->execute([CUSTOMER_MESSAGE_HELMI_PHONE]);
    $job=fn()=>$db->query('SELECT * FROM JobDetails')->fetch();
    $sync=fn()=>mitraJobSyncUpsertOrderTable($db,'helmi',4,$job());
    $sync(); $sync();
    $q=TempoDesign::quote($db,$job());
    checkDesign($q['waiting'] && !$q['fee']);
    $db->beginTransaction();
    TempoDesign::save($db,1,['revision'=>$q['revision'],'fee'=>25000],'test');
    $db->commit();
    checkDesign(TempoDesign::quote($db,$job())['pending']);
    $sync(); $sync();
    $q=TempoDesign::quote($db,$job());
    checkDesign(!$q['pending'] && $q['fee']===25000 && $job()['total_price']===null);
    checkDesign($db->query('SELECT harga_total FROM helmi')->fetchColumn()===null);
    // Harga tanpa rincian dan penghapusan desain harus gagal tanpa mengubah nota.
    foreach (['total_price=150000','pending_design_fee=NULL','is_paid=1'] as $change) {
        try { $db->exec("UPDATE JobDetails SET $change"); throw new RuntimeException('Perubahan tidak aman lolos'); }
        catch (PDOException $e) { checkDesign((string)$e->getCode()==='45000'); }
    }
    $size=['source'=>'helmi_titanium','items'=>[['total'=>150000,'line_length_cm'=>1875,'line_rate'=>80,'qty'=>1]]];
    $db->prepare("UPDATE JobDetails SET total_price=150000,ukuran_items=?,extra_charges=NULL")->execute([json_encode($size)]);
    checkDesign((int)$job()['total_price']===175000 && $job()['pending_design_fee']===null);
    mitraResumeHelmiDesign($db,4,CUSTOMER_MESSAGE_HELMI_PHONE);
    checkDesign((int)$db->query('SELECT harga_total FROM helmi')->fetchColumn()===175000);
    $sync(); $sync();
    $rows=$db->query('SELECT * FROM helmi')->fetchAll();
    checkDesign(count($rows)===1 && (int)$rows[0]['harga_total']===175000 && !$rows[0]['is_paid']);
    checkDesign(array_column(json_decode($rows[0]['items_json'],true),'total')===[150000,25000]);
    checkDesign(!TempoDesign::quote($db,$job())['pending']);
    try { $db->exec('UPDATE JobDetails SET total_price=150000,extra_charges=NULL'); throw new RuntimeException('Desain tertimpa'); }
    catch (PDOException $e) { checkDesign((string)$e->getCode()==='45000'); }
    echo "OK satu nota, desain sementara, pemulihan, sinkronisasi ulang dan proteksi harga.\n";
} finally {
    $db->exec("DROP DATABASE $schema");
}
