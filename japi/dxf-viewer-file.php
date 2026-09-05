<?php
/**
 * File DXF terhubung untuk viewer Nota.
 *
 * Caption arsitektur:
 * - Endpoint hanya dapat dibaca Admin yang membawa JWT dashboard valid.
 * - Nama file dicari hanya di folder fiber yang terdaftar untuk job terkait.
 * - Validasi realpath mencegah pembacaan file di luar FIBER_BASE.
 */
require_once dirname(__DIR__) . '/db.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');

/** Caption: kirim error seragam tanpa membocorkan lokasi file server. */
function dxfViewerError(string $message, int $status = 400): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Caption: verifikasi tanda tangan dan masa aktif JWT dashboard. */
function dxfViewerVerifyJwt(string $token, string $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $signature = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true);
    if (!is_string($signature) || !hash_equals($expected, $signature)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

/** Caption: samakan format permission string/array sebelum pengecekan role. */
function dxfViewerPermissions(array $jwt): array {
    $permissions = $jwt['permissions'] ?? [];
    if (is_string($permissions)) $permissions = json_decode($permissions, true) ?: [];
    return is_array($permissions) ? $permissions : [];
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') dxfViewerError('Method tidak diizinkan.', 405);

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $match)) dxfViewerError('Token tidak ada.', 401);
$jwt = dxfViewerVerifyJwt($match[1], JWT_SECRET);
if (!$jwt) dxfViewerError('Token tidak valid.', 401);
if (!in_array('job_admin', dxfViewerPermissions($jwt), true)) {
    dxfViewerError('Viewer file DXF terhubung hanya tersedia untuk Admin.', 403);
}

$jobId = filter_var($_GET['job_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$filename = trim((string)($_GET['filename'] ?? ''));
if (!$jobId) dxfViewerError('ID nota tidak valid.');
if ($filename === '' || basename(str_replace('\\', '/', $filename)) !== $filename) {
    dxfViewerError('Nama file DXF tidak valid.');
}
if (!preg_match('/\.dxf$/i', $filename)) dxfViewerError('File harus berformat DXF.');

$fiberRoot = realpath(FIBER_BASE);
if (!$fiberRoot || !is_dir($fiberRoot)) dxfViewerError('Penyimpanan DXF tidak tersedia.', 503);
$fiberPrefix = rtrim(str_replace('\\', '/', $fiberRoot), '/') . '/';

try {
    $pdo = getDB();
    $folderStmt = $pdo->prepare(
        "SELECT folder_path AS path FROM FiberFolders WHERE job_id = ?
         UNION
         SELECT file_dxf AS path FROM JobDetails WHERE id = ? AND file_dxf IS NOT NULL AND file_dxf != ''"
    );
    $folderStmt->execute([$jobId, $jobId]);
    $registeredPaths = $folderStmt->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $error) {
    dxfViewerError('Data folder DXF tidak dapat dibaca.', 500);
}

$resolvedFile = null;
foreach ($registeredPaths as $registeredPath) {
    $registeredReal = realpath((string)$registeredPath);
    if (!$registeredReal) continue;
    $registeredNormalized = str_replace('\\', '/', $registeredReal);
    if ($registeredNormalized !== rtrim($fiberRoot, '/') && !str_starts_with($registeredNormalized . '/', $fiberPrefix)) continue;

    if (is_file($registeredReal)) {
        if (basename($registeredReal) !== $filename) continue;
        $folderReal = dirname($registeredReal);
    } else {
        $folderReal = $registeredReal;
    }
    $folderNormalized = rtrim(str_replace('\\', '/', $folderReal), '/') . '/';
    $candidateReal = realpath($folderReal . DIRECTORY_SEPARATOR . $filename);
    if (!$candidateReal || !is_file($candidateReal)) continue;
    $candidateNormalized = str_replace('\\', '/', $candidateReal);
    if (!str_starts_with($candidateNormalized, $fiberPrefix)) continue;
    if (!str_starts_with($candidateNormalized, $folderNormalized)) continue;
    $resolvedFile = $candidateReal;
    break;
}

if (!$resolvedFile) dxfViewerError('File DXF terhubung tidak ditemukan.', 404);
$fileSize = filesize($resolvedFile);
if ($fileSize === false || $fileSize > 30 * 1024 * 1024) {
    dxfViewerError('File DXF terlalu besar untuk viewer.', 413);
}

header('Content-Type: application/dxf; charset=utf-8');
header('Content-Length: ' . $fileSize);
readfile($resolvedFile);
