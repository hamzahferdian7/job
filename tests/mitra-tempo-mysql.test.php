<?php
declare(strict_types=1);
require __DIR__.'/mitra-tempo.test.php';
if (PHP_SAPI !== 'cli' || getenv('TEMPO_TEST_MYSQL') !== '1') exit;

/** Tabel sementara hanya berlaku di koneksi ini. Alias tambahan menghindari batas buka ulang tabel sementara MySQL. */
class TempoFixture extends PDO
{
    public function query(string $sql, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        return parent::query(str_replace(['mitra.rekap_items x','mitra.rekap_payment_allocations z'],
            ['mitra.test_items x','mitra.test_alloc z'], $sql), $fetchMode, ...$args);
    }
}
$db = new TempoFixture('mysql:host=localhost;dbname=Dashboard_BCM;charset=utf8mb4', getenv('DB_USER') ?: 'root', getenv('DB_PASS') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach ([
    'JobDetails'=>'id INT, order_number VARCHAR(50),customer_phone VARCHAR(30),date_in DATE,status VARCHAR(30),total_price INT,diskon INT,dp_amount INT,is_paid INT,updatedAt DATETIME',
    'Payments'=>'job_id INT',
    'mitra.HelmiJobArchive'=>'job_id INT,user_id INT,order_number VARCHAR(50),cutting_id INT,design_id INT,reference_total INT,harga_total INT',
    'mitra.helmi'=>'source_type VARCHAR(30),id INT, job_id INT,user_id INT,order_number VARCHAR(50),harga_total INT,status VARCHAR(30)',
    'mitra.mitra_tables'=>'user_id INT,table_name VARCHAR(20)',
    'mitra.rekap_items'=>'id INT,user_id INT,source_table VARCHAR(20),source_id INT,order_number VARCHAR(50),harga_total INT,rekap_id INT',
    'mitra.rekap_batches'=>'id INT,user_id INT',
    'mitra.rekap_payment_allocations'=>'rekap_id INT,user_id INT,payment_id INT,amount INT',
    'mitra.pembayaran'=>'id INT,user_id INT,jumlah INT',
    'mitra.test_items'=>'rekap_id INT,harga_total INT',
    'mitra.test_alloc'=>'payment_id INT,amount INT'
] as $table=>$fields) $db->exec("CREATE TEMPORARY TABLE $table ($fields)");
$db->prepare("INSERT INTO JobDetails VALUES (1,'TEST',?,'2026-09-01','SELESAI',120,20,0,0,NULL)")->execute([CUSTOMER_MESSAGE_HELMI_PHONE]);
$db->exec("INSERT INTO mitra.helmi VALUES('job_import',1,1,4,'TEST',100,'selesai')");
$db->exec("INSERT INTO mitra.mitra_tables VALUES(4,'helmi')");
$db->exec("INSERT INTO mitra.rekap_items VALUES(1,4,'helmi',1,'TEST',100,2)");
$db->exec("INSERT INTO mitra.rekap_batches VALUES(2,4)");
$db->exec("INSERT INTO mitra.test_items VALUES(2,100)");
$db->exec("INSERT INTO mitra.pembayaran VALUES(7,4,150)");
foreach ([50,100,151,100,0] as $amount) {
    $db->exec('DELETE FROM mitra.rekap_payment_allocations');
    $db->exec('DELETE FROM mitra.test_alloc');
    if ($amount) {
        $db->exec("INSERT INTO mitra.rekap_payment_allocations VALUES(2,4,7,$amount)");
        $db->exec("INSERT INTO mitra.test_alloc VALUES(7,$amount)");
    }
    tempoCheck(MitraTempoSync::run($db)===1);
    tempoCheck(MitraTempoSync::run($db)===0);
    $r=$db->query('SELECT * FROM JobDetails')->fetch(PDO::FETCH_ASSOC);
    tempoCheck($r['status']==='SELESAI' && (int)$r['dp_amount']===($amount>150?0:$amount) && (int)$r['is_paid']===(int)($amount===100));
}
echo "MySQL tempo parsial, penuh, alokasi berlebih, pengulangan dan pembatalan lulus.\n";

// Caption: satu JO arsip berasal dari dua baris Mitra tanpa nomor order di rekap.
$db->exec("INSERT INTO mitra.HelmiJobArchive VALUES(1,4,'TEST',2,3,100,80)");
$db->exec("INSERT INTO mitra.helmi VALUES('dxf',2,NULL,4,NULL,81,'selesai'),('dxf',3,NULL,4,NULL,19,'selesai')");
$db->exec("INSERT INTO mitra.rekap_items VALUES(2,4,'helmi',2,NULL,81,2),(3,4,'helmi',3,NULL,19,2)");
$db->exec("UPDATE JobDetails SET date_in='2026-06-21'");
foreach ([50,100,0] as $amount) {
    $db->exec('DELETE FROM mitra.rekap_payment_allocations');
    $db->exec('DELETE FROM mitra.test_alloc');
    if ($amount) {
        $db->exec("INSERT INTO mitra.rekap_payment_allocations VALUES(2,4,7,$amount)");
        $db->exec("INSERT INTO mitra.test_alloc VALUES(7,$amount)");
    }
    tempoCheck(MitraTempoSync::run($db)===1 && MitraTempoSync::run($db)===0);
    $r=$db->query('SELECT * FROM JobDetails')->fetch(PDO::FETCH_ASSOC);
    tempoCheck((int)$r['dp_amount']===$amount && (int)$r['is_paid']===(int)($amount===100));
}
echo "Rekap cutting dan desain, pembulatan, pembatalan dan sinkronisasi ulang lulus.\n";
