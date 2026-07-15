<?php
/**
 * OCR / Vision helper for dashboard.
 *
 * POST /japi/ocr.php
 * Auth: Bearer JWT
 * Form fields:
 *   mode=size|payment
 *   image=<file>
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function ocrErr(string $msg, int $code = 400): void {
    ob_clean();
    http_response_code($code);
    echo json_encode(['error' => $msg, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function ocrOk(array $data): void {
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data), JSON_UNESCAPED_UNICODE);
    exit;
}

function ocrVerifyJwt(string $token) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

function ocrRequireAuth(PDO $pdo) {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) ocrErr('Token tidak ada', 401);
    $jwt = ocrVerifyJwt($m[1]);
    if (!$jwt) ocrErr('Token tidak valid', 401);
    enforceInternetAccess($pdo, $jwt);
    return $jwt;
}

function ocrConfig(): array {
    $cfg = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
    return [
        'key' => trim((string)(getenv('OPENROUTER_API_KEY') ?: ($cfg['openrouter_key'] ?? ''))),
        'model' => trim((string)(getenv('OPENROUTER_MODEL') ?: ($cfg['openrouter_model'] ?? 'openai/gpt-4o-mini'))),
    ];
}

function ocrPrompt(string $mode): string {
    if ($mode === 'payment') {
        return 'Ini adalah bukti transfer/pembayaran. Ekstrak NOMINAL uang yang ditransfer/dibayar. HANYA balas dengan angka saja tanpa format. Contoh: 500000. Jika tidak ditemukan nominal, balas: 0';
    }
    return <<<'PROMPT'
Anda adalah "Agent Barokah CNC", asisten cerdas untuk jasa laser cutting plat besi/galvanis/stainless/aluminium.

TUGAS: Ekstrak SEMUA komponen ukuran dari gambar ini (bisa tulisan tangan, catatan, tabel, desain teknis).

ATURAN:
- Panjang = dimensi sumbu X/horizontal, dalam CM.
- Tinggi = dimensi sumbu Y/vertikal, dalam CM.
- Tebal = ketebalan plat/material, dalam MM.
- Qty = jumlah/kuantitas.
- P atau panjang = panjang.
- T atau tinggi = tinggi.
- L/lebar dipetakan ke tinggi jika berpasangan dengan P, dan dipetakan ke panjang jika berpasangan dengan T.
- Jika dimensi bidang ditulis dalam mm, konversi ke CM. Contoh 1200mm x 800mm menjadi 120 x 80.
- Angka kecil dengan satuan mm seperti 0.8mm, 1.2mm, 3mm adalah tebal, bukan dimensi bidang.
- Hanya ekstrak yang tertulis di gambar, jangan mengarang.

HANYA balas JSON array tanpa markdown/codeblock.
Format: [{"panjang":120,"tinggi":80,"tebal":3,"qty":2}]
Jika tidak ada ukuran sama sekali, balas: []
PROMPT;
}

function ocrUploadData(): array {
    if (empty($_FILES['image']) || !is_uploaded_file($_FILES['image']['tmp_name'])) {
        ocrErr('File image wajib dikirim');
    }
    $file = $_FILES['image'];
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) ocrErr('Upload image gagal');
    if (($file['size'] ?? 0) > 12 * 1024 * 1024) ocrErr('Ukuran gambar maksimal 12MB');

    $bytes = file_get_contents($file['tmp_name']);
    if ($bytes === false || $bytes === '') ocrErr('Gambar kosong');
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']) ?: ($file['type'] ?? 'image/jpeg');
    if (!preg_match('#^image/(jpeg|png|webp|gif)$#i', $mime)) ocrErr('Format gambar tidak didukung');
    return [$mime, base64_encode($bytes)];
}

function ocrOpenRouter(string $mode, string $mime, string $base64): array {
    $cfg = ocrConfig();
    if ($cfg['key'] === '') ocrErr('OpenRouter key belum diset di server', 500);

    $payload = [
        'model' => $cfg['model'] ?: 'openai/gpt-4o-mini',
        'messages' => [[
            'role' => 'user',
            'content' => [
                ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $base64]],
                ['type' => 'text', 'text' => ocrPrompt($mode)],
            ],
        ]],
        'max_tokens' => $mode === 'payment' ? 40 : 700,
    ];

    $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $cfg['key'],
            'HTTP-Referer: ' . (($GLOBALS['waBaseUrl'] ?? '') ?: 'https://job.barokahcncmadura.my.id'),
            'X-Title: Barokah CNC Dashboard OCR',
        ],
        CURLOPT_TIMEOUT => 35,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($resp === false || $err) ocrErr('AI tidak bisa dihubungi: ' . ($err ?: 'unknown'), 502);
    $data = json_decode($resp, true);
    if ($code === 402 || $code === 429 || str_contains(strtolower((string)($data['error']['message'] ?? '')), 'insufficient')) {
        ocrErr('SALDO_HABIS', 402);
    }
    if ($code < 200 || $code >= 300) ocrErr('AI_HTTP_' . $code . ': ' . ($data['error']['message'] ?? $resp), 502);
    if (!empty($data['error'])) ocrErr('AI_ERROR: ' . ($data['error']['message'] ?? json_encode($data['error'])), 502);

    return [
        'raw' => trim((string)($data['choices'][0]['message']['content'] ?? '')),
        'model' => $cfg['model'],
    ];
}

function ocrCleanJsonText(string $text): string {
    $text = preg_replace('/```[a-zA-Z]*\s*/', '', $text);
    $text = str_replace('```', '', $text);
    $text = trim($text);
    if (preg_match('/(\[[\s\S]*\])/', $text, $m)) return trim($m[1]);
    return $text;
}

