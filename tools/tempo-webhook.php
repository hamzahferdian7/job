<?php
/** Hanya penerima internal. Pelunasan selalu mengikuti rekap dan deposit Mitra. */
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
// Jalur bertanda tangan ini hanya menambah desain pada nota tempo yang belum dibayar.
function addHistory(PDO $db, int $id, ?string $from, string $to, string $actor, ?string $note = null): void {
    $db->prepare('INSERT INTO JobOrderHistories (job_order_id,from_status,to_status,changed_by,note,createdAt)
        VALUES (?,?,?,?,?,NOW())')->execute([$id,$from,$to,$actor,$note]);
}

/** Kunci ulang kedua sisi ketika menyimpan agar rekap baru atau klik ganda tidak mengubah harga. */
function tempoDesignFromMitra(PDO $db, array $data): array {
    require_once dirname(__DIR__).'/app/Order/TempoDesign.php';
    $save = $data['action'] === 'design-add';
    $row = (int)$data['row'];
    $q = $db->prepare("SELECT COALESCE(a.job_id,h.job_id) FROM mitra.helmi h
        LEFT JOIN mitra.HelmiJobArchive a ON h.source_type='dxf' AND a.cutting_id=h.id AND h.user_id=a.user_id
        WHERE h.id=? AND h.user_id=4 AND (h.source_type='job_import' OR a.cutting_id IS NOT NULL)");
    $q->execute([$row]);
    $id = (int)$q->fetchColumn();
    $db->beginTransaction();
    $q = $db->prepare('SELECT * FROM JobDetails WHERE id=?'.($save ? ' FOR UPDATE' : ''));
    $q->execute([$id]);
    $job = $q->fetch(PDO::FETCH_ASSOC);
    if (!$job) throw new DomainException('Nota belum terhubung ke Job.');
    if ($save) {
        foreach (['helmi WHERE id=?', "rekap_items WHERE source_table='helmi' AND source_id=?"] as $filter) {
            $lock = $db->prepare("SELECT id FROM mitra.$filter FOR SHARE");
            $lock->execute([$row]);
            $lock->fetchAll();
        }
    }
    $quote = TempoDesign::quote($db,$job);
    if ($quote['fee'] !== null) throw new DomainException('Biaya desain sudah diisi di Job.');
    if (!$save) {
        $db->commit();
        return ['cut'=>$quote['cut'], 'revision'=>$quote['revision']];
    }
    TempoDesign::save($db,$id,$data,'Admin Mitra #'.(int)$data['admin']);
    $db->commit();
    syncClientOmset($db,$id);
    notifySSE('job_changed',['action'=>'updated','id'=>$id]);
    try {
        TempoWebhook::send($db,$id);
        $q = $db->prepare('SELECT * FROM JobDetails WHERE id=?');
        $q->execute([$id]);
        $updated = TempoDesign::quote($db,$q->fetch(PDO::FETCH_ASSOC));
        if (!$updated['pending'] && $updated['fee']===$data['fee']) return ['saved'=>true];
    } catch (Throwable $error) {
        error_log('Sinkronisasi desain dari Mitra tertunda: '.$error->getMessage());
    }
    return ['saved'=>false,'error'=>'Desain tersimpan di Job. Sinkronisasi Mitra tertunda.'];
}

// Hanya perintah khusus desain yang menerima nominal. Jalur pelunasan tetap membaca deposit.
if (in_array($data['action'] ?? '', ['design-quote','design-add'],true)) {
    header('Content-Type: application/json');
    try {
        $db = getDB(false);
        echo json_encode(tempoDesignFromMitra($db,$data),JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        if (isset($db) && $db->inTransaction()) $db->rollBack();
        if ($error instanceof DomainException) {
            http_response_code(409);
            echo json_encode(['error'=>$error->getMessage()]);
        } else {
            error_log('Desain dari Mitra: '.$error->getMessage());
            http_response_code(500);
        }
    }
    exit;
}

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
