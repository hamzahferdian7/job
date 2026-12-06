<?php
ob_start();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/design-image-lib.php';
require_once __DIR__ . '/app/Design/DesignerHandler.php';
require_once __DIR__ . '/app/Gallery/GalleryThumbnail.php';

use App\Design\DesignerHandler;
/**
 * Get job orders for designer portal
 * GET /designer-jobs.php
 * Auth: Bearer <designer JWT>
 * Returns: { jobs: [...] }
 */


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
$isDesainer = ($payload['role'] ?? '') === 'desainer';
$perms      = (array)($payload['permissions'] ?? []);
$isAdmin    = in_array('job_admin', $perms);

// Cek akses internet per user
$pdo = getDB();
enforceInternetAccess($pdo, $payload);
if (!$isDesainer && !$isAdmin) jsonErr('Akses ditolak', 403);

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    jsonErr('DB error', 500);
}

// Tampilkan PROSES_DESAIN, REVIEW_DESAIN, dan SVG_TO_DXF
// - PROSES_DESAIN: desainer sedang mengerjakan desain
// - REVIEW_DESAIN: desain sedang ditinjau pelanggan (read-only, berpeluang revisi)
// - SVG_TO_DXF: revisi diminta admin via minta-revisi.php
// Mode hash: cek cepat apakah data berubah (lightweight, tanpa kirim semua data)
$hashOnly = isset($_GET['hash']);
if ($hashOnly) {
    // Foto persetujuan bisa dicatat sesaat setelah status berubah.
    $hStmt = $pdo->query(
        "SELECT MD5(GROUP_CONCAT(
                    CONCAT_WS(':', jo.id, jo.status, jo.updatedAt, CRC32(COALESCE(jo.foto_approved, '')), COALESCE((
                        SELECT MAX(handler_history.id)
                        FROM JobOrderHistories handler_history
                        WHERE handler_history.job_order_id=jo.id
                          AND handler_history.from_status='DP_MASUK'
                          AND handler_history.to_status='PROSES_DESAIN'
                    ), 0))
                    ORDER BY jo.id SEPARATOR '|'
                ))
         FROM JobDetails jo
         WHERE jo.status IN ('PROSES_DESAIN', 'REVIEW_DESAIN', 'SVG_TO_DXF')"
    );
    $hash = $hStmt->fetchColumn() ?: '';
    ob_clean();
    echo json_encode(['hash' => $hash]);
    exit;
}

// Nota sebelum pencatatan ID persetujuan masih bisa dicocokkan lewat path foto yang disetujui.
$approvedId = designImageHasApprovedSubmissionColumn($pdo) ? 'jo.approved_submission_id' : 'NULL';
$hasCleanPath = designImageDbHasColumn($pdo, 'DesignSubmissions', 'jpg_clean_path');
$approvedCleanPath = $hasCleanPath ? 'approved.jpg_clean_path' : 'NULL';
$lookupCleanPath = $hasCleanPath ? 'candidate.jpg_clean_path' : 'NULL';
$stmt = $pdo->query(
    "SELECT jo.id, jo.order_number, jo.job_name, jo.customer_name, jo.customer_address,
            jo.material_type, jo.ukuran_items AS size, jo.bahan_dari, jo.deadline, jo.status, jo.notes, jo.catatan_desainer,
            jo.desain_referensi,
            jo.date_in,
            approved.id AS approved_preview_id,
            approved.jpg_path AS approved_preview_jpg,
            {$approvedCleanPath} AS approved_preview_clean,
            (SELECT handler_history.note
             FROM JobOrderHistories handler_history
             WHERE handler_history.job_order_id=jo.id
               AND handler_history.from_status='DP_MASUK'
               AND handler_history.to_status='PROSES_DESAIN'
             ORDER BY handler_history.id DESC LIMIT 1
            ) AS designer_route_note,
            (SELECT REPLACE(ds.notes, 'REVISI:', '')
             FROM DesignSubmissions ds
             WHERE ds.job_order_id = jo.id AND ds.revision_num = 0
               AND ds.notes LIKE 'REVISI:%'
             ORDER BY ds.id DESC LIMIT 1
            ) AS revisi_msg
     FROM JobDetails jo
     LEFT JOIN DesignSubmissions approved ON approved.job_order_id = jo.id
        AND (approved.notes IS NULL OR approved.notes NOT LIKE 'REVISI:%')
        AND approved.id = COALESCE(NULLIF({$approvedId}, 0), (
            SELECT candidate.id
            FROM DesignSubmissions candidate
            WHERE candidate.job_order_id = jo.id
              AND NULLIF(jo.foto_approved, '') IN (candidate.jpg_path, {$lookupCleanPath})
              AND (candidate.notes IS NULL OR candidate.notes NOT LIKE 'REVISI:%')
            ORDER BY candidate.submitted_at DESC, candidate.id DESC
            LIMIT 1
        ))
     WHERE jo.status IN ('PROSES_DESAIN', 'REVIEW_DESAIN', 'SVG_TO_DXF')
     ORDER BY jo.deadline ASC, jo.id DESC"
);
$jobs = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Caption API: Portal menerima identitas stabil dan tidak perlu menebak tujuan draft dari teks riwayat.
foreach ($jobs as &$job) {
    $handler = DesignerHandler::fromDraftRouteNote($job['designer_route_note'] ?? null);
    $job['designer_handler_key'] = $handler['key'];
    $job['designer_handler_label'] = $handler['label'];
    $job['designer_handler_person'] = $handler['person'];
    $job['designer_handler_display'] = $handler['display'];
    unset($job['designer_route_note']);

    // Tanda tangan thumbnail mempertahankan watermark desain dan menghindari unduhan foto asli pada daftar.
    $job['approved_thumb_url'] = designImageUrl([
        'id' => $job['approved_preview_id'],
        'jpg_path' => $job['approved_preview_jpg'],
        'jpg_clean_path' => $job['approved_preview_clean'],
    ], '', 320);
    unset($job['approved_preview_id'], $job['approved_preview_jpg'], $job['approved_preview_clean']);

    $references = json_decode((string)$job['desain_referensi'], true);
    foreach (is_array($references) ? $references : [] as $reference) {
        if (!is_string($reference) || trim($reference) === '') continue;
        // URL thumbnail mentah hanya boleh menandatangani folder unggahan referensi.
        $path = trim($reference);
        if (preg_match('~^/designs/(?:sq-)?reference/[^/]+\.(?:jpe?g|png|webp)$~iD', $path) && designImageSafePath($path)) {
            $job['reference_thumb_url'] = galleryThumbUrl($path, 320);
        }
        break;
    }
}
unset($job);

ob_clean();
echo json_encode(['success' => true, 'jobs' => $jobs]);
