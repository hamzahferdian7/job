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
    file_put_contents($dir.'/dana-device.sha256',hash('sha256','diganti'));
    danaReject(fn()=>\App\PaymentReconciliation\DanaTestDownload::downloadMacro());
} finally {
    foreach (glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
}
