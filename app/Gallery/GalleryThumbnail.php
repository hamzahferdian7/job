<?php

/** URL bertanda tangan untuk path yang sudah divalidasi, dengan versi mengikuti isi file sumber. */
function galleryThumbUrl(string $urlPath, int $maxSize = 640): string
{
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
