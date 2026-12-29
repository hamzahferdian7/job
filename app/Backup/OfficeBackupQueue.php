<?php
declare(strict_types=1);

/** Caption: antrian privat menyimpan salinan tetap sebelum PC mengambil dan memverifikasi file di Drive. */
final class BcmOfficeBackupQueue
{
    public function __construct(private string $root, private string $healthFile)
    {
        foreach ([$root, $root . '/pending', $root . '/state', $root . '/retry'] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException('Antrian backup tidak dapat dibuat.');
            }
        }
        if (is_link($root) || (fileperms($root) & 0077) !== 0) {
            throw new RuntimeException('Folder antrian backup wajib privat.');
        }
    }

    /** Caption: katalog aplikasi menyimpan waktu dump dan sidik source setelah antrian berhasil ditulis. */
    public function state(string $key): array
    {
        return self::read($this->root . '/state/' . hash('sha256', $key) . '.json');
    }

    public function saveState(string $key, array $state): void
    {
        self::write($this->root . '/state/' . hash('sha256', $key) . '.json', $state);
    }

    /** Caption: ID deterministik menjadikan retry aman dan versi media lama tetap dapat dibuka. */
    public function enqueue(string $file, array $parts, bool $media = false, ?string $expectedHash = null): void
    {
        foreach ($parts as $part) {
            if (!is_string($part) || trim($part) === '' || in_array(trim($part), ['.', '..'], true)
                || str_contains($part, '/') || str_contains($part, "\\") || preg_match('/[\x00-\x1f]/', $part)
            ) throw new RuntimeException('Nama tujuan backup tidak valid.');
        }
        clearstatcache(true, $file);
        $stat = stat($file);
        if ($stat === false || is_link($file)) throw new RuntimeException('File backup tidak dapat dibaca.');
        $stamp = [$stat['size'], $stat['mtime'], $stat['ctime'], $stat['ino']];
        $key = implode('/', $parts);
        $cached = $media ? $this->state($key) : [];
        $previousCheck = (int)($cached['checkedAt'] ?? 0);
        if ($media && ($cached['stamp'] ?? null) === $stamp
            && $previousCheck > max($stat['mtime'], $stat['ctime']) && $previousCheck >= time() - 86400
        ) return;
        $sha = hash_file('sha256', $file);
        if ($sha === false || ($expectedHash !== null && !hash_equals($expectedHash, $sha))) {
            throw new RuntimeException('Checksum sumber backup tidak cocok.');
        }
        $originalParts = $parts;
        $revision = 'media-version:' . $key . ':' . $sha;
        if ($media) {
            if (($cached['sha256'] ?? null) === $sha) {
                $this->saveState($key, array_replace($cached, ['stamp' => $stamp, 'checkedAt' => time()]));
                return;
            }
            $known = $this->state($revision);
            if ($known) {
                $this->saveState($key, $known + ['stamp' => $stamp, 'checkedAt' => time()]);
                return;
            }
            if ($cached) {
                // Caption: perubahan isi mendapat subfolder versi dengan nama file asli.
                array_splice($parts, 3, 0, ['_VERSI_LAMA', $sha]);
            }
        }
        $id = hash('sha256', implode('/', $parts) . "\n" . $sha);
        $item = $this->root . '/pending/' . $id . '.json';
        $done = $this->state('done:' . $id);
        if (!is_file($item) && !$done) {
            $blob = $this->root . '/pending/' . $id . '.bin';
            $temporary = $blob . '.part';
            try {
                if (!copy($file, $temporary) || filesize($temporary) !== $stat['size']
                    || !hash_equals($sha, (string)hash_file('sha256', $temporary)) || !rename($temporary, $blob)
                ) throw new RuntimeException('File berubah atau gagal disalin ke antrian.');
                $md5 = hash_file('md5', $blob);
                if ($md5 === false) throw new RuntimeException('Checksum transfer tidak bisa dihitung.');
                self::write($item, [
                    'id' => $id, 'path' => $parts, 'size' => $stat['size'], 'sha256' => $sha,
                    'md5' => $md5, 'queuedAt' => time(),
                ]);
            } finally {
                if (is_file($temporary)) unlink($temporary);
            }
        }
        if ($media) {
            $record = [
                'sha256' => $sha, 'path' => $parts, 'originalPath' => $originalParts,
                'size' => $stat['size'], 'id' => $id,
            ];
            $this->saveState($revision, $record);
            $this->saveState($key, $record + ['stamp' => $stamp, 'checkedAt' => time()]);
        }
    }

    /** Caption: PC mengambil batch dari antrean; daftar tidak pernah memuat lokasi lokal server. */
    public function pending(int $limit = 100): array
    {
        $items = [];
        $retry = [];
        foreach (glob($this->root . '/pending/*.json') ?: [] as $file) {
            $item = self::read($file);
            if (!$item) continue;
            if (is_file($this->root . '/retry/' . $item['id'])) $retry[] = $item;
            else $items[] = $item;
        }
        $compare = static fn (array $a, array $b): int => $a['queuedAt'] <=> $b['queuedAt'];
        usort($items, $compare);
        usort($retry, $compare);
        return array_slice(array_merge($items, $retry), 0, $limit);
    }

    public function blob(string $id): string
    {
        $this->validateId($id);
        $file = $this->root . '/pending/' . $id . '.bin';
        if (!is_file($file) || !is_file($this->root . '/pending/' . $id . '.json')) {
            throw new RuntimeException('File tersebut tidak ada di antrian.');
        }
        return $file;
    }

    /** Caption: status sukses memerlukan bukti ukuran dan checksum yang dikembalikan API Drive di PC. */
    public function confirm(string $id, string $fileId, int $size, string $md5): void
    {
        $this->validateId($id);
        $item = $this->root . '/pending/' . $id . '.json';
        $metadata = self::read($item);
        if (!$metadata && $this->state('done:' . $id)) return;
        if (!$metadata || $size !== $metadata['size'] || !hash_equals((string)$metadata['md5'], $md5)
            || !preg_match('/^[A-Za-z0-9_-]+$/', $fileId)
        ) throw new RuntimeException('Bukti verifikasi Drive tidak cocok.');
        $verifiedAt = time();
        $this->saveState('done:' . $id, ['fileId' => $fileId, 'verifiedAt' => $verifiedAt]);
        self::write($this->root . '/verified.json', ['at' => $verifiedAt]);
        if (is_file($this->root . '/retry/' . $id)) unlink($this->root . '/retry/' . $id);
        unlink($item);
        unlink($this->root . '/pending/' . $id . '.bin');
    }

    public function fail(string $id): void
    {
        $this->validateId($id);
        if (!is_file($this->root . '/pending/' . $id . '.json')
            || file_put_contents($this->root . '/retry/' . $id, "failed\n") === false
        ) throw new RuntimeException('Kegagalan untuk file antrian tidak dapat dicatat.');
    }

    private function validateId(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $id)) throw new InvalidArgumentException('ID antrian tidak valid.');
    }

    /** Caption: snapshot khusus dashboard hanya berisi kesehatan, tanpa nama file atau kredensial. */
    public function publishHealth(bool $officeChecked = false, ?bool $prepareFailed = null, bool $refreshPending = true): void
    {
        $lock = fopen($this->root . '/health.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) throw new RuntimeException('Status backup sedang terkunci.');
        try {
            $state = self::read($this->healthFile);
            $pending = (int)($state['pending'] ?? 0);
            $oldest = (int)($state['oldestAt'] ?? 0);
            if ($refreshPending || !$state) {
                $records = glob($this->root . '/pending/*.json') ?: [];
                $times = array_filter(array_map(static fn (string $path) => @filemtime($path), $records));
                $pending = count($records);
                $oldest = $times ? min($times) : 0;
            }
            $next = [
                'pending' => $pending,
                'oldestAt' => $oldest,
                'officeAt' => $officeChecked ? time() : (int)($state['officeAt'] ?? 0),
                'verifiedAt' => (int)(self::read($this->root . '/verified.json')['at'] ?? 0),
                'failed' => count(glob($this->root . '/retry/*') ?: []),
                'prepareFailed' => $prepareFailed ?? ($state['prepareFailed'] ?? false),
            ];
            self::write($this->healthFile, $next, 0644);
        } finally {
            fclose($lock);
        }
    }

    public static function read(string $path): array
    {
        if (!is_file($path)) return [];
        $contents = @file_get_contents($path);
        if ($contents === false) return [];
        $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Status backup tidak valid.');
        return $data;
    }

    private static function write(string $path, array $content, int $mode = 0600): void
    {
        $temporary = $path . '.part-' . bin2hex(random_bytes(5));
        try {
            if (file_put_contents($temporary, json_encode($content, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false
                || !chmod($temporary, $mode) || !rename($temporary, $path)
            ) throw new RuntimeException('Status backup gagal disimpan.');
        } finally {
            if (is_file($temporary)) unlink($temporary);
        }
    }
}
