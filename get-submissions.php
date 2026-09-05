<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/design-image-lib.php';
/**
 * Get design submissions for a job order (admin view)
 * GET /get-submissions.php?jobOrderId=X
 * Auth: Bearer <admin JWT>
 * Returns: { submissions: [...] }
 */


$waConfig = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
$BASE_URL = rtrim($waConfig['base_url'] ?? 'https://job.barokahcncmadura.my.id', '/');

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) {
    ob_clean(); http_response_code($code);
    echo json_encode(['error' => $msg]); exit;
}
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

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

$jobOrderId = (int)($_GET['jobOrderId'] ?? 0);
if (!$jobOrderId) jsonErr('jobOrderId tidak valid');

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    jsonErr('DB error', 500);
}
enforceInternetAccess($pdo, $payload);
designImageEnsureColumns($pdo);

$approvedSubmissionId = 0;
$approvedPath = null;
try {
    $hasApprovedSubmission = designImageHasApprovedSubmissionColumn($pdo);
    $jobFields = $hasApprovedSubmission ? 'foto_approved, approved_submission_id' : 'foto_approved';
    $jobStmt = $pdo->prepare("SELECT {$jobFields} FROM JobDetails WHERE id = ? LIMIT 1");
    $jobStmt->execute([$jobOrderId]);
    $jobRow = $jobStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $approvedSubmissionId = $hasApprovedSubmission ? (int)($jobRow['approved_submission_id'] ?? 0) : 0;
    $approvedPath = designImageNormalizePublicPath($jobRow['foto_approved'] ?? null);
} catch (Throwable $e) {
    $approvedSubmissionId = 0;
    $approvedPath = null;
}

$stmt = $pdo->prepare(
    "SELECT ds.*, du.name AS designer_name
     FROM DesignSubmissions ds
     LEFT JOIN DesignerUsers du ON du.id = ds.designer_id
     WHERE ds.job_order_id = ? AND ds.notes NOT LIKE 'REVISI:%'
     ORDER BY ds.submitted_at DESC"
);
$stmt->execute([$jobOrderId]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$svgPathStats = [];
foreach ($rows as $row) {
    $svgPath = designImageNormalizePublicPath($row['svg_path'] ?? null);
    if (!$svgPath) continue;
    if (!isset($svgPathStats[$svgPath])) {
        $svgPathStats[$svgPath] = ['count' => 0, 'latest_id' => 0, 'latest_at' => ''];
    }
    $svgPathStats[$svgPath]['count']++;
    $submittedAt = (string)($row['submitted_at'] ?? '');
    if (
        $submittedAt > $svgPathStats[$svgPath]['latest_at']
        || ($submittedAt === $svgPathStats[$svgPath]['latest_at'] && (int)$row['id'] > $svgPathStats[$svgPath]['latest_id'])
    ) {
        $svgPathStats[$svgPath]['latest_id'] = (int)$row['id'];
        $svgPathStats[$svgPath]['latest_at'] = $submittedAt;
    }
}

foreach ($rows as &$row) {
    if ((int)($row['designer_id'] ?? 0) === 0 && trim((string)($row['designer_name'] ?? '')) === '') {
        $row['designer_name'] = 'Shop Master';
    }
    $row['jpg_url'] = designImageUrl($row, $BASE_URL);
    $row['svg_url'] = $row['svg_path'] ? $BASE_URL . $row['svg_path'] : null;
    // Local URLs for WA bot
    $row['jpg_local'] = designImageUrl($row, 'http://127.0.0.1:3003');
    $row['svg_local'] = $row['svg_path'] ? 'http://127.0.0.1:3003' . $row['svg_path'] : null;
    $row['has_no_wm'] = designImageHasClean($row);
    $rowSourcePaths = array_filter([
        designImageNormalizePublicPath($row['jpg_clean_path'] ?? null),
        designImageNormalizePublicPath($row['jpg_path'] ?? null),
    ]);
    $row['is_approved'] = (
        ($approvedSubmissionId > 0 && (int)$row['id'] === $approvedSubmissionId)
        || ($approvedPath && in_array($approvedPath, $rowSourcePaths, true))
    ) ? 1 : 0;
    $svgPath = designImageNormalizePublicPath($row['svg_path'] ?? null);
    $svgStat = $svgPath ? ($svgPathStats[$svgPath] ?? null) : null;
    $row['svg_is_shared'] = ($svgStat && $svgStat['count'] > 1) ? 1 : 0;
    $row['svg_may_be_overwritten'] = (
        $svgStat
        && $svgStat['count'] > 1
        && (int)$row['id'] !== (int)$svgStat['latest_id']
    ) ? 1 : 0;
}
unset($row);

ob_clean();
echo json_encode([
    'success' => true,
    'approved_submission_id' => $approvedSubmissionId ?: null,
    'approved_path' => $approvedPath,
    'submissions' => $rows,
]);
