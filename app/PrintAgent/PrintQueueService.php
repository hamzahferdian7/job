<?php
declare(strict_types=1);

/**
 * Layanan antrean BCM Print Agent.
 *
 * Caption bisnis: dokumen dari pengguna yang memang berhak mencetak disimpan
 * sebagai snapshot, diambil satu kali oleh komputer printer, lalu seluruh
 * perubahan status dicatat agar proses cetak mudah diaudit dan ditelusuri.
 */
final class PrintQueueService
{
    public const DOCUMENT_TYPES = ['nota', 'quotation', 'gambar_teknik', 'checklist_qc', 'surat_jalan'];
    public const AGENT_STATUSES = ['CLAIMED', 'PRINTING', 'COMPLETED', 'FAILED'];
    /** Caption versi rilis: satu sumber kebenaran ini dipakai API dan Dashboard untuk menawarkan pembaruan yang memang lebih baru. */
    public const LATEST_AGENT_VERSION = '1.3.2';

    public function __construct(private PDO $pdo)
    {
    }

    /** Caption skema: tabel baru berada di Dashboard_BCM sehingga ikut kontrak backup database yang sudah ada. */
    public function ensureSchema(): void
    {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS PrintAgents (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                agent_key VARCHAR(80) NOT NULL,
                display_name VARCHAR(160) NOT NULL,
                token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                computer_name VARCHAR(160) NULL,
                app_version VARCHAR(40) NULL,
                watchdog_version VARCHAR(40) NULL,
                watchdog_seen_at DATETIME NULL,
                default_printer VARCHAR(255) NULL,
                printers_json LONGTEXT NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'OFFLINE',
                last_error VARCHAR(1000) NULL,
                last_seen_at DATETIME NULL,
                pending_command VARCHAR(16) NULL,
                command_requested_at DATETIME NULL,
                command_requested_by VARCHAR(255) NULL,
                command_ack_at DATETIME NULL,
                command_result VARCHAR(1000) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_print_agent_key (agent_key),
                KEY idx_print_agent_seen (last_seen_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        // Caption migrasi kontrol jarak jauh: instalasi lama mendapat status watchdog dan satu slot perintah admin tanpa mengubah token agent.
        $agentMigrations = [
            'watchdog_version' => 'ALTER TABLE PrintAgents ADD COLUMN watchdog_version VARCHAR(40) NULL AFTER app_version',
            'watchdog_seen_at' => 'ALTER TABLE PrintAgents ADD COLUMN watchdog_seen_at DATETIME NULL AFTER watchdog_version',
            'pending_command' => 'ALTER TABLE PrintAgents ADD COLUMN pending_command VARCHAR(16) NULL AFTER last_seen_at',
            'command_requested_at' => 'ALTER TABLE PrintAgents ADD COLUMN command_requested_at DATETIME NULL AFTER pending_command',
            'command_requested_by' => 'ALTER TABLE PrintAgents ADD COLUMN command_requested_by VARCHAR(255) NULL AFTER command_requested_at',
            'command_ack_at' => 'ALTER TABLE PrintAgents ADD COLUMN command_ack_at DATETIME NULL AFTER command_requested_by',
            'command_result' => 'ALTER TABLE PrintAgents ADD COLUMN command_result VARCHAR(1000) NULL AFTER command_ack_at',
        ];
        foreach ($agentMigrations as $column => $sql) {
            $stmt = $this->pdo->prepare("SHOW COLUMNS FROM PrintAgents LIKE ?");
            $stmt->execute([$column]);
            if (!$stmt->fetch(PDO::FETCH_ASSOC)) $this->pdo->exec($sql);
        }
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS PrintQueue (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                public_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                source_kind VARCHAR(20) NOT NULL DEFAULT 'JOB',
                source_id INT UNSIGNED NULL,
                job_id INT UNSIGNED NULL,
                document_type VARCHAR(32) NOT NULL,
                document_title VARCHAR(255) NOT NULL,
                document_html MEDIUMTEXT NOT NULL,
                document_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                copies TINYINT UNSIGNED NOT NULL DEFAULT 1,
                requested_printer VARCHAR(255) NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'QUEUED',
                requested_by_id INT UNSIGNED NULL,
                requested_by_name VARCHAR(255) NOT NULL,
                request_device_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
                wake_requested_at DATETIME NULL,
                agent_id INT UNSIGNED NULL,
                agent_job_ref VARCHAR(120) NULL,
                attempt_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                queued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                claimed_at DATETIME NULL,
                lease_until DATETIME NULL,
                started_at DATETIME NULL,
                completed_at DATETIME NULL,
                dismissed_at DATETIME NULL,
                dismissed_by VARCHAR(255) NULL,
                physical_confirmed_at DATETIME NULL,
                physical_confirmed_by VARCHAR(255) NULL,
                canceled_at DATETIME NULL,
                last_error VARCHAR(1500) NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_print_queue_public (public_id),
                KEY idx_print_queue_claim (status, queued_at),
                KEY idx_print_queue_job (job_id, queued_at),
                KEY idx_print_queue_agent (agent_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        // Caption migrasi kompatibel: instalasi lama menerima metadata perangkat
        // dan penutupan kartu tanpa mengubah maupun menghapus histori antrean.
        $queueMigrations = [
            'lease_until' => 'ALTER TABLE PrintQueue ADD COLUMN lease_until DATETIME NULL AFTER claimed_at',
            'request_device_id' => 'ALTER TABLE PrintQueue ADD COLUMN request_device_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER requested_by_name',
            'wake_requested_at' => 'ALTER TABLE PrintQueue ADD COLUMN wake_requested_at DATETIME NULL AFTER request_device_id',
            'dismissed_at' => 'ALTER TABLE PrintQueue ADD COLUMN dismissed_at DATETIME NULL AFTER completed_at',
            'dismissed_by' => 'ALTER TABLE PrintQueue ADD COLUMN dismissed_by VARCHAR(255) NULL AFTER dismissed_at',
        ];
        foreach ($queueMigrations as $column => $sql) {
            $stmt = $this->pdo->prepare("SHOW COLUMNS FROM PrintQueue LIKE ?");
            $stmt->execute([$column]);
            if (!$stmt->fetch(PDO::FETCH_ASSOC)) $this->pdo->exec($sql);
        }
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS PrintQueueEvents (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                print_queue_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(32) NOT NULL,
                actor_type VARCHAR(24) NOT NULL,
                actor_name VARCHAR(255) NOT NULL,
                message VARCHAR(1500) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_print_event_queue (print_queue_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    /** Caption izin: permissions array maupun JSON dipahami seragam oleh API dan tes kontrak. */
    public static function permissions(array $jwt): array
    {
        $permissions = $jwt['permissions'] ?? [];
        if (is_string($permissions)) $permissions = json_decode($permissions, true) ?: [$permissions];
        return is_array($permissions) ? array_values(array_filter(array_map('strval', $permissions))) : [];
    }

    /** Caption identitas: nama audit tidak boleh kosong walau akun lama hanya memiliki username. */
    public static function actorName(array $jwt): string
    {
        return trim((string)($jwt['name'] ?? $jwt['username'] ?? 'Pengguna Dashboard')) ?: 'Pengguna Dashboard';
    }

    /**
     * Caption otorisasi server: aturan tombol frontend diulang di server agar
     * pengguna tidak dapat mencetak dokumen di luar role lewat request manual.
     */
    public static function canPrintJob(array $jwt, array $job, string $documentType): bool
    {
        $permissions = self::permissions($jwt);
        $status = strtoupper(trim((string)($job['status'] ?? '')));
        $actor = self::actorName($jwt);
        $sales = trim((string)($job['sales_name'] ?? ''));
        if (in_array('job_admin', $permissions, true)) return in_array($documentType, self::DOCUMENT_TYPES, true);
        if ($status === 'SIAP_JEMPUT' && $documentType === 'surat_jalan') return true;
        if (in_array('job_finance', $permissions, true) && $sales !== '' && strcasecmp($actor, $sales) === 0) {
            return $documentType === 'nota';
        }
        if (in_array('job_produksi', $permissions, true)) {
            return $documentType === 'gambar_teknik'
                && in_array($status, ['SVG_TO_DXF', 'ANTRI_CUTTING', 'PROSES_CUTTING'], true);
        }
        if (in_array('job_finishing', $permissions, true)) {
            $canPrintChecklist = $documentType === 'checklist_qc'
                && in_array($status, ['FINISHING', 'QC', 'SIAP_JEMPUT', 'SELESAI'], true);
            // Caption izin Nota: finishing baru menerima dokumen harga ketika job sudah Selesai.
            return $canPrintChecklist || ($documentType === 'nota' && $status === 'SELESAI');
        }
        return false;
    }

    /** Caption otorisasi quotation: admin atau sales pemilik yang boleh mengirim snapshot penawaran ke printer. */
    public static function canPrintQuotation(array $jwt, array $quotation): bool
    {
        $permissions = self::permissions($jwt);
        if (in_array('job_admin', $permissions, true)) return true;
        if (!in_array('job_finance', $permissions, true)) return false;
        $actor = self::actorName($jwt);
        $owner = trim((string)($quotation['assist_for_sales'] ?? $quotation['sales_name'] ?? ''));
        return $owner !== '' && strcasecmp($actor, $owner) === 0;
    }

    /**
     * Caption keamanan dokumen: agent hanya menerima HTML pasif. Script, form,
     * frame, handler event, dan URL javascript dibuang sebelum snapshot disimpan.
     */
    public static function sanitizeDocumentHtml(string $html): string
    {
        $html = trim($html);
        $length = strlen($html);
        if ($length < 80) throw new InvalidArgumentException('Dokumen cetak kosong atau terlalu pendek.');
        if ($length > 4 * 1024 * 1024) throw new InvalidArgumentException('Dokumen cetak maksimal 4 MB.');
        $html = preg_replace('~<(script|iframe|object|embed|form|input|button|textarea|select)\b[^>]*>.*?</\1\s*>~is', '', $html) ?? '';
        $html = preg_replace('~<(script|iframe|object|embed|form|input|button|textarea|select)\b[^>]*/?>~is', '', $html) ?? '';
        $html = preg_replace('~\s+on[a-z0-9_-]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~is', '', $html) ?? '';
        $html = preg_replace('~javascript\s*:~i', '', $html) ?? '';
        $html = preg_replace('~data\s*:\s*text/html~i', '', $html) ?? '';
        if (!preg_match('~<html\b~i', $html)) {
            $html = '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>';
        }
        return $html;
    }

    /** Caption enqueue: snapshot dan checksum menjamin agent mencetak isi yang sama dengan preview pengguna. */
    public function enqueue(array $input, array $jwt): array
    {
        $documentType = strtolower(trim((string)($input['document_type'] ?? '')));
        if (!in_array($documentType, self::DOCUMENT_TYPES, true)) throw new InvalidArgumentException('Jenis dokumen cetak tidak valid.');
        $sourceKind = strtoupper(trim((string)($input['source_kind'] ?? ($documentType === 'quotation' ? 'QUOTATION' : 'JOB'))));
        $sourceId = max(0, (int)($input['source_id'] ?? $input['job_id'] ?? 0));
        if ($sourceId < 1) throw new InvalidArgumentException('Sumber dokumen cetak wajib ada.');

        $jobId = null;
        if ($sourceKind === 'JOB') {
            $stmt = $this->pdo->prepare('SELECT id, order_number, customer_name, sales_name, status, ukuran_items FROM JobDetails WHERE id=? AND status != \'DELETE\' LIMIT 1');
            $stmt->execute([$sourceId]);
            $source = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$source) throw new RuntimeException('Job tidak ditemukan.', 404);
            if (!self::canPrintJob($jwt, $source, $documentType)) throw new RuntimeException('Akses cetak ditolak untuk role atau status job ini.', 403);
            $missingPrices = \App\Order\NotaPriceGuard::missingPriceRows($source['ukuran_items'] ?? '[]');
            if ($missingPrices) throw new RuntimeException('Lengkapi harga baris ' . implode(', ', $missingPrices) . ' sebelum mencetak dokumen.', 422);
            $jobId = $sourceId;
            $fallbackTitle = trim((string)($source['order_number'] ?? 'Job #' . $sourceId));
        } elseif ($sourceKind === 'QUOTATION' && $documentType === 'quotation') {
            $stmt = $this->pdo->prepare('SELECT id, quote_number, customer_name, sales_name, assist_for_sales FROM SalesQuotations WHERE id=? LIMIT 1');
            $stmt->execute([$sourceId]);
            $source = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$source) throw new RuntimeException('Quotation tidak ditemukan.', 404);
            if (!self::canPrintQuotation($jwt, $source)) throw new RuntimeException('Akses cetak quotation ditolak.', 403);
            $fallbackTitle = trim((string)($source['quote_number'] ?? 'Quotation #' . $sourceId));
        } else {
            throw new InvalidArgumentException('Sumber dokumen cetak tidak sesuai jenis dokumen.');
        }

        $html = self::sanitizeDocumentHtml((string)($input['document_html'] ?? ''));
        $title = trim((string)($input['document_title'] ?? $fallbackTitle));
        $title = mb_substr($title !== '' ? $title : $fallbackTitle, 0, 255);
        $copies = max(1, min(10, (int)($input['copies'] ?? 1)));
        $printer = mb_substr(trim((string)($input['printer_name'] ?? '')), 0, 255);
        $requestDeviceId = strtolower(trim((string)($input['request_device_id'] ?? '')));
        if (!preg_match('/^[a-f0-9]{32}$/', $requestDeviceId)) $requestDeviceId = null;
        $publicId = bin2hex(random_bytes(16));
        $actor = self::actorName($jwt);
        // Caption permintaan bantuan: hanya cetakan non-admin yang dibuat saat seluruh agent offline memanggil perhatian admin.
        $wakeRequestedAt = !in_array('job_admin', self::permissions($jwt), true) && !$this->hasOnlineAgent()
            ? date('Y-m-d H:i:s')
            : null;

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO PrintQueue
                 (public_id, source_kind, source_id, job_id, document_type, document_title, document_html,
                  document_sha256, copies, requested_printer, status, requested_by_id, requested_by_name, request_device_id, wake_requested_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,\'QUEUED\',?,?,?,?)'
            );
            $stmt->execute([
                $publicId, $sourceKind, $sourceId, $jobId, $documentType, $title, $html,
                hash('sha256', $html), $copies, $printer !== '' ? $printer : null,
                max(0, (int)($jwt['id'] ?? 0)) ?: null, $actor, $requestDeviceId, $wakeRequestedAt,
            ]);
            $id = (int)$this->pdo->lastInsertId();
            $this->recordEvent($id, 'QUEUED', 'USER', $actor, 'Dokumen masuk antrean printer.');
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
        return $this->findPublic($publicId) ?? throw new RuntimeException('Antrean gagal dibaca kembali.', 500);
    }

    /** Caption dashboard: isi HTML tidak pernah dikirim kembali ke daftar agar respons tetap ringan dan privat. */
    public function listQueue(int $limit = 80): array
    {
        $this->expireStaleJobs();
        $limit = max(1, min(200, $limit));
        $rows = $this->pdo->query(
            "SELECT q.id, q.public_id, q.source_kind, q.source_id, q.job_id, q.document_type,
                    q.document_title, q.document_sha256, q.copies, q.requested_printer, q.status,
                    q.requested_by_id, q.requested_by_name, q.request_device_id, q.wake_requested_at, q.agent_job_ref, q.attempt_count,
                    q.queued_at, q.claimed_at, q.lease_until, q.started_at, q.completed_at,
                    q.dismissed_at, q.dismissed_by, q.physical_confirmed_at, q.physical_confirmed_by, q.canceled_at,
                    q.last_error, q.updated_at, a.display_name AS agent_name,
                    a.computer_name, a.default_printer AS agent_default_printer
             FROM PrintQueue q LEFT JOIN PrintAgents a ON a.id=q.agent_id
             ORDER BY q.id DESC LIMIT {$limit}"
        )->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'normalizeQueueRow'], $rows);
    }

    /** Caption perangkat: lima absen satu-detik yang terlewat mengubah status menjadi offline tanpa menghapus konfigurasi agent. */
    public function listAgents(): array
    {
        $rows = $this->pdo->query(
            "SELECT id, agent_key, display_name, computer_name, app_version, watchdog_version, watchdog_seen_at,
                    default_printer, printers_json, status, last_error, last_seen_at,
                    pending_command, command_requested_at, command_requested_by, command_ack_at, command_result,
                    created_at, updated_at,
                    CASE WHEN last_seen_at IS NOT NULL AND last_seen_at >= DATE_SUB(NOW(), INTERVAL 5 SECOND)
                         THEN 1 ELSE 0 END AS online,
                    CASE WHEN watchdog_seen_at IS NOT NULL AND watchdog_seen_at >= DATE_SUB(NOW(), INTERVAL 45 SECOND)
                         THEN 1 ELSE 0 END AS watchdog_online
             FROM PrintAgents ORDER BY display_name, id"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['online'] = (bool)$row['online'];
            $row['watchdog_online'] = (bool)$row['watchdog_online'];
            $currentVersion = trim((string)($row['app_version'] ?? ''));
            $row['latest_version'] = self::LATEST_AGENT_VERSION;
            $row['update_available'] = $currentVersion !== ''
                && version_compare($currentVersion, self::LATEST_AGENT_VERSION, '<');
            $decoded = json_decode((string)($row['printers_json'] ?? '[]'), true);
            $row['printers'] = is_array($decoded) ? array_values(array_filter(array_map('strval', $decoded))) : [];
            unset($row['printers_json']);
            if (!$row['online']) $row['status'] = 'OFFLINE';
        }
        unset($row);
        return $rows;
    }

    /** Caption provisioning: hash token disimpan di database; token asli hanya masuk file secret paket Property. */
    public function provisionAgent(string $agentKey, string $displayName, string $token): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{3,80}$/', $agentKey)) throw new InvalidArgumentException('Agent key tidak valid.');
        if (strlen($token) < 32) throw new InvalidArgumentException('Token agent terlalu pendek.');
        $stmt = $this->pdo->prepare(
            "INSERT INTO PrintAgents (agent_key, display_name, token_hash, status)
             VALUES (?,?,?,'OFFLINE')
             ON DUPLICATE KEY UPDATE display_name=VALUES(display_name), token_hash=VALUES(token_hash), updated_at=NOW()"
        );
        $stmt->execute([$agentKey, mb_substr(trim($displayName), 0, 160), hash('sha256', $token)]);
        $stmt = $this->pdo->prepare('SELECT id, agent_key, display_name FROM PrintAgents WHERE agent_key=? LIMIT 1');
        $stmt->execute([$agentKey]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** Caption autentikasi mesin: perbandingan hash konstan mencegah token mentah tersimpan atau bocor lewat respons. */
    public function authenticateAgent(string $agentKey, string $token): array
    {
        if ($agentKey === '' || $token === '') throw new RuntimeException('Token Print Agent tidak ada.', 401);
        $stmt = $this->pdo->prepare('SELECT * FROM PrintAgents WHERE agent_key=? LIMIT 1');
        $stmt->execute([$agentKey]);
        $agent = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$agent || !hash_equals((string)$agent['token_hash'], hash('sha256', $token))) {
            throw new RuntimeException('Token Print Agent tidak valid.', 401);
        }
        return $agent;
    }

    /** Caption heartbeat: daftar printer berasal dari Windows dan dibatasi agar driver rusak tidak membebani database. */
    public function heartbeat(int $agentId, array $input): array
    {
        $printers = $input['printers'] ?? [];
        if (!is_array($printers)) $printers = [];
        $printers = array_slice(array_values(array_unique(array_filter(array_map(
            static fn($value): string => mb_substr(trim((string)$value), 0, 255),
            $printers
        )))), 0, 100);
        $status = strtoupper(trim((string)($input['status'] ?? 'IDLE')));
        if (!in_array($status, ['IDLE', 'BUSY', 'ERROR'], true)) $status = 'IDLE';
        $stmt = $this->pdo->prepare(
            'UPDATE PrintAgents SET computer_name=?, app_version=?, default_printer=?, printers_json=?,
             status=?, last_error=?, last_seen_at=NOW(), updated_at=NOW() WHERE id=?'
        );
        $stmt->execute([
            mb_substr(trim((string)($input['computer_name'] ?? '')), 0, 160) ?: null,
            mb_substr(trim((string)($input['app_version'] ?? '')), 0, 40) ?: null,
            mb_substr(trim((string)($input['default_printer'] ?? '')), 0, 255) ?: null,
            json_encode($printers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $status,
            mb_substr(trim((string)($input['last_error'] ?? '')), 0, 1000) ?: null,
            $agentId,
        ]);
        $activePublicId = trim((string)($input['active_job_id'] ?? ''));
        if (preg_match('/^[a-f0-9]{32}$/', $activePublicId)) {
            // Caption lease aktif: heartbeat job mencegah proses cetak panjang ditandai putus di tengah spooler.
            $this->pdo->prepare(
                "UPDATE PrintQueue SET lease_until=DATE_ADD(NOW(), INTERVAL 5 MINUTE), updated_at=NOW()
                 WHERE public_id=? AND agent_id=? AND status IN ('CLAIMED','PRINTING')"
            )->execute([$activePublicId, $agentId]);
        }
        return ['online' => true, 'status' => $status, 'server_time' => gmdate('c')];
    }

    /** Caption presence ringan: callback antrean memperbarui keaktifan tanpa mengosongkan daftar printer heartbeat. */
    public function touchAgent(int $agentId, string $status): void
    {
        $status = in_array($status, ['IDLE', 'BUSY', 'ERROR'], true) ? $status : 'IDLE';
        $this->pdo->prepare('UPDATE PrintAgents SET status=?, last_seen_at=NOW(), updated_at=NOW() WHERE id=?')
            ->execute([$status, $agentId]);
    }

    /** Caption absen ringan: proses khusus hanya memperbarui waktu hidup dan lease job tanpa mengirim ulang daftar printer. */
    public function presence(int $agentId, string $activePublicId = ''): array
    {
        $this->pdo->prepare('UPDATE PrintAgents SET last_seen_at=NOW(), updated_at=NOW() WHERE id=?')->execute([$agentId]);
        if (preg_match('/^[a-f0-9]{32}$/', $activePublicId)) {
            $this->pdo->prepare(
                "UPDATE PrintQueue SET lease_until=DATE_ADD(NOW(), INTERVAL 5 MINUTE), updated_at=NOW()
                 WHERE public_id=? AND agent_id=? AND status IN ('CLAIMED','PRINTING')"
            )->execute([$activePublicId, $agentId]);
        }
        return ['online' => true, 'server_time' => gmdate('c')];
    }

    /** Caption tutup normal: Dashboard menerima offline seketika; crash tetap ditangani timeout absen. */
    public function disconnect(int $agentId): array
    {
        $this->pdo->prepare("UPDATE PrintAgents SET status='OFFLINE', last_seen_at=NULL, updated_at=NOW() WHERE id=?")
            ->execute([$agentId]);
        return ['online' => false, 'server_time' => gmdate('c')];
    }

    /** Caption polling watchdog: proses tersembunyi memperbarui presence dan mengambil hanya perintah yang sudah divalidasi server. */
    public function pollCommand(int $agentId, string $watchdogVersion): array
    {
        $version = mb_substr(trim($watchdogVersion), 0, 40);
        $this->pdo->prepare('UPDATE PrintAgents SET watchdog_version=?, watchdog_seen_at=NOW(), updated_at=NOW() WHERE id=?')
            ->execute([$version !== '' ? $version : null, $agentId]);
        $stmt = $this->pdo->prepare(
            'SELECT pending_command, command_requested_at, command_requested_by
             FROM PrintAgents WHERE id=? LIMIT 1'
        );
        $stmt->execute([$agentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'command' => in_array((string)($row['pending_command'] ?? ''), ['WAKE', 'UPDATE'], true) ? $row['pending_command'] : null,
            'requested_at' => $row['command_requested_at'] ?? null,
            'requested_by' => $row['command_requested_by'] ?? null,
        ];
    }

    /** Caption hasil watchdog: ACK hanya boleh menyelesaikan perintah yang sama sehingga respons lama tidak menghapus perintah admin baru. */
    public function acknowledgeCommand(int $agentId, string $command, bool $success, string $message): array
    {
        $command = strtoupper(trim($command));
        if (!in_array($command, ['WAKE', 'UPDATE'], true)) throw new InvalidArgumentException('Perintah watchdog tidak valid.');
        $result = mb_substr(($success ? 'BERHASIL: ' : 'GAGAL: ') . trim($message), 0, 1000);
        $stmt = $this->pdo->prepare(
            'UPDATE PrintAgents SET pending_command=NULL, command_ack_at=NOW(), command_result=?, watchdog_seen_at=NOW(), updated_at=NOW()
             WHERE id=? AND pending_command=?'
        );
        $stmt->execute([$result, $agentId, $command]);
        return ['acknowledged' => $stmt->rowCount() === 1, 'command' => $command, 'success' => $success, 'message' => $result];
    }

    /** Caption perintah admin: satu slot terbaru mencegah tumpukan wake/update dan mencatat siapa yang meminta tindakan komputer. */
    public function requestCommand(string $agentKey, string $command, array $jwt): array
    {
        $command = strtoupper(trim($command));
        if (!in_array($command, ['WAKE', 'UPDATE'], true)) throw new InvalidArgumentException('Perintah agent hanya WAKE atau UPDATE.');
        $stmt = $this->pdo->prepare('SELECT id, agent_key, display_name FROM PrintAgents WHERE agent_key=? LIMIT 1');
        $stmt->execute([$agentKey]);
        $agent = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$agent) throw new RuntimeException('Print Agent tidak ditemukan.', 404);
        $actor = self::actorName($jwt);
        $this->pdo->prepare(
            'UPDATE PrintAgents SET pending_command=?, command_requested_at=NOW(), command_requested_by=?, command_ack_at=NULL,
             command_result=NULL, updated_at=NOW() WHERE id=?'
        )->execute([$command, $actor, (int)$agent['id']]);
        return ['agent_key' => $agent['agent_key'], 'display_name' => $agent['display_name'], 'command' => $command, 'requested_by' => $actor];
    }

    /** Caption claim atomik: satu antrean hanya boleh dimiliki satu agent untuk mencegah cetak ganda. */
    public function claimNext(array $agent): ?array
    {
        $this->expireStaleJobs();
        $agentId = (int)$agent['id'];
        $agentPrinters = json_decode((string)($agent['printers_json'] ?? '[]'), true);
        $agentPrinters = is_array($agentPrinters) ? array_map('strval', $agentPrinters) : [];
        $agentDefault = trim((string)($agent['default_printer'] ?? ''));
        $this->pdo->beginTransaction();
        try {
            // Caption routing printer: agent melewati job untuk printer yang tidak terpasang agar perangkat lain dapat mengambilnya.
            $stmt = $this->pdo->query("SELECT id, requested_printer FROM PrintQueue WHERE status='QUEUED' ORDER BY id ASC LIMIT 50 FOR UPDATE");
            $id = 0;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
                $requested = trim((string)($candidate['requested_printer'] ?? ''));
                if ($requested === '' || $requested === $agentDefault || in_array($requested, $agentPrinters, true)) {
                    $id = (int)$candidate['id'];
                    break;
                }
            }
            if ($id < 1) {
                $this->pdo->commit();
                return null;
            }
            $update = $this->pdo->prepare(
                "UPDATE PrintQueue SET status='CLAIMED', agent_id=?, claimed_at=NOW(), lease_until=DATE_ADD(NOW(), INTERVAL 5 MINUTE),
                 wake_requested_at=NULL, attempt_count=attempt_count+1, last_error=NULL WHERE id=? AND status='QUEUED'"
            );
            $update->execute([$agentId, $id]);
            if ($update->rowCount() !== 1) {
                $this->pdo->rollBack();
                return null;
            }
            $this->recordEvent($id, 'CLAIMED', 'AGENT', (string)$agent['display_name'], 'Antrean diambil komputer printer.');
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
        $row = $this->findById($id, true);
        if (!$row) return null;
        unset($row['document_html']);
        $row['document_url'] = '/japi/print-agent.php?agent=1&action=document&id=' . rawurlencode((string)$row['public_id']);
        return $row;
    }

    /** Caption transisi agent: urutan status dikunci agar callback terlambat tidak menghidupkan antrean yang selesai/batal. */
    public function updateFromAgent(array $agent, string $publicId, string $status, array $input): array
    {
        $status = strtoupper(trim($status));
        if (!in_array($status, self::AGENT_STATUSES, true)) throw new InvalidArgumentException('Status Print Agent tidak valid.');
        $row = $this->findPublic($publicId, true);
        if (!$row) throw new RuntimeException('Antrean cetak tidak ditemukan.', 404);
        if ((int)($row['agent_id'] ?? 0) !== (int)$agent['id']) throw new RuntimeException('Antrean dimiliki Print Agent lain.', 409);
        $current = (string)$row['status'];
        $allowed = [
            'CLAIMED' => ['CLAIMED', 'PRINTING', 'FAILED'],
            'PRINTING' => ['PRINTING', 'COMPLETED', 'FAILED'],
            'COMPLETED' => ['COMPLETED'],
            'FAILED' => ['FAILED'],
        ];
        if (!in_array($status, $allowed[$current] ?? [], true)) throw new RuntimeException("Transisi {$current} ke {$status} ditolak.", 409);
        $message = mb_substr(trim((string)($input['message'] ?? '')), 0, 1500);
        $agentJobRef = mb_substr(trim((string)($input['agent_job_ref'] ?? '')), 0, 120);
        // Caption error langsung: gangguan kertas/offline boleh tampil saat job masih PRINTING agar operator dapat memperbaikinya tanpa retry.
        $printerError = $status === 'PRINTING' && filter_var($input['printer_error'] ?? false, FILTER_VALIDATE_BOOL);
        $displayError = $status === 'FAILED'
            ? ($message ?: 'Proses cetak gagal tanpa rincian.')
            : ($printerError ? ($message ?: 'Printer memerlukan tindakan operator.') : null);
        $sets = ['status=?', 'agent_job_ref=?', 'last_error=?', 'updated_at=NOW()'];
        $values = [$status, $agentJobRef !== '' ? $agentJobRef : ($row['agent_job_ref'] ?? null), $displayError];
        if (in_array($status, ['CLAIMED', 'PRINTING'], true)) $sets[] = 'lease_until=DATE_ADD(NOW(), INTERVAL 5 MINUTE)';
        else $sets[] = 'lease_until=NULL';
        if ($status === 'PRINTING' && empty($row['started_at'])) $sets[] = 'started_at=NOW()';
        if ($status === 'COMPLETED') {
            if (empty($row['completed_at'])) $sets[] = 'completed_at=NOW()';
            // Caption minimisasi data: setelah spooler selesai, HTML pelanggan dibuang tetapi checksum audit dipertahankan.
            $sets[] = "document_html=''";
        }
        $values[] = (int)$row['id'];
        $this->pdo->prepare('UPDATE PrintQueue SET ' . implode(', ', $sets) . ' WHERE id=?')->execute($values);
        $this->recordEvent((int)$row['id'], $status, 'AGENT', (string)$agent['display_name'], $message ?: null);
        return $this->findPublic($publicId) ?? [];
    }

    /** Caption dokumen privat: hanya agent pemilik claim yang boleh mengunduh snapshot dan checksum diverifikasi ulang. */
    public function documentForAgent(array $agent, string $publicId): array
    {
        $row = $this->findPublic($publicId, true);
        if (!$row) throw new RuntimeException('Dokumen cetak tidak ditemukan.', 404);
        if ((int)($row['agent_id'] ?? 0) !== (int)$agent['id']) throw new RuntimeException('Dokumen dimiliki Print Agent lain.', 403);
        if (!in_array((string)$row['status'], ['CLAIMED', 'PRINTING'], true)) throw new RuntimeException('Dokumen tidak lagi aktif untuk dicetak.', 409);
        $html = (string)$row['document_html'];
        if (!hash_equals((string)$row['document_sha256'], hash('sha256', $html))) throw new RuntimeException('Checksum dokumen cetak tidak cocok.', 500);
        return ['html' => $html, 'sha256' => (string)$row['document_sha256'], 'title' => (string)$row['document_title']];
    }

    /** Caption aksi dashboard: pembatalan, retry, dan penutupan kartu selalu meninggalkan jejak audit. */
    public function dashboardAction(string $publicId, string $action, array $jwt): array
    {
        $row = $this->findPublic($publicId, true);
        if (!$row) throw new RuntimeException('Antrean cetak tidak ditemukan.', 404);
        $isAdmin = in_array('job_admin', self::permissions($jwt), true);
        $isRequester = (int)($jwt['id'] ?? 0) > 0 && (int)($jwt['id'] ?? 0) === (int)($row['requested_by_id'] ?? 0);
        if (!$isAdmin && !$isRequester) throw new RuntimeException('Hanya peminta cetak atau admin yang dapat mengubah antrean ini.', 403);
        $actor = self::actorName($jwt);
        $action = strtolower(trim($action));
        if ($action === 'cancel') {
            if (!in_array((string)$row['status'], ['QUEUED', 'FAILED'], true)) throw new RuntimeException('Cetak aktif atau selesai tidak dapat dibatalkan.', 409);
            $status = 'CANCELED';
            $sql = "UPDATE PrintQueue SET status='CANCELED', lease_until=NULL, canceled_at=NOW(), updated_at=NOW() WHERE id=?";
            $message = 'Antrean dibatalkan dari dashboard.';
        } elseif ($action === 'retry') {
            if (!in_array((string)$row['status'], ['FAILED', 'CANCELED'], true)) throw new RuntimeException('Hanya cetak gagal atau batal yang dapat diantrekan ulang.', 409);
            $status = 'QUEUED';
            $wakeRequestedSql = !$isAdmin && !$this->hasOnlineAgent() ? 'NOW()' : 'NULL';
            $sql = "UPDATE PrintQueue SET status='QUEUED', agent_id=NULL, agent_job_ref=NULL, claimed_at=NULL, lease_until=NULL,
                    started_at=NULL, completed_at=NULL, canceled_at=NULL, last_error=NULL, wake_requested_at={$wakeRequestedSql},
                    queued_at=NOW(), updated_at=NOW() WHERE id=?";
            $message = 'Antrean diminta ulang dari dashboard.';
        } elseif (in_array($action, ['dismiss', 'confirm'], true)) {
            if ((string)$row['status'] !== 'COMPLETED') throw new RuntimeException('Notifikasi hanya dapat ditutup setelah proses cetak selesai.', 409);
            $status = 'DISMISSED';
            $sql = "UPDATE PrintQueue SET status='DISMISSED', dismissed_at=NOW(), dismissed_by=?, updated_at=NOW() WHERE id=?";
            $message = 'Kartu proses cetak ditutup pengguna.';
        } else {
            throw new InvalidArgumentException('Aksi antrean cetak tidak valid.');
        }
        if (in_array($action, ['dismiss', 'confirm'], true)) $this->pdo->prepare($sql)->execute([$actor, (int)$row['id']]);
        else $this->pdo->prepare($sql)->execute([(int)$row['id']]);
        $this->recordEvent((int)$row['id'], $status, 'USER', $actor, $message);
        return $this->findPublic($publicId) ?? [];
    }

    /** Caption histori: panel troubleshooting dapat menjelaskan kapan dan oleh siapa status berubah. */
    public function events(string $publicId): array
    {
        $row = $this->findPublic($publicId, true);
        if (!$row) throw new RuntimeException('Antrean cetak tidak ditemukan.', 404);
        $stmt = $this->pdo->prepare('SELECT status, actor_type, actor_name, message, created_at FROM PrintQueueEvents WHERE print_queue_id=? ORDER BY id ASC');
        $stmt->execute([(int)$row['id']]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function recordEvent(int $queueId, string $status, string $actorType, string $actorName, ?string $message): void
    {
        $this->pdo->prepare('INSERT INTO PrintQueueEvents (print_queue_id, status, actor_type, actor_name, message) VALUES (?,?,?,?,?)')
            ->execute([$queueId, $status, $actorType, mb_substr($actorName, 0, 255), $message !== null ? mb_substr($message, 0, 1500) : null]);
    }

    private function findById(int $id, bool $withHtml = false): ?array
    {
        $columns = $withHtml ? 'q.*' : 'q.id, q.public_id, q.source_kind, q.source_id, q.job_id, q.document_type, q.document_title, q.document_sha256, q.copies, q.requested_printer, q.status, q.requested_by_id, q.requested_by_name, q.request_device_id, q.wake_requested_at, q.agent_id, q.agent_job_ref, q.attempt_count, q.queued_at, q.claimed_at, q.lease_until, q.started_at, q.completed_at, q.dismissed_at, q.dismissed_by, q.physical_confirmed_at, q.physical_confirmed_by, q.canceled_at, q.last_error, q.updated_at';
        $stmt = $this->pdo->prepare("SELECT {$columns}, a.display_name AS agent_name, a.computer_name, a.default_printer AS agent_default_printer FROM PrintQueue q LEFT JOIN PrintAgents a ON a.id=q.agent_id WHERE q.id=? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->normalizeQueueRow($row) : null;
    }

    private function findPublic(string $publicId, bool $withHtml = false): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $publicId)) return null;
        $columns = $withHtml ? 'q.*' : 'q.id, q.public_id, q.source_kind, q.source_id, q.job_id, q.document_type, q.document_title, q.document_sha256, q.copies, q.requested_printer, q.status, q.requested_by_id, q.requested_by_name, q.request_device_id, q.wake_requested_at, q.agent_id, q.agent_job_ref, q.attempt_count, q.queued_at, q.claimed_at, q.lease_until, q.started_at, q.completed_at, q.dismissed_at, q.dismissed_by, q.physical_confirmed_at, q.physical_confirmed_by, q.canceled_at, q.last_error, q.updated_at';
        $stmt = $this->pdo->prepare("SELECT {$columns}, a.display_name AS agent_name, a.computer_name, a.default_printer AS agent_default_printer FROM PrintQueue q LEFT JOIN PrintAgents a ON a.id=q.agent_id WHERE q.public_id=? LIMIT 1");
        $stmt->execute([$publicId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->normalizeQueueRow($row) : null;
    }

    /** Caption serialisasi: angka database dikembalikan sebagai angka agar UI tidak salah membandingkan ID/copies. */
    private function normalizeQueueRow(array $row): array
    {
        foreach (['id', 'source_id', 'job_id', 'requested_by_id', 'agent_id', 'attempt_count', 'copies'] as $field) {
            if (array_key_exists($field, $row)) $row[$field] = $row[$field] === null ? null : (int)$row[$field];
        }
        return $row;
    }

    /** Caption keputusan antrean: status online memakai batas absen yang sama dengan indikator Dashboard. */
    private function hasOnlineAgent(): bool
    {
        return (bool)$this->pdo->query(
            'SELECT 1 FROM PrintAgents WHERE last_seen_at IS NOT NULL AND last_seen_at >= DATE_SUB(NOW(), INTERVAL 5 SECOND) LIMIT 1'
        )->fetchColumn();
    }

    /** Caption recovery: agent yang hilang tidak meninggalkan status biru selamanya dan tidak dicetak ulang otomatis secara ambigu. */
    private function expireStaleJobs(): void
    {
        $stmt = $this->pdo->query(
            "SELECT q.id, COALESCE(a.display_name, 'Print Agent') AS agent_name
             FROM PrintQueue q LEFT JOIN PrintAgents a ON a.id=q.agent_id
             WHERE q.status IN ('CLAIMED','PRINTING') AND q.lease_until IS NOT NULL AND q.lease_until < NOW()
             ORDER BY q.id LIMIT 50"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $message = 'Koneksi Print Agent terputus. Periksa printer sebelum menekan Coba Lagi agar tidak tercetak ganda.';
            $update = $this->pdo->prepare(
                "UPDATE PrintQueue SET status='FAILED', lease_until=NULL, last_error=?, updated_at=NOW()
                 WHERE id=? AND status IN ('CLAIMED','PRINTING') AND lease_until < NOW()"
            );
            $update->execute([$message, (int)$row['id']]);
            if ($update->rowCount() === 1) $this->recordEvent((int)$row['id'], 'FAILED', 'SYSTEM', (string)$row['agent_name'], $message);
        }
    }
}
