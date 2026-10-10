<?php
declare(strict_types=1);

/**
 * Error bisnis yang aman ditampilkan tanpa membocorkan pesan PDO/database.
 */
final class CustomerRequestException extends RuntimeException
{
}

/**
 * Penyimpanan formulir pelanggan dan tautan milik admin/sales.
 *
 * Caption bisnis: permintaan pelanggan sengaja dipisahkan dari SQ agar harga
 * belum terbentuk sampai pemilik tautan meninjau dan menyimpannya sebagai SQ.
 */
final class CustomerRequestRepository
{
    /** Caption: pilihan ini menentukan blok form publik tanpa mengubah kontrak harga internal. */
    private const DEFAULT_FORM_OPTIONS = [
        'data_pelanggan' => true,
        'cara_penyerahan' => true,
        'bahan_dari' => true,
        'catatan' => true,
        'gambar_referensi' => true,
        'kamera' => true,
    ];

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /** Caption: migrasi idempoten membuat fitur aman dipasang tanpa skrip database terpisah. */
    public function ensureSchema(): void
    {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS CustomerFormLinks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            owner_user_id INT NOT NULL,
            owner_name VARCHAR(120) NOT NULL,
            public_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            form_options JSON NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            last_used_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_customer_form_owner (owner_user_id),
            UNIQUE KEY uq_customer_form_token (public_token),
            KEY idx_customer_form_active (is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS CustomerRequests (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            request_number VARCHAR(32) NOT NULL,
            form_link_id BIGINT UNSIGNED NOT NULL,
            owner_user_id INT NOT NULL,
            owner_name VARCHAR(120) NOT NULL,
            customer_name VARCHAR(180) NOT NULL,
            customer_phone VARCHAR(30) NOT NULL,
            customer_address TEXT NOT NULL,
            location_lat DECIMAL(10,7) NULL,
            location_lng DECIMAL(10,7) NULL,
            location_accuracy_m DECIMAL(9,2) NULL,
            location_maps_url VARCHAR(1000) NULL,
            delivery_method VARCHAR(20) NOT NULL DEFAULT 'PICKUP',
            material_type VARCHAR(120) NULL,
            bahan_dari VARCHAR(40) NULL,
            motif_type VARCHAR(30) NOT NULL DEFAULT 'standar',
            ukuran_items JSON NOT NULL,
            qty_total INT NOT NULL DEFAULT 0,
            notes TEXT NULL,
            reference_images JSON NULL,
            camera_visit_id CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'SUBMITTED',
            converted_sq_id INT NULL,
            handled_at DATETIME NULL,
            client_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
            createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_customer_request_number (request_number),
            UNIQUE KEY uq_customer_request_sq (converted_sq_id),
            KEY idx_customer_request_owner_status (owner_user_id, status, createdAt),
            KEY idx_customer_request_link_created (form_link_id, createdAt),
            KEY idx_customer_request_rate (form_link_id, client_fingerprint, createdAt)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Caption migrasi: instalasi lama mendapat kolom konfigurasi/media tanpa menghapus histori request.
        $linkOptions = $this->pdo->query("SHOW COLUMNS FROM CustomerFormLinks LIKE 'form_options'")->fetch(PDO::FETCH_ASSOC);
        if (!$linkOptions) $this->pdo->exec("ALTER TABLE CustomerFormLinks ADD COLUMN form_options JSON NULL AFTER public_token");
        $referenceImages = $this->pdo->query("SHOW COLUMNS FROM CustomerRequests LIKE 'reference_images'")->fetch(PDO::FETCH_ASSOC);
        if (!$referenceImages) $this->pdo->exec("ALTER TABLE CustomerRequests ADD COLUMN reference_images JSON NULL AFTER notes");
        $cameraVisit = $this->pdo->query("SHOW COLUMNS FROM CustomerRequests LIKE 'camera_visit_id'")->fetch(PDO::FETCH_ASSOC);
        if (!$cameraVisit) $this->pdo->exec("ALTER TABLE CustomerRequests ADD COLUMN camera_visit_id CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER reference_images");
        // Caption migrasi: request jemput boleh tanpa GPS, sedangkan histori lokasi pengantaran tetap utuh.
        $locationLat = $this->pdo->query("SHOW COLUMNS FROM CustomerRequests LIKE 'location_lat'")->fetch(PDO::FETCH_ASSOC);
        if (($locationLat['Null'] ?? 'NO') !== 'YES') {
            $this->pdo->exec("ALTER TABLE CustomerRequests
                MODIFY COLUMN location_lat DECIMAL(10,7) NULL,
                MODIFY COLUMN location_lng DECIMAL(10,7) NULL,
                MODIFY COLUMN location_maps_url VARCHAR(1000) NULL");
        }

        // Caption migrasi: semua token lama yang panjang diganti menjadi kode enam karakter acak.
        $legacyLinks = $this->pdo->query("SELECT id FROM CustomerFormLinks WHERE CHAR_LENGTH(public_token) <> 6")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($legacyLinks as $linkId) $this->replaceLinkToken((int)$linkId, true);

    }

    /** Caption: hanya admin dan sales yang boleh membuat link serta membaca inbox miliknya. */
    public static function dashboardIdentity(array $jwt): array
    {
        $permissions = $jwt['permissions'] ?? [];
        if (is_string($permissions)) {
            $permissions = json_decode($permissions, true) ?: [];
        }
        $allowed = ($jwt['role'] ?? '') === 'ADMIN'
            || in_array('job_admin', (array)$permissions, true)
            || in_array('job_finance', (array)$permissions, true);
        $id = (int)($jwt['id'] ?? 0);
        $name = trim((string)($jwt['name'] ?? $jwt['username'] ?? ''));
        if (!$allowed || $id <= 0 || $name === '') {
            throw new CustomerRequestException('Akses formulir pelanggan hanya untuk admin atau sales.', 403);
        }
        return ['id' => $id, 'name' => $name];
    }

    /** Caption: kode enam karakter memakai CSPRNG dan alfabet sederhana agar mudah dikirim lewat chat. */
    public static function newToken(): string
    {
        $alphabet = '0123456789abcdefghijklmnopqrstuvwxyz';
        $token = '';
        for ($index = 0; $index < 6; $index++) $token .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        return $token;
    }

    /** Caption: hanya enam karakter huruf kecil/angka diterima agar URL tidak membawa token panjang lama. */
    public static function validToken(string $token): bool
    {
        return preg_match('/^[a-z0-9]{6}$/D', $token) === 1;
    }

    /** Caption: opsi yang tidak dikenal dibuang dan nilai kosong selalu kembali ke default aman. */
    public static function normalizeFormOptions(mixed $value): array
    {
        if (is_string($value)) $value = json_decode($value, true);
        $source = is_array($value) ? $value : [];
        $normalized = self::DEFAULT_FORM_OPTIONS;
        foreach (array_keys($normalized) as $key) {
            if (array_key_exists($key, $source)) $normalized[$key] = filter_var($source[$key], FILTER_VALIDATE_BOOLEAN);
        }
        return $normalized;
    }

    /** Caption: retry collision menjaga kode pendek tetap unik tanpa menurunkan constraint database. */
    private function replaceLinkToken(int $linkId, bool $onlyIfLegacy = false): string
    {
        for ($attempt = 0; $attempt < 12; $attempt++) {
            $token = self::newToken();
            try {
                $sql = 'UPDATE CustomerFormLinks SET public_token=? WHERE id=?';
                if ($onlyIfLegacy) $sql .= ' AND CHAR_LENGTH(public_token) <> 6';
                $statement = $this->pdo->prepare($sql);
                $statement->execute([$token, $linkId]);
                if ($onlyIfLegacy && $statement->rowCount() === 0) {
                    $current = $this->pdo->prepare('SELECT public_token FROM CustomerFormLinks WHERE id=? LIMIT 1');
                    $current->execute([$linkId]);
                    $existing = (string)($current->fetchColumn() ?: '');
                    if (self::validToken($existing)) return $existing;
                    continue;
                }
                return $token;
            } catch (PDOException $e) {
                if ((string)$e->getCode() !== '23000') throw $e;
            }
        }
        throw new CustomerRequestException('Gagal membuat kode formulir unik. Silakan coba lagi.');
    }

    /** Caption keamanan: tebakan kode pendek dibatasi per perangkat tanpa menyimpan IP mentah. */
    public static function assertPublicTokenAttemptAllowed(string $fingerprint): void
    {
        $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'bcm-customer-token-rate';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return;
        $path = $dir . DIRECTORY_SEPARATOR . preg_replace('/[^a-f0-9]/', '', strtolower($fingerprint)) . '.json';
        $now = time();
        $handle = @fopen($path, 'c+');
        if (!$handle) return;
        try {
            if (!flock($handle, LOCK_EX)) return;
            $raw = stream_get_contents($handle);
            $state = json_decode((string)$raw, true);
            if (!is_array($state) || $now - (int)($state['started_at'] ?? 0) >= 600) $state = ['started_at' => $now, 'failures' => 0];
            if ((int)($state['failures'] ?? 0) >= 25) throw new CustomerRequestException('Terlalu banyak percobaan kode. Tunggu 10 menit lalu coba lagi.', 429);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Caption keamanan: hanya token gagal yang menambah hitungan sehingga kamera/link sah tidak ikut dibatasi. */
    public static function recordInvalidPublicTokenAttempt(string $fingerprint): void
    {
        $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'bcm-customer-token-rate';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return;
        $path = $dir . DIRECTORY_SEPARATOR . preg_replace('/[^a-f0-9]/', '', strtolower($fingerprint)) . '.json';
        $now = time();
        $handle = @fopen($path, 'c+');
        if (!$handle) return;
        try {
            if (!flock($handle, LOCK_EX)) return;
            $raw = stream_get_contents($handle);
            $state = json_decode((string)$raw, true);
            if (!is_array($state) || $now - (int)($state['started_at'] ?? 0) >= 600) $state = ['started_at' => $now, 'failures' => 0];
            $state['failures'] = (int)($state['failures'] ?? 0) + 1;
            ftruncate($handle, 0); rewind($handle);
            fwrite($handle, json_encode($state)); fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Caption: ambil tautan tanpa otomatis membuat data saat dashboard hanya membaca. */
    public function findOwnerLink(int $ownerUserId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM CustomerFormLinks WHERE owner_user_id = ? LIMIT 1');
        $stmt->execute([$ownerUserId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Caption: satu akun memiliki satu tautan aktif agar pelanggan selalu masuk ke inbox yang benar. */
    public function getOrCreateOwnerLink(int $ownerUserId, string $ownerName): array
    {
        $link = $this->findOwnerLink($ownerUserId);
        if ($link) {
            if (!self::validToken((string)$link['public_token'])) {
                $this->replaceLinkToken((int)$link['id'], true);
                $link = $this->findOwnerLink($ownerUserId);
            }
            if ($link && ((string)$link['owner_name'] !== $ownerName || !(int)$link['is_active'])) {
                $this->pdo->prepare('UPDATE CustomerFormLinks SET owner_name=?, is_active=1 WHERE id=?')
                    ->execute([$ownerName, (int)$link['id']]);
                $link = $this->findOwnerLink($ownerUserId);
            }
            return $link ?: [];
        }

        try {
            $this->pdo->prepare(
                'INSERT INTO CustomerFormLinks (owner_user_id, owner_name, public_token, is_active) VALUES (?,?,?,1)'
            )->execute([$ownerUserId, $ownerName, self::newToken()]);
        } catch (PDOException $e) {
            // Caption troubleshooting: request bersamaan boleh kalah insert, lalu memakai tautan yang sudah menang.
            if ((string)$e->getCode() !== '23000') throw $e;
        }
        $link = $this->findOwnerLink($ownerUserId);
        if (!$link) throw new CustomerRequestException('Gagal membuat tautan formulir pelanggan.');
        return $link;
    }

    /** Caption: regenerasi langsung menonaktifkan token lama tanpa menghapus histori kiriman. */
    public function regenerateOwnerLink(int $ownerUserId, string $ownerName): array
    {
        $link = $this->getOrCreateOwnerLink($ownerUserId, $ownerName);
        $this->replaceLinkToken((int)$link['id']);
        $this->pdo->prepare('UPDATE CustomerFormLinks SET owner_name=?, is_active=1 WHERE id=?')
            ->execute([$ownerName, (int)$link['id']]);
        $link = $this->findOwnerLink($ownerUserId);
        if (!$link) throw new CustomerRequestException('Gagal memperbarui tautan formulir pelanggan.');
        return $link;
    }

    /** Caption: halaman publik hanya menerima identitas tampilan, tidak pernah ID akun atau data login. */
    public function publicLink(string $token): ?array
    {
        if (!self::validToken($token)) return null;
        $stmt = $this->pdo->prepare(
            'SELECT id, owner_user_id, owner_name, form_options FROM CustomerFormLinks WHERE public_token=? AND is_active=1 LIMIT 1'
        );
        $stmt->execute([$token]);
        $link = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($link) $link['form_options'] = self::normalizeFormOptions($link['form_options'] ?? null);
        return $link;
    }

    /** Caption: perubahan centang memperbarui isi form pada link yang sama tanpa memutus pelanggan. */
    public function updateOwnerLinkOptions(int $ownerUserId, string $ownerName, mixed $options): array
    {
        $link = $this->getOrCreateOwnerLink($ownerUserId, $ownerName);
        $normalized = self::normalizeFormOptions($options);
        $this->pdo->prepare('UPDATE CustomerFormLinks SET form_options=? WHERE id=? AND owner_user_id=?')
            ->execute([json_encode($normalized, JSON_UNESCAPED_UNICODE), (int)$link['id'], $ownerUserId]);
        return $this->findOwnerLink($ownerUserId) ?: [];
    }

    /** Caption: potong teks dari browser agar kolom database dan tampilan tetap terkendali. */
    private static function textValue(mixed $value, int $max): string
    {
        $text = trim(strip_tags((string)$value));
        return mb_substr($text, 0, $max, 'UTF-8');
    }

    /** Caption: angka ukuran dinormalisasi tanpa pernah menerima atau menghitung harga pelanggan. */
    private static function dimensionValue(mixed $value, string $label, bool $required = false): float|null
    {
        if ($value === '' || $value === null) {
            if ($required) throw new InvalidArgumentException($label . ' wajib diisi.');
            return null;
        }
        if (!is_numeric($value)) throw new InvalidArgumentException($label . ' harus berupa angka.');
        $number = (float)$value;
        if ($number <= 0 || $number > 100000) throw new InvalidArgumentException($label . ' tidak valid.');
        return round($number, 4);
    }

    /** Caption: resolver jenis bentuk menyamakan ejaan UI tanpa menerima tipe bebas dari browser. */
    private static function itemShapeType(array $item): string
    {
        $raw = strtolower(trim((string)($item['jenis'] ?? $item['type'] ?? $item['tipe_bentuk'] ?? '')));
        if (in_array($raw, ['tangga', 'stair', 'stairs'], true)) return 'tangga';
        if (in_array($raw, ['polygon', 'poligon', 'freeform'], true)) return 'polygon';
        return 'kotak';
    }

    /** Caption: koordinat Poligon boleh nol/negatif, tetapi tetap dibatasi agar payload tidak membebani editor. */
    private static function coordinateValue(mixed $value, string $label): float
    {
        if (!is_numeric($value)) throw new InvalidArgumentException($label . ' harus berupa angka.');
        $number = (float)$value;
        if (!is_finite($number) || abs($number) > 100000) throw new InvalidArgumentException($label . ' tidak valid.');
        return round($number, 4);
    }

    /** Caption: uji ruas mencegah Poligon menyilang lolos ke ukuran_items dan membingungkan operator produksi. */
    private static function polygonSegmentsIntersect(array $a, array $b, array $c, array $d): bool
    {
        $cross = static fn(array $p, array $q, array $r): float =>
            (($q[0] - $p[0]) * ($r[1] - $p[1])) - (($q[1] - $p[1]) * ($r[0] - $p[0]));
        $onSegment = static fn(array $p, array $q, array $r): bool =>
            $q[0] >= min($p[0], $r[0]) - 0.00001 && $q[0] <= max($p[0], $r[0]) + 0.00001
            && $q[1] >= min($p[1], $r[1]) - 0.00001 && $q[1] <= max($p[1], $r[1]) + 0.00001;
        $o1 = $cross($a, $b, $c); $o2 = $cross($a, $b, $d);
        $o3 = $cross($c, $d, $a); $o4 = $cross($c, $d, $b);
        if ((($o1 > 0 && $o2 < 0) || ($o1 < 0 && $o2 > 0))
            && (($o3 > 0 && $o4 < 0) || ($o3 < 0 && $o4 > 0))) return true;
        if (abs($o1) <= 0.00001 && $onSegment($a, $c, $b)) return true;
        if (abs($o2) <= 0.00001 && $onSegment($a, $d, $b)) return true;
        if (abs($o3) <= 0.00001 && $onSegment($c, $a, $d)) return true;
        return abs($o4) <= 0.00001 && $onSegment($c, $b, $d);
    }

    /** Caption: geometri Poligon dihitung ulang oleh server; panjang/lebar kiriman browser tidak dipercaya. */
    private static function normalizePolygonGeometry(array $item, int $row): array
    {
        if (($item['polygon_confirmed'] ?? false) !== true) {
            throw new InvalidArgumentException("Poligon baris {$row} masih berupa contoh; ubah titik atau isi salah satu sisi.");
        }
        $source = $item['polygon_points'] ?? $item['polygonPoints'] ?? [];
        if (!is_array($source) || count($source) < 3 || count($source) > 24) {
            throw new InvalidArgumentException("Poligon baris {$row} harus memiliki 3 sampai 24 titik.");
        }
        $points = [];
        foreach ($source as $pointIndex => $point) {
            if (!is_array($point)) throw new InvalidArgumentException("Titik Poligon baris {$row} tidak valid.");
            $x = $point[0] ?? $point['x'] ?? null;
            $y = $point[1] ?? $point['y'] ?? null;
            $points[] = [
                self::coordinateValue($x, 'Koordinat X titik ' . ($pointIndex + 1) . " baris {$row}"),
                self::coordinateValue($y, 'Koordinat Y titik ' . ($pointIndex + 1) . " baris {$row}"),
            ];
        }
        $count = count($points);
        for ($index = 0; $index < $count; $index++) {
            $next = ($index + 1) % $count;
            if (hypot($points[$next][0] - $points[$index][0], $points[$next][1] - $points[$index][1]) <= 0.0001) {
                throw new InvalidArgumentException("Poligon baris {$row} memiliki dua titik berurutan yang sama.");
            }
            for ($other = $index + 1; $other < $count; $other++) {
                $otherNext = ($other + 1) % $count;
                if ($other === $index || $other === $next || $otherNext === $index) continue;
                if (self::polygonSegmentsIntersect($points[$index], $points[$next], $points[$other], $points[$otherNext])) {
                    throw new InvalidArgumentException("Poligon baris {$row} memiliki garis yang saling menyilang.");
                }
            }
        }
        $xValues = array_column($points, 0);
        $yValues = array_column($points, 1);
        $width = max($xValues) - min($xValues);
        $height = max($yValues) - min($yValues);
        $signedTwiceArea = 0.0; $perimeter = 0.0;
        foreach ($points as $index => $point) {
            $next = $points[($index + 1) % $count];
            $signedTwiceArea += ($point[0] * $next[1]) - ($next[0] * $point[1]);
            $perimeter += hypot($next[0] - $point[0], $next[1] - $point[1]);
        }
        $area = abs($signedTwiceArea) / 2;
        if ($width <= 0 || $height <= 0 || $area <= 0.0001) {
            throw new InvalidArgumentException("Poligon baris {$row} belum membentuk bidang tertutup yang valid.");
        }

        $sideSource = $item['polygon_side_lengths'] ?? [];
        $sideLengths = [];
        for ($index = 0; $index < $count; $index++) {
            $value = is_array($sideSource) ? ($sideSource[$index] ?? null) : null;
            $sideLengths[] = ($value === null || $value === '') ? null : self::dimensionValue($value, "Kunci sisi Poligon baris {$row}");
        }
        $distanceConstraints = [];
        foreach ((array)($item['polygon_distance_constraints'] ?? []) as $constraint) {
            if (!is_array($constraint)) continue;
            $from = filter_var($constraint['from'] ?? null, FILTER_VALIDATE_INT);
            $to = filter_var($constraint['to'] ?? null, FILTER_VALIDATE_INT);
            if ($from === false || $to === false || $from < 0 || $to < 0 || $from >= $count || $to >= $count || $from === $to) continue;
            $length = self::dimensionValue($constraint['length'] ?? null, "Kunci jarak Poligon baris {$row}");
            if ($length !== null) $distanceConstraints[] = ['from' => min($from, $to), 'to' => max($from, $to), 'length' => $length];
        }
        /** Caption: server hanya meneruskan kunci sumbu yang indeks dan koordinat aktualnya benar-benar selaras. */
        $axisConstraints = [];
        foreach ((array)($item['polygon_axis_constraints'] ?? $item['polygonAxisConstraints'] ?? []) as $constraint) {
            if (!is_array($constraint)) continue;
            $from = filter_var($constraint['from'] ?? null, FILTER_VALIDATE_INT);
            $to = filter_var($constraint['to'] ?? null, FILTER_VALIDATE_INT);
            if ($from === false || $to === false || $from < 0 || $to < 0 || $from >= $count || $to >= $count || $from === $to) continue;
            $rawOrientation = strtolower(trim((string)($constraint['orientation'] ?? $constraint['axis'] ?? '')));
            $orientation = in_array($rawOrientation, ['vertical', 'vertikal', 'v'], true)
                ? 'vertical'
                : (in_array($rawOrientation, ['horizontal', 'horisontal', 'h'], true) ? 'horizontal' : '');
            if ($orientation === '') continue;
            $axisDelta = $orientation === 'horizontal'
                ? abs($points[$to][1] - $points[$from][1])
                : abs($points[$to][0] - $points[$from][0]);
            if ($axisDelta > 0.001) throw new InvalidArgumentException("Kunci arah Poligon baris {$row} tidak sesuai koordinat titik.");
            $normalizedFrom = min($from, $to); $normalizedTo = max($from, $to);
            $axisConstraints[$normalizedFrom . ':' . $normalizedTo] = [
                'from' => $normalizedFrom, 'to' => $normalizedTo, 'orientation' => $orientation,
            ];
        }
        return [
            'jenis' => 'polygon',
            'panjang' => round($width, 4),
            'lebar' => round($height, 4),
            'polygon_points' => $points,
            'polygon_side_lengths' => $sideLengths,
            'polygon_distance_constraints' => array_values($distanceConstraints),
            'polygon_axis_constraints' => array_values($axisConstraints),
            'polygon_area_cm2' => round($area, 4),
            'polygon_perimeter_cm' => round($perimeter, 4),
        ];
    }

    /** Caption: hanya field Tangga yang dikenal diteruskan agar JSON tetap aman dan kompatibel dengan editor SQ. */
    private static function normalizeStairGeometry(array $item, int $row, float $panjang, float $lebar): array
    {
        $method = ($item['stair_measurement_method'] ?? '') === 'diagonal' ? 'diagonal' : 'dt';
        $dimensionCodes = ['ab','bc','cd','at','dt','da','dh','ch','ac','bd'];
        $values = [];
        foreach ($dimensionCodes as $code) {
            $values[$code] = self::dimensionValue($item['stair_' . $code] ?? null, strtoupper($code) . " Tangga baris {$row}");
        }
        if ($method === 'diagonal') {
            foreach (['ab','bc','cd','da','ac','bd'] as $requiredCode) {
                if (($values[$requiredCode] ?? null) === null) throw new InvalidArgumentException("Lengkapi ukuran Tangga diagonal baris {$row}.");
            }
        } elseif (($values['ab'] ?? null) === null || ($values['at'] ?? null) === null
            || (($values['bc'] ?? null) === null && ($values['dt'] ?? null) === null)) {
            throw new InvalidArgumentException("Lengkapi AB, AT, lalu BC atau DT Tangga baris {$row}.");
        }
        $manualFields = array_values(array_intersect($dimensionCodes, array_map('strval', (array)($item['stair_manual_fields'] ?? []))));
        $customFields = array_values(array_intersect(['cd','da','ch'], array_map('strval', (array)($item['stair_custom_fields'] ?? []))));
        $geometry = [
            'jenis' => 'tangga', 'panjang' => $panjang, 'lebar' => $lebar,
            'arah_tangga' => ($item['arah_tangga'] ?? '') === 'kiri' ? 'kiri' : 'kanan',
            'stair_measurement_method' => $method,
            'stair_manual_fields' => $manualFields,
            'stair_custom_fields' => $customFields,
            'stair_link_ab_cd' => ($item['stair_link_ab_cd'] ?? true) !== false,
            'stair_link_bc_da' => ($item['stair_link_bc_da'] ?? true) !== false,
        ];
        foreach ($values as $code => $value) $geometry['stair_' . $code] = $value ?? '';
        return $geometry;
    }

    /** Caption: hanya gambar hasil endpoint publik sendiri yang boleh masuk ke request dan diteruskan ke SQ. */
    private static function normalizeReferenceImages(mixed $value, bool $enabled, ?int $formLinkId = null): array
    {
        if (!$enabled) return [];
        if (is_string($value)) $value = json_decode($value, true);
        if (!is_array($value)) return [];
        $root = dirname(__DIR__, 2);
        $clean = [];
        foreach (array_slice($value, 0, 5) as $path) {
            $path = trim((string)$path);
            if (!preg_match('~^/designs/customer-requests/[0-9]+/ref-[a-z0-9-]+\.(?:jpg|jpeg|png|webp)$~D', $path)) continue;
            if ($formLinkId !== null && !str_starts_with($path, '/designs/customer-requests/' . $formLinkId . '/')) continue;
            $absolute = $root . $path;
            if (!is_file($absolute)) continue;
            $clean[] = $path;
        }
        return array_values(array_unique($clean));
    }

    /** Caption: kontrak payload publik menyimpan lokasi tersembunyi dan membuang seluruh harga browser. */
    public static function normalizePublicPayload(array $body, mixed $options = null, ?int $formLinkId = null): array
    {
        if (trim((string)($body['website'] ?? '')) !== '') {
            throw new InvalidArgumentException('Kiriman tidak valid.');
        }

        $formOptions = self::normalizeFormOptions($options);
        $name = self::textValue($body['customer_name'] ?? '', 180);
        $phone = preg_replace('/\D+/', '', (string)($body['customer_phone'] ?? '')) ?: '';
        $address = self::textValue($body['customer_address'] ?? '', 1200);
        if ($formOptions['data_pelanggan'] && $name === '') throw new InvalidArgumentException('Nama pelanggan wajib diisi.');
        if ($formOptions['data_pelanggan'] && $phone === '') throw new InvalidArgumentException('Nomor WhatsApp wajib diisi.');
        if (str_starts_with($phone, '0')) $phone = '62' . substr($phone, 1);
        if (str_starts_with($phone, '8')) $phone = '62' . $phone;
        if ($formOptions['data_pelanggan'] && $address === '') throw new InvalidArgumentException('Alamat pelanggan wajib diisi.');
        if (!$formOptions['data_pelanggan']) { $name = ''; $phone = ''; $address = ''; }

        // Caption: pengantaran default membutuhkan GPS, sedangkan pilihan jemput tidak dipaksa membagikan lokasi pelanggan.
        $requestedDelivery = strtoupper((string)($body['delivery_method'] ?? 'DELIVERY'));
        $delivery = !$formOptions['cara_penyerahan']
            ? 'PICKUP'
            : ($requestedDelivery === 'PICKUP' ? 'PICKUP' : 'DELIVERY');
        $lat = null;
        $lng = null;
        $accuracy = null;
        if ($delivery === 'DELIVERY') {
            $lat = $body['location_lat'] ?? null;
            $lng = $body['location_lng'] ?? null;
            if (!is_numeric($lat) || (float)$lat < -90 || (float)$lat > 90) {
                throw new InvalidArgumentException('Data lokasi pengantaran belum tersedia. Silakan coba lagi.');
            }
            if (!is_numeric($lng) || (float)$lng < -180 || (float)$lng > 180) {
                throw new InvalidArgumentException('Data lokasi pengantaran belum tersedia. Silakan coba lagi.');
            }
            $accuracyInput = $body['location_accuracy_m'] ?? null;
            $accuracy = is_numeric($accuracyInput) && (float)$accuracyInput >= 0 ? min((float)$accuracyInput, 999999.99) : null;
        }

        $items = $body['items'] ?? [];
        if (is_string($items)) $items = json_decode($items, true);
        if (!is_array($items) || !$items) throw new InvalidArgumentException('Minimal satu ukuran wajib diisi.');
        if (count($items) > 50) throw new InvalidArgumentException('Maksimal 50 baris ukuran.');

        $cleanItems = [];
        $qtyTotal = 0;
        foreach ($items as $index => $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Baris ukuran tidak valid.');
            $row = $index + 1;
            $shapeType = self::itemShapeType($item);
            if ($shapeType === 'polygon') {
                $geometry = self::normalizePolygonGeometry($item, $row);
                $panjang = $geometry['panjang'];
                $lebar = $geometry['lebar'];
            } else {
                $panjang = self::dimensionValue($item['panjang'] ?? null, "Panjang baris {$row}", true);
                $lebar = self::dimensionValue($item['lebar'] ?? $item['tinggi'] ?? null, "Tinggi baris {$row}", true);
                $geometry = $shapeType === 'tangga'
                    ? self::normalizeStairGeometry($item, $row, $panjang, $lebar)
                    : ['jenis' => 'kotak', 'panjang' => $panjang, 'lebar' => $lebar];
            }
            $tebal = self::dimensionValue($item['tebal'] ?? null, "Tebal baris {$row}", true);
            $qty = filter_var($item['qty'] ?? 1, FILTER_VALIDATE_INT);
            if ($qty === false || $qty < 1 || $qty > 10000) throw new InvalidArgumentException("Qty baris {$row} tidak valid.");
            $qtyTotal += $qty;
            $cleanItems[] = array_merge($geometry, [
                'tebal' => $tebal,
                'qty' => $qty,
                'opsi' => 'bahan',
                'catatan' => $formOptions['catatan'] ? self::textValue($item['catatan'] ?? '', 300) : '',
                'harga_m2' => '',
                'harga_pcs' => 0,
                'total' => 0,
            ]);
        }

        $material = self::textValue($body['material_type'] ?? '', 120);
        if ($material === '') throw new InvalidArgumentException('Material wajib dipilih.');
        // Caption: pilihan ketebalan standar divalidasi ulang agar manipulasi browser tidak masuk ke SQ.
        $standardThickness = match (strtolower($material)) {
            'galvanis' => [1.2, 2.0],
            'plat baja hitam', 'baja hitam' => [1.5, 2.0],
            default => [],
        };
        if ($standardThickness) {
            foreach ($cleanItems as $index => $cleanItem) {
                $thickness = (float)($cleanItem['tebal'] ?? 0);
                $validThickness = array_filter($standardThickness, static fn(float $allowed): bool => abs($thickness - $allowed) < 0.0001);
                if (!$validThickness) throw new InvalidArgumentException('Ketebalan material baris ' . ($index + 1) . ' tidak sesuai pilihan standar.');
            }
        }
        // Caption: link tanpa pilihan sumber bahan selalu berarti bahan disediakan perusahaan.
        $bahanDari = $formOptions['bahan_dari'] ? (string)($body['bahan_dari'] ?? '') : 'perusahaan';
        if (!in_array($bahanDari, ['perusahaan', 'pelanggan', 'campuran'], true)) $bahanDari = '';
        $motif = 'standar';
        $referenceImages = self::normalizeReferenceImages($body['reference_images'] ?? [], $formOptions['gambar_referensi'], $formLinkId);
        if ($formOptions['gambar_referensi'] && !$referenceImages) {
            throw new InvalidArgumentException('Minimal satu gambar motif wajib ditambahkan.');
        }
        $cameraVisitId = $formOptions['kamera'] && preg_match('/^[a-f0-9]{24}$/D', (string)($body['camera_visit_id'] ?? ''))
            ? (string)$body['camera_visit_id']
            : null;
        return [
            'customer_name' => $name,
            'customer_phone' => $phone,
            'customer_address' => $address,
            'location_lat' => $lat === null ? null : round((float)$lat, 7),
            'location_lng' => $lng === null ? null : round((float)$lng, 7),
            'location_accuracy_m' => $accuracy === null ? null : round($accuracy, 2),
            'location_maps_url' => $lat === null || $lng === null ? null : sprintf('https://www.google.com/maps?q=%.7F,%.7F', (float)$lat, (float)$lng),
            'delivery_method' => $delivery,
            'material_type' => $material ?: null,
            'bahan_dari' => $bahanDari,
            'motif_type' => $motif,
            'ukuran_items' => json_encode(['items' => $cleanItems, 'motif_tipe' => $motif], JSON_UNESCAPED_UNICODE),
            'qty_total' => $qtyTotal,
            'notes' => null,
            'reference_images' => $referenceImages ? json_encode($referenceImages, JSON_UNESCAPED_SLASHES) : null,
            'camera_visit_id' => $cameraVisitId,
        ];
    }

    /** Caption: sidik perangkat di-hash agar rate limit bekerja tanpa menyimpan IP mentah pelanggan. */
    public static function fingerprint(string $ip, string $userAgent, string $secret): string
    {
        return hash_hmac('sha256', trim($ip) . '|' . mb_substr($userAgent, 0, 500), $secret);
    }

    /** Caption: batas per tautan dan perangkat mengurangi spam tanpa mengunci pelanggan lain. */
    private function assertRateLimit(int $linkId, string $fingerprint): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM CustomerRequests
             WHERE form_link_id=? AND client_fingerprint=? AND createdAt >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)"
        );
        $stmt->execute([$linkId, $fingerprint]);
        if ((int)$stmt->fetchColumn() >= 5) {
            throw new CustomerRequestException('Terlalu banyak kiriman. Tunggu 10 menit lalu coba lagi.', 429);
        }
    }

    /** Caption: transaksi mengikat token, pemilik, data teknis, dan nomor permintaan dalam satu commit. */
    public function createPublic(string $token, array $body, string $fingerprint): array
    {
        if (!self::validToken($token)) throw new CustomerRequestException('Tautan formulir tidak valid.', 404);
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT id, owner_user_id, owner_name, form_options FROM CustomerFormLinks WHERE public_token=? AND is_active=1 LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([$token]);
            $link = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$link) throw new CustomerRequestException('Tautan formulir sudah tidak aktif.', 404);
            $data = self::normalizePublicPayload($body, $link['form_options'] ?? null, (int)$link['id']);
            $this->assertRateLimit((int)$link['id'], $fingerprint);

            $requestNumber = 'FP-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insert = $this->pdo->prepare(
                'INSERT INTO CustomerRequests
                 (request_number, form_link_id, owner_user_id, owner_name, customer_name, customer_phone, customer_address,
                  location_lat, location_lng, location_accuracy_m, location_maps_url, delivery_method, material_type,
                  bahan_dari, motif_type, ukuran_items, qty_total, notes, reference_images, camera_visit_id, status, client_fingerprint)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'SUBMITTED\',?)'
            );
            $insert->execute([
                $requestNumber, (int)$link['id'], (int)$link['owner_user_id'], $link['owner_name'],
                $data['customer_name'], $data['customer_phone'], $data['customer_address'],
                $data['location_lat'], $data['location_lng'], $data['location_accuracy_m'], $data['location_maps_url'],
                $data['delivery_method'], $data['material_type'], $data['bahan_dari'], $data['motif_type'],
                $data['ukuran_items'], $data['qty_total'], $data['notes'], $data['reference_images'],
                $data['camera_visit_id'], $fingerprint,
            ]);
            $id = (int)$this->pdo->lastInsertId();
            $this->pdo->prepare('UPDATE CustomerFormLinks SET last_used_at=NOW() WHERE id=?')->execute([(int)$link['id']]);
            $this->pdo->commit();
            return $this->ownedById($id, (int)$link['owner_user_id']) ?: [];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Caption: sales hanya membaca hasil dari link miliknya berdasarkan ID akun, bukan kecocokan nama. */
    public function listOwned(int $ownerUserId, ?string $from = null, string $status = 'SUBMITTED'): array
    {
        $where = ['owner_user_id=?'];
        $values = [$ownerUserId];
        if ($status !== 'ALL') {
            $where[] = 'status=?';
            $values[] = $status;
        }
        if ($from && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from)) {
            $where[] = 'createdAt>=?';
            $values[] = $from . ' 00:00:00';
        }
        $stmt = $this->pdo->prepare(
            'SELECT * FROM CustomerRequests WHERE ' . implode(' AND ', $where) . ' ORDER BY createdAt DESC LIMIT 200'
        );
        $stmt->execute($values);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Caption: angka badge hanya menghitung kiriman baru yang belum diberi harga. */
    public function countOwnedSubmitted(int $ownerUserId, ?string $from = null): int
    {
        $where = 'owner_user_id=? AND status=\'SUBMITTED\'';
        $values = [$ownerUserId];
        if ($from && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from)) {
            $where .= ' AND createdAt>=?';
            $values[] = $from . ' 00:00:00';
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM CustomerRequests WHERE ' . $where);
        $stmt->execute($values);
        return (int)$stmt->fetchColumn();
    }

    /** Caption: pemeriksaan detail selalu menyertakan owner_user_id untuk mencegah sales saling melihat. */
    public function ownedById(int $id, int $ownerUserId, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT * FROM CustomerRequests WHERE id=? AND owner_user_id=? LIMIT 1';
        if ($forUpdate) $sql .= ' FOR UPDATE';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id, $ownerUserId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Caption: request dikunci sebelum SQ dibuat agar klik ganda tidak menghasilkan dua penawaran. */
    public function lockForConversion(int $id, int $ownerUserId): array
    {
        $request = $this->ownedById($id, $ownerUserId, true);
        if (!$request) throw new CustomerRequestException('Permintaan pelanggan tidak ditemukan.', 404);
        if (($request['status'] ?? '') === 'QUOTED' && (int)($request['converted_sq_id'] ?? 0) > 0) return $request;
        if (($request['status'] ?? '') !== 'SUBMITTED') {
            throw new CustomerRequestException('Permintaan ini sudah tidak dapat diberi harga.', 409);
        }
        return $request;
    }

    /** Caption: relasi ke SQ dicatat setelah insert berhasil dan masih di transaksi yang sama. */
    public function markConverted(int $id, int $ownerUserId, int $sqId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE CustomerRequests SET status='QUOTED', converted_sq_id=?, handled_at=NOW(), updatedAt=NOW()
             WHERE id=? AND owner_user_id=? AND status='SUBMITTED'"
        );
        $stmt->execute([$sqId, $id, $ownerUserId]);
        if ($stmt->rowCount() !== 1) throw new CustomerRequestException('Status permintaan berubah. Muat ulang dashboard.', 409);
    }

    /** Caption: abaikan bersifat soft-state; data pelanggan tidak dihapus dari histori database. */
    public function rejectOwned(int $id, int $ownerUserId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE CustomerRequests SET status='REJECTED', handled_at=NOW(), updatedAt=NOW()
             WHERE id=? AND owner_user_id=? AND status='SUBMITTED'"
        );
        $stmt->execute([$id, $ownerUserId]);
        if ($stmt->rowCount() !== 1) throw new CustomerRequestException('Permintaan tidak ditemukan atau sudah diproses.', 409);
    }
}
