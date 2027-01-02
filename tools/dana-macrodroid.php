<?php
/** Buat ekspor privat dua macro DANA. Token baru hanya aktif setelah digest dipasang di luar web. */
if (PHP_SAPI !== 'cli' || $argc !== 2 || !is_dir($argv[1])) exit(1);
umask(0077);
$dir = realpath($argv[1]);
$dest = $dir . '/DANA-Bisnis-Hamzah.mdr';
if (file_exists($dest) || file_exists($dir . '/dana-device.sha256')) exit(1);
$template = file_get_contents(dirname(__DIR__).'/templates/macrodroid-brimo-listener.mdr');
if (substr_count($template, '__BRIMO_WEBHOOK_TOKEN__') !== 1 || preg_match('/brimo_[a-f0-9]{64}/i',$template)) exit(1);
$export = json_decode(str_replace(['brimo_http_code','brimo_response','Kode balasan Brimo','Isi balasan webtoon BRImo'],['dana_http_code','dana_response','Kode balasan DANA','Isi balasan DANA'],$template),true,512,JSON_THROW_ON_ERROR);
$token = bin2hex(random_bytes(32));
$export['timestamp'] = (int)round(microtime(true)*1000);
$source = $export['macroList'][0];
$export['macroList'] = [];
foreach (['payment','ping'] as $event) {
    $payment = $event === 'payment';
    $macro = $source;
    $macro['m_GUID'] = random_int(1,PHP_INT_MAX);
    $macro['lastEditedTimestamp'] = $export['timestamp'];
    $macro['m_excludeLog'] = true;
    $macro['m_name'] = 'DANA Hamzah · ' . ($payment ? 'Pembayaran masuk' : 'Koneksi HP');
    $macro['m_description'] = $payment ? 'Teruskan pembayaran merchant BCM ke pemeriksaan admin.' : 'Kirim status MacroDroid setiap 5 menit. Login DANA perlu diperiksa terpisah.';
    $trigger = $payment ? $source['m_triggerList'][0] : [
        'm_classType'=>'RegularIntervalTrigger','m_seconds'=>300,'m_ignoreReferenceStartTime'=>true,
        'm_useAlarm'=>false,'m_constraintList'=>[],'m_isDisabled'=>false,'m_isOrCondition'=>false,
    ];
    $trigger['m_SIGUID'] = random_int(1,PHP_INT_MAX);
    $trigger['disableLogging'] = true;
    if ($payment) {
        $trigger['m_applicationNameList'] = ['DANA'];
        $trigger['m_packageNameList'] = ['id.dana'];
        $trigger['m_textContent'] = 'diterima di Barokah CNC Madura';
        $trigger['m_supressMultiples'] = false;
    }
    $macro['m_triggerList'] = [$trigger];
    $request = $source['m_actionList'][0];
    $request['disableLogging'] = true;
    $request['m_SIGUID'] = random_int(1,PHP_INT_MAX);
    $request['requestConfig'] = array_replace($request['requestConfig'], [
        'urlToOpen'=>'https://job.barokahcncmadura.my.id/japi/webhooks/brimo.php?dana='.$event,
        'followRedirects'=>false,'queryParams'=>[],
        'headerParams'=>[['paramName'=>'X-Dana-Device','paramValue'=>$token]],
        'contentType'=>'text/plain',
        'contentBodyText'=>$payment ? "{not_timestamp}\n{not_title}\n{notification}" : 'ping',
    ]);
    $macro['m_actionList'] = [$request];
    if ($payment) {
        $notice = $source['m_actionList'][1];
        $notice['m_SIGUID'] = random_int(1,PHP_INT_MAX);
        $notice['disableLogging'] = true;
        $notice['group'] = 'DANA Bisnis';
        $notice['m_notificationSubject'] = 'Rekonsiliasi DANA · Job';
        $notice['notificationIdString'] = '9351';
        $notice['notificatonId'] = 9351;
        $macro['m_actionList'][] = $notice;
    }
    $export['macroList'][] = $macro;
}
$body = json_encode($export, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
if (file_put_contents($dest,$body) !== strlen($body) || file_put_contents($dir.'/dana-device.sha256',hash('sha256',$token)) !== 64) exit(1);
