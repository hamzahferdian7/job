<?php

declare(strict_types=1);

/** Caption endpoint popup: admin melihat semua desain baru, sales hanya Nota miliknya, dan status baca tersimpan per akun. */
ob_start();
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/design-image-lib.php';
require_once dirname(__DIR__) . '/app/Design/DesignWorkflowRepository.php';

use App\Design\DesignWorkflowRepository;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function designNoticeError(string $message, int $status = 400): never
{
    ob_clean();
    http_response_code($status);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function designNoticeOk(array $payload = []): never
{
    ob_clean();
    echo json_encode(['success' => true] + $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function designNoticeJwt(string $token): array|false
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $signature = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $signature)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && (int)$payload['exp'] < time())) return false;
    return $payload;
}

$authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (!preg_match('/^Bearer\s+(.+)$/i', $authorization, $match)) designNoticeError('Token tidak ada', 401);
$user = designNoticeJwt($match[1]);
if (!$user) designNoticeError('Token tidak valid', 401);
$permissions = $user['permissions'] ?? [];
if (is_string($permissions)) $permissions = json_decode($permissions, true) ?: [$permissions];
if (!is_array($permissions)) $permissions = [];
$isAdmin = in_array('job_admin', $permissions, true);
$isSales = in_array('job_finance', $permissions, true);
if (!$isAdmin && !$isSales) designNoticeError('Akses notifikasi desain ditolak.', 403);
$userId = (int)($user['id'] ?? 0);
if ($userId <= 0) designNoticeError('Identitas akun tidak valid.', 401);
$salesNames = [(string)($user['name'] ?? ''), (string)($user['username'] ?? '')];

try {
    $pdo = getDB(false);
    enforceInternetAccess($pdo, $user);
    designImageEnsureColumns($pdo);
    $repository = new DesignWorkflowRepository($pdo);
    $repository->ensureSchema();

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $rows = $repository->unreadNotices($userId, $isAdmin, $salesNames);
        foreach ($rows as &$row) {
            $row['notice_id'] = (int)$row['notice_id'];
            $row['submission_id'] = (int)$row['submission_id'];
            $row['job_order_id'] = (int)$row['job_order_id'];
            $row['revision_num'] = (int)$row['revision_num'];
            /** Caption preview: helper gambar membutuhkan ID submission, bukan ID notifikasi. */
            $previewSubmission = $row;
            $previewSubmission['id'] = $row['submission_id'];
            $row['preview_url'] = designImageUrl($previewSubmission, '', 900);
            unset($row['jpg_path'], $row['jpg_clean_path'], $row['jpg_render_meta']);
        }
        unset($row);
        designNoticeOk(['notifications' => $rows, 'count' => count($rows)]);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $noticeId = (int)($body['notice_id'] ?? 0);
        if ($noticeId <= 0) designNoticeError('notice_id tidak valid.', 422);
        if (!$repository->acknowledgeNotice($noticeId, $userId, $isAdmin, $salesNames)) {
            designNoticeError('Notifikasi tidak ditemukan atau bukan milik akun ini.', 404);
        }
        designNoticeOk(['notice_id' => $noticeId, 'acknowledged' => true]);
    }

    designNoticeError('Method not allowed', 405);
} catch (Throwable $error) {
    error_log('[design-notifications] ' . $error->getMessage());
    designNoticeError('Notifikasi desain gagal diproses. Detail teknis sudah dicatat.', 500);
}
