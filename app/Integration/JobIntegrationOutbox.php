<?php

namespace App\Integration;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Caption bisnis: outbox menyimpan permintaan sinkronisasi setelah transaksi
 * utama agar browser tidak menunggu Cashflow/Mitra dan perubahan tidak hilang.
 */
final class JobIntegrationOutbox
{
    private bool $schemaReady = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Caption skema: satu baris per job/tujuan menggabungkan klik berulang tanpa kehilangan revisi terbaru. */
    public function ensureSchema(): void
    {
        if ($this->schemaReady) return;

        /** Caption transaksi: tabel yang sudah ada cukup diverifikasi tanpa menjalankan DDL di tengah mutasi Nota. */
        $table = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=? LIMIT 1'
        );
        $table->execute(['JobIntegrationOutbox']);
        if ($table->fetchColumn()) {
            $this->schemaReady = true;
            return;
        }
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('Skema outbox belum tersedia sebelum transaksi bisnis dimulai');
        }

        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS JobIntegrationOutbox (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    job_id INT NOT NULL,
    destination VARCHAR(24) NOT NULL,
    enqueued_revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
    processed_revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
    replace_attachment TINYINT(1) NOT NULL DEFAULT 0,
    attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
    consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_at DATETIME NULL,
    locked_by VARCHAR(80) NULL,
    locked_revision BIGINT UNSIGNED NULL,
    last_error TEXT NULL,
    last_success_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_job_integration_destination (job_id, destination),
    KEY idx_job_integration_pending (available_at, locked_at, processed_revision, enqueued_revision),
    KEY idx_job_integration_job (job_id, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $this->schemaReady = true;
    }

    /**
     * Caption enqueue: revisi naik atomik; enqueue ketika worker sedang berjalan
     * tetap menyisakan revisi baru untuk putaran berikutnya.
     */
    public function enqueue(int $jobId, string $destination, bool $replaceAttachment = false): void
    {
        if ($jobId <= 0) throw new InvalidArgumentException('Job outbox tidak valid');
        if (!in_array($destination, ['mitra', 'cashflow', 'cashflow_delete'], true)) {
            throw new InvalidArgumentException('Tujuan outbox tidak dikenal');
        }
        $this->ensureSchema();

        $stmt = $this->pdo->prepare(<<<'SQL'
INSERT INTO JobIntegrationOutbox
    (job_id, destination, enqueued_revision, processed_revision, replace_attachment, available_at)
VALUES (?, ?, 1, 0, ?, NOW())
ON DUPLICATE KEY UPDATE
    enqueued_revision = enqueued_revision + 1,
    replace_attachment = GREATEST(replace_attachment, VALUES(replace_attachment)),
    available_at = LEAST(available_at, NOW()),
    updated_at = NOW()
SQL);
        $stmt->execute([$jobId, $destination, $replaceAttachment ? 1 : 0]);
    }

    /** Caption claim: transaksi pendek mencegah dua worker mengambil revisi yang sama. */
    public function claimNext(string $workerId): ?array
    {
        $this->ensureSchema();
        $workerId = substr(trim($workerId), 0, 80);
        if ($workerId === '') throw new InvalidArgumentException('Identitas worker kosong');

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->query(<<<'SQL'
SELECT *
FROM JobIntegrationOutbox
WHERE enqueued_revision > processed_revision
  AND available_at <= NOW()
  AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE))
ORDER BY available_at ASC, id ASC
LIMIT 1
FOR UPDATE
SQL);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $this->pdo->commit();
                return null;
            }

            $revision = (int)$row['enqueued_revision'];
            $update = $this->pdo->prepare(<<<'SQL'
UPDATE JobIntegrationOutbox
SET locked_at=NOW(), locked_by=?, locked_revision=?, attempt_count=attempt_count+1, updated_at=NOW()
WHERE id=?
SQL);
            $update->execute([$workerId, $revision, (int)$row['id']]);
            $this->pdo->commit();

            $row['locked_by'] = $workerId;
            $row['locked_revision'] = $revision;
            $row['attempt_count'] = (int)$row['attempt_count'] + 1;
            return $row;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Caption sukses: hanya revisi yang benar-benar diproses ditandai selesai. */
    public function complete(array $row): void
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
UPDATE JobIntegrationOutbox
SET processed_revision=GREATEST(processed_revision, ?),
    replace_attachment=IF(enqueued_revision=?, 0, replace_attachment),
    consecutive_failures=0,
    available_at=NOW(),
    locked_at=NULL,
    locked_by=NULL,
    locked_revision=NULL,
    last_error=NULL,
    last_success_at=NOW(),
    updated_at=NOW()
WHERE id=? AND locked_by=? AND locked_revision=?
SQL);
        $revision = (int)$row['locked_revision'];
        $stmt->execute([$revision, $revision, (int)$row['id'], (string)$row['locked_by'], $revision]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Lease outbox berubah sebelum ditandai selesai');
    }

    /** Caption retry: kegagalan integrasi diberi jeda bertingkat tanpa membuang revisi. */
    public function fail(array $row, Throwable $error): void
    {
        $failures = max(1, (int)($row['consecutive_failures'] ?? 0) + 1);
        $delaySeconds = min(300, 2 ** min(8, $failures));
        $message = mb_substr(trim($error->getMessage()) ?: get_class($error), 0, 2000);
        $stmt = $this->pdo->prepare(<<<'SQL'
UPDATE JobIntegrationOutbox
SET consecutive_failures=consecutive_failures+1,
    available_at=DATE_ADD(NOW(), INTERVAL ? SECOND),
    locked_at=NULL,
    locked_by=NULL,
    locked_revision=NULL,
    last_error=?,
    updated_at=NOW()
WHERE id=? AND locked_by=? AND locked_revision=?
SQL);
        $stmt->execute([
            $delaySeconds,
            $message,
            (int)$row['id'],
            (string)$row['locked_by'],
            (int)$row['locked_revision'],
        ]);
    }

    /** Caption health: angka antrean dipakai troubleshooting tanpa membuka isi pelanggan. */
    public function health(): array
    {
        $this->ensureSchema();
        $row = $this->pdo->query(<<<'SQL'
SELECT
    SUM(enqueued_revision > processed_revision) AS pending,
    SUM(locked_at IS NOT NULL) AS locked,
    SUM(consecutive_failures > 0 AND enqueued_revision > processed_revision) AS retrying,
    MAX(consecutive_failures) AS max_failures,
    MIN(CASE WHEN enqueued_revision > processed_revision THEN created_at END) AS oldest_pending_at
FROM JobIntegrationOutbox
SQL)->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'pending' => (int)($row['pending'] ?? 0),
            'locked' => (int)($row['locked'] ?? 0),
            'retrying' => (int)($row['retrying'] ?? 0),
            'max_failures' => (int)($row['max_failures'] ?? 0),
            'oldest_pending_at' => $row['oldest_pending_at'] ?? null,
        ];
    }
}
