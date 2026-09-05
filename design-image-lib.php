<?php
/**
 * Helpers for designer-submission images.
 *
 * New submissions store a clean JPG only. Public/normal previews are rendered
 * with the centered logo watermark on demand through signed URLs.
 */

if (!defined('DESIGN_WM_OPACITY')) define('DESIGN_WM_OPACITY', 0.15);
if (!defined('DESIGN_WM_LOGO')) define('DESIGN_WM_LOGO', JOB_ROOT . '/icons/logo-original.png');

function designImageDbHasColumn(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($column));
    return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
}

function designImageEnsureColumns(PDO $pdo): void {
    try {
        if (!designImageDbHasColumn($pdo, 'DesignSubmissions', 'jpg_clean_path')) {
            $pdo->exec("ALTER TABLE `DesignSubmissions` ADD COLUMN `jpg_clean_path` VARCHAR(500) NULL AFTER `jpg_path`");
        }
        if (!designImageDbHasColumn($pdo, 'DesignSubmissions', 'jpg_render_meta')) {
            $pdo->exec("ALTER TABLE `DesignSubmissions` ADD COLUMN `jpg_render_meta` TEXT NULL AFTER `jpg_clean_path`");
        }
        if (!designImageDbHasColumn($pdo, 'JobDetails', 'approved_submission_id')) {
            $after = designImageDbHasColumn($pdo, 'JobDetails', 'foto_approved') ? ' AFTER `foto_approved`' : '';
            $pdo->exec("ALTER TABLE `JobDetails` ADD COLUMN `approved_submission_id` INT NULL" . $after);
        }
    } catch (Throwable $e) {
        // Let the caller continue with legacy columns if schema migration is not available.
    }
}

function designImageHasApprovedSubmissionColumn(PDO $pdo): bool {
    try {
        return designImageDbHasColumn($pdo, 'JobDetails', 'approved_submission_id');
    } catch (Throwable $e) {
        return false;
    }
}

function designImageSafePath(?string $path): ?string {
    $path = str_replace('\\/', '/', trim((string)$path));
    if ($path === '' || strpos($path, "\0") !== false) return null;
    $urlPath = parse_url($path, PHP_URL_PATH) ?: $path;
    $urlPath = str_replace('\\', '/', $urlPath);
    if (!str_starts_with($urlPath, '/designs/')) return null;
    if (str_starts_with($urlPath, '/designs/gallery-cache/')) return null;

    $full = realpath(JOB_ROOT . $urlPath);
    $designRoot = realpath(JOB_ROOT . '/designs');
    if (!$full || !$designRoot || strpos($full, $designRoot . DIRECTORY_SEPARATOR) !== 0) return null;
    if (!is_file($full)) return null;
    return $urlPath;
}

function designImageSourcePath(array $submission): ?string {
    return designImageSafePath($submission['jpg_clean_path'] ?? null)
        ?: designImageSafePath($submission['jpg_path'] ?? null);
}

function designImageNormalizePublicPath(?string $path): ?string {
    $path = str_replace('\\/', '/', trim((string)$path));
    if ($path === '') return null;
    $urlPath = parse_url($path, PHP_URL_PATH) ?: $path;
    $urlPath = str_replace('\\', '/', $urlPath);
    return $urlPath !== '' ? $urlPath : null;
}

function designImageMarkApprovedSubmission(PDO $pdo, int $jobId, int $submissionId, ?string $approvedPath): void {
    if ($jobId <= 0 || $submissionId <= 0) return;
    designImageEnsureColumns($pdo);
    $approvedPath = designImageNormalizePublicPath($approvedPath);
    $hasApprovedSubmission = designImageHasApprovedSubmissionColumn($pdo);

    if ($approvedPath && $hasApprovedSubmission) {
        $pdo->prepare("UPDATE JobDetails SET foto_approved = ?, approved_submission_id = ? WHERE id = ?")
            ->execute([$approvedPath, $submissionId, $jobId]);
    } elseif ($approvedPath) {
        $pdo->prepare("UPDATE JobDetails SET foto_approved = ? WHERE id = ?")
            ->execute([$approvedPath, $jobId]);
    } elseif ($hasApprovedSubmission) {
        $pdo->prepare("UPDATE JobDetails SET approved_submission_id = ? WHERE id = ?")
            ->execute([$submissionId, $jobId]);
    }
}

