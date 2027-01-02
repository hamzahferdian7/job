<?php
/** Uji nominal, filter aplikasi dan input riwayat tanpa menyentuh database produksi. */
use App\PaymentReconciliation\DanaBusiness;
use App\PaymentReconciliation\PaymentReconciliationException;
foreach (['PaymentReconciliationException','WebhookInput','DanaBusiness'] as $class) require_once dirname(__DIR__)."/app/PaymentReconciliation/$class.php";
function danaCheck(bool $ok): void {
    if (!$ok) throw new RuntimeException('Kontrak DANA gagal di baris '.debug_backtrace()[0]['line']);
}
function danaReject(callable $action): void {
    try { $action(); } catch (PaymentReconciliationException $e) { return; }
    throw new RuntimeException('Input DANA seharusnya ditolak.');
}
$event = time()."123\nPembayaran Masuk\nRp2 diterima di Barokah CNC Madura, Service.";
danaCheck(DanaBusiness::parse($event)[0]===2);
danaCheck(DanaBusiness::parse(str_replace('Rp2','Rp750.000,00',$event))[0]===750000);
foreach (['Pembayaran Masuk'=>'Pembayaran Keluar','Rp2'=>'Rp0','Barokah'=>'Lain','Rp2'=>'Rp2,50','Service.'=>'Service. OTP','diterima'=>'dikirim'] as $a=>$b) {
    danaReject(fn()=>DanaBusiness::parse(str_replace($a,$b,$event)));
}
danaReject(fn()=>DanaBusiness::parse("Login ulang ke DANA"));
danaReject(fn()=>DanaBusiness::history(['rrn'=>'123','amount'=>'10','at'=>'2026-12-01T10:25']));
danaCheck(DanaBusiness::history(['rrn'=>'000000000001','amount'=>'10','at'=>'2026-12-01T10:25'])[2]==='rrn-000000000001');
echo "Filter DANA dan input riwayat lulus.\n";
/** Periksa paket hasil ekspor sintetis di lokasi privat lalu bersihkan token tes. */
$dir = sys_get_temp_dir().'/dana-md-test-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/tools/dana-macrodroid.php').' '.escapeshellarg($dir),$out,$status);
    danaCheck($status===0);
    $macros=json_decode(file_get_contents($dir.'/DANA-Bisnis-Hamzah.mdr'),true,512,JSON_THROW_ON_ERROR)['macroList'];
    danaCheck(count($macros)===2 && $macros[0]['m_GUID']!==$macros[1]['m_GUID']);
    danaCheck($macros[0]['m_triggerList'][0]['m_packageNameList']===['id.dana']);
    danaCheck($macros[1]['m_triggerList'][0]['m_seconds']===300);
    foreach ($macros as $macro) {
        $request=$macro['m_actionList'][0]['requestConfig'];
        danaCheck($macro['m_enabled'] && !$request['followRedirects'] && !$request['allowAnyCertificate']);
        danaCheck($request['queryParams']===[] && $request['headerParams'][0]['paramName']==='X-Dana-Device');
        danaCheck(hash('sha256',$request['headerParams'][0]['paramValue'])===file_get_contents($dir.'/dana-device.sha256'));
    }
    // Uji unduhan dan penolakan kunci lama di direktori privat sementara.
    $class = file_get_contents(dirname(__DIR__).'/app/PaymentReconciliation/DanaBusiness.php');
    $fixture = str_replace(['class DanaBusiness', '/opt/bcm-qris/'], ['class DanaTestDownload', $dir.'/'], $class);
    file_put_contents($dir.'/fixture.php',$fixture);
    require $dir.'/fixture.php';
    $download = \App\PaymentReconciliation\DanaTestDownload::downloadMacro();
    danaCheck($download['content'] === file_get_contents($dir.'/DANA-Bisnis-Hamzah.mdr'));
    // Kedua kelompok ikut dalam satu ekspor, dengan ID dan kunci yang tetap sama.
    require_once dirname(__DIR__).'/app/PaymentReconciliation/MacroDroidTemplate.php';
    require_once dirname(__DIR__).'/app/PaymentReconciliation/BrimoVoice.php';
    $generator = new \App\PaymentReconciliation\MacroDroidTemplate(dirname(__DIR__).'/templates/macrodroid-brimo-listener.mdr');
    $bank = $generator->render('brimo_'.bin2hex(random_bytes(32)), ['id'=>1,'sales_name'=>'Contoh']);
    $bank = \App\PaymentReconciliation\BrimoVoice::addMacro($bank,'1.'.bin2hex(random_bytes(32)));
    $combined = DanaBusiness::combineMacros($bank['content'],$download['content']);
    $list = json_decode($combined['content'],true,512,JSON_THROW_ON_ERROR)['macroList'];
    $expected = array_merge(json_decode($bank['content'],true)['macroList'],$macros);
    foreach ($expected as $i=>$item) $expected[$i]['m_category'] = $i<2 ? 'BRImo Hamzah' : 'DANA Hamzah';
    danaCheck($list === $expected && count($list) === 4);
    danaReject(fn()=>DanaBusiness::combineMacros($bank['content'],$bank['content']));
    file_put_contents($dir.'/dana-device.sha256',hash('sha256','diganti'));
    danaReject(fn()=>\App\PaymentReconciliation\DanaTestDownload::downloadMacro());
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}

