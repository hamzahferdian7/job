<?php

namespace App\Design;

use PDO;

/** Caption data desain: satu repository menyimpan notifikasi, jejak kirim pelanggan, dan retry otomatisasi. */
final class DesignWorkflowRepository
{
    private const SCHEMA_SETTING_KEY = 'design_workflow_schema_version';
    private const SCHEMA_VERSION = '1';
    private bool $schemaReady = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Caption migrasi: penambahan skema bersifat idempoten dan tidak mengubah data desain lama. */
    public function ensureSchema(): void
    {
        if ($this->schemaReady) return;

        /** Caption performa migrasi: polling popup cukup membaca versi dan tidak menjalankan SHOW/DDL setiap menit. */
        $version = $this->pdo->prepare('SELECT value FROM Settings WHERE `key`=? LIMIT 1');
        $version->execute([self::SCHEMA_SETTING_KEY]);
        if ((string)($version->fetchColumn() ?: '') === self::SCHEMA_VERSION) {
            $this->schemaReady = true;
            return;
        }
        $lock = $this->pdo->query("SELECT GET_LOCK('dashboard-bcm-design-workflow-schema', 10)");
        if ((int)$lock->fetchColumn() !== 1) {
            throw new DesignWorkflowException('Migrasi alur desain sedang dipakai proses lain.', 503);
        }

        try {
            $version->execute([self::SCHEMA_SETTING_KEY]);
            if ((string)($version->fetchColumn() ?: '') === self::SCHEMA_VERSION) {
                $this->schemaReady = true;
                return;
            }

            $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS DesignSubmissionNotices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    submission_id INT NOT NULL,
    job_order_id INT NOT NULL,
    sales_name VARCHAR(120) NULL,
    job_status VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_design_notice_submission (submission_id),
    KEY idx_design_notice_scope (sales_name, created_at),
    KEY idx_design_notice_job (job_order_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS DesignSubmissionNoticeReads (
    notice_id BIGINT UNSIGNED NOT NULL,
    dashboard_user_id INT NOT NULL,
    read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notice_id, dashboard_user_id),
    KEY idx_design_notice_read_user (dashboard_user_id, read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
            $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS DesignAutomationAttempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_key VARCHAR(190) NOT NULL,
    workflow VARCHAR(48) NOT NULL,
    job_order_id INT NOT NULL,
    submission_id INT NULL,
    external_id VARCHAR(190) NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'PENDING',
    attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
    payload_json JSON NULL,
    last_error VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_design_automation_event (event_key),
    KEY idx_design_automation_retry (workflow, status, updated_at),
    KEY idx_design_automation_job (job_order_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

            $columns = array_column(
                $this->pdo->query('SHOW COLUMNS FROM DesignSubmissions')->fetchAll(PDO::FETCH_ASSOC),
                null,
                'Field'
            );
            $additions = [
                'customer_delivery_state' => "VARCHAR(24) NULL AFTER wa_sent",
                'customer_delivered_at' => 'DATETIME NULL AFTER customer_delivery_state',
                'customer_delivery_session' => 'VARCHAR(80) NULL AFTER customer_delivered_at',
                'approved_at' => 'DATETIME NULL AFTER customer_delivery_session',
                'approval_external_id' => 'VARCHAR(190) NULL AFTER approved_at',
            ];
            foreach ($additions as $column => $definition) {
                if (!isset($columns[$column])) {
                    $this->pdo->exec("ALTER TABLE DesignSubmissions ADD COLUMN `{$column}` {$definition}");
                }
            }

            $indexes = array_values(array_unique(array_column(
                $this->pdo->query('SHOW INDEX FROM DesignSubmissions')->fetchAll(PDO::FETCH_ASSOC),
                'Key_name'
            )));
            if (!in_array('idx_design_submission_customer_delivery', $indexes, true)) {
                $this->pdo->exec(
                    'CREATE INDEX idx_design_submission_customer_delivery '
                    . 'ON DesignSubmissions (job_order_id, customer_delivery_state, customer_delivered_at)'
                );
            }
            $saveVersion = $this->pdo->prepare(<<<'SQL'
INSERT INTO Settings (`key`, value, createdAt, updatedAt)
VALUES (?, ?, NOW(), NOW())
ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()
SQL);
            $saveVersion->execute([self::SCHEMA_SETTING_KEY, self::SCHEMA_VERSION]);
            $this->schemaReady = true;
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('dashboard-bcm-design-workflow-schema')");
        }
    }

    /** Caption popup: notifikasi hanya dibuat untuk desain nyata pada dua tahap yang diminta pemilik. */
    public function createSubmissionNotice(
        int $submissionId,
        int $jobId,
        string $salesName,
        string $jobStatus
    ): int {
        $this->ensureSchema();
        if (!in_array($jobStatus, ['PROSES_DESAIN', 'REVIEW_DESAIN'], true)) return 0;
        $stmt = $this->pdo->prepare(<<<'SQL'
INSERT IGNORE INTO DesignSubmissionNotices
    (submission_id, job_order_id, sales_name, job_status, created_at)
VALUES (?, ?, NULLIF(?, ''), ?, NOW())
SQL);
        $stmt->execute([$submissionId, $jobId, trim($salesName), $jobStatus]);
        if ($stmt->rowCount() > 0) return (int)$this->pdo->lastInsertId();

        $lookup = $this->pdo->prepare('SELECT id FROM DesignSubmissionNotices WHERE submission_id=? LIMIT 1');
        $lookup->execute([$submissionId]);
        return (int)($lookup->fetchColumn() ?: 0);
    }

    /** Caption antrean popup: admin melihat semua, sedangkan sales hanya menerima desain pada Nota miliknya. */
    public function unreadNotices(int $userId, bool $isAdmin, array $salesNames, int $limit = 20): array
    {
        $this->ensureSchema();
        $limit = max(1, min(50, $limit));
        $params = [$userId];
        $scopeSql = '';
        if (!$isAdmin) {
            $names = array_values(array_unique(array_filter(array_map(
                static fn($name): string => mb_strtolower(trim((string)$name)),
                $salesNames
            ))));
            if (!$names) return [];
            $scopeSql = ' AND LOWER(TRIM(COALESCE(n.sales_name,\'\'))) IN ('
                . implode(',', array_fill(0, count($names), '?')) . ')';
            array_push($params, ...$names);
        }

        $stmt = $this->pdo->prepare(<<<SQL
SELECT n.id AS notice_id, n.submission_id, n.job_order_id, n.job_status, n.created_at,
       n.sales_name, ds.revision_num, ds.jpg_path, ds.jpg_clean_path, ds.jpg_render_meta,
       ds.notes, ds.submitted_at, j.order_number, j.customer_name, j.status AS current_status,
       COALESCE(NULLIF(du.name, ''), CASE WHEN ds.designer_id=0 THEN 'Shop Master' ELSE 'Desainer' END) AS designer_name
FROM DesignSubmissionNotices n
INNER JOIN DesignSubmissions ds ON ds.id=n.submission_id
INNER JOIN JobDetails j ON j.id=n.job_order_id
LEFT JOIN DesignerUsers du ON du.id=ds.designer_id
LEFT JOIN DesignSubmissionNoticeReads nr
       ON nr.notice_id=n.id AND nr.dashboard_user_id=?
WHERE nr.notice_id IS NULL
  {$scopeSql}
ORDER BY n.created_at ASC, n.id ASC
LIMIT {$limit}
SQL);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Caption baca popup: scope diperiksa lagi agar ID notifikasi tidak dapat diakui oleh sales lain. */
    public function acknowledgeNotice(int $noticeId, int $userId, bool $isAdmin, array $salesNames): bool
    {
        $this->ensureSchema();
        $params = [$noticeId];
        $scopeSql = '';
        if (!$isAdmin) {
            $names = array_values(array_unique(array_filter(array_map(
                static fn($name): string => mb_strtolower(trim((string)$name)),
                $salesNames
            ))));
            if (!$names) return false;
            $scopeSql = ' AND LOWER(TRIM(COALESCE(sales_name,\'\'))) IN ('
                . implode(',', array_fill(0, count($names), '?')) . ')';
            array_push($params, ...$names);
        }
        $visible = $this->pdo->prepare('SELECT id FROM DesignSubmissionNotices WHERE id=?' . $scopeSql . ' LIMIT 1');
        $visible->execute($params);
        if (!(int)$visible->fetchColumn()) return false;

        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO DesignSubmissionNoticeReads (notice_id, dashboard_user_id, read_at) VALUES (?, ?, NOW())'
        );
        $stmt->execute([$noticeId, $userId]);
        return true;
    }

    /** Caption kirim pelanggan: hanya respons langsung dari gateway yang menandai desain sebagai telah diterima pelanggan. */
    public function markCustomerDelivery(int $submissionId, string $state, ?string $sessionId = null): void
    {
        $this->ensureSchema();
        if (!in_array($state, ['SENT', 'MANUAL_PENDING'], true)) {
            throw new DesignWorkflowException('Status pengiriman desain ke pelanggan tidak valid.', 500);
        }
        $deliveredAt = $state === 'SENT' ? date('Y-m-d H:i:s') : null;
        $stmt = $this->pdo->prepare(<<<'SQL'
UPDATE DesignSubmissions
SET customer_delivery_state=?, customer_delivered_at=?, customer_delivery_session=?
WHERE id=?
SQL);
        $stmt->execute([$state, $deliveredAt, trim((string)$sessionId) ?: null, $submissionId]);
    }

    /** Caption desain sah: persetujuan hanya menunjuk revisi terakhir yang terbukti dikirim langsung ke pelanggan. */
    public function latestDeliveredSubmission(int $jobId): ?array
    {
        $this->ensureSchema();
        $stmt = $this->pdo->prepare(<<<'SQL'
SELECT * FROM DesignSubmissions
WHERE job_order_id=?
  AND customer_delivery_state='SENT'
  AND customer_delivered_at IS NOT NULL
  AND (notes IS NULL OR notes NOT LIKE 'REVISI:%')
ORDER BY customer_delivered_at DESC, id DESC
LIMIT 1
SQL);
        $stmt->execute([$jobId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Caption target persetujuan: job lunas tetap boleh disetujui karena tahap desain tidak bergantung pada sisa tagihan. */
    public function reviewTargets(string $phone): array
    {
        $phone = preg_replace('/\D+/', '', $phone) ?: '';
        if (!str_starts_with($phone, '62')) return [];
        $local = '0' . substr($phone, 2);
        $withoutCountry = substr($phone, 2);
        $stmt = $this->pdo->prepare(<<<'SQL'
SELECT id, order_number, customer_name, sales_name, status
FROM JobDetails
WHERE status='REVIEW_DESAIN'
  AND REGEXP_REPLACE(COALESCE(customer_phone,''), '[^0-9]', '') IN (?,?,?)
ORDER BY updatedAt DESC, id DESC
SQL);
        $stmt->execute([$phone, $local, $withoutCountry]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Caption outbox: intent otomatis dibuat dalam transaksi pembayaran agar kegagalan WA tidak menghilangkan jejak kerja. */
    public function queueAttempt(
        string $workflow,
        string $eventKey,
        int $jobId,
        ?int $submissionId = null,
        ?string $externalId = null,
        array $payload = []
    ): string {
        $this->ensureSchema();
        $encoded = $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
        $stmt = $this->pdo->prepare(<<<'SQL'
INSERT IGNORE INTO DesignAutomationAttempts
    (event_key, workflow, job_order_id, submission_id, external_id, status, payload_json, created_at, updated_at)
VALUES (?, ?, ?, ?, ?, 'PENDING', ?, NOW(), NOW())
SQL);
        $stmt->execute([$eventKey, $workflow, $jobId, $submissionId, $externalId, $encoded]);
        return $eventKey;
    }

    /** Caption retry: proses gagal boleh dicoba lagi, sedangkan proses sukses tidak pernah dikirim dua kali. */
    public function claimAttempt(string $eventKey): ?array
    {
        $this->ensureSchema();
        $stmt = $this->pdo->prepare(<<<'SQL'
UPDATE DesignAutomationAttempts
SET status='PROCESSING', attempt_count=attempt_count+1, last_error=NULL, updated_at=NOW()
WHERE event_key=?
  AND (status IN ('PENDING','FAILED') OR (status='PROCESSING' AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)))
SQL);
        $stmt->execute([$eventKey]);
        if ($stmt->rowCount() !== 1) return null;

        $lookup = $this->pdo->prepare('SELECT * FROM DesignAutomationAttempts WHERE event_key=? LIMIT 1');
        $lookup->execute([$eventKey]);
        return $lookup->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Caption hasil outbox: status akhir dan error terakhir tersedia untuk audit tanpa membuka log server. */
    public function finishAttempt(string $eventKey, bool $accepted, ?string $error = null): void
    {
        $this->ensureSchema();
        $stmt = $this->pdo->prepare(<<<'SQL'
UPDATE DesignAutomationAttempts
SET status=?, last_error=?, completed_at=IF(?, NOW(), NULL), updated_at=NOW()
WHERE event_key=?
SQL);
        $stmt->execute([
            $accepted ? 'ACCEPTED' : 'FAILED',
            $accepted ? null : mb_substr(trim((string)$error), 0, 1000),
            $accepted ? 1 : 0,
            $eventKey,
        ]);
    }

    /** Caption idempotensi webhook: hasil lama dikembalikan tanpa memanggil gateway WA lagi. */
    public function attempt(string $eventKey): ?array
    {
        $this->ensureSchema();
        $stmt = $this->pdo->prepare('SELECT * FROM DesignAutomationAttempts WHERE event_key=? LIMIT 1');
        $stmt->execute([$eventKey]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Caption retry rekonsiliasi: admin dapat membangunkan intent DP yang gagal tanpa menyentuh ledger pembayaran. */
    public function retryableAttemptKeys(string $workflow, int $limit = 100): array
    {
        $this->ensureSchema();
        $limit = max(1, min(500, $limit));
        $stmt = $this->pdo->prepare(<<<SQL
SELECT event_key
FROM DesignAutomationAttempts
WHERE workflow=?
  AND (status IN ('PENDING','FAILED') OR (status='PROCESSING' AND updated_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)))
ORDER BY updated_at ASC, id ASC
LIMIT {$limit}
SQL);
        $stmt->execute([$workflow]);
        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Caption audit persetujuan: submission dan message ID disimpan setelah status produksi berhasil diterima atau dibuffer. */
    public function markApproved(int $submissionId, ?string $externalId): void
    {
        $this->ensureSchema();
        $stmt = $this->pdo->prepare(<<<'SQL'
UPDATE DesignSubmissions
SET approved_at=NOW(), approval_external_id=?
WHERE id=?
SQL);
        $stmt->execute([trim((string)$externalId) ?: null, $submissionId]);
    }
}
