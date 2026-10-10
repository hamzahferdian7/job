<?php

namespace App\Http;

use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * Caption bisnis: kunci idempotensi memastikan retry jaringan atau klik ganda
 * tidak menjalankan mutasi Nota yang sama lebih dari sekali.
 */
final class MutationIdempotencyStore
{
    private bool $schemaReady = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Caption skema: respons sukses disimpan singkat agar retry menerima hasil identik. */
    public function ensureSchema(): void
    {
        if ($this->schemaReady) return;
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS MutationIdempotency (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    idempotency_key VARCHAR(128) NOT NULL,
    scope VARCHAR(190) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    status ENUM('processing','completed') NOT NULL DEFAULT 'processing',
    lock_token CHAR(32) NOT NULL,
    http_status SMALLINT UNSIGNED NULL,
    response_body LONGTEXT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_mutation_idempotency (scope, idempotency_key),
    KEY idx_mutation_idempotency_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $this->schemaReady = true;
    }

    /** Caption claim: hasil completed diputar ulang; request aktif ditolak agar tidak paralel. */
    public function begin(string $scope, string $key, string $requestBody): array
    {
        $key = trim($key);
        if ($key === '') return ['enabled' => false];
        if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $key)) {
            throw new InvalidArgumentException('Idempotency-Key tidak valid');
        }
        $scope = substr(trim($scope), 0, 190);
        if ($scope === '') throw new InvalidArgumentException('Scope idempotensi kosong');

        $this->ensureSchema();
        // Caption perawatan: sampel kecil membersihkan replay kedaluwarsa tanpa
        // menambah query DELETE pada setiap klik operator.
        if (random_int(1, 100) === 1) {
            $this->pdo->exec('DELETE FROM MutationIdempotency WHERE expires_at < NOW() LIMIT 500');
        }
        $hash = hash('sha256', $requestBody);
        $lockToken = bin2hex(random_bytes(16));
        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare(<<<'SQL'
INSERT IGNORE INTO MutationIdempotency
    (idempotency_key, scope, request_hash, status, lock_token, expires_at)
VALUES (?, ?, ?, 'processing', ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))
SQL);
            $insert->execute([$key, $scope, $hash, $lockToken]);
            if ($insert->rowCount() === 1) {
                $id = (int)$this->pdo->lastInsertId();
                $this->pdo->commit();
                return ['enabled' => true, 'owner' => true, 'id' => $id, 'lock_token' => $lockToken];
            }

            $select = $this->pdo->prepare('SELECT * FROM MutationIdempotency WHERE scope=? AND idempotency_key=? LIMIT 1 FOR UPDATE');
            $select->execute([$scope, $key]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new InvalidArgumentException('Kunci idempotensi tidak dapat dibaca');
            if (!hash_equals((string)$row['request_hash'], $hash)) {
                throw new InvalidArgumentException('Idempotency-Key dipakai untuk isi request berbeda');
            }
            if (($row['status'] ?? '') === 'completed') {
                $this->pdo->commit();
                return [
                    'enabled' => true,
                    'owner' => false,
                    'completed' => true,
                    'http_status' => (int)($row['http_status'] ?? 200),
                    'response_body' => (string)($row['response_body'] ?? '{}'),
                ];
            }

            $updatedAt = strtotime((string)($row['updated_at'] ?? '')) ?: 0;
            if ($updatedAt >= time() - 120) {
                $this->pdo->commit();
                return ['enabled' => true, 'owner' => false, 'processing' => true];
            }

            // Caption recovery: lease lebih dari dua menit dianggap worker lama terputus.
            $takeover = $this->pdo->prepare(<<<'SQL'
UPDATE MutationIdempotency
SET lock_token=?, status='processing', http_status=NULL, response_body=NULL,
    expires_at=DATE_ADD(NOW(), INTERVAL 24 HOUR), updated_at=NOW()
WHERE id=?
SQL);
            $takeover->execute([$lockToken, (int)$row['id']]);
            $this->pdo->commit();
            return ['enabled' => true, 'owner' => true, 'id' => (int)$row['id'], 'lock_token' => $lockToken];
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Caption sukses: replay hanya tersedia sesudah mutasi dan respons tersimpan lengkap. */
    public function complete(array $claim, int $httpStatus, string $responseBody): void
    {
        if (empty($claim['enabled']) || empty($claim['owner'])) return;
        $stmt = $this->pdo->prepare(<<<'SQL'
UPDATE MutationIdempotency
SET status='completed', http_status=?, response_body=?, expires_at=DATE_ADD(NOW(), INTERVAL 24 HOUR), updated_at=NOW()
WHERE id=? AND lock_token=?
SQL);
        $stmt->execute([$httpStatus, $responseBody, (int)$claim['id'], (string)$claim['lock_token']]);
        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException('Claim idempotensi berubah sebelum respons disimpan');
        }
    }

    /** Caption gagal: claim dibuang agar operator boleh mencoba lagi setelah error nyata. */
    public function release(array $claim): void
    {
        if (empty($claim['enabled']) || empty($claim['owner'])) return;
        $stmt = $this->pdo->prepare('DELETE FROM MutationIdempotency WHERE id=? AND lock_token=? AND status=\'processing\'');
        $stmt->execute([(int)$claim['id'], (string)$claim['lock_token']]);
    }
}
