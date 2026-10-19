<?php
/**
 * Read-only gallery for designs approved by customers.
 *
 * Access:
 * - Dashboard users with job_admin or job_finance
 * - Designer users with a valid designer JWT and X-Designer-Password
 */
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/design-image-lib.php';
require_once dirname(__DIR__) . '/app/Gallery/GalleryOrderSearch.php';

use App\Gallery\GalleryOrderSearch;

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Designer-Password');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function galleryErr(string $msg, int $code = 400): void {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function galleryJwt(string $token) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

function galleryPerms(array $jwt): array {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [$perms];
    return is_array($perms) ? $perms : [];
}

function gallerySafeImage(?string $path): ?string {
    $path = str_replace('\\/', '/', trim((string)$path));
    if ($path === '') return null;
    $urlPath = parse_url($path, PHP_URL_PATH) ?: $path;
    if (!str_starts_with($urlPath, '/designs/')) return null;
    if (str_starts_with($urlPath, '/designs/gallery-cache/')) return null;

    $full = realpath(JOB_ROOT . $urlPath);
    $designRoot = realpath(JOB_ROOT . '/designs');
    if (!$full || !$designRoot || strpos($full, $designRoot . DIRECTORY_SEPARATOR) !== 0) return null;
    if (!is_file($full)) return null;
    return $urlPath;
}

function galleryThumbUrl(string $urlPath, int $maxSize = 640): string {
    $full = realpath(JOB_ROOT . $urlPath);
    if (!$full || !is_file($full)) return $urlPath;

    $mtime = (int)filemtime($full);
    $size = (int)filesize($full);
    $sig = hash_hmac('sha256', $urlPath . '|' . $mtime . '|' . $size . '|' . $maxSize, JWT_SECRET);

    return '/japi/gallery-thumb.php?' . http_build_query([
        'src' => $urlPath,
        'mtime' => $mtime,
        'size' => $size,
        'w' => $maxSize,
        'sig' => $sig,
    ]);
}

function galleryRequireAccess(PDO $pdo, array $jwt): array {
    $perms = galleryPerms($jwt);
    if (in_array('job_admin', $perms, true) || in_array('job_finance', $perms, true)) {
        enforceInternetAccess($pdo, $jwt);
        return ['type' => 'dashboard'];
    }

    if (($jwt['role'] ?? '') === 'desainer') {
        enforceInternetAccess($pdo, $jwt);
        $password = (string)($_SERVER['HTTP_X_DESIGNER_PASSWORD'] ?? '');
        if ($password === '') galleryErr('Password desainer wajib diisi', 403);

        $stmt = $pdo->prepare("SELECT id, password_hash FROM DesignerUsers WHERE id = ? LIMIT 1");
        $stmt->execute([(int)($jwt['id'] ?? 0)]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || !password_verify($password, (string)$user['password_hash'])) {
            galleryErr('Password desainer salah', 403);
        }
        return ['type' => 'designer'];
    }

    galleryErr('Akses ditolak', 403);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') galleryErr('Method not allowed', 405);

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) galleryErr('Token tidak ada', 401);
$jwt = galleryJwt($m[1]);
if (!$jwt) galleryErr('Token tidak valid', 401);

$pdo = getDB();
designImageEnsureColumns($pdo);
galleryRequireAccess($pdo, $jwt);

$q = trim((string)($_GET['q'] ?? ''));
// Caption query: format exact diseragamkan tanpa mengubah pencarian nama dan alamat.
$orderQuery = GalleryOrderSearch::normalize($q);
$searchQuery = $orderQuery ?? $q;
$limit = max(1, min(500, (int)($_GET['limit'] ?? 300)));
$candidateLimit = min(700, max($limit * 3, $limit));

$approvedStatuses = [
    // Caption: job tetap tersedia di galeri ketika barang sedang diantar.
    'SVG_TO_DXF', 'ANTRI_CUTTING', 'PROSES_CUTTING', 'FINISHING', 'QC', 'SIAP_JEMPUT', 'DALAM_PENGANTARAN', 'SELESAI',
];
$statusPlaceholders = implode(',', array_fill(0, count($approvedStatuses), '?'));

$where = ["j.status IN ($statusPlaceholders)"];
$params = $approvedStatuses;
if ($searchQuery !== '') {
    $where[] = "(j.customer_name LIKE ? OR j.customer_address LIKE ? OR j.order_number LIKE ? OR j.job_name LIKE ?)";
    $like = '%' . $searchQuery . '%';
    array_push($params, $like, $like, $like, $like);
}

