<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/Fiber/LocalFiberScan.php';

use App\Fiber\LocalFiberScan;

$root = sys_get_temp_dir() . '/bcm-fiber-' . bin2hex(random_bytes(8));
mkdir($root, 0700);

/** Caption: mount simulasi tetap dapat dibaca agar tes membuktikan penyaringan berdasarkan batas mount. */
$mountInfo = [
    '21 1 8:1 / / rw - ext4 /dev/local rw',
    "22 21 0:46 / $root/remote rw - fuse.rclone rclone rw",
    "23 21 0:47 / $root/local/mount\\040jaringan rw - cifs //server/share rw",
    "24 21 8:1 /bind $root/bind rw - ext4 /dev/local rw",
    "25 21 8:1 /file $root/mount.dxf rw - ext4 /dev/local rw",
];
$fixture = [
    'top.dxf', 'local/deep/cutting.dxf', 'remote-sibling/keep.dxf',
    'remote/unscanned.dxf', 'local/mount jaringan/unscanned.dxf', 'bind/unscanned.dxf', 'mount.dxf',
];
$links = ['alias-direktori' => 'remote', 'alias-file.dxf' => 'top.dxf'];

try {
    foreach ($fixture as $relative) {
        $path = "$root/$relative";
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
        touch($path);
    }
    foreach ($links as $name => $target) symlink($target, "$root/$name");

    $found = [];
    foreach (LocalFiberScan::files($root, $mountInfo) as $file) {
        $found[] = substr($file->getPathname(), strlen($root) + 1);
    }
    sort($found);
    if ($found !== ['local/deep/cutting.dxf', 'remote-sibling/keep.dxf', 'top.dxf']) {
        throw new RuntimeException('Pindai Fiber harus melewati submount dan tautan simbolis.');
    }

    // Tanpa bukti akar lokal, proses harus berhenti sebelum membuka folder.
    foreach ([
        [$root, []],
        [$root, ['baris mount rusak']],
        ["$root/remote", $mountInfo],
        ["$root/alias-direktori", $mountInfo],
        ["$root/tidak-ada", $mountInfo],
    ] as [$scanPath, $scanMountInfo]) {
        try {
            iterator_to_array(LocalFiberScan::files($scanPath, $scanMountInfo));
            throw new RuntimeException('Akar Fiber yang tidak valid harus ditolak.');
        } catch (UnexpectedValueException) {
            // Endpoint memakai pengecualian ini untuk mengirim HTTP 503.
        }
    }
} finally {
    foreach (array_keys($links) as $name) unlink("$root/$name");
    foreach ($fixture as $relative) unlink("$root/$relative");
    foreach (['local/deep', 'local/mount jaringan', 'local', 'remote', 'remote-sibling', 'bind'] as $directory) {
        rmdir("$root/$directory");
    }
    rmdir($root);
}

echo "local-fiber-scan: DXF lokal dipindai, submount dan tautan dilewati.\n";
