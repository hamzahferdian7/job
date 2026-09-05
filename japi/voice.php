<?php
/**
 * Voice Message API
 * GET    /japi/voice.php        → list pesan suara aktif
 * POST   /japi/voice.php        → kirim pesan suara baru (admin)
 * DELETE /japi/voice.php?id=X   → hapus pesan suara
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jOk($data = [])         { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }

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

$pdo = getDB();
enforceInternetAccess($pdo, $jwt);
$pdo->exec("CREATE TABLE IF NOT EXISTS VoiceMessages (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    author     VARCHAR(100) NOT NULL,
    file_path  VARCHAR(255) NOT NULL,
    message_type VARCHAR(20) NOT NULL DEFAULT 'audio',
    text_message TEXT NULL,
    tts_rate   FLOAT NOT NULL DEFAULT 1,
    tts_pitch  FLOAT NOT NULL DEFAULT 1,
    duration   FLOAT NOT NULL DEFAULT 0,
    is_active  TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function ensureVoiceColumn(PDO $pdo, string $column, string $definition): void {
    $stmt = $pdo->prepare("SHOW COLUMNS FROM VoiceMessages LIKE ?");
    $stmt->execute([$column]);
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE VoiceMessages ADD COLUMN {$column} {$definition}");
    }
}

ensureVoiceColumn($pdo, 'message_type', "VARCHAR(20) NOT NULL DEFAULT 'audio'");
ensureVoiceColumn($pdo, 'text_message', 'TEXT NULL');
ensureVoiceColumn($pdo, 'tts_rate', 'FLOAT NOT NULL DEFAULT 1');
ensureVoiceColumn($pdo, 'tts_pitch', 'FLOAT NOT NULL DEFAULT 1');

function voiceFileUrl(string $filePath): string {
    $filename = basename($filePath);
    return $filename !== '' ? '/voice-messages/' . rawurlencode($filename) : '';
}

function splitTtsText(string $text, int $maxLen = 180): array {
    $words = preg_split('/\s+/', trim($text)) ?: [];
    $chunks = [];
    $cur = '';
    foreach ($words as $word) {
        if ($word === '') continue;
        $next = $cur === '' ? $word : $cur . ' ' . $word;
        if (strlen($next) > $maxLen && $cur !== '') {
            $chunks[] = $cur;
            $cur = $word;
        } else {
            $cur = $next;
        }
    }
    if ($cur !== '') $chunks[] = $cur;
    return $chunks ?: [$text];
}

function fetchTtsMp3(string $text): string {
    $chunks = splitTtsText($text);
    $audio = '';
    foreach ($chunks as $chunk) {
        $url = 'https://translate.google.com/translate_tts?ie=UTF-8&tl=id&client=tw-ob&q=' . rawurlencode($chunk);
        $ctx = stream_context_create(['http' => [
            'method'  => 'GET',
            'header'  => "User-Agent: Mozilla/5.0\r\nAccept: audio/mpeg,*/*\r\n",
            'timeout' => 12,
        ]]);
        $part = @file_get_contents($url, false, $ctx);
        if ($part === false || strlen($part) < 500) {
            jErr('Gagal membuat audio TTS. Coba lagi beberapa detik lagi.', 502);
        }
        $audio .= $part;
    }
    return $audio;
}

$method = $_SERVER['REQUEST_METHOD'];
$voiceDir = dirname(__DIR__) . '/voice-messages/';
if (!is_dir($voiceDir)) @mkdir($voiceDir, 0755, true);

