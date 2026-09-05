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
            location_lat DECIMAL(10,7) NOT NULL,
            location_lng DECIMAL(10,7) NOT NULL,
            location_accuracy_m DECIMAL(9,2) NULL,
            location_maps_url VARCHAR(1000) NOT NULL,
            delivery_method VARCHAR(20) NOT NULL DEFAULT 'PICKUP',
            material_type VARCHAR(120) NULL,
            bahan_dari VARCHAR(40) NULL,
            motif_type VARCHAR(30) NOT NULL DEFAULT 'standar',
            ukuran_items JSON NOT NULL,
            qty_total INT NOT NULL DEFAULT 0,
            notes TEXT NULL,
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

    /** Caption: token acak 256-bit tidak membocorkan ID maupun nama pemilik tautan. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Caption: validasi token ketat menolak nilai pendek, karakter asing, dan tebakan ID. */
    public static function validToken(string $token): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', $token) === 1;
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
            if ((string)$link['owner_name'] !== $ownerName || !(int)$link['is_active']) {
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
        $token = self::newToken();
        $this->pdo->prepare('UPDATE CustomerFormLinks SET public_token=?, owner_name=?, is_active=1 WHERE id=?')
            ->execute([$token, $ownerName, (int)$link['id']]);
        $link = $this->findOwnerLink($ownerUserId);
        if (!$link) throw new CustomerRequestException('Gagal memperbarui tautan formulir pelanggan.');
        return $link;
    }

    /** Caption: halaman publik hanya menerima identitas tampilan, tidak pernah ID akun atau data login. */
    public function publicLink(string $token): ?array
    {
        if (!self::validToken($token)) return null;
        $stmt = $this->pdo->prepare(
            'SELECT id, owner_user_id, owner_name FROM CustomerFormLinks WHERE public_token=? AND is_active=1 LIMIT 1'
        );
        $stmt->execute([$token]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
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

    /** Caption: kontrak payload publik menyimpan lokasi tersembunyi dan membuang seluruh harga browser. */
    public static function normalizePublicPayload(array $body): array
    {
        if (trim((string)($body['website'] ?? '')) !== '') {
            throw new InvalidArgumentException('Kiriman tidak valid.');
        }

        $name = self::textValue($body['customer_name'] ?? '', 180);
        $phone = preg_replace('/\D+/', '', (string)($body['customer_phone'] ?? '')) ?: '';
        $address = self::textValue($body['customer_address'] ?? '', 1200);
        if ($name === '') throw new InvalidArgumentException('Nama pelanggan wajib diisi.');
        if ($phone === '') throw new InvalidArgumentException('Nomor WhatsApp wajib diisi.');
        if (str_starts_with($phone, '0')) $phone = '62' . substr($phone, 1);
        if (str_starts_with($phone, '8')) $phone = '62' . $phone;
        if ($address === '') throw new InvalidArgumentException('Alamat pelanggan wajib diisi.');

        // Caption: koordinat tetap wajib di server walaupun tidak dibahas pada tampilan pelanggan.
        $lat = $body['location_lat'] ?? null;
        $lng = $body['location_lng'] ?? null;
        if (!is_numeric($lat) || (float)$lat < -90 || (float)$lat > 90) {
            throw new InvalidArgumentException('Data lokasi perangkat belum tersedia. Silakan coba lagi.');
        }
        if (!is_numeric($lng) || (float)$lng < -180 || (float)$lng > 180) {
            throw new InvalidArgumentException('Data lokasi perangkat belum tersedia. Silakan coba lagi.');
        }
        $accuracy = $body['location_accuracy_m'] ?? null;
        $accuracy = is_numeric($accuracy) && (float)$accuracy >= 0 ? min((float)$accuracy, 999999.99) : null;

        $items = $body['items'] ?? [];
        if (is_string($items)) $items = json_decode($items, true);
        if (!is_array($items) || !$items) throw new InvalidArgumentException('Minimal satu ukuran wajib diisi.');
        if (count($items) > 50) throw new InvalidArgumentException('Maksimal 50 baris ukuran.');

        $cleanItems = [];
        $qtyTotal = 0;
        foreach ($items as $index => $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Baris ukuran tidak valid.');
            $row = $index + 1;
            $panjang = self::dimensionValue($item['panjang'] ?? null, "Panjang baris {$row}", true);
            $lebar = self::dimensionValue($item['lebar'] ?? $item['tinggi'] ?? null, "Tinggi baris {$row}", true);
            $tebal = self::dimensionValue($item['tebal'] ?? null, "Tebal baris {$row}");
            $qty = filter_var($item['qty'] ?? 1, FILTER_VALIDATE_INT);
            if ($qty === false || $qty < 1 || $qty > 10000) throw new InvalidArgumentException("Qty baris {$row} tidak valid.");
            $qtyTotal += $qty;
            $cleanItems[] = [
                'panjang' => $panjang,
                'lebar' => $lebar,
                'tebal' => $tebal,
                'qty' => $qty,
                'opsi' => in_array(($item['opsi'] ?? ''), ['jasa', 'bahan'], true) ? $item['opsi'] : 'bahan',
                'catatan' => self::textValue($item['catatan'] ?? '', 300),
                'harga_m2' => '',
                'harga_pcs' => 0,
                'total' => 0,
            ];
        }

        $material = self::textValue($body['material_type'] ?? '', 120);
        $bahanDari = (string)($body['bahan_dari'] ?? '');
        if (!in_array($bahanDari, ['perusahaan', 'pelanggan', 'campuran'], true)) $bahanDari = '';
        $motif = (string)($body['motif_type'] ?? 'standar');
        if (!in_array($motif, ['standar', 'rumit'], true)) $motif = 'standar';
        $delivery = strtoupper((string)($body['delivery_method'] ?? 'PICKUP')) === 'DELIVERY' ? 'DELIVERY' : 'PICKUP';
        return [
            'customer_name' => $name,
            'customer_phone' => $phone,
            'customer_address' => $address,
            'location_lat' => round((float)$lat, 7),
            'location_lng' => round((float)$lng, 7),
            'location_accuracy_m' => $accuracy === null ? null : round($accuracy, 2),
            'location_maps_url' => sprintf('https://www.google.com/maps?q=%.7F,%.7F', (float)$lat, (float)$lng),
            'delivery_method' => $delivery,
            'material_type' => $material ?: null,
            'bahan_dari' => $bahanDari,
            'motif_type' => $motif,
            'ukuran_items' => json_encode(['items' => $cleanItems, 'motif_tipe' => $motif], JSON_UNESCAPED_UNICODE),
            'qty_total' => $qtyTotal,
            'notes' => self::textValue($body['notes'] ?? '', 2500) ?: null,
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
        $data = self::normalizePublicPayload($body);
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT id, owner_user_id, owner_name FROM CustomerFormLinks WHERE public_token=? AND is_active=1 LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([$token]);
            $link = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$link) throw new CustomerRequestException('Tautan formulir sudah tidak aktif.', 404);
            $this->assertRateLimit((int)$link['id'], $fingerprint);

            $requestNumber = 'FP-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $insert = $this->pdo->prepare(
                'INSERT INTO CustomerRequests
                 (request_number, form_link_id, owner_user_id, owner_name, customer_name, customer_phone, customer_address,
                  location_lat, location_lng, location_accuracy_m, location_maps_url, delivery_method, material_type,
                  bahan_dari, motif_type, ukuran_items, qty_total, notes, status, client_fingerprint)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'SUBMITTED\',?)'
            );
            $insert->execute([
                $requestNumber, (int)$link['id'], (int)$link['owner_user_id'], $link['owner_name'],
                $data['customer_name'], $data['customer_phone'], $data['customer_address'],
                $data['location_lat'], $data['location_lng'], $data['location_accuracy_m'], $data['location_maps_url'],
                $data['delivery_method'], $data['material_type'], $data['bahan_dari'], $data['motif_type'],
                $data['ukuran_items'], $data['qty_total'], $data['notes'], $fingerprint,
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
