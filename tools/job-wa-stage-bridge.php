<?php

declare(strict_types=1);

// Caption: hanya proses lokal WA yang dapat menjalankan perintah antrean; file ini tidak melayani HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/db.php';
require_once JOB_ROOT . '/app/WhatsApp/DraftSizeAccess.php';

try {
    $pdo = getDB(false);
    if (($argv[1] ?? '') === 'install') {
        (new \App\WhatsApp\JobStageUndo($pdo))->install();
        draftSizeAccessEnsureSchema($pdo);
        jobIntegrationOutbox($pdo)->ensureSchema();
        echo "{\"installed\":true}\n";
        exit;
    }
    $store = jobWaStageUndo($pdo);
    if (!$store) {
        echo "{\"disabled\":true}\n";
        exit;
    }
    $input = json_decode((string)stream_get_contents(STDIN, 8192),true,512,JSON_THROW_ON_ERROR);
    $token = (string)($input['token'] ?? '');
    $session = (string)($input['session'] ?? '');
    $id = (string)($input['id'] ?? '');
    $action = $input['action'] ?? '';
    // Caption: status mundur dan antrean Mitra ikut rollback jika database menolak salah satunya.
    $canDemote = in_array($action, ['receipt', 'sent'], true);
    if ($canDemote) $pdo->beginTransaction();
    $result = match ($action) {
        'health' => $store->health(),
        'claim' => $store->claim($token,$session,(string)($input['number'] ?? '')),
        'sent' => $store->sent($token,$session,$id,isset($input['ack']) ? (int)$input['ack'] : null),
        'uncertain' => $store->uncertain($token,$session),
        'receipt' => $store->receipt($session,$id),
        'ack' => $store->ack($session,$id,(int)($input['ack'] ?? 0)),
        'pull' => $store->pull(),
        'retract_result' => $store->retractResult($token,(string)$input['state'],(string)($input['reason'] ?? '')),
        default => throw new InvalidArgumentException('Aksi bridge WA tidak dikenal.'),
    };
    if (!empty($result['job_id'])) {
        enqueueJobIntegrationSync($pdo,$result['job_id'],true,false);
    }
    if ($canDemote) $pdo->commit();
    if (!empty($result['job_id'])) {
        notifySSE('job_changed',['action'=>'status','id'=>$result['job_id'],'status'=>$result['status']]);
    }
    echo json_encode($result ?? ['ok'=>true],JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[job-wa-stage] ' . $error->getMessage());
    exit(1);
}
