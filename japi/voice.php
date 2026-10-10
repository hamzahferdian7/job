<?php
/**
 * Voice Message API
 * GET    /japi/voice.php        → list pesan suara aktif
 * POST   /japi/voice.php        → kirim pesan suara baru (admin)
 * DELETE /japi/voice.php?id=X   → hapus pesan suara
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Audio/VoiceTtsQueue.php';
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jOk($data = [], $code = 200) { ob_clean(); http_response_code($code); echo json_encode(array_merge(['success' => true], $data)); exit; }

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt) jErr('Token tidak valid', 401);

$pdo = getDB(false);
enforceInternetAccess($pdo, $jwt);

/** Caption deteksi migrasi: hanya error tabel/kolom lama yang boleh memicu DDL fallback. */
function voiceSchemaMissing(Throwable $error): bool {
    return in_array((string)$error->getCode(), ['42S02', '42S22'], true)
        || (bool)preg_match('/Base table.*not found|Unknown column/i', $error->getMessage());
}

/** Caption polling ringan: GET normal hanya membersihkan kedaluwarsa dan membaca sepuluh pesan aktif. */
function fetchActiveVoiceRows(PDO $pdo): array {
    $pdo->exec("UPDATE VoiceMessages SET is_active=0 WHERE is_active=1 AND created_at < NOW() - INTERVAL 4 HOUR");
    return $pdo->query(
        "SELECT id, author, file_path, message_type, text_message, tts_rate, tts_pitch, duration, created_at
         FROM VoiceMessages
         WHERE is_active=1 AND processing_status='READY'
         ORDER BY id DESC LIMIT 10"
    )->fetchAll(PDO::FETCH_ASSOC);
}

function voiceFileUrl(string $filePath): string {
    $filename = basename($filePath);
    return $filename !== '' ? '/voice-messages/' . rawurlencode($filename) : '';
}

$method = $_SERVER['REQUEST_METHOD'];
$voiceDir = dirname(__DIR__) . '/voice-messages/';
if (!is_dir($voiceDir)) @mkdir($voiceDir, 0755, true);
$voiceTtsQueue = new \App\Audio\VoiceTtsQueue($pdo, $voiceDir);

/** Caption skema: DDL hanya berjalan saat instalasi/fallback atau mutasi, bukan pada polling normal. */
function ensureVoiceSchema(PDO $pdo): void {
    global $voiceTtsQueue;
    $voiceTtsQueue->ensureSchema();
}

// ─── GET: list pesan aktif ───────────────────────────────────────────────────
if ($method === 'GET') {
    try {
        $rows = fetchActiveVoiceRows($pdo);
    } catch (PDOException $error) {
        if (!voiceSchemaMissing($error)) throw $error;
        ensureVoiceSchema($pdo);
        $rows = fetchActiveVoiceRows($pdo);
    }

    foreach ($rows as &$row) {
        $type = $row['message_type'] ?: 'audio';
        $row['message_type'] = $type;
        $row['file_url'] = voiceFileUrl((string)$row['file_path']);
        $row['id']        = (int)$row['id'];
        $row['tts_rate']  = (float)($row['tts_rate'] ?? 1);
        $row['tts_pitch'] = (float)($row['tts_pitch'] ?? 1);
        unset($row['file_path']);
    }
    unset($row);

    jOk(['messages' => $rows]);
}

