<?php
/** Hanya penerima internal. Nominal tidak diambil dari HTTP, melainkan dari rekap dan deposit Mitra. */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit; }
$body = file_get_contents('php://input');
$key = trim((string)file_get_contents('/etc/bcm-tempo.key'));
if (strlen($key)<32 || !hash_equals(hash_hmac('sha256', 'mitra:'.$body, $key), $_SERVER['HTTP_X_TEMPO'] ?? '')) {
    http_response_code(403); exit;
}
$data = json_decode($body, true);
if (abs(time()-(int)($data['time'] ?? 0))>60 || empty($data['revision'])) { http_response_code(403); exit; }
require_once dirname(__DIR__).'/db.php';
require_once dirname(__DIR__).'/app/Order/MitraTempoSync.php';
try {
    $db = getDB(false);
    $revision = (int)$data['revision'];
    $check = $db->prepare('SELECT 1 FROM mitra.TempoWebhook WHERE id=1 AND revision>=? AND sent<?');
    $check->execute([$revision,$revision]);
    if (!$check->fetchColumn()) { http_response_code(409); exit; }
    $changed = MitraTempoSync::run($db);
    if ($changed) notifySSE('job_changed', ['action'=>'payment']);
    header('Content-Type: application/json');
    echo json_encode(['revision'=>$revision, 'changed'=>$changed]);
} catch (Throwable $e) {
    error_log('Webhook tempo gagal: '.$e->getMessage());
    http_response_code(500);
}
