<?php
declare(strict_types=1);

/** Caption: ZIP standar Windows dengan path relatif, pemeriksaan isi, dan pemulihan tanpa symlink. */
final class BcmBackupZip
{
    public static function isArchive(string $name): bool
    {
        return str_ends_with($name, '.zip') || str_ends_with($name, '.tar.gz');
    }

    /** Caption: pemindai yang sama menentukan perubahan source dan daftar file yang masuk arsip. */
    public static function files(string $root, array $excludes = []): Generator
    {
        $root = rtrim($root, '/');
        $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $filtered = new RecursiveCallbackFilterIterator($directory, static function (SplFileInfo $entry) use ($root, $excludes): bool {
            $relative = substr($entry->getPathname(), strlen($root) + 1);
            foreach ($excludes as $pattern) {
                if (fnmatch($pattern, str_contains($pattern, '/') ? $relative : $entry->getFilename())) return false;
            }
            return !$entry->isLink() && ($entry->isDir() || $entry->isFile());
        });
        foreach (new RecursiveIteratorIterator($filtered, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            yield substr($entry->getPathname(), strlen($root) + 1) => $entry;
        }
    }

    /** Caption: simpan arsip lengkap secara atomik hanya setelah setiap isi ZIP terbaca kembali. */
    public static function create(string $path, iterable $entries, array $metadata = []): void
    {
        $temporary = $path . '.part-' . bin2hex(random_bytes(6));
        $zip = new ZipArchive();
        if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('ZIP tidak bisa dibuat.');
        }
        $opened = true;
        try {
            foreach ($entries as $name => $entry) {
                self::validateName($name);
                $added = $entry->isDir() ? $zip->addEmptyDir($name) : $zip->addFile($entry->getPathname(), $name);
                if (!$added || !$zip->setExternalAttributesName(
                    $entry->isDir() ? $name . '/' : $name,
                    ZipArchive::OPSYS_UNIX,
                    ($entry->getPerms() & 0170777) << 16
                )) throw new RuntimeException('File tidak bisa dimasukkan ke ZIP: ' . $name);
            }
            foreach ($metadata as $name => $contents) {
                self::validateName($name);
                if (!$zip->addFromString($name, $contents)) throw new RuntimeException('Metadata ZIP gagal dibuat.');
            }
            $closed = $zip->close();
            $opened = false;
            if (!$closed) throw new RuntimeException('ZIP gagal disimpan.');
            chmod($temporary, 0640);
            self::verify($temporary);
            if (!rename($temporary, $path)) throw new RuntimeException('ZIP gagal dipublikasikan.');
        } finally {
            if ($opened) $zip->close();
            if (is_file($temporary)) unlink($temporary);
        }
    }

    public static function verify(string $path): void
    {
        self::read($path, null);
    }

    /** Caption: verifikasi CRC semua entri sebelum restore dan jaga file lama sampai salinan baru lengkap. */
    public static function extract(string $path, string $destination, array $allowedRoots = []): void
    {
        self::read($path, null, $allowedRoots);
        self::read($path, rtrim($destination, '/'), $allowedRoots);
    }

    private static function read(string $path, ?string $destination, array $allowedRoots = []): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Arsip ZIP rusak atau tidak terbaca.');
        }
        try {
            if ($zip->numFiles < 1) throw new RuntimeException('Arsip ZIP kosong.');
            $seen = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) throw new RuntimeException('Entri ZIP tidak terbaca.');
                $name = rtrim($stat['name'], '/');
                self::validateName($name);
                if ($allowedRoots && !in_array(explode('/', $name)[0], $allowedRoots, true)) {
                    throw new RuntimeException('Isi ZIP berada di luar folder pemulihan.');
                }
                $directory = str_ends_with($stat['name'], '/');
                if (isset($seen[strtolower($name)]) || ($stat['encryption_method'] ?? 0) !== 0) {
                    throw new RuntimeException('ZIP memuat nama ganda atau file terkunci.');
                }
                $seen[strtolower($name)] = true;
                $zip->getExternalAttributesIndex($index, $os, $attributes);
                $mode = $os === ZipArchive::OPSYS_UNIX ? ($attributes >> 16) & 0170777 : 0;
                $type = $mode & 0170000;
                if ($type && $type !== ($directory ? 0040000 : 0100000)) {
                    throw new RuntimeException('ZIP memuat tipe file yang tidak didukung.');
                }
                if ($directory) {
                    if ($destination !== null) self::directory($destination, $name);
                    continue;
                }
                $input = $zip->getStream($stat['name']);
                if ($input === false) throw new RuntimeException('Isi ZIP tidak dapat dibaca.');
                try {
                    if ($destination === null) {
                        $hash = hash_init('crc32b');
                        $bytes = hash_update_stream($hash, $input);
                        if ($bytes !== $stat['size'] || hash_final($hash) !== sprintf('%08x', $stat['crc'])) {
                            throw new RuntimeException('Isi ZIP rusak: ' . $name);
                        }
                        continue;
                    }
                    $parent = self::directory($destination, dirname($name));
                    $target = $parent . '/' . basename($name);
                    $temporary = tempnam($parent, '.restore-');
                    if ($temporary === false) throw new RuntimeException('File sementara restore gagal dibuat.');
                    try {
                        $output = fopen($temporary, 'wb');
                        if ($output === false) throw new RuntimeException('File restore gagal dibuka.');
                        try {
                            $written = stream_copy_to_stream($input, $output);
                        } finally {
                            fclose($output);
                        }
                        if ($written !== $stat['size'] || is_link($target)
                            || !chmod($temporary, ($mode & 0110) | 0640)
                            || !rename($temporary, $target)
                        ) throw new RuntimeException('File gagal dipulihkan: ' . $name);
                    } finally {
                        if (is_file($temporary)) unlink($temporary);
                    }
                } finally {
                    fclose($input);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function directory(string $root, string $relative): string
    {
        if (!is_dir($root)) throw new RuntimeException('Folder pemulihan belum tersedia.');
        if ($relative === '.') return $root;
        foreach (explode('/', $relative) as $part) {
            $root .= '/' . $part;
            if (is_link($root) || (!is_dir($root) && !mkdir($root, 0750))) {
                throw new RuntimeException('Folder pemulihan tidak bisa ditulis.');
            }
        }
        return $root;
    }

    private static function validateName(string $name): void
    {
        if ($name === '' || str_starts_with($name, '/') || preg_match('~[\x00-\x1f\\\\:]|(?:^|/)\.{1,2}(?:/|$)|//~', $name)) {
            throw new RuntimeException('Path ZIP tidak aman.');
        }
    }
}
