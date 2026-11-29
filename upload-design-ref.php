<?php
/**
 * Upload gambar referensi desain (kualitas penuh, tanpa kompresi)
 * POST multipart/form-data, field: file
 * Auth: Bearer JWT
 * Returns: { success, url }
 */

define('UPLOAD_DIR', __DIR__ . '/designs/reference/');
require_once __DIR__ . '/db.php';
define('UPLOAD_URL', '/designs/reference/');

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data)              { echo json_encode(array_merge(['success' => true], $data)); exit; }
function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload  = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonErr('Method not allowed', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);
// Caption performa: upload hanya membaca aturan akses; migrasi skema lengkap
// tidak perlu diulang untuk setiap foto referensi.
$pdo = getDB(false);
enforceInternetAccess($pdo, $payload);

if (empty($_FILES['file'])) jsonErr('File tidak ada');
$f = $_FILES['file'];
if ($f['error'] !== UPLOAD_ERR_OK) jsonErr('Upload error: ' . $f['error']);
if ((int)($f['size'] ?? 0) <= 0 || (int)$f['size'] > 12 * 1024 * 1024) jsonErr('Ukuran gambar harus antara 1 byte dan 12 MB');

// Validasi tipe file
$allowedMime = ['image/jpeg','image/png','image/webp','image/gif'];
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime  = finfo_file($finfo, $f['tmp_name']);
finfo_close($finfo);
if (!in_array($mime, $allowedMime)) jsonErr('Tipe file tidak didukung: ' . $mime);
$dimensions = @getimagesize($f['tmp_name']);
if ($dimensions === false || (int)$dimensions[0] < 1 || (int)$dimensions[1] < 1 || (int)$dimensions[0] > 12000 || (int)$dimensions[1] > 12000) jsonErr('Dimensi gambar tidak valid');

// Buat nama file unik
$ext      = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'][$mime];
$basename = 'ref-' . date('Ymd-His') . '-' . substr(md5(uniqid()), 0, 6) . '.' . $ext;
$dest     = UPLOAD_DIR . $basename;

if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0775, true);
if (!move_uploaded_file($f['tmp_name'], $dest)) jsonErr('Gagal menyimpan file', 500);
@chmod($dest, 0644);
// Caption draft Mal: hasil ukur disimpan bersih, sedangkan referensi umum tetap bertanggal.
$isMalDraft = (string)($_POST['purpose'] ?? '') === 'mal-draft';
if (!$isMalDraft) jobStampImageTimestamp($dest, 'Referensi Job');

jsonOk(['url' => UPLOAD_URL . $basename, 'filename' => $basename]);