function ocrNum($value): float {
    if ($value === null || $value === '') return 0.0;
    return (float)str_replace(',', '.', (string)$value);
}

function ocrNormalizeSizeRow(array $row): ?array {
    $panjang = ocrNum($row['panjang'] ?? $row['p'] ?? $row['length'] ?? $row['width'] ?? 0);
    $tinggi = ocrNum($row['tinggi'] ?? $row['lebar'] ?? $row['l'] ?? $row['t'] ?? $row['height'] ?? 0);
    $tebal = ocrNum($row['tebal'] ?? $row['tb'] ?? $row['thickness'] ?? 0);
    $qty = (int)ocrNum($row['qty'] ?? $row['jumlah'] ?? $row['quantity'] ?? 1);

    if ($panjang >= 1000 || (!empty($row['unit']) && strtolower((string)$row['unit']) === 'mm')) $panjang = round($panjang / 10, 2);
    if ($tinggi >= 1000 || (!empty($row['unit']) && strtolower((string)$row['unit']) === 'mm')) $tinggi = round($tinggi / 10, 2);
    if ($panjang <= 0 || $tinggi <= 0 || $panjang > 10000 || $tinggi > 10000) return null;

    $out = ['panjang' => $panjang, 'tinggi' => $tinggi, 'qty' => max(1, $qty)];
    if ($tebal > 0 && $tebal < 100) $out['tebal'] = $tebal;
    return $out;
}

function ocrRegexSizes(string $text): array {
    $rows = [];
    if (preg_match_all('/(\d+(?:[,.]\d+)?)\s*(mm|cm)?\s*[xX×]\s*(\d+(?:[,.]\d+)?)\s*(mm|cm)?(?:\s*[xX×]\s*(\d+(?:[,.]\d+)?)\s*(mm)?)?(?:\s*(?:x|qty|pcs|buah)\s*(\d+))?/iu', $text, $m, PREG_SET_ORDER)) {
        foreach ($m as $r) {
            $p = ocrNum($r[1]);
            $t = ocrNum($r[3]);
            $unitP = strtolower($r[2] ?? '');
            $unitT = strtolower($r[4] ?? '');
            if ($unitP === 'mm' || $p >= 1000) $p = round($p / 10, 2);
            if ($unitT === 'mm' || $t >= 1000) $t = round($t / 10, 2);
            $row = ['panjang' => $p, 'tinggi' => $t, 'qty' => (int)($r[7] ?? 1) ?: 1];
            $tb = ocrNum($r[5] ?? 0);
            if ($tb > 0 && $tb < 100) $row['tebal'] = $tb;
            $norm = ocrNormalizeSizeRow($row);
            if ($norm) $rows[] = $norm;
        }
    }
    return $rows;
}

function ocrParseSizes(string $raw): array {
    $clean = ocrCleanJsonText($raw);
    $parsed = json_decode($clean, true);
    $rows = [];
    if (is_array($parsed)) {
        foreach ($parsed as $row) {
            if (!is_array($row)) continue;
            $norm = ocrNormalizeSizeRow($row);
            if ($norm) $rows[] = $norm;
        }
    }
    if (!$rows) $rows = ocrRegexSizes($raw);
    return $rows;
}

function ocrParseNominal(string $raw): int {
    $raw = trim($raw);
    if ($raw === '') return 0;
    if (preg_match_all('/(?:Rp\.?\s*)?([0-9]{1,3}(?:[.,][0-9]{3})+|[0-9]{4,})/i', $raw, $m)) {
        $vals = [];
        foreach ($m[1] as $v) {
            $vals[] = (int)preg_replace('/\D+/', '', $v);
        }
        return $vals ? max($vals) : 0;
    }
    return (int)preg_replace('/\D+/', '', $raw);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ocrErr('Method not allowed', 405);

$pdo = getDB();
$jwt = ocrRequireAuth($pdo);
$mode = strtolower(trim((string)($_POST['mode'] ?? $_GET['mode'] ?? 'size')));
if (!in_array($mode, ['size', 'payment'], true)) ocrErr('mode harus size atau payment');
[$mime, $base64] = ocrUploadData();
$ai = ocrOpenRouter($mode, $mime, $base64);

if ($mode === 'payment') {
    ocrOk(['nominal' => ocrParseNominal($ai['raw']), 'raw' => $ai['raw'], 'model' => $ai['model']]);
}

ocrOk(['sizes' => ocrParseSizes($ai['raw']), 'raw' => $ai['raw'], 'model' => $ai['model']]);