function designImageBackfillApprovedFromLatest(PDO $pdo, int $jobId, ?array $jobRow = null): ?array {
    if ($jobId <= 0) return null;
    designImageEnsureColumns($pdo);
    $hasApprovedSubmission = designImageHasApprovedSubmissionColumn($pdo);

    if (!$jobRow) {
        $fields = $hasApprovedSubmission ? 'foto_approved, approved_submission_id' : 'foto_approved';
        $stmt = $pdo->prepare("SELECT {$fields} FROM JobDetails WHERE id = ? LIMIT 1");
        $stmt->execute([$jobId]);
        $jobRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    $existingPath = trim((string)($jobRow['foto_approved'] ?? ''));
    $existingSubmissionId = $hasApprovedSubmission ? (int)($jobRow['approved_submission_id'] ?? 0) : 0;
    if ($existingPath !== '' || $existingSubmissionId > 0) return null;

    $subStmt = $pdo->prepare(
        "SELECT id, COALESCE(NULLIF(jpg_clean_path, ''), NULLIF(jpg_path, '')) AS approved_path
         FROM DesignSubmissions
         WHERE job_order_id = ?
           AND (COALESCE(jpg_clean_path, '') != '' OR COALESCE(jpg_path, '') != '')
           AND (notes IS NULL OR notes NOT LIKE 'REVISI:%')
         ORDER BY revision_num DESC, id DESC
         LIMIT 1"
    );
    $subStmt->execute([$jobId]);
    $row = $subStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$row || empty($row['approved_path'])) return null;

    designImageMarkApprovedSubmission($pdo, $jobId, (int)$row['id'], (string)$row['approved_path']);
    return $row;
}

function designImageHasClean(array $submission): bool {
    return designImageSafePath($submission['jpg_clean_path'] ?? null) !== null;
}

function designImageSourceInfo(array $submission): ?array {
    $path = designImageSourcePath($submission);
    if (!$path) return null;
    $full = realpath(JOB_ROOT . $path);
    if (!$full || !is_file($full)) return null;
    return [
        'path' => $path,
        'full' => $full,
        'mtime' => (int)filemtime($full),
        'size' => (int)filesize($full),
    ];
}

function designImageSigPayload(int $id, string $path, int $width, int $mtime, int $size): string {
    return $id . '|' . $path . '|' . $width . '|' . $mtime . '|' . $size;
}

function designImageSignature(int $id, string $path, int $width, int $mtime, int $size): string {
    return hash_hmac('sha256', designImageSigPayload($id, $path, $width, $mtime, $size), JWT_SECRET);
}

function designImageUrl(array $submission, string $baseUrl = '', int $width = 0): ?string {
    $id = (int)($submission['id'] ?? 0);
    if ($id <= 0) return null;
    $info = designImageSourceInfo($submission);
    if (!$info) return null;

    $width = max(0, min(2400, (int)$width));
    $sig = designImageSignature($id, $info['path'], $width, $info['mtime'], $info['size']);
    $url = '/design-image.php?' . http_build_query([
        'id' => $id,
        'w' => $width,
        'mtime' => $info['mtime'],
        'size' => $info['size'],
        'sig' => $sig,
    ]);

    return rtrim($baseUrl, '/') . $url;
}

function designImageDecodeMeta(array $submission): array {
    $meta = json_decode((string)($submission['jpg_render_meta'] ?? ''), true);
    return is_array($meta) ? $meta : [];
}

function designImageLoadGd(string $fullPath) {
    $info = @getimagesize($fullPath);
    if (!$info) return false;
    $type = (int)$info[2];
    if ($type === IMAGETYPE_JPEG) return @imagecreatefromjpeg($fullPath);
    if ($type === IMAGETYPE_PNG) return @imagecreatefrompng($fullPath);
    if ($type === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) return @imagecreatefromwebp($fullPath);
    return false;
}

function designImageResizeGd($source, int $maxWidth) {
    $sourceW = imagesx($source);
    $sourceH = imagesy($source);
    if ($sourceW <= 0 || $sourceH <= 0 || $maxWidth <= 0 || $sourceW <= $maxWidth) return $source;

    $targetW = $maxWidth;
    $targetH = max(1, (int)round($sourceH * ($targetW / $sourceW)));
    $target = imagecreatetruecolor($targetW, $targetH);
    if (!$target) return $source;
    $white = imagecolorallocate($target, 255, 255, 255);
    imagefilledrectangle($target, 0, 0, $targetW, $targetH, $white);
    imagecopyresampled($target, $source, 0, 0, 0, 0, $targetW, $targetH, $sourceW, $sourceH);
    imagedestroy($source);
    return $target;
}