// Foto QRIS wajib dibaca dari media. Uji nominal kecil, model gagal dan perbedaan antar pembacaan.
require_once dirname(__DIR__).'/app/PaymentReconciliation/PaymentProofOcr.php';
$sample = "QRIS Berhasil\nBarokah CNC Madura\nTotal Rp2\n02 Jan 2027 09:19 WIB";
$llm = ['receipt'=>true,'success'=>true,'merchant'=>true,'qris'=>true,'amount'=>2];
$read = static fn($a,$b,$model)=>\App\PaymentReconciliation\PaymentProofOcr::readQr($a,$b,'2027-01-02 09:22:00',$model);
danaCheck($read($sample,$sample,$llm)['dana_verified']);
danaCheck(!$read($sample,$sample,null)['dana_verified']);
danaCheck(!$read($sample,'Rp3',$llm)['dana_verified']);
danaCheck(!$read($sample,'pending',$llm)['dana_verified']);
danaCheck(!$read($sample,'',['amount'=>2000]+$llm)['dana_verified']);
danaCheck(!$read(str_replace('Barokah','Lain',$sample),'',$llm)['dana_verified']);
danaCheck(!$read(str_replace('09:19','',$sample),'',$llm)['dana_verified']);

// Struk tanpa logo terbaca harus cocok dengan PAN terdaftar dan satu RRN lengkap.
$pan = str_repeat('1',18);
$plain = str_replace(['QRIS ','Barokah'],['DANA ','Pembayaran ke Barokah'],$sample)."\nMerchant PAN $pan"."3\nRRN 123456789012";
$verify = static fn($a,$b='', $model=[])=>\App\PaymentReconciliation\PaymentProofOcr::readQr(
    $a,$b,'2027-01-02 09:22:00',$model+['qris'=>false]+$llm,$pan)['dana_verified'];
danaCheck($verify($plain,$plain));
danaCheck($verify(str_replace($pan.'3',$pan,$plain)));
danaCheck(!$verify(str_replace($pan.'3',$pan.'4',$plain)));
danaCheck(!$verify(str_replace($pan,str_repeat('2',18),$plain)));
danaCheck(!$verify($plain,'RRN 123456789013'));
danaCheck(!$verify(str_replace('RRN','ID',$plain)));
danaCheck(!$verify($plain,'pending'));
danaCheck(!$verify($plain,'',['merchant'=>false]));
