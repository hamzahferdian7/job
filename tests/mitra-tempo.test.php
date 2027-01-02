<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/Order/MitraTempoSync.php';

/** Uji batas tanggal, identitas, pembagian pembayaran dan pembatalan tanpa data produksi. */
function tempoCheck(bool $valid): void
{
    if (!$valid) throw new RuntimeException('Kontrak tempo gagal pada baris '.debug_backtrace()[0]['line']);
}
$job = ['date_in'=>MitraTempo::START, 'customer_phone'=>CUSTOMER_MESSAGE_HELMI_PHONE];
tempoCheck(MitraTempo::applies($job));
tempoCheck(!MitraTempo::applies(['date_in'=>'2026-08-30']+$job));
tempoCheck(!MitraTempo::applies(['customer_phone'=>'08000','customer_name'=>'Helmi']+$job));
tempoCheck(MitraTempoSync::amounts(100,100,400,200)===[50,0]);
tempoCheck(MitraTempoSync::amounts(100,100,400,401)===[100,1]);
tempoCheck(MitraTempoSync::amounts(100,100,400,0)===[0,0]);
tempoCheck(MitraTempoSync::amounts(120,100,400,400)===[0,0]);
tempoCheck(MitraTempoSync::amounts(0,0,0,0)===[0,0]);
try { MitraTempo::requireLocal($job); throw new LogicException('Kas lokal lolos'); }
catch (RuntimeException $e) { tempoCheck($e->getMessage()===MitraTempo::MESSAGE); }
echo "Aturan tempo dan pembagian alokasi lulus.\n";
