<?php
ob_start();
require_once dirname(__DIR__) . '/db.php';
/**
 * POST /japi/upload-sq-ref  (multipart/form-data)
 * Auth: Bearer JWT (job_finance atau job_admin)
 * Field: image (file)
 * Returns: { path: '/designs/sq-reference/filename.jpg' }
 */

define('SQ_REF_DIR', dirname(__DIR__) . '/designs/sq-reference');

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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jErr('Method not allowed', 405);

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jErr('Token tidak ada', 401);
$jwt = verifyJwt($m[1], JWT_SECRET);
if (!$jwt) jErr('Token tidak valid', 401);

$perms = (array)($jwt['permissions'] ?? []);
if (!array_intersect($perms, ['job_admin', 'job_finance', 'job_asisten_sales'])) jErr('Tidak ada izin', 403);

// Kontrol akses internet per user
// Caption performa: endpoint gambar hanya membaca aturan akses dan tidak perlu
// memeriksa seluruh migrasi Dashboard pada setiap file.
$pdo = getDB(false);
enforceInternetAccess($pdo, $jwt);

if (empty($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
    jErr('File tidak valid atau tidak ada');
}

$tmpPath = (string)$_FILES['image']['tmp_name'];
$size = (int)($_FILES['image']['size'] ?? 0);
if ($size <= 0 || $size > 12 * 1024 * 1024) jErr('Ukuran gambar harus antara 1 byte dan 12 MB');
// Caption keamanan: nama file boleh dipalsukan, sehingga format ditentukan dari isi bitmap.
$mimeMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime = $finfo ? (string)finfo_file($finfo, $tmpPath) : '';
if ($finfo) finfo_close($finfo);
$dimensions = @getimagesize($tmpPath);
if (!isset($mimeMap[$mime]) || $dimensions === false) jErr('Format gambar harus JPG, PNG, atau WebP');
if ((int)$dimensions[0] < 1 || (int)$dimensions[1] < 1 || (int)$dimensions[0] > 12000 || (int)$dimensions[1] > 12000) jErr('Dimensi gambar tidak valid');
$ext = $mimeMap[$mime];

if (!is_dir(SQ_REF_DIR)) @mkdir(SQ_REF_DIR, 0777, true);

$fname = 'sq-ref-' . date('Ymd-His') . '-' . substr(uniqid(), -5) . '.' . $ext;
$fpath = SQ_REF_DIR . '/' . $fname;

if (!move_uploaded_file($tmpPath, $fpath)) jErr('Gagal menyimpan gambar', 500);
@chmod($fpath, 0644);
// Caption draft Mal: cap waktu hanya untuk referensi motif biasa, bukan gambar kerja 1:1.
$isMalDraft = (string)($_POST['purpose'] ?? '') === 'mal-draft';
if (!$isMalDraft) jobStampImageTimestamp($fpath, 'Referensi SQ');

jOk(['path' => '/designs/sq-reference/' . $fname]);
