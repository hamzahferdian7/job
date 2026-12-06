<?php

declare(strict_types=1);

namespace App\Fiber;

use FilesystemIterator;
use Generator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use UnexpectedValueException;

final class LocalFiberScan
{
    private const LOCAL_FILESYSTEMS = ['ext2', 'ext3', 'ext4', 'xfs', 'btrfs', 'zfs', 'f2fs', 'bcachefs'];

    /** Caption: folder Fiber dipindai dalam satu filesystem lokal, termasuk bila ada mount jaringan di bawahnya. */
    public static function files(string $root, ?array $mountInfo = null): Generator
    {
        $root = rtrim($root, '/');
        $mountInfo ??= @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES) ?: [];
        $boundary = null;
        $localRoot = false;
        $nestedMounts = [];

        // Baca batas mount dari kernel sebelum walker mencoba membuka direktori anak.
        foreach ($mountInfo as $line) {
            [$mount, $filesystem] = array_pad(explode(' - ', $line, 2), 2, '');
            $fields = explode(' ', $mount);
            if (!isset($fields[4]) || $filesystem === '') {
                throw new UnexpectedValueException('Tabel mount tidak dapat dibaca.');
            }
            $target = rtrim(strtr($fields[4], ['\040' => ' ', '\011' => "\t", '\012' => "\n", '\134' => '\\']), '/');
            if (str_starts_with($target, $root . '/')) {
                $nestedMounts[$target] = true;
            } elseif (str_starts_with($root . '/', $target . '/') && ($boundary === null || strlen($target) >= strlen($boundary))) {
                $isLocal = in_array(explode(' ', $filesystem, 2)[0], self::LOCAL_FILESYSTEMS, true);
                $localRoot = $target === $boundary ? $localRoot && $isLocal : $isLocal;
                $boundary = $target;
            }
        }

        if ($root === '' || !$localRoot) {
            throw new UnexpectedValueException('Folder Fiber tidak berada pada filesystem lokal yang didukung.');
        }

        // Tolak tautan pada jalur akar sebelum PHP membukanya sebagai direktori.
        $path = '';
        foreach (explode('/', ltrim($root, '/')) as $segment) {
            $path .= '/' . $segment;
            if (is_link($path)) {
                throw new UnexpectedValueException('Jalur folder Fiber memuat tautan simbolis.');
            }
        }

        $directories = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $localOnly = new RecursiveCallbackFilterIterator($directories, static function ($entry) use ($nestedMounts) {
            return !isset($nestedMounts[$entry->getPathname()]) && !$entry->isLink();
        });
        yield from new RecursiveIteratorIterator($localOnly);
    }
}
