#!/usr/bin/env php
<?php
declare(strict_types=1);

if ($argc !== 3) {
    fwrite(STDERR, "Pemakaian: verify-media-index.php INDEX_JSON ROOT_MEDIA\n");
    exit(2);
}

$indexPath = realpath($argv[1]);
$mediaRoot = realpath($argv[2]);
if ($indexPath === false || !is_file($indexPath) || $mediaRoot === false || !is_dir($mediaRoot)) {
    fwrite(STDERR, "Indeks atau root media tidak ditemukan.\n");
    exit(2);
}

try {
    $index = json_decode((string)file_get_contents($indexPath), true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    fwrite(STDERR, 'Indeks media rusak: ' . $exception->getMessage() . PHP_EOL);
    exit(2);
}

$files = $index['files'] ?? null;
if (!is_array($files) || $files === []) {
    fwrite(STDERR, "Indeks media tidak memiliki daftar file.\n");
    exit(2);
}

$failures = [];
$verified = 0;
foreach ($files as $entry) {
    $relativePath = str_replace('\\', '/', (string)($entry['path'] ?? ''));
    $expectedSize = (int)($entry['size'] ?? -1);
    $expectedHash = strtolower((string)($entry['sha256'] ?? ''));
    $segments = explode('/', $relativePath);
    if ($relativePath === '' || str_starts_with($relativePath, '/') || in_array('..', $segments, true)
        || !preg_match('/^[a-f0-9]{64}$/', $expectedHash)
    ) {
        $failures[] = "Metadata path/hash tidak aman: {$relativePath}";
        continue;
    }

    $path = $mediaRoot . '/' . implode('/', $segments);
    $realPath = realpath($path);
    if ($realPath === false || !is_file($realPath) || is_link($path)
        || !str_starts_with($realPath, rtrim($mediaRoot, '/') . '/')
    ) {
        $failures[] = "File tidak ditemukan atau keluar dari root: {$relativePath}";
        continue;
    }
    if (filesize($realPath) !== $expectedSize) {
        $failures[] = "Ukuran berbeda: {$relativePath}";
        continue;
    }
    $actualHash = hash_file('sha256', $realPath);
    if ($actualHash === false || !hash_equals($expectedHash, strtolower($actualHash))) {
        $failures[] = "SHA-256 berbeda: {$relativePath}";
        continue;
    }
    $verified++;
}

if ($failures !== []) {
    fwrite(STDERR, "VERIFIKASI MEDIA GAGAL ({$verified} lulus, " . count($failures) . " gagal):\n- " . implode("\n- ", array_slice($failures, 0, 20)) . PHP_EOL);
    exit(1);
}

echo "MEDIA AMAN: {$verified} file cocok ukuran dan SHA-256.\n";