function designImageApplyLogoOpacity($image, float $opacity): void {
    $w = imagesx($image);
    $h = imagesy($image);
    $opacity = max(0, min(1, $opacity));
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $rgba = imagecolorat($image, $x, $y);
            $a = ($rgba >> 24) & 0x7F;
            if ($a >= 127) continue;
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            $pixelOpacity = 1 - ($a / 127);
            $newOpacity = $pixelOpacity * $opacity;
            $newAlpha = 127 - (int)round($newOpacity * 127);
            $color = imagecolorallocatealpha($image, $r, $g, $b, max(0, min(127, $newAlpha)));
            imagesetpixel($image, $x, $y, $color);
        }
    }
}

function designImageApplyLogoWatermark($base, array $meta): void {
    if (!is_file(DESIGN_WM_LOGO)) return;
    $logo = @imagecreatefrompng(DESIGN_WM_LOGO);
    if (!$logo) return;

    $baseW = imagesx($base);
    $baseH = imagesy($base);
    $logoW = imagesx($logo);
    $logoH = imagesy($logo);
    if ($baseW <= 0 || $baseH <= 0 || $logoW <= 0 || $logoH <= 0) {
        imagedestroy($logo);
        return;
    }

    $canvasW = max(1, (float)($meta['canvasWidth'] ?? $baseW));
    $canvasH = max(1, (float)($meta['canvasHeight'] ?? $baseH));
    $designY = (int)round(((float)($meta['designY'] ?? 0)) * ($baseH / $canvasH));
    $designH = (int)round(((float)($meta['designHeight'] ?? $baseH)) * ($baseH / $canvasH));
    $designY = max(0, min($baseH - 1, $designY));
    $designH = max(1, min($baseH - $designY, $designH));

    $maxW = $baseW * 0.7;
    $maxH = $designH * 0.7;
    $ratio = min($maxW / $logoW, $maxH / $logoH);
    if ($ratio <= 0) {
        imagedestroy($logo);
        return;
    }

    $targetW = max(1, (int)round($logoW * $ratio));
    $targetH = max(1, (int)round($logoH * $ratio));
    $wm = imagecreatetruecolor($targetW, $targetH);
    if (!$wm) {
        imagedestroy($logo);
        return;
    }

    imagealphablending($wm, false);
    imagesavealpha($wm, true);
    $transparent = imagecolorallocatealpha($wm, 0, 0, 0, 127);
    imagefilledrectangle($wm, 0, 0, $targetW, $targetH, $transparent);
    imagecopyresampled($wm, $logo, 0, 0, 0, 0, $targetW, $targetH, $logoW, $logoH);
    imagedestroy($logo);

    designImageApplyLogoOpacity($wm, DESIGN_WM_OPACITY);

    imagealphablending($base, true);
    $dstX = (int)round(($baseW - $targetW) / 2);
    $dstY = (int)round($designY + ($designH - $targetH) / 2);
    imagecopy($base, $wm, $dstX, $dstY, 0, 0, $targetW, $targetH);
    imagedestroy($wm);
}

function designImageRenderGd(array $submission, int $maxWidth = 0) {
    $source = designImageSourceInfo($submission);
    if (!$source) return false;
    $image = designImageLoadGd($source['full']);
    if (!$image) return false;

    $cleanPath = designImageSafePath($submission['jpg_clean_path'] ?? null);
    if ($cleanPath && $cleanPath === $source['path']) {
        designImageApplyLogoWatermark($image, designImageDecodeMeta($submission));
    }

    $image = designImageResizeGd($image, max(0, $maxWidth));
    if (function_exists('imageinterlace')) imageinterlace($image, true);
    return $image;
}

function designImageRenderToFile(array $submission, string $destFile, int $maxWidth = 0, int $quality = 88): bool {
    $image = designImageRenderGd($submission, $maxWidth);
    if (!$image) return false;
    $dir = dirname($destFile);
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    $ok = @imagejpeg($image, $destFile, max(1, min(100, $quality)));
    imagedestroy($image);
    if ($ok) @chmod($destFile, 0644);
    return (bool)$ok;
}