$sql = "
    SELECT
        j.id, j.order_number, j.customer_name, j.customer_address, j.job_name,
        j.material_type, j.status, j.foto_approved, j.updatedAt,
        (
            SELECT ds.id
            FROM DesignSubmissions ds
            WHERE ds.job_order_id = j.id
              AND (COALESCE(ds.jpg_clean_path, '') <> '' OR COALESCE(ds.jpg_path, '') <> '')
              AND (ds.notes IS NULL OR ds.notes NOT LIKE 'REVISI:%')
            ORDER BY ds.revision_num DESC, ds.id DESC
            LIMIT 1
        ) AS latest_submission_id,
        (
            SELECT ds.jpg_path
            FROM DesignSubmissions ds
            WHERE ds.job_order_id = j.id
              AND (COALESCE(ds.jpg_clean_path, '') <> '' OR COALESCE(ds.jpg_path, '') <> '')
              AND (ds.notes IS NULL OR ds.notes NOT LIKE 'REVISI:%')
            ORDER BY ds.revision_num DESC, ds.id DESC
            LIMIT 1
        ) AS latest_jpg_path,
        (
            SELECT ds.jpg_clean_path
            FROM DesignSubmissions ds
            WHERE ds.job_order_id = j.id
              AND (COALESCE(ds.jpg_clean_path, '') <> '' OR COALESCE(ds.jpg_path, '') <> '')
              AND (ds.notes IS NULL OR ds.notes NOT LIKE 'REVISI:%')
            ORDER BY ds.revision_num DESC, ds.id DESC
            LIMIT 1
        ) AS latest_clean_path,
        (
            SELECT ds.jpg_render_meta
            FROM DesignSubmissions ds
            WHERE ds.job_order_id = j.id
              AND (COALESCE(ds.jpg_clean_path, '') <> '' OR COALESCE(ds.jpg_path, '') <> '')
              AND (ds.notes IS NULL OR ds.notes NOT LIKE 'REVISI:%')
            ORDER BY ds.revision_num DESC, ds.id DESC
            LIMIT 1
        ) AS latest_render_meta,
        (
            SELECT ds.submitted_at
            FROM DesignSubmissions ds
            WHERE ds.job_order_id = j.id
              AND (COALESCE(ds.jpg_clean_path, '') <> '' OR COALESCE(ds.jpg_path, '') <> '')
              AND (ds.notes IS NULL OR ds.notes NOT LIKE 'REVISI:%')
            ORDER BY ds.revision_num DESC, ds.id DESC
            LIMIT 1
        ) AS approved_at
    FROM JobDetails j
    WHERE " . implode(' AND ', $where) . "
      AND (
        COALESCE(j.foto_approved, '') <> ''
        OR EXISTS (
            SELECT 1 FROM DesignSubmissions ds2
            WHERE ds2.job_order_id = j.id
              AND (COALESCE(ds2.jpg_clean_path, '') <> '' OR COALESCE(ds2.jpg_path, '') <> '')
              AND (ds2.notes IS NULL OR ds2.notes NOT LIKE 'REVISI:%')
        )
      )
    ORDER BY j.updatedAt DESC, j.id DESC
    LIMIT $candidateLimit
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = [];

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $sub = [
        'id' => (int)($row['latest_submission_id'] ?? 0),
        'jpg_path' => $row['latest_jpg_path'] ?? null,
        'jpg_clean_path' => $row['latest_clean_path'] ?? null,
        'jpg_render_meta' => $row['latest_render_meta'] ?? null,
    ];
    $imageUrl = $sub['id'] ? designImageUrl($sub) : null;
    $thumbUrl = $sub['id'] ? designImageUrl($sub, '', 640) : null;
    if (!$imageUrl) {
        $imagePath = gallerySafeImage($row['foto_approved'] ?? null) ?: gallerySafeImage($row['latest_jpg_path'] ?? null);
        if (!$imagePath) continue;
        $imageUrl = $imagePath;
        $thumbUrl = galleryThumbUrl($imagePath);
    }

    $items[] = [
        'id' => (int)$row['id'],
        'order_number' => (string)$row['order_number'],
        'customer_name' => (string)$row['customer_name'],
        'customer_address' => (string)($row['customer_address'] ?? ''),
        'job_name' => (string)($row['job_name'] ?? ''),
        'material_type' => (string)($row['material_type'] ?? ''),
        'status' => (string)$row['status'],
        'image_url' => $imageUrl,
        'thumb_url' => $thumbUrl ?: $imageUrl,
        'approved_at' => $row['approved_at'] ?: $row['updatedAt'],
    ];

    if (count($items) >= $limit) break;
}

// Caption respons: jawaban pemilik berasal dari item yang benar-benar tampil di Galeri.
$orderLookup = GalleryOrderSearch::buildLookup($orderQuery, $items);

echo json_encode([
    'success' => true,
    'items' => $items,
    'count' => count($items),
    'order_lookup' => $orderLookup,
]);