// ─── POST: simpan pesan suara baru ──────────────────────────────────────────
if ($method === 'POST') {
    ensureVoiceSchema($pdo);
    $perms = (array)($jwt['permissions'] ?? []);
    if (!array_intersect($perms, ['job_admin', 'job_finance'])) {
        jErr('Hanya admin atau sales yang bisa mengirim pesan suara', 403);
    }

    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    $isMultipart = str_starts_with($contentType, 'multipart/form-data');
    $body     = $isMultipart ? $_POST : (json_decode(file_get_contents('php://input'), true) ?: []);
    $ttsText  = trim((string)($body['tts_text'] ?? ''));
    $duration = (float)($body['duration'] ?? 0);
    $author   = $jwt['name'] ?? $jwt['username'] ?? 'Admin';

    if ($ttsText !== '') {
        $ttsText = preg_replace('/\s+/', ' ', $ttsText);
        $textLen = function_exists('mb_strlen') ? mb_strlen($ttsText) : strlen($ttsText);
        if ($textLen > 500) jErr('Teks maksimal 500 karakter');
        $rate  = max(0.7, min(1.25, (float)($body['tts_rate'] ?? 1)));
        $pitch = max(0.8, min(1.2, (float)($body['tts_pitch'] ?? 1)));

        $message = $voiceTtsQueue->enqueue($author, $ttsText, $rate, $pitch, $duration);
        notifySSE('voice_tts_queued', ['id' => $message['id'], 'author' => $author]);
        jOk(['queued' => true, 'message' => $message], 202);
    }

    // Caption upload biner: browser mengirim Blob multipart agar ukuran dan beban CPU tidak membengkak karena base64.
    if ($isMultipart) {
        $upload = $_FILES['audio'] ?? null;
        if (!$upload || !is_array($upload)) jErr('File audio tidak ada');
        $uploadError = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
                jErr('File audio melebihi batas upload server', 413);
            }
            jErr('Upload audio gagal (kode ' . $uploadError . ')');
        }
        $size = (int)($upload['size'] ?? 0);
        if ($size <= 0) jErr('File audio kosong');
        if ($size > 8 * 1024 * 1024) jErr('File audio maksimal 8MB', 413);

        $reportedMime = strtolower(trim(explode(';', (string)($upload['type'] ?? ''))[0]));
        $detectedMime = class_exists('finfo')
            ? strtolower((string)(new finfo(FILEINFO_MIME_TYPE))->file((string)$upload['tmp_name']))
            : $reportedMime;
        $mimeExtensions = [
            'audio/webm' => 'webm', 'video/webm' => 'webm',
            'audio/ogg' => 'ogg', 'application/ogg' => 'ogg',
            'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'video/mp4' => 'mp4',
            'audio/wav' => 'wav', 'audio/x-wav' => 'wav',
        ];
        $ext = $mimeExtensions[$reportedMime] ?? $mimeExtensions[$detectedMime] ?? '';
        $detectedAllowed = isset($mimeExtensions[$detectedMime]) || $detectedMime === 'application/octet-stream';
        if ($ext === '' || !$detectedAllowed) jErr('Format audio tidak didukung');

        $pdo->prepare("INSERT INTO VoiceMessages
            (author, file_path, message_type, duration, processing_status, ready_at)
            VALUES (?, '', 'audio', ?, 'READY', NOW())")
            ->execute([$author, $duration]);
        $id = (int)$pdo->lastInsertId();
        $filename = 'voice_' . $id . '_' . time() . '.' . $ext;
        $filepath = $voiceDir . $filename;
        if (!move_uploaded_file((string)$upload['tmp_name'], $filepath)) {
            $pdo->prepare('DELETE FROM VoiceMessages WHERE id=?')->execute([$id]);
            jErr('Gagal menyimpan file audio', 500);
        }
        @chmod($filepath, 0644);
        $pdo->prepare('UPDATE VoiceMessages SET file_path=? WHERE id=?')->execute([$filepath, $id]);
        notifySSE('voice_changed', ['action' => 'created', 'id' => $id, 'type' => 'audio']);
        jOk(['message' => [
            'id' => $id,
            'author' => $author,
            'message_type' => 'audio',
            'file_url' => voiceFileUrl($filepath),
            'duration' => $duration,
        ]]);
    }

    jErr('Rekaman suara wajib dikirim sebagai multipart biner', 415);
}

// ─── DELETE: hapus pesan ─────────────────────────────────────────────────────
if ($method === 'DELETE') {
    ensureVoiceSchema($pdo);
    $perms = (array)($jwt['permissions'] ?? []);
    if (!array_intersect($perms, ['job_admin', 'job_produksi'])) {
        jErr('Tidak ada izin menghapus pesan suara', 403);
    }

    $id = (int)($_GET['id'] ?? 0);
    if (!$id) jErr('id wajib ada');

    $row = $pdo->prepare("SELECT file_path FROM VoiceMessages WHERE id=? LIMIT 1");
    $row->execute([$id]);
    $vm = $row->fetch(PDO::FETCH_ASSOC);
    if ($vm && $vm['file_path'] && file_exists($vm['file_path'])) {
        @unlink($vm['file_path']); // hapus file fisik
    }
    $pdo->prepare("UPDATE VoiceMessages SET is_active=0 WHERE id=?")->execute([$id]);
    notifySSE('voice_changed', ['action' => 'deleted']);
    jOk(['deleted_id' => $id]);
}

jErr('Method not allowed', 405);