// ─── GET: list pesan aktif ───────────────────────────────────────────────────
if ($method === 'GET') {
    // Auto-cleanup pesan >4 jam
    $pdo->exec("UPDATE VoiceMessages SET is_active=0 WHERE is_active=1 AND created_at < NOW() - INTERVAL 4 HOUR");

    $rows = $pdo->query(
        "SELECT id, author, file_path, message_type, text_message, tts_rate, tts_pitch, duration, created_at
         FROM VoiceMessages WHERE is_active=1 ORDER BY id DESC LIMIT 10"
    )->fetchAll(PDO::FETCH_ASSOC);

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
    $perms = (array)($jwt['permissions'] ?? []);
    if (!array_intersect($perms, ['job_admin', 'job_finance'])) {
        jErr('Hanya admin atau sales yang bisa mengirim pesan suara', 403);
    }

    $body     = json_decode(file_get_contents('php://input'), true) ?: [];
    $audio    = $body['audio']    ?? '';
    $ttsText  = trim((string)($body['tts_text'] ?? ''));
    $duration = (float)($body['duration'] ?? 0);
    $author   = $jwt['name'] ?? $jwt['username'] ?? 'Admin';

    if ($ttsText !== '') {
        $ttsText = preg_replace('/\s+/', ' ', $ttsText);
        $textLen = function_exists('mb_strlen') ? mb_strlen($ttsText) : strlen($ttsText);
        if ($textLen > 500) jErr('Teks maksimal 500 karakter');
        $rate  = max(0.7, min(1.25, (float)($body['tts_rate'] ?? 1)));
        $pitch = max(0.8, min(1.2, (float)($body['tts_pitch'] ?? 1)));

        $pdo->prepare("INSERT INTO VoiceMessages (author, file_path, message_type, text_message, tts_rate, tts_pitch, duration)
                       VALUES (?, '', 'tts', ?, ?, ?, ?)")
            ->execute([$author, $ttsText, $rate, $pitch, $duration]);
        $id = (int)$pdo->lastInsertId();
        $filename = 'tts_' . $id . '_' . time() . '.mp3';
        $filepath = $voiceDir . $filename;
        $mp3 = fetchTtsMp3($ttsText);
        if (file_put_contents($filepath, $mp3) === false) {
            $pdo->prepare("DELETE FROM VoiceMessages WHERE id=?")->execute([$id]);
            jErr('Gagal menyimpan audio TTS', 500);
        }
        @chmod($filepath, 0644);

        $pdo->prepare("UPDATE VoiceMessages SET file_path=? WHERE id=?")->execute([$filepath, $id]);
        notifySSE('voice_changed', ['action' => 'created', 'id' => $id, 'type' => 'tts']);

        jOk([
            'message' => [
                'id'           => $id,
                'author'       => $author,
                'message_type' => 'tts',
                'text_message' => $ttsText,
                'file_url'     => voiceFileUrl($filepath),
                'tts_rate'     => $rate,
                'tts_pitch'    => $pitch,
                'duration'     => $duration,
            ]
        ]);
    }

    if (!$audio) jErr('Data audio tidak ada');

    // Validasi format base64 data URL (codec params seperti ;codecs=opus diabaikan)
    // Contoh valid: data:audio/webm;base64,... ATAU data:audio/webm;codecs=opus;base64,...
    if (!preg_match('/^data:(audio\/[a-zA-Z0-9+.-]+)[^,]*;base64,(.+)$/s', $audio, $dm)) {
        jErr('Format audio tidak valid');
    }
    // Ambil sub-type saja dari mime type (audio/webm → webm)
    $ext     = strtolower(explode('/', $dm[1])[1] ?? '');
    // Normalisasi ekstensi
    $extMap  = ['mpeg' => 'mp3', 'mp4' => 'mp4', 'webm' => 'webm', 'ogg' => 'ogg', 'wav' => 'wav', 'x-m4a' => 'm4a'];
    $ext     = $extMap[$ext] ?? $ext;
    if (!in_array($ext, ['webm','ogg','mp3','mp4','wav','m4a'])) jErr('Format audio tidak didukung: ' . $ext);

    $decoded = base64_decode($dm[2], true);
    if ($decoded === false) jErr('Gagal decode audio');
    if (strlen($decoded) > 8 * 1024 * 1024) jErr('File audio maksimal 8MB');

    // Insert dulu untuk dapat ID
    $pdo->prepare("INSERT INTO VoiceMessages (author, file_path, message_type, duration) VALUES (?, '', 'audio', ?)")
        ->execute([$author, $duration]);
    $id = (int)$pdo->lastInsertId();

    $filename = 'voice_' . $id . '_' . time() . '.' . $ext;
    $filepath = $voiceDir . $filename;

    if (file_put_contents($filepath, $decoded) === false) {
        $pdo->prepare("DELETE FROM VoiceMessages WHERE id=?")->execute([$id]);
        jErr('Gagal menyimpan file audio', 500);
    }
    @chmod($filepath, 0644);

    $pdo->prepare("UPDATE VoiceMessages SET file_path=? WHERE id=?")->execute([$filepath, $id]);
    notifySSE('voice_changed', ['action' => 'created', 'id' => $id]);

    jOk([
        'message' => [
            'id'       => $id,
            'author'   => $author,
            'message_type' => 'audio',
            'file_url' => voiceFileUrl($filepath),
            'duration' => $duration,
        ]
    ]);
}

// ─── DELETE: hapus pesan ─────────────────────────────────────────────────────
if ($method === 'DELETE') {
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
