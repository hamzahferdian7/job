<?php
declare(strict_types=1);

/**
 * Layanan stok sisa bahan hasil cutting XC3000S.
 *
 * Caption bisnis: satu kartu mewakili satu plat/sisa plat. Status fisik bahan
 * dipisahkan dari status mesin supaya ESTIMATE tidak pernah dianggap FINISH.
 */
final class MaterialRemnantService
{
    public const SHEET_WIDTH_CM = 120.0;
    public const SHEET_HEIGHT_CM = 240.0;
    public const STOCK_STATUSES = ['AVAILABLE', 'PARTIAL', 'USED', 'WASTE'];
    public const CUTTING_STATES = ['NOT_CUT', 'CUTTING', 'CUT'];

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Caption database: metadata masuk Dashboard_BCM dan gambar masuk folder
     * designs/material-remnants; keduanya sudah tercakup kontrak backup utama.
     */
    public function ensureSchema(): void
    {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS MaterialRemnants (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                public_id CHAR(36) NOT NULL,
                source_type ENUM('MANUAL','XC3000S') NOT NULL DEFAULT 'MANUAL',
                external_key VARCHAR(191) NULL,
                customer_name VARCHAR(255) NOT NULL DEFAULT '',
                job_order_number VARCHAR(100) NOT NULL DEFAULT '',
                material_owner VARCHAR(255) NOT NULL DEFAULT '',
                material_type VARCHAR(160) NOT NULL DEFAULT '',
                thickness_mm DECIMAL(8,2) NULL,
                sheet_width_cm DECIMAL(8,2) NOT NULL DEFAULT 120,
                sheet_height_cm DECIMAL(8,2) NOT NULL DEFAULT 240,
                usable_width_cm DECIMAL(8,2) NOT NULL DEFAULT 120,
                usable_height_cm DECIMAL(8,2) NOT NULL DEFAULT 240,
                remaining_area_pct DECIMAL(5,2) NOT NULL DEFAULT 100,
                waste_edge_cm DECIMAL(8,2) NULL,
                stock_status ENUM('AVAILABLE','PARTIAL','USED','WASTE') NOT NULL DEFAULT 'AVAILABLE',
                cutting_state ENUM('NOT_CUT','CUTTING','CUT') NOT NULL DEFAULT 'NOT_CUT',
                geometry_json LONGTEXT NULL,
                preview_path VARCHAR(500) NULL,
                preview_original_name VARCHAR(255) NULL,
                source_file VARCHAR(1000) NULL,
                machine_name VARCHAR(120) NULL,
                profile_text TEXT NULL,
                note TEXT NULL,
                last_event_id CHAR(64) NULL,
                last_event_type VARCHAR(50) NULL,
                last_event_at DATETIME NULL,
                created_by INT NULL,
                created_by_name VARCHAR(160) NULL,
                updated_by INT NULL,
                updated_by_name VARCHAR(160) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                deleted_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_material_remnant_public (public_id),
                UNIQUE KEY uq_material_remnant_external (external_key),
                KEY idx_material_remnant_gallery (stock_status, cutting_state, updated_at),
                KEY idx_material_remnant_job (job_order_number),
                KEY idx_material_remnant_material (material_type, thickness_mm)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Caption audit: event mesin disimpan idempoten agar retry Windows tidak menggandakan perubahan stok.
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS MaterialRemnantEvents (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id CHAR(64) NOT NULL,
                material_remnant_id BIGINT UNSIGNED NOT NULL,
                event_type VARCHAR(50) NOT NULL,
                event_value VARCHAR(1000) NULL,
                raw_log TEXT NULL,
                payload_json LONGTEXT NULL,
                occurred_at DATETIME NOT NULL,
                received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_material_remnant_event (event_id),
                KEY idx_material_remnant_event_item (material_remnant_id, occurred_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Caption kompatibilitas: state mesin menghubungkan event lama yang belum membawa external_key.
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS MaterialRemnantMachineState (
                machine_name VARCHAR(120) NOT NULL,
                external_key VARCHAR(191) NOT NULL,
                source_file VARCHAR(1000) NULL,
                machine_status VARCHAR(30) NOT NULL DEFAULT 'IDLE',
                current_job_order VARCHAR(100) NULL,
                last_event_type VARCHAR(50) NULL,
                agent_version VARCHAR(30) NULL,
                connected_window_title VARCHAR(255) NULL,
                connected_window_width_px INT UNSIGNED NOT NULL DEFAULT 0,
                connected_window_height_px INT UNSIGNED NOT NULL DEFAULT 0,
                connected_window_process_id INT UNSIGNED NOT NULL DEFAULT 0,
                connected_window_candidates INT UNSIGNED NOT NULL DEFAULT 0,
                connected_window_strategy VARCHAR(30) NULL,
                processing_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
                processing_source VARCHAR(30) NULL,
                processing_elapsed_seconds INT UNSIGNED NOT NULL DEFAULT 0,
                selected_object_count INT UNSIGNED NOT NULL DEFAULT 0,
                pierce_total INT UNSIGNED NOT NULL DEFAULT 0,
                completed_object_count INT UNSIGNED NOT NULL DEFAULT 0,
                visual_part_total INT UNSIGNED NOT NULL DEFAULT 0,
                visual_part_completed INT UNSIGNED NOT NULL DEFAULT 0,
                visual_part_active INT UNSIGNED NOT NULL DEFAULT 0,
                visual_part_pending INT UNSIGNED NOT NULL DEFAULT 0,
                visual_counter_confidence DECIMAL(4,2) NOT NULL DEFAULT 0,
                shape_count_method VARCHAR(40) NULL,
                shape_count_estimated TINYINT(1) NOT NULL DEFAULT 1,
                last_control_action VARCHAR(20) NULL,
                last_control_at VARCHAR(40) NULL,
                control_history_json LONGTEXT NULL,
                xc_connected TINYINT(1) NOT NULL DEFAULT 0,
                latest_preview_path VARCHAR(1200) NULL,
                preview_updated_at DATETIME NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (machine_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        // Caption migrasi aman: instalasi lama mendapat kolom presence tanpa menghapus state sesi mesin yang sudah ada.
        $machineColumns = $this->pdo->query('SHOW COLUMNS FROM MaterialRemnantMachineState')->fetchAll(PDO::FETCH_COLUMN);
        $machineMigrations = [
            'machine_status' => "ALTER TABLE MaterialRemnantMachineState ADD COLUMN machine_status VARCHAR(30) NOT NULL DEFAULT 'IDLE' AFTER source_file",
            'current_job_order' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN current_job_order VARCHAR(100) NULL AFTER machine_status',
            'last_event_type' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN last_event_type VARCHAR(50) NULL AFTER current_job_order',
            'agent_version' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN agent_version VARCHAR(30) NULL AFTER last_event_type',
            'connected_window_title' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN connected_window_title VARCHAR(255) NULL AFTER agent_version',
            'connected_window_width_px' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN connected_window_width_px INT UNSIGNED NOT NULL DEFAULT 0 AFTER connected_window_title',
            'connected_window_height_px' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN connected_window_height_px INT UNSIGNED NOT NULL DEFAULT 0 AFTER connected_window_width_px',
            'connected_window_process_id' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN connected_window_process_id INT UNSIGNED NOT NULL DEFAULT 0 AFTER connected_window_height_px',
            'connected_window_candidates' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN connected_window_candidates INT UNSIGNED NOT NULL DEFAULT 0 AFTER connected_window_process_id',
            'connected_window_strategy' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN connected_window_strategy VARCHAR(30) NULL AFTER connected_window_candidates',
            'processing_percent' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN processing_percent DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER agent_version',
            'processing_source' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN processing_source VARCHAR(30) NULL AFTER processing_percent',
            'processing_elapsed_seconds' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN processing_elapsed_seconds INT UNSIGNED NOT NULL DEFAULT 0 AFTER processing_source',
            'selected_object_count' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN selected_object_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER processing_source',
            'pierce_total' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN pierce_total INT UNSIGNED NOT NULL DEFAULT 0 AFTER selected_object_count',
            'completed_object_count' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN completed_object_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER pierce_total',
            'visual_part_total' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN visual_part_total INT UNSIGNED NOT NULL DEFAULT 0 AFTER completed_object_count',
            'visual_part_completed' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN visual_part_completed INT UNSIGNED NOT NULL DEFAULT 0 AFTER visual_part_total',
            'visual_part_active' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN visual_part_active INT UNSIGNED NOT NULL DEFAULT 0 AFTER visual_part_completed',
            'visual_part_pending' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN visual_part_pending INT UNSIGNED NOT NULL DEFAULT 0 AFTER visual_part_active',
            'visual_counter_confidence' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN visual_counter_confidence DECIMAL(4,2) NOT NULL DEFAULT 0 AFTER visual_part_active',
            'shape_count_method' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN shape_count_method VARCHAR(40) NULL AFTER visual_counter_confidence',
            'shape_count_estimated' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN shape_count_estimated TINYINT(1) NOT NULL DEFAULT 1 AFTER shape_count_method',
            'last_control_action' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN last_control_action VARCHAR(20) NULL AFTER shape_count_estimated',
            'last_control_at' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN last_control_at VARCHAR(40) NULL AFTER last_control_action',
            'control_history_json' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN control_history_json LONGTEXT NULL AFTER last_control_at',
            'xc_connected' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN xc_connected TINYINT(1) NOT NULL DEFAULT 0 AFTER control_history_json',
            'latest_preview_path' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN latest_preview_path VARCHAR(1200) NULL AFTER agent_version',
            'preview_updated_at' => 'ALTER TABLE MaterialRemnantMachineState ADD COLUMN preview_updated_at DATETIME NULL AFTER latest_preview_path',
        ];
        foreach ($machineMigrations as $column => $sql) {
            if (!in_array($column, $machineColumns, true)) $this->pdo->exec($sql);
        }
    }

    /** Caption validasi: nilai teks dibatasi agar payload log tidak memenuhi database. */
    public static function text($value, int $max = 255): string
    {
        $value = trim(strip_tags((string)$value));
        $value = preg_replace('/\s+/u', ' ', $value) ?: '';
        return mb_substr($value, 0, $max);
    }

    /** Caption ukuran: koma desimal diterima, nilai negatif dan tidak masuk akal ditolak. */
    public static function decimal($value, float $default, float $min = 0.0, float $max = 10000.0): float
    {
        $number = filter_var(str_replace(',', '.', trim((string)$value)), FILTER_VALIDATE_FLOAT);
        if ($number === false || !is_finite((float)$number)) return $default;
        return round(max($min, min($max, (float)$number)), 2);
    }

    /** Caption counter mesin: angka negatif/rusak ditolak dan ukuran payload dibatasi. */
    public static function counter($value, int $max = 10000000): int
    {
        if (!is_numeric($value)) return 0;
        return max(0, min($max, (int)$value));
    }

    /** Caption histori kontrol: hanya empat tombol produksi dan dua belas aktivitas terakhir yang disimpan. */
    public static function controlHistory($value): array
    {
        if (is_string($value)) $value = json_decode($value, true);
        if (!is_array($value)) return [];
        $history = [];
        foreach (array_slice($value, -12) as $item) {
            if (!is_array($item)) continue;
            $action = strtoupper(self::text($item['action'] ?? '', 20));
            if (!in_array($action, ['START', 'CONTINUE', 'PAUSE', 'STOP'], true)) continue;
            $entry = ['action' => $action, 'at' => self::text($item['at'] ?? '', 40)];
            if ($history && $history[array_key_last($history)]['action'] === $action) {
                $history[array_key_last($history)] = $entry;
            } else {
                $history[] = $entry;
            }
        }
        return $history;
    }

    /** Caption status: API hanya menerima lifecycle yang tampil pada galeri. */
    public static function stockStatus($value): string
    {
        $status = strtoupper(self::text($value, 30));
        return in_array($status, self::STOCK_STATUSES, true) ? $status : 'AVAILABLE';
    }

    /** Caption mesin: status cutting sengaja terpisah dari ketersediaan sisa bahan. */
    public static function cuttingState($value): string
    {
        $state = strtoupper(self::text($value, 30));
        return in_array($state, self::CUTTING_STATES, true) ? $state : 'NOT_CUT';
    }

    /**
     * Caption event: mengikuti referensi WinPy; ESTIMATE belum memotong dan
     * FINISH adalah satu-satunya event yang memastikan cutting selesai.
     */
    public static function cuttingStateForEvent(string $event, string $current = 'NOT_CUT'): string
    {
        $event = strtoupper(trim($event));
        if ($event === 'FINISH') return 'CUT';
        if (in_array($event, ['START', 'CONTINUE', 'PAUSE', 'ALARM'], true)) return 'CUTTING';
        if (in_array($event, ['FILE_LOADED', 'SELECTION', 'ESTIMATE'], true)) return 'NOT_CUT';
        return self::cuttingState($current);
    }

    /** Caption presence: log mesin dan event dinormalisasi menjadi warna status Dashboard yang terbatas. */
    public static function machineStatusForPayload(array $payload, string $event = ''): string
    {
        $event = strtoupper(self::text($event ?: ($payload['event'] ?? $payload['event_type'] ?? ''), 50));
        $state = strtoupper(self::text($payload['machine_state'] ?? $payload['status'] ?? '', 80));
        if ($event === 'ALARM' || str_contains($state, 'ALARM') || str_contains($state, 'ERROR')) return 'ALARM';
        if ($event === 'PAUSE' || str_contains($state, 'PAUSE')) return 'PAUSED';
        if (in_array($event, ['FINISH', 'STOP', 'ALARM_CLEARED', 'FILE_LOADED', 'ESTIMATE'], true)
            || str_contains($state, 'SELESAI')
            || str_contains($state, 'IDLE')
            || $state === 'STOP') return 'IDLE';
        if (in_array($event, ['START', 'CONTINUE'], true) || str_contains($state, 'CUTTING') || str_contains($state, 'RUNNING')) return 'CUTTING';
        return 'IDLE';
    }

    /** Caption heartbeat: presence mesin diperbarui tanpa membuat kartu sisa atau histori cutting palsu. */
    public function recordMachineHeartbeat(array $payload): array
    {
        $machine = self::text($payload['machine_name'] ?? 'XC3000S', 120) ?: 'XC3000S';
        $externalKey = self::text($payload['external_key'] ?? $payload['cut_session_id'] ?? '', 191);
        $sourceFile = self::text($payload['source_file'] ?? '', 1000);
        $jobOrder = self::text($payload['job_order_number'] ?? '', 100);
        $event = strtoupper(self::text($payload['last_event_type'] ?? $payload['event'] ?? '', 50));
        $status = self::machineStatusForPayload($payload, $event);
        $counters = [
            'processing_percent' => self::decimal($payload['processing_percent'] ?? 0, 0, 0, 100),
            'processing_source' => self::text($payload['processing_source'] ?? '', 30),
            'processing_elapsed_seconds' => self::counter($payload['processing_elapsed_seconds'] ?? 0, 604800),
            'selected_object_count' => self::counter($payload['selected_object_count'] ?? 0),
            'pierce_total' => self::counter($payload['pierce_total'] ?? 0),
            'completed_object_count' => self::counter($payload['completed_object_count'] ?? 0),
            'visual_part_total' => self::counter($payload['visual_part_total'] ?? 0, 100000),
            'visual_part_completed' => self::counter($payload['visual_part_completed'] ?? 0, 100000),
            'visual_part_active' => self::counter($payload['visual_part_active'] ?? 0, 100000),
            'visual_part_pending' => self::counter($payload['visual_part_pending'] ?? 0, 100000),
            'visual_counter_confidence' => self::decimal($payload['visual_counter_confidence'] ?? 0, 0, 0, 1),
            'shape_count_method' => self::text($payload['shape_count_method'] ?? '', 40),
            'shape_count_estimated' => in_array(strtolower(trim((string)($payload['shape_count_estimated'] ?? '1'))), ['1', 'true', 'yes'], true) ? 1 : 0,
            'last_control_action' => strtoupper(self::text($payload['last_control_action'] ?? '', 20)),
            'last_control_at' => self::text($payload['last_control_at'] ?? '', 40),
            'control_history_json' => json_encode(self::controlHistory($payload['control_history'] ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'xc_connected' => in_array(strtolower(trim((string)($payload['xc_connected'] ?? '0'))), ['1', 'true', 'yes'], true) ? 1 : 0,
            'connected_window_title' => self::text($payload['connected_window_title'] ?? '', 255),
            'connected_window_width_px' => self::counter($payload['connected_window_width_px'] ?? 0, 10000),
            'connected_window_height_px' => self::counter($payload['connected_window_height_px'] ?? 0, 10000),
            'connected_window_process_id' => self::counter($payload['connected_window_process_id'] ?? 0, 4294967295),
            'connected_window_candidates' => self::counter($payload['connected_window_candidates'] ?? 0, 1000),
            'connected_window_strategy' => strtoupper(self::text($payload['connected_window_strategy'] ?? '', 30)),
        ];
        $objectTotal = max($counters['pierce_total'], $counters['selected_object_count']);
        if ($objectTotal > 0) $counters['completed_object_count'] = min($counters['completed_object_count'], $objectTotal);
        $counters['visual_part_completed'] = min($counters['visual_part_completed'], $counters['visual_part_total']);
        $counters['visual_part_active'] = min($counters['visual_part_active'], max(0, $counters['visual_part_total'] - $counters['visual_part_completed']));
        $counters['visual_part_pending'] = min($counters['visual_part_pending'], max(0, $counters['visual_part_total'] - $counters['visual_part_completed'] - $counters['visual_part_active']));
        $this->upsertMachineState(
            $machine,
            $externalKey,
            $sourceFile,
            $status,
            $jobOrder,
            $event,
            self::text($payload['app_version'] ?? '', 30),
            $counters
        );
        return $this->machineStatus($machine);
    }

    /** Caption preview mesin: frame terbaru memperbarui presence tanpa membuat kartu sisa atau histori event. */
    public function recordMachineCapture(array $payload, string $previewPath): array
    {
        $machine = self::text($payload['machine_name'] ?? 'XC3000S', 120) ?: 'XC3000S';
        $this->recordMachineHeartbeat($payload);
        $this->pdo->prepare(
            'UPDATE MaterialRemnantMachineState
             SET latest_preview_path=?, preview_updated_at=CURRENT_TIMESTAMP, updated_at=CURRENT_TIMESTAMP
             WHERE machine_name=?'
        )->execute([$previewPath, $machine]);
        return $this->machineStatus($machine);
    }

    /** Caption indikator: lebih dari 20 detik tanpa heartbeat dianggap offline walau state terakhir tersimpan. */
    public function machineStatus(?string $machineName = null): array
    {
        $params = [];
        $where = '';
        if ($machineName !== null && trim($machineName) !== '') {
            $where = 'WHERE s.machine_name=?';
            $params[] = self::text($machineName, 120);
        }
        $stmt = $this->pdo->prepare(
            "SELECT s.machine_name, s.external_key, s.source_file, s.machine_status,
                    COALESCE(NULLIF(s.current_job_order,''), NULLIF(r.job_order_number,''), '') AS job_order_number,
                    COALESCE(NULLIF(r.customer_name,''), NULLIF(j.customer_name,''), '') AS customer_name,
                    j.id AS matched_job_id, j.status AS matched_job_status, j.ukuran_items AS matched_job_items,
                    s.last_event_type, s.agent_version,
                    s.connected_window_title, s.connected_window_width_px, s.connected_window_height_px,
                    s.connected_window_process_id, s.connected_window_candidates, s.connected_window_strategy,
                    s.processing_percent, s.processing_source, s.processing_elapsed_seconds,
                    s.selected_object_count, s.pierce_total, s.completed_object_count,
                    s.visual_part_total, s.visual_part_completed, s.visual_part_active, s.visual_part_pending,
                    s.visual_counter_confidence, s.shape_count_method, s.shape_count_estimated,
                    s.last_control_action, s.last_control_at, s.control_history_json, s.xc_connected,
                    s.latest_preview_path, s.preview_updated_at,
                    s.updated_at AS last_seen_at,
                    GREATEST(0, TIMESTAMPDIFF(SECOND, s.updated_at, NOW())) AS seconds_ago
             FROM MaterialRemnantMachineState s
             LEFT JOIN MaterialRemnants r ON r.external_key=s.external_key AND r.deleted_at IS NULL
             LEFT JOIN JobDetails j ON BINARY j.order_number=BINARY COALESCE(NULLIF(s.current_job_order,''), NULLIF(r.job_order_number,'')) AND j.status!='DELETE'
             {$where}
             ORDER BY s.updated_at DESC LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$row) {
            return [
                'machine_name' => 'XC3000S',
                'status' => 'OFFLINE',
                'online' => false,
                'job_order_number' => '',
                'customer_name' => '',
                'matched_job_id' => 0,
                'matched_job_status' => '',
                'matched_job_cutting_target' => 0,
                'last_seen_at' => null,
                'has_preview' => false,
                'preview_updated_at' => null,
                'processing_percent' => 0,
                'processing_elapsed_seconds' => 0,
                'selected_object_count' => 0,
                'completed_object_count' => 0,
                'visual_part_total' => 0,
                'visual_part_completed' => 0,
                'visual_part_active' => 0,
                'visual_part_pending' => 0,
                'shape_count_method' => '',
                'shape_count_estimated' => true,
                'last_control_action' => '',
                'last_control_at' => '',
                'control_history' => [],
                'xc_connected' => false,
                'connected_window_title' => '',
                'connected_window_width_px' => 0,
                'connected_window_height_px' => 0,
                'connected_window_process_id' => 0,
                'connected_window_candidates' => 0,
                'connected_window_strategy' => '',
            ];
        }
        $secondsAgo = (int)($row['seconds_ago'] ?? 999999);
        $online = $secondsAgo <= 20;
        $xcConnected = (bool)($row['xc_connected'] ?? false);
        $jobTarget = 0;
        $jobItems = json_decode((string)($row['matched_job_items'] ?? ''), true);
        if (is_array($jobItems)) {
            $jobItems = isset($jobItems['items']) && is_array($jobItems['items']) ? $jobItems['items'] : $jobItems;
            foreach ($jobItems as $jobItem) {
                if (is_array($jobItem)) $jobTarget += max(1, (int)($jobItem['qty'] ?? 1));
            }
        }
        return [
            'machine_name' => (string)$row['machine_name'],
            'status' => $online && $xcConnected ? self::machineStatusForPayload(['machine_state' => $row['machine_status']]) : 'OFFLINE',
            'online' => $online,
            'xc_connected' => $xcConnected,
            'job_order_number' => (string)($row['job_order_number'] ?? ''),
            'customer_name' => (string)($row['customer_name'] ?? ''),
            'matched_job_id' => (int)($row['matched_job_id'] ?? 0),
            'matched_job_status' => (string)($row['matched_job_status'] ?? ''),
            'matched_job_cutting_target' => $jobTarget,
            'source_file' => (string)($row['source_file'] ?? ''),
            'last_event_type' => (string)($row['last_event_type'] ?? ''),
            'agent_version' => (string)($row['agent_version'] ?? ''),
            'processing_percent' => (float)($row['processing_percent'] ?? 0),
            'processing_source' => (string)($row['processing_source'] ?? ''),
            'processing_elapsed_seconds' => (int)($row['processing_elapsed_seconds'] ?? 0),
            'selected_object_count' => (int)($row['selected_object_count'] ?? 0),
            'pierce_total' => (int)($row['pierce_total'] ?? 0),
            'completed_object_count' => (int)($row['completed_object_count'] ?? 0),
            'visual_part_total' => (int)($row['visual_part_total'] ?? 0),
            'visual_part_completed' => (int)($row['visual_part_completed'] ?? 0),
            'visual_part_active' => (int)($row['visual_part_active'] ?? 0),
            'visual_part_pending' => (int)($row['visual_part_pending'] ?? 0),
            'visual_counter_confidence' => (float)($row['visual_counter_confidence'] ?? 0),
            'shape_count_method' => (string)($row['shape_count_method'] ?? ''),
            'shape_count_estimated' => (bool)($row['shape_count_estimated'] ?? true),
            'last_control_action' => (string)($row['last_control_action'] ?? ''),
            'last_control_at' => (string)($row['last_control_at'] ?? ''),
            'control_history' => self::controlHistory($row['control_history_json'] ?? ''),
            'connected_window_title' => (string)($row['connected_window_title'] ?? ''),
            'connected_window_width_px' => (int)($row['connected_window_width_px'] ?? 0),
            'connected_window_height_px' => (int)($row['connected_window_height_px'] ?? 0),
            'connected_window_process_id' => (int)($row['connected_window_process_id'] ?? 0),
            'connected_window_candidates' => (int)($row['connected_window_candidates'] ?? 0),
            'connected_window_strategy' => (string)($row['connected_window_strategy'] ?? ''),
            'has_preview' => trim((string)($row['latest_preview_path'] ?? '')) !== '',
            'preview_updated_at' => $row['preview_updated_at'] ?? null,
            'last_seen_at' => $row['last_seen_at'] ?? null,
            'seconds_ago' => $secondsAgo,
        ];
    }

    /** Caption akses bitmap: path internal hanya diberikan ke endpoint JWT, tidak pernah ke browser. */
    public function machinePreviewPath(?string $machineName = null): ?string
    {
        $params = [];
        $where = "latest_preview_path IS NOT NULL AND latest_preview_path<>''";
        if ($machineName !== null && trim($machineName) !== '') {
            $where .= ' AND machine_name=?';
            $params[] = self::text($machineName, 120);
        }
        $stmt = $this->pdo->prepare(
            "SELECT latest_preview_path FROM MaterialRemnantMachineState
             WHERE {$where} ORDER BY preview_updated_at DESC LIMIT 1"
        );
        $stmt->execute($params);
        $path = trim((string)($stmt->fetchColumn() ?: ''));
        return $path !== '' ? $path : null;
    }

    /** Caption upsert: heartbeat mempertahankan sesi/job lama bila payload sementara belum mengenalinya. */
    private function upsertMachineState(
        string $machine,
        string $externalKey,
        string $sourceFile,
        string $status,
        string $jobOrder,
        string $event,
        string $agentVersion = '',
        array $counters = []
    ): void {
        $this->pdo->prepare(
            "INSERT INTO MaterialRemnantMachineState
             (machine_name, external_key, source_file, machine_status, current_job_order, last_event_type, agent_version,
              connected_window_title, connected_window_width_px, connected_window_height_px,
              connected_window_process_id, connected_window_candidates, connected_window_strategy,
              processing_percent, processing_source, processing_elapsed_seconds, selected_object_count, pierce_total, completed_object_count,
              visual_part_total, visual_part_completed, visual_part_active, visual_part_pending, visual_counter_confidence,
              shape_count_method, shape_count_estimated, last_control_action, last_control_at,
              control_history_json, xc_connected, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE
                external_key=IF(VALUES(external_key)<>'', VALUES(external_key), external_key),
                source_file=IF(VALUES(source_file)<>'', VALUES(source_file), source_file),
                machine_status=VALUES(machine_status),
                current_job_order=IF(VALUES(current_job_order)<>'', VALUES(current_job_order), current_job_order),
                last_event_type=IF(VALUES(last_event_type)<>'', VALUES(last_event_type), last_event_type),
                agent_version=IF(VALUES(agent_version)<>'', VALUES(agent_version), agent_version),
                connected_window_title=IF(VALUES(connected_window_title)<>'', VALUES(connected_window_title), connected_window_title),
                connected_window_width_px=IF(VALUES(connected_window_width_px)>0, VALUES(connected_window_width_px), connected_window_width_px),
                connected_window_height_px=IF(VALUES(connected_window_height_px)>0, VALUES(connected_window_height_px), connected_window_height_px),
                connected_window_process_id=IF(VALUES(connected_window_process_id)>0, VALUES(connected_window_process_id), connected_window_process_id),
                connected_window_candidates=IF(VALUES(connected_window_candidates)>0, VALUES(connected_window_candidates), connected_window_candidates),
                connected_window_strategy=IF(VALUES(connected_window_strategy)<>'', VALUES(connected_window_strategy), connected_window_strategy),
                processing_percent=VALUES(processing_percent),
                processing_source=VALUES(processing_source),
                processing_elapsed_seconds=VALUES(processing_elapsed_seconds),
                selected_object_count=VALUES(selected_object_count),
                pierce_total=VALUES(pierce_total),
                completed_object_count=VALUES(completed_object_count),
                visual_part_total=VALUES(visual_part_total),
                visual_part_completed=VALUES(visual_part_completed),
                visual_part_active=VALUES(visual_part_active),
                visual_part_pending=VALUES(visual_part_pending),
                visual_counter_confidence=VALUES(visual_counter_confidence),
                shape_count_method=VALUES(shape_count_method),
                shape_count_estimated=VALUES(shape_count_estimated),
                last_control_action=IF(VALUES(last_control_action)<>'', VALUES(last_control_action), last_control_action),
                last_control_at=IF(VALUES(last_control_at)<>'', VALUES(last_control_at), last_control_at),
                control_history_json=VALUES(control_history_json),
                xc_connected=VALUES(xc_connected),
                updated_at=CURRENT_TIMESTAMP"
        )->execute([
            $machine, $externalKey, $sourceFile ?: null, $status, $jobOrder ?: null, $event ?: null, $agentVersion ?: null,
            ($counters['connected_window_title'] ?? '') ?: null,
            $counters['connected_window_width_px'] ?? 0, $counters['connected_window_height_px'] ?? 0,
            $counters['connected_window_process_id'] ?? 0, $counters['connected_window_candidates'] ?? 0,
            ($counters['connected_window_strategy'] ?? '') ?: null,
            $counters['processing_percent'] ?? 0, ($counters['processing_source'] ?? '') ?: null,
            $counters['processing_elapsed_seconds'] ?? 0,
            $counters['selected_object_count'] ?? 0, $counters['pierce_total'] ?? 0,
            $counters['completed_object_count'] ?? 0, $counters['visual_part_total'] ?? 0,
            $counters['visual_part_completed'] ?? 0, $counters['visual_part_active'] ?? 0,
            $counters['visual_part_pending'] ?? 0, $counters['visual_counter_confidence'] ?? 0,
            ($counters['shape_count_method'] ?? '') ?: null, $counters['shape_count_estimated'] ?? 1,
            ($counters['last_control_action'] ?? '') ?: null, ($counters['last_control_at'] ?? '') ?: null,
            $counters['control_history_json'] ?? '[]', $counters['xc_connected'] ?? 0,
        ]);
    }

    /** Caption idempoten: fingerprint stabil dipakai oleh retry webhook dan antrean offline. */
    public static function eventId(array $payload): string
    {
        $provided = strtolower(trim((string)($payload['event_id'] ?? '')));
        if (preg_match('/^[a-f0-9]{64}$/', $provided)) return $provided;
        $parts = [
            $payload['machine_name'] ?? 'XC3000S',
            $payload['cut_session_id'] ?? $payload['external_key'] ?? '',
            strtoupper((string)($payload['event'] ?? $payload['event_type'] ?? 'UNKNOWN')),
            $payload['timestamp'] ?? $payload['occurred_at'] ?? '',
            $payload['value'] ?? '',
            $payload['raw_log'] ?? '',
        ];
        return hash('sha256', implode('|', array_map('strval', $parts)));
    }

    /** Caption geometri: JSON kontur disimpan sekarang agar WinPy final dapat memasok data nesting tanpa migrasi baru. */
    public static function geometryJson($value): ?string
    {
        if ($value === null || $value === '') return null;
        $decoded = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($decoded)) throw new InvalidArgumentException('Data kontur nesting tidak valid.');
        $json = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > 2000000) throw new InvalidArgumentException('Data kontur nesting terlalu besar.');
        return $json;
    }

    /** Caption pencarian: kata operator diubah menjadi token agar pola nama, alamat, dan JO dapat dicocokkan aman. */
    public static function jobSearchTokens(string $query): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', self::text($query, 120), $matches);
        $tokens = array_values(array_unique(array_map(
            static fn(string $token): string => mb_strtolower($token),
            $matches[0] ?? []
        )));
        return array_slice($tokens, 0, 8);
    }

    /** Caption regex: setiap kata di-escape sebelum menjadi pola, sehingga operator tidak menjalankan regex mentah di server. */
    public static function jobSearchMatches(array $job, string $query): bool
    {
        $tokens = self::jobSearchTokens($query);
        if (!$tokens) return false;
        $haystack = implode(' ', [
            (string)($job['order_number'] ?? ''),
            (string)($job['customer_name'] ?? ''),
            (string)($job['customer_address'] ?? ''),
        ]);
        foreach ($tokens as $token) {
            if (preg_match('/' . preg_quote($token, '/') . '/iu', $haystack) !== 1) return false;
        }
        return true;
    }

    /** Caption bahan JO: setiap kombinasi material dan tebal dipertahankan agar job campuran tidak salah terisi. */
    public static function jobMaterialOptions(array $job): array
    {
        $fallbackMaterial = self::text($job['material_type'] ?? '', 160);
        $decoded = json_decode((string)($job['ukuran_items'] ?? ''), true);
        $items = is_array($decoded) ? ($decoded['items'] ?? $decoded) : [];
        $options = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $material = self::text($item['material_type'] ?? $item['material'] ?? $fallbackMaterial, 160);
            $thickness = self::decimal($item['tebal'] ?? $item['tebal_mm'] ?? $item['thickness_mm'] ?? 0, 0, 0, 100) ?: null;
            if ($material === '' && $thickness === null) continue;
            $key = mb_strtolower($material) . '|' . ($thickness === null ? '' : number_format($thickness, 2, '.', ''));
            $options[$key] = [
                'material_type' => $material,
                'thickness_mm' => $thickness,
                'label' => trim($material . ($thickness === null ? '' : ', ' . rtrim(rtrim(number_format($thickness, 2, '.', ''), '0'), '.') . ' mm'), ', '),
            ];
        }
        if (!$options && $fallbackMaterial !== '') {
            $options['fallback'] = ['material_type' => $fallbackMaterial, 'thickness_mm' => null, 'label' => $fallbackMaterial];
        }
        return array_values($options);
    }

    /** Caption kepemilikan: istilah database diterjemahkan sekali agar Catat Manual dan webhook selalu sama. */
    public static function materialOwnerForJob(array $job): string
    {
        $owner = strtolower(self::text($job['bahan_dari'] ?? '', 80));
        return match ($owner) {
            'perusahaan' => 'Barokah CNC Madura',
            'pelanggan' => self::text($job['customer_name'] ?? 'Pelanggan', 255) ?: 'Pelanggan',
            'campuran' => 'Campuran perusahaan dan pelanggan',
            default => $owner,
        };
    }

    /** Caption kandidat JO: SQL membatasi calon, lalu regex kata nama/alamat memastikan semua kata yang dicari benar-benar cocok. */
    public function suggestJobs(string $query): array
    {
        $query = self::text($query, 120);
        $tokens = self::jobSearchTokens($query);
        if (!$tokens) return [];
        usort($tokens, static fn(string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));
        $like = '%' . $tokens[0] . '%';
        $stmt = $this->pdo->prepare(
            "SELECT id, order_number, customer_name, customer_address, material_type, bahan_dari, ukuran_items, status
             FROM JobDetails
             WHERE status!='DELETE'
               AND (order_number LIKE ? OR customer_name LIKE ? OR customer_address LIKE ?)
             ORDER BY updatedAt DESC, id DESC
             LIMIT 80"
        );
        $stmt->execute([$like, $like, $like]);
        $matches = array_values(array_filter(
            $stmt->fetchAll(PDO::FETCH_ASSOC),
            static fn(array $job): bool => self::jobSearchMatches($job, $query)
        ));
        usort($matches, static function (array $left, array $right) use ($query): int {
            $leftExact = mb_strtolower((string)($left['order_number'] ?? '')) === mb_strtolower($query);
            $rightExact = mb_strtolower((string)($right['order_number'] ?? '')) === mb_strtolower($query);
            if ($leftExact !== $rightExact) return $leftExact ? -1 : 1;
            return (int)($right['id'] ?? 0) <=> (int)($left['id'] ?? 0);
        });
        return array_map(static function (array $job): array {
            return [
                'id' => (int)($job['id'] ?? 0),
                'order_number' => self::text($job['order_number'] ?? '', 100),
                'customer_name' => self::text($job['customer_name'] ?? '', 255),
                'customer_address' => self::text($job['customer_address'] ?? '', 500),
                'material_owner' => self::materialOwnerForJob($job),
                'material_type' => self::text($job['material_type'] ?? '', 160),
                'material_options' => self::jobMaterialOptions($job),
                'status' => self::text($job['status'] ?? '', 80),
            ];
        }, array_slice($matches, 0, 8));
    }

    /** Caption formulir: nilai standar 120×240 dipakai sebagai dasar perhitungan sisa bahan. */
    public static function normalizeManual(array $input, bool $requireIdentity = true): array
    {
        $sheetWidth = self::decimal($input['sheet_width_cm'] ?? self::SHEET_WIDTH_CM, self::SHEET_WIDTH_CM, 1, 1000);
        $sheetHeight = self::decimal($input['sheet_height_cm'] ?? self::SHEET_HEIGHT_CM, self::SHEET_HEIGHT_CM, 1, 2000);
        $usableWidth = self::decimal($input['usable_width_cm'] ?? $sheetWidth, $sheetWidth, 0, $sheetWidth);
        $usableHeight = self::decimal($input['usable_height_cm'] ?? $sheetHeight, $sheetHeight, 0, $sheetHeight);
        $computedArea = $sheetWidth * $sheetHeight > 0
            ? ($usableWidth * $usableHeight / ($sheetWidth * $sheetHeight)) * 100
            : 0;
        $area = self::decimal($input['remaining_area_pct'] ?? $computedArea, $computedArea, 0, 100);

        $data = [
            'customer_name' => self::text($input['customer_name'] ?? '', 255),
            'job_order_number' => self::text($input['job_order_number'] ?? '', 100),
            'material_owner' => self::text($input['material_owner'] ?? '', 255),
            'material_type' => self::text($input['material_type'] ?? '', 160),
            'thickness_mm' => self::decimal($input['thickness_mm'] ?? 0, 0, 0, 100) ?: null,
            'sheet_width_cm' => $sheetWidth,
            'sheet_height_cm' => $sheetHeight,
            'usable_width_cm' => $usableWidth,
            'usable_height_cm' => $usableHeight,
            'remaining_area_pct' => $area,
            'waste_edge_cm' => self::decimal($input['waste_edge_cm'] ?? 0, 0, 0, 1000) ?: null,
            'stock_status' => self::stockStatus($input['stock_status'] ?? 'AVAILABLE'),
            'cutting_state' => self::cuttingState($input['cutting_state'] ?? 'NOT_CUT'),
            'geometry_json' => self::geometryJson($input['geometry_json'] ?? null),
            'source_file' => self::text($input['source_file'] ?? '', 1000) ?: null,
            'machine_name' => self::text($input['machine_name'] ?? '', 120) ?: null,
            'profile_text' => self::text($input['profile_text'] ?? '', 4000) ?: null,
            'note' => self::text($input['note'] ?? '', 4000) ?: null,
        ];

        if ($requireIdentity) {
            foreach (['customer_name', 'job_order_number', 'material_owner', 'material_type'] as $field) {
                if ($data[$field] === '') throw new InvalidArgumentException('Nama pelanggan, No. JO, bahan dari siapa, dan jenis material wajib diisi.');
            }
        }
        return $data;
    }

    /** Caption daftar: filter whitelist menjaga query galeri tetap ringan dan mudah diaudit. */
    public function list(array $filters = []): array
    {
        $where = ['deleted_at IS NULL'];
        $params = [];
        $status = strtoupper(self::text($filters['status'] ?? '', 30));
        if (in_array($status, self::STOCK_STATUSES, true)) {
            $where[] = 'stock_status = ?';
            $params[] = $status;
        }
        $cutting = strtoupper(self::text($filters['cutting_state'] ?? '', 30));
        if (in_array($cutting, self::CUTTING_STATES, true)) {
            $where[] = 'cutting_state = ?';
            $params[] = $cutting;
        }
        $query = self::text($filters['q'] ?? '', 120);
        if ($query !== '') {
            $where[] = '(customer_name LIKE ? OR job_order_number LIKE ? OR material_owner LIKE ? OR material_type LIKE ? OR source_file LIKE ?)';
            $like = '%' . $query . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }
        $limit = max(1, min(500, (int)($filters['limit'] ?? 250)));
        $stmt = $this->pdo->prepare('SELECT * FROM MaterialRemnants WHERE ' . implode(' AND ', $where) . " ORDER BY updated_at DESC, id DESC LIMIT {$limit}");
        $stmt->execute($params);
        return array_map(fn(array $row): array => $this->present($row, false), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Caption pembacaan: satu pintu normalisasi dipakai daftar, edit, dan respons webhook. */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM MaterialRemnants WHERE id=? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->present($row, true) : null;
    }

    /** Caption pemakaian: galeri hanya boleh memajukan stok dari tersedia ke terpakai sebagian lalu habis. */
    public function changeStockStatus(int $id, string $nextStatus, array $actor): array
    {
        $current = $this->find($id);
        if (!$current) throw new RuntimeException('Data sisa bahan tidak ditemukan.', 404);
        $currentStatus = self::stockStatus($current['stock_status'] ?? 'AVAILABLE');
        $nextStatus = self::stockStatus($nextStatus);
        $allowed = ['AVAILABLE' => ['PARTIAL'], 'PARTIAL' => ['USED'], 'USED' => [], 'WASTE' => []];
        if ($nextStatus === $currentStatus) return $current;
        if (!in_array($nextStatus, $allowed[$currentStatus] ?? [], true)) {
            throw new InvalidArgumentException('Perubahan status sisa bahan tidak sesuai urutan pemakaian.');
        }
        $actorId = (int)($actor['id'] ?? 0) ?: null;
        $actorName = self::text($actor['name'] ?? $actor['username'] ?? 'Operator', 160) ?: 'Operator';
        $this->pdo->prepare('UPDATE MaterialRemnants SET stock_status=?, updated_by=?, updated_by_name=? WHERE id=?')
            ->execute([$nextStatus, $actorId, $actorName, $id]);
        $event = ['from' => $currentStatus, 'to' => $nextStatus];
        $eventId = hash('sha256', 'STOCK_STATUS|' . $id . '|' . microtime(true) . '|' . random_bytes(8));
        $this->insertEvent($id, $eventId, 'STOCK_STATUS', $actorName, '', $event, date('Y-m-d H:i:s'));
        return $this->find($id) ?? throw new RuntimeException('Status sisa bahan gagal dibaca setelah diubah.');
    }

    /** Caption edit manual: stok lama boleh disimpan tanpa identitas agar kepemilikan tidak diterka. */
    public function saveManual(array $input, array $actor, ?string $previewPath = null, ?string $previewName = null): array
    {
        $id = (int)($input['id'] ?? 0);
        $existing = $id > 0 ? $this->find($id) : null;
        if ($id > 0 && !$existing) throw new RuntimeException('Data sisa bahan tidak ditemukan.', 404);
        // Caption standar: Catat Manual selalu memakai plat operasional 120×240 dan area dihitung dari ukuran sisa.
        $input['sheet_width_cm'] = self::SHEET_WIDTH_CM;
        $input['sheet_height_cm'] = self::SHEET_HEIGHT_CM;
        unset($input['remaining_area_pct'], $input['waste_edge_cm']);
        $input['stock_status'] = $existing['stock_status'] ?? 'AVAILABLE';
        $input['cutting_state'] = $existing['cutting_state'] ?? 'CUT';
        // Caption edit: identitas kartu lama dipertahankan ketika editor hanya mengubah ukuran atau foto.
        foreach (['customer_name', 'job_order_number', 'material_owner', 'material_type'] as $field) {
            if ($existing && self::text($input[$field] ?? '') === '') $input[$field] = $existing[$field] ?? '';
        }
        $data = self::normalizeManual($input, false);
        $actorId = (int)($actor['id'] ?? 0) ?: null;
        $actorName = self::text($actor['name'] ?? $actor['username'] ?? 'Operator', 160) ?: 'Operator';

        if ($id > 0) {
            $updates = [
                'customer_name' => $data['customer_name'],
                'job_order_number' => $data['job_order_number'],
                'material_owner' => $data['material_owner'],
                'material_type' => $data['material_type'],
                'thickness_mm' => $data['thickness_mm'],
                'sheet_width_cm' => $data['sheet_width_cm'],
                'sheet_height_cm' => $data['sheet_height_cm'],
                'usable_width_cm' => $data['usable_width_cm'],
                'usable_height_cm' => $data['usable_height_cm'],
                'remaining_area_pct' => $data['remaining_area_pct'],
                'waste_edge_cm' => $data['waste_edge_cm'],
                'stock_status' => $data['stock_status'],
                'cutting_state' => $data['cutting_state'],
                'note' => $data['note'],
                'updated_by' => $actorId,
                'updated_by_name' => $actorName,
            ];
            // Caption preservasi: edit kartu biasa tidak boleh menghapus kontur atau identitas mesin yang tidak ada di form.
            foreach (['geometry_json', 'source_file', 'machine_name', 'profile_text'] as $optionalField) {
                if (array_key_exists($optionalField, $input)) $updates[$optionalField] = $data[$optionalField];
            }
            if ($previewPath) {
                $updates['preview_path'] = $previewPath;
                $updates['preview_original_name'] = self::text($previewName ?? '', 255) ?: null;
            }
            $set = implode(', ', array_map(static fn($key) => "`{$key}`=?", array_keys($updates)));
            $params = array_values($updates);
            $params[] = $id;
            $this->pdo->prepare("UPDATE MaterialRemnants SET {$set} WHERE id=?")->execute($params);
        } else {
            $publicId = self::uuidV4();
            $stmt = $this->pdo->prepare(
                "INSERT INTO MaterialRemnants
                 (public_id, source_type, customer_name, job_order_number, material_owner, material_type, thickness_mm,
                  sheet_width_cm, sheet_height_cm, usable_width_cm, usable_height_cm, remaining_area_pct, waste_edge_cm,
                  stock_status, cutting_state, geometry_json, preview_path, preview_original_name, source_file, machine_name,
                  profile_text, note, created_by, created_by_name, updated_by, updated_by_name)
                 VALUES (?, 'MANUAL', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $publicId, $data['customer_name'], $data['job_order_number'], $data['material_owner'], $data['material_type'],
                $data['thickness_mm'], $data['sheet_width_cm'], $data['sheet_height_cm'], $data['usable_width_cm'],
                $data['usable_height_cm'], $data['remaining_area_pct'], $data['waste_edge_cm'], $data['stock_status'],
                $data['cutting_state'], $data['geometry_json'], $previewPath, self::text($previewName ?? '', 255) ?: null,
                $data['source_file'], $data['machine_name'], $data['profile_text'], $data['note'],
                $actorId, $actorName, $actorId, $actorName,
            ]);
            $id = (int)$this->pdo->lastInsertId();
        }

        $eventId = hash('sha256', 'MANUAL|' . $id . '|' . microtime(true) . '|' . random_bytes(8));
        $this->insertEvent($id, $eventId, 'MANUAL_UPDATE', $actorName, '', $input, date('Y-m-d H:i:s'));
        return $this->find($id) ?? throw new RuntimeException('Data gagal dibaca setelah disimpan.');
    }

    /**
     * Caption webhook: payload WinPy lama maupun bridge PowerShell baru masuk ke
     * sesi plat yang sama dan retry event tidak mengubah data untuk kedua kali.
     */
    public function ingestWebhook(array $payload, ?string $previewPath = null, ?string $previewName = null): array
    {
        $event = strtoupper(self::text($payload['event'] ?? $payload['event_type'] ?? 'UNKNOWN', 50));
        $value = self::text($payload['value'] ?? '', 1000);
        $rawLog = mb_substr(trim((string)($payload['raw_log'] ?? '')), 0, 8000);
        $machine = self::text($payload['machine_name'] ?? 'XC3000S', 120) ?: 'XC3000S';
        $sourceFile = self::text($payload['source_file'] ?? $payload['file_path'] ?? '', 1000);
        if ($sourceFile === '' && $event === 'FILE_LOADED') $sourceFile = $value;
        $eventId = self::eventId($payload);
        $occurredAt = self::occurredAt($payload['occurred_at'] ?? $payload['timestamp'] ?? null);

        $duplicate = $this->pdo->prepare('SELECT material_remnant_id FROM MaterialRemnantEvents WHERE event_id=? LIMIT 1');
        $duplicate->execute([$eventId]);
        $duplicateId = (int)($duplicate->fetchColumn() ?: 0);
        if ($duplicateId > 0) {
            return ['duplicate' => true, 'item' => $this->find($duplicateId)];
        }

        $externalKey = self::text($payload['external_key'] ?? $payload['cut_session_id'] ?? '', 191);
        if ($externalKey === '') {
            $state = $this->pdo->prepare('SELECT external_key, source_file FROM MaterialRemnantMachineState WHERE machine_name=? LIMIT 1');
            $state->execute([$machine]);
            $machineState = $state->fetch(PDO::FETCH_ASSOC) ?: [];
            if ($event !== 'FILE_LOADED') {
                $externalKey = self::text($machineState['external_key'] ?? '', 191);
                if ($sourceFile === '') $sourceFile = self::text($machineState['source_file'] ?? '', 1000);
            }
            if ($externalKey === '') {
                $sessionSeed = $sourceFile ?: ($value ?: $eventId);
                $externalKey = 'xc:' . substr(hash('sha256', $machine . '|' . $sessionSeed . '|' . $occurredAt), 0, 56);
            }
        }

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM MaterialRemnants WHERE external_key=? LIMIT 1 FOR UPDATE');
            $stmt->execute([$externalKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $currentState = $row['cutting_state'] ?? 'NOT_CUT';
            $cuttingState = self::cuttingStateForEvent($event, (string)$currentState);
            $manual = self::normalizeManual($payload, false);

            if ($row) {
                $id = (int)$row['id'];
                $updates = [
                    'cutting_state' => $cuttingState,
                    'last_event_id' => $eventId,
                    'last_event_type' => $event,
                    'last_event_at' => $occurredAt,
                    'machine_name' => $machine,
                    'source_file' => $sourceFile ?: ($row['source_file'] ?? null),
                    'profile_text' => $manual['profile_text'] ?: ($row['profile_text'] ?? null),
                ];
                foreach (['customer_name', 'job_order_number', 'material_owner', 'material_type'] as $field) {
                    if ($manual[$field] !== '') $updates[$field] = $manual[$field];
                }
                if ($manual['thickness_mm']) $updates['thickness_mm'] = $manual['thickness_mm'];
                if ($manual['geometry_json']) $updates['geometry_json'] = $manual['geometry_json'];
                // Caption ukuran mesin: hanya event deteksi ukuran yang boleh mengubah dimensi agar edit manual tidak ditimpa START/FINISH berikutnya.
                if (in_array($event, ['SELECTION', 'SHEET_SIZE'], true)
                    && array_key_exists('sheet_width_cm', $payload)
                    && array_key_exists('sheet_height_cm', $payload)) {
                    $updates['sheet_width_cm'] = $manual['sheet_width_cm'];
                    $updates['sheet_height_cm'] = $manual['sheet_height_cm'];
                    $updates['usable_width_cm'] = array_key_exists('usable_width_cm', $payload)
                        ? $manual['usable_width_cm']
                        : min((float)($row['usable_width_cm'] ?? $manual['sheet_width_cm']), $manual['sheet_width_cm']);
                    $updates['usable_height_cm'] = array_key_exists('usable_height_cm', $payload)
                        ? $manual['usable_height_cm']
                        : min((float)($row['usable_height_cm'] ?? $manual['sheet_height_cm']), $manual['sheet_height_cm']);
                }
                if ($previewPath) {
                    $updates['preview_path'] = $previewPath;
                    $updates['preview_original_name'] = self::text($previewName ?? '', 255) ?: null;
                }
                $set = implode(', ', array_map(static fn($key) => "`{$key}`=?", array_keys($updates)));
                $params = array_values($updates);
                $params[] = $id;
                $this->pdo->prepare("UPDATE MaterialRemnants SET {$set} WHERE id=?")->execute($params);
            } else {
                $stmt = $this->pdo->prepare(
                    "INSERT INTO MaterialRemnants
                     (public_id, source_type, external_key, customer_name, job_order_number, material_owner, material_type,
                      thickness_mm, sheet_width_cm, sheet_height_cm, usable_width_cm, usable_height_cm, remaining_area_pct,
                      stock_status, cutting_state, geometry_json, preview_path, preview_original_name, source_file, machine_name,
                      profile_text, note, last_event_id, last_event_type, last_event_at, created_by_name, updated_by_name)
                     VALUES (?, 'XC3000S', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'XC3000S Webhook', 'XC3000S Webhook')"
                );
                $stmt->execute([
                    self::uuidV4(), $externalKey, $manual['customer_name'], $manual['job_order_number'], $manual['material_owner'],
                    $manual['material_type'], $manual['thickness_mm'], $manual['sheet_width_cm'], $manual['sheet_height_cm'],
                    $manual['usable_width_cm'], $manual['usable_height_cm'], $manual['remaining_area_pct'], $manual['stock_status'],
                    $cuttingState, $manual['geometry_json'], $previewPath, self::text($previewName ?? '', 255) ?: null,
                    $sourceFile ?: null, $machine, $manual['profile_text'], $manual['note'], $eventId, $event, $occurredAt,
                ]);
                $id = (int)$this->pdo->lastInsertId();
            }

            // Caption presence event: event dan heartbeat memakai normalisasi
            // counter yang sama agar klik tombol tidak mereset progres ke nol.
            $machinePayload = $payload;
            $machinePayload['machine_name'] = $machine;
            $machinePayload['external_key'] = $externalKey;
            $machinePayload['source_file'] = $sourceFile;
            $machinePayload['job_order_number'] = self::text($manual['job_order_number'] ?? '', 100);
            $machinePayload['last_event_type'] = $event;
            $this->recordMachineHeartbeat($machinePayload);
            $this->insertEvent($id, $eventId, $event, $value, $rawLog, $payload, $occurredAt);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }

        return ['duplicate' => false, 'item' => $this->find($id)];
    }

    /** Caption audit: payload asli dipertahankan tanpa pernah dieksekusi sebagai perintah. */
    private function insertEvent(int $itemId, string $eventId, string $event, string $value, string $rawLog, array $payload, string $occurredAt): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->pdo->prepare(
            'INSERT IGNORE INTO MaterialRemnantEvents
             (event_id, material_remnant_id, event_type, event_value, raw_log, payload_json, occurred_at)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([$eventId, $itemId, $event, $value ?: null, $rawLog ?: null, $json ?: null, $occurredAt]);
    }

    /** Caption respons: kebutuhan review dan kesiapan nesting dihitung konsisten untuk semua klien. */
    public function present(array $row, bool $includeGeometry = false): array
    {
        foreach (['id', 'created_by', 'updated_by'] as $field) {
            if (isset($row[$field])) $row[$field] = (int)$row[$field];
        }
        foreach (['thickness_mm', 'sheet_width_cm', 'sheet_height_cm', 'usable_width_cm', 'usable_height_cm', 'remaining_area_pct', 'waste_edge_cm'] as $field) {
            $row[$field] = $row[$field] === null ? null : (float)$row[$field];
        }
        $row['needs_review'] = ($row['customer_name'] ?? '') === ''
            || ($row['job_order_number'] ?? '') === ''
            || ($row['material_owner'] ?? '') === ''
            || ($row['material_type'] ?? '') === '';
        $row['nesting_ready'] = !empty($row['geometry_json'])
            && in_array($row['stock_status'] ?? '', ['AVAILABLE', 'PARTIAL'], true)
            && ($row['cutting_state'] ?? '') === 'CUT';
        if (!$includeGeometry) unset($row['geometry_json']);
        $row['has_preview'] = !empty($row['preview_path']);
        unset($row['preview_path']);
        $row['preview_url'] = $row['has_preview'] ? '/japi/material-remnants.php?action=image&id=' . (int)$row['id'] : null;
        return $row;
    }

    /** Caption waktu: epoch WinPy dan ISO PowerShell sama-sama dinormalisasi ke waktu server. */
    private static function occurredAt($value): string
    {
        if (is_numeric($value) && (float)$value > 0) return date('Y-m-d H:i:s', (int)$value);
        $timestamp = $value ? strtotime((string)$value) : false;
        return $timestamp ? date('Y-m-d H:i:s', $timestamp) : date('Y-m-d H:i:s');
    }

    /** Caption identitas: UUID acak membuat URL/kartu tidak bergantung pada nomor urut database. */
    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
