<?php
/**
 * External Job Source API
 *
 * Dashboard JWT:
 * GET  /japi/external-job-api.php?stats=1
 * GET  /japi/external-job-api.php?requests=1&status=PENDING[&source=helmi]
 * GET  /japi/external-job-api.php?id=X
 * GET  /japi/external-job-api.php?sources=1
 * POST /japi/external-job-api.php?sources=1
 * POST /japi/external-job-api.php?source=helmi&scan=1
 * POST /japi/external-job-api.php?id=X&action=update|import|reject|restore
 *
 * External source:
 * POST /japi/external-job-api.php with X-Job-Source-Key or X-API-Key
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/ExternalJob/DxfLengthCalculator.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-API-Key, X-Job-Source-Key');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

const HELMI_SOURCE_NAME = 'HELMI TITANIUM';
const HELMI_SOURCE_SLUG = 'helmi-titanium';
const HELMI_CUSTOMER_NAME = 'Helmi';
const HELMI_CUSTOMER_PHONE = '6281999017895';
const HELMI_SALES_NAME = 'Hamzah Ferdian';
const HELMI_MATERIAL = 'Titanium';
const HELMI_BAHAN_DARI = 'pelanggan';
const HELMI_LINE_RATE = 80;
const HELMI_DEFAULT_THICKNESS = 1.0;
const HELMI_SCAN_COOLDOWN_SECONDS = 45;

function jErr(string $msg, int $code = 400): void {
    ob_clean();
    http_response_code($code);
    echo json_encode(['error' => $msg, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function jOk(array $data = []): void {
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data), JSON_UNESCAPED_UNICODE);
    exit;
}

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

function authJwtOrNull() {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) return null;
    return verifyJwt($m[1], JWT_SECRET) ?: null;
}

function permsOf($jwt): array {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    return is_array($perms) ? $perms : [];
}

function hasPerm($jwt, array $roles): bool {
    return $jwt && (bool)array_intersect(permsOf($jwt), $roles);
}

function requireDashboardAuth(PDO $pdo) {
    $jwt = authJwtOrNull();
    if (!$jwt) jErr('Token tidak valid atau tidak ada', 401);
    enforceInternetAccess($pdo, $jwt);
    return $jwt;
}

function dbHasColumn(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($column));
    return (bool)$stmt->fetch();
}

/** Caption performa: cek katalog ringan menghindari CREATE TABLE berulang pada polling. */
function dbHasTable(PDO $pdo, string $table): bool {
    $stmt = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($table));
    return (bool)$stmt->fetchColumn();
}

function ensureColumn(PDO $pdo, string $table, string $column, string $definition): void {
    if (!dbHasColumn($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN $definition");
    }
}

function ensureTables(PDO $pdo): void {
    // Caption performa: DDL hanya dijalankan saat tabel memang belum tersedia.
    if (!dbHasTable($pdo, 'ExternalJobSources')) {
        $pdo->exec("CREATE TABLE ExternalJobSources (
        id         INT AUTO_INCREMENT PRIMARY KEY,
        name       VARCHAR(120) NOT NULL,
        slug       VARCHAR(80) NOT NULL,
        api_key    VARCHAR(80) NOT NULL,
        is_active  TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_external_source_slug (slug),
        UNIQUE KEY uq_external_source_key (api_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    if (!dbHasTable($pdo, 'ExternalJobRequests')) {
        $pdo->exec("CREATE TABLE ExternalJobRequests (
        id               INT AUTO_INCREMENT PRIMARY KEY,
        source_id        INT NOT NULL,
        source_name      VARCHAR(120) NOT NULL,
        external_id      VARCHAR(160) NULL,
        customer_name    VARCHAR(180) NOT NULL,
        customer_phone   VARCHAR(60) NOT NULL,
        customer_address TEXT NULL,
        work_name        VARCHAR(220) NOT NULL,
        deadline         DATE NULL,
        notes            TEXT NULL,
        items_json       JSON NULL,
        attachments_json JSON NULL,
        raw_payload      JSON NULL,
        status           ENUM('PENDING','IMPORTED','REJECTED') NOT NULL DEFAULT 'PENDING',
        reviewed_by      VARCHAR(120) NULL,
        reviewed_at      DATETIME NULL,
        created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_source_external_id (source_id, external_id),
        KEY idx_status_created (status, created_at),
        KEY idx_source_status (source_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    ensureColumn($pdo, 'ExternalJobSources', 'source_type', "`source_type` VARCHAR(40) NOT NULL DEFAULT 'api' AFTER `slug`");
    ensureColumn($pdo, 'ExternalJobSources', 'folder_path', "`folder_path` VARCHAR(500) NULL AFTER `api_key`");

    ensureColumn($pdo, 'ExternalJobRequests', 'source_type', "`source_type` VARCHAR(40) NOT NULL DEFAULT 'api' AFTER `source_name`");
    ensureColumn($pdo, 'ExternalJobRequests', 'sales_name', "`sales_name` VARCHAR(120) NULL AFTER `customer_address`");
    ensureColumn($pdo, 'ExternalJobRequests', 'material_type', "`material_type` VARCHAR(100) NULL AFTER `work_name`");
    ensureColumn($pdo, 'ExternalJobRequests', 'bahan_dari', "`bahan_dari` VARCHAR(50) NULL AFTER `material_type`");
    ensureColumn($pdo, 'ExternalJobRequests', 'dxf_path', "`dxf_path` VARCHAR(500) NULL AFTER `bahan_dari`");
    ensureColumn($pdo, 'ExternalJobRequests', 'dxf_hash', "`dxf_hash` VARCHAR(64) NULL AFTER `dxf_path`");
    ensureColumn($pdo, 'ExternalJobRequests', 'dxf_mtime', "`dxf_mtime` INT NULL AFTER `dxf_hash`");
    ensureColumn($pdo, 'ExternalJobRequests', 'line_length_cm', "`line_length_cm` DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER `dxf_mtime`");
    ensureColumn($pdo, 'ExternalJobRequests', 'thickness_mm', "`thickness_mm` DECIMAL(5,2) NULL AFTER `line_length_cm`");
    ensureColumn($pdo, 'ExternalJobRequests', 'line_rate', "`line_rate` INT NOT NULL DEFAULT 80 AFTER `thickness_mm`");
    ensureColumn($pdo, 'ExternalJobRequests', 'line_price', "`line_price` INT NOT NULL DEFAULT 0 AFTER `line_rate`");
    ensureColumn($pdo, 'ExternalJobRequests', 'design_fee', "`design_fee` INT NOT NULL DEFAULT 0 AFTER `line_price`");
    ensureColumn($pdo, 'ExternalJobRequests', 'total_price', "`total_price` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `design_fee`");
    ensureColumn($pdo, 'ExternalJobRequests', 'imported_job_id', "`imported_job_id` INT NULL AFTER `reviewed_at`");
    ensureColumn($pdo, 'ExternalJobRequests', 'imported_sq_id', "`imported_sq_id` INT NULL AFTER `imported_job_id`");
}

function randomApiKey(): string {
    return 'bcm_' . bin2hex(random_bytes(18));
}

function slugifySource(string $name): string {
    $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-'));
    return $slug ?: 'source';
}

function ensureSource(PDO $pdo, string $name, string $slug, string $sourceType = 'api', ?string $folderPath = null): array {
    $stmt = $pdo->prepare("SELECT * FROM ExternalJobSources WHERE slug = ? LIMIT 1");
    $stmt->execute([$slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $pdo->prepare("UPDATE ExternalJobSources SET name=?, source_type=?, folder_path=COALESCE(?, folder_path), is_active=1 WHERE id=?")
            ->execute([$name, $sourceType, $folderPath, (int)$row['id']]);
        $stmt->execute([$slug]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    $pdo->prepare("INSERT INTO ExternalJobSources (name, slug, source_type, api_key, folder_path, is_active) VALUES (?,?,?,?,?,1)")
        ->execute([$name, $slug, $sourceType, randomApiKey(), $folderPath]);
    $stmt->execute([$slug]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function ensureDefaultSources(PDO $pdo): void {
    ensureSource($pdo, 'Web Shop', 'web-shop', 'api');
    $dirs = ensureHelmiFolders();
    ensureSource($pdo, HELMI_SOURCE_NAME, HELMI_SOURCE_SLUG, 'helmi_folder', $dirs['production']);
}

function cleanPhone(string $phone): string {
    $phone = preg_replace('/\D+/', '', $phone);
    if (str_starts_with($phone, '0')) $phone = '62' . substr($phone, 1);
    return $phone;
}

function sourceFromKey(PDO $pdo): ?array {
    $key = trim($_SERVER['HTTP_X_JOB_SOURCE_KEY'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '');
    if ($key === '') return null;
    $stmt = $pdo->prepare("SELECT * FROM ExternalJobSources WHERE api_key = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function ensureHelmiFolders(): array {
    $root = FIBER_BASE . '/SYSTEM JOB DASHBOARD/' . HELMI_SOURCE_NAME;
    $master = $root . '/Master Desain';
    $production = $root . '/Produksi';
    foreach ([$root, $master, $production] as $dir) {
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0777, true)) jErr('Gagal membuat folder: ' . $dir, 500);
        }
        @chmod($dir, 0777);
    }
    return ['root' => $root, 'master' => $master, 'production' => $production];
}

function normalizePayload(array $body): array {
    $customer = is_array($body['customer'] ?? null) ? $body['customer'] : [];
    $name = trim((string)($body['customer_name'] ?? $body['nama_pelanggan'] ?? $customer['name'] ?? ''));
    $phone = cleanPhone((string)($body['customer_phone'] ?? $body['phone'] ?? $customer['phone'] ?? ''));
    $address = trim((string)($body['customer_address'] ?? $body['address'] ?? $customer['address'] ?? ''));
    $work = trim((string)($body['work_name'] ?? $body['job_name'] ?? $body['nama_garapan'] ?? $body['title'] ?? ''));
    $deadline = trim((string)($body['deadline'] ?? ''));
    $notes = trim((string)($body['notes'] ?? $body['catatan'] ?? ''));
    $externalId = trim((string)($body['external_id'] ?? $body['order_id'] ?? $body['id'] ?? ''));
    $items = $body['items'] ?? $body['produk'] ?? null;
    $attachments = $body['attachments'] ?? $body['files'] ?? $body['foto'] ?? null;
    $salesName = trim((string)($body['sales_name'] ?? $body['sales'] ?? ''));
    $materialType = trim((string)($body['material_type'] ?? $body['material'] ?? $body['bahan'] ?? ''));
    $bahanDari = trim((string)($body['bahan_dari'] ?? $body['bahan_from'] ?? $body['source_material'] ?? ''));
    $totalPrice = $body['total_price'] ?? $body['grand_total'] ?? $body['total'] ?? 0;

    if ($deadline !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) jErr('Format deadline harus YYYY-MM-DD');
    if ($items !== null && !is_array($items)) jErr('items harus array');
    if ($attachments !== null && !is_array($attachments)) jErr('attachments harus array');

    return [
        'external_id' => $externalId ?: null,
        'customer_name' => $name,
        'customer_phone' => $phone,
        'customer_address' => $address ?: null,
        'sales_name' => $salesName ?: null,
        'work_name' => $work,
        'material_type' => $materialType ?: null,
        'bahan_dari' => $bahanDari ?: null,
        'deadline' => $deadline ?: null,
        'notes' => $notes ?: null,
        'items' => $items,
        'attachments' => $attachments,
        'total_price' => is_numeric($totalPrice) ? (float)$totalPrice : (float)preg_replace('/[^\d.]+/', '', str_replace(',', '.', (string)$totalPrice)),
    ];
}

function dxfPairs(string $path): array {
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if (!$lines) return [];
    $pairs = [];
    $n = count($lines);
    for ($i = 0; $i + 1 < $n; $i += 2) {
        $pairs[] = [trim((string)$lines[$i]), trim((string)$lines[$i + 1])];
    }
    return $pairs;
}

function collectDxfEntity(array $pairs, int &$i): array {
    $raw = [];
    $i++;
    $n = count($pairs);
    while ($i < $n && $pairs[$i][0] !== '0') {
        $raw[] = $pairs[$i];
        $i++;
    }
    return $raw;
}

function dxfFirst(array $raw, string $code, $default = null) {
    foreach ($raw as $p) {
        if ($p[0] === $code) return $p[1];
    }
    return $default;
}

function dxfFloat($value): float {
    return (float)str_replace(',', '.', (string)$value);
}

function dxfSegmentLength(array $a, array $b): float {
    $chord = hypot(($b['x'] ?? 0) - ($a['x'] ?? 0), ($b['y'] ?? 0) - ($a['y'] ?? 0));
    $bulge = (float)($a['bulge'] ?? 0);
    if ($chord <= 0) return 0.0;
    if (abs($bulge) < 1e-9) return $chord;
    $theta = 4 * atan(abs($bulge));
    $radius = $chord / (2 * sin($theta / 2));
    return abs($radius * $theta);
}

function dxfPolylineLength(array $vertices, bool $closed): float {
    $count = count($vertices);
    if ($count < 2) return 0.0;
    $len = 0.0;
    for ($i = 0; $i < $count - 1; $i++) {
        $len += dxfSegmentLength($vertices[$i], $vertices[$i + 1]);
    }
    if ($closed) $len += dxfSegmentLength($vertices[$count - 1], $vertices[0]);
    return $len;
}

function dxfLwPolylineVertices(array $raw): array {
    $vertices = [];
    $cur = null;
    foreach ($raw as [$code, $value]) {
        if ($code === '10') {
            if ($cur !== null && isset($cur['x'], $cur['y'])) $vertices[] = $cur;
            $cur = ['x' => dxfFloat($value), 'y' => 0.0, 'bulge' => 0.0];
        } elseif ($code === '20' && $cur !== null) {
            $cur['y'] = dxfFloat($value);
        } elseif ($code === '42' && $cur !== null) {
            $cur['bulge'] = dxfFloat($value);
        }
    }
    if ($cur !== null && isset($cur['x'], $cur['y'])) $vertices[] = $cur;
    return $vertices;
}

function dxfPolylineEntityLength(array $pairs, int &$i): float {
    $header = collectDxfEntity($pairs, $i);
    $flag = (int)dxfFirst($header, '70', 0);
    $closed = (bool)($flag & 1);
    $vertices = [];
    $n = count($pairs);

    while ($i < $n && $pairs[$i][0] === '0') {
        $type = strtoupper($pairs[$i][1]);
        if ($type === 'VERTEX') {
            $raw = collectDxfEntity($pairs, $i);
            $x = dxfFirst($raw, '10', null);
            $y = dxfFirst($raw, '20', null);
            if ($x !== null && $y !== null) {
                $vertices[] = ['x' => dxfFloat($x), 'y' => dxfFloat($y), 'bulge' => dxfFloat(dxfFirst($raw, '42', 0))];
            }
            continue;
        }
        if ($type === 'SEQEND') {
            $i++;
            break;
        }
        break;
    }

    return dxfPolylineLength($vertices, $closed);
}

function dxfArcDelta(float $startDeg, float $endDeg): float {
    $delta = fmod($endDeg - $startDeg, 360.0);
    if ($delta < 0) $delta += 360.0;
    return $delta ?: 360.0;
}

function dxfLengthCm(string $path): float {
    // Caption: parser lama dipertahankan sebagai helper kompatibilitas, tetapi jalur
    // aktif memakai pembaca streaming agar worker PHP tidak kehabisan memori.
    return \App\ExternalJob\DxfLengthCalculator::calculateCm($path);
}

function inferHelmiThickness(string $filename): ?float {
    $name = strtolower(str_replace(',', '.', $filename));
    if (preg_match('/(^|[^0-9])((?:0\.[68])|(?:1(?:\.0)?))(?:\s*mm)?([^0-9]|$)/', $name, $m)) {
        return round((float)$m[2], 2);
    }
    return null;
}

function helmiWorkName(string $filename): string {
    $base = pathinfo($filename, PATHINFO_FILENAME);
    $base = preg_replace('/\s+/', ' ', str_replace(['_', '-'], ' ', $base));
    return trim($base) ?: 'Garapan Helmi Titanium';
}

function isHolidayDate(PDO $pdo, string $date): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
    try {
        $dt = new DateTime($date);
        $md = $dt->format('m-d');
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM Holidays WHERE date = ? OR (recurring = 1 AND DATE_FORMAT(date, '%m-%d') = ?)");
        $stmt->execute([$date, $md]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Exception $e) {
        return false;
    }
}

function helmiDeadlineFromMtime(PDO $pdo, int $mtime): string {
    $dt = new DateTime('@' . $mtime);
    $dt->setTimezone(new DateTimeZone('Asia/Jakarta'));
    $dt->modify('+2 days');
    $date = $dt->format('Y-m-d');
    $guard = 0;
    while (isHolidayDate($pdo, $date) && $guard++ < 14) {
        $dt->modify('+1 day');
        $date = $dt->format('Y-m-d');
    }
    return $date;
}

function helmiItemPayload(string $workName, float $lineLengthCm, ?float $thickness, int $lineRate, int $linePrice): array {
    $safeThickness = $thickness && $thickness > 0 ? $thickness : HELMI_DEFAULT_THICKNESS;
    return [
        'items' => [[
            'panjang' => $lineLengthCm,
            'lebar' => 1,
            'tebal' => $safeThickness,
            'qty' => 1,
            'opsi' => 'jasa',
            'harga_m2' => 0,
            'harga_pcs' => $linePrice,
            'total' => $linePrice,
            'catatan' => $workName . ' - panjang garis ' . number_format($lineLengthCm, 2, '.', '') . ' cm',
            'pricing_mode' => 'line_length',
            'line_length_cm' => $lineLengthCm,
            'line_rate' => $lineRate,
        ]],
        'pricing_tipe' => 'standar',
        'source' => 'helmi_titanium',
    ];
}

/** Caption: respons scan yang dilewati tetap stabil bagi UI tanpa memulai pekerjaan berat. */
function skippedHelmiScan(string $reason): array {
    return [
        'created' => 0,
        'updated' => 0,
        'skipped' => 0,
        'imported' => 0,
        'import_failed' => 0,
        'ids' => [],
        'job_ids' => [],
        'order_numbers' => [],
        'errors' => [],
        'scan_skipped' => true,
        'skip_reason' => $reason,
    ];
}

/** Caption: kunci lintas worker dan cooldown server mencegah banyak tab Dashboard
 * memindai folder serta mengimpor file yang sama secara bersamaan. */
function scanHelmiFolder(PDO $pdo, array $jwt = [], bool $force = false): array {
    $lockPath = sys_get_temp_dir() . '/dashboard-bcm-helmi-scan.lock';
    $stampPath = sys_get_temp_dir() . '/dashboard-bcm-helmi-scan.last';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) throw new RuntimeException('Kunci scan Helmi tidak dapat dibuka');
    @chmod($lockPath, 0666);
    $locked = false;
    try {
        $locked = @flock($lock, LOCK_EX | LOCK_NB);
        if (!$locked) return skippedHelmiScan('busy');
        if (!$force && is_file($stampPath) && time() - (int)filemtime($stampPath) < HELMI_SCAN_COOLDOWN_SECONDS) {
            return skippedHelmiScan('cooldown');
        }
        $result = scanHelmiFolderUnlocked($pdo, $jwt);
        @touch($stampPath);
        @chmod($stampPath, 0666);
        return $result;
    } finally {
        if ($locked) @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function scanHelmiFolderUnlocked(PDO $pdo, array $jwt = []): array {
    $dirs = ensureHelmiFolders();
    $source = ensureSource($pdo, HELMI_SOURCE_NAME, HELMI_SOURCE_SLUG, 'helmi_folder', $dirs['production']);
    $prodReal = realpath($dirs['production']);
    if (!$prodReal) jErr('Folder Produksi Helmi tidak ditemukan', 500);

    $created = 0;
    $updated = 0;
    $skipped = 0;
    $rows = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($prodReal, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    $latestByPath = $pdo->prepare("SELECT * FROM ExternalJobRequests WHERE dxf_path = ? ORDER BY id DESC LIMIT 1");
    $pendingByPath = $pdo->prepare("SELECT * FROM ExternalJobRequests WHERE dxf_path = ? AND status = 'PENDING' ORDER BY id DESC LIMIT 1");

    foreach ($it as $file) {
        if (!$file->isFile()) continue;
        if (strtolower($file->getExtension()) !== 'dxf') continue;
        $real = $file->getRealPath();
        if (!$real || !str_starts_with($real, rtrim($prodReal, '/') . '/')) { $skipped++; continue; }

        $mtime = $file->getMTime();
        $size = $file->getSize();
        $hash = @sha1_file($real) ?: sha1($real . '|' . $mtime . '|' . $size);
        $externalId = 'helmi:' . sha1($real . '|' . $mtime . '|' . $size . '|' . $hash);
        // Caption: file identik tidak dihitung ulang. Request PENDING tetap masuk
        // antrean retry impor tanpa membaca ulang jutaan baris geometri.
        $latestByPath->execute([$real]);
        $latest = $latestByPath->fetch(PDO::FETCH_ASSOC);
        if ($latest
            && (int)($latest['dxf_mtime'] ?? 0) === $mtime
            && hash_equals((string)($latest['dxf_hash'] ?? ''), $hash)) {
            if (($latest['status'] ?? '') === 'PENDING') {
                $rows[] = (int)$latest['id'];
            } else {
                $skipped++;
            }
            continue;
        }
        $filename = $file->getFilename();
        $workName = helmiWorkName($filename);
        $lineLengthCm = dxfLengthCm($real);
        $thickness = inferHelmiThickness($filename) ?? HELMI_DEFAULT_THICKNESS;
        $linePrice = max(0, (int)round($lineLengthCm * HELMI_LINE_RATE));
        $deadline = helmiDeadlineFromMtime($pdo, $mtime);
        $notes = $workName . ' - panjang garis ' . number_format($lineLengthCm, 2, '.', '') . ' cm';
        $items = helmiItemPayload($workName, $lineLengthCm, $thickness, HELMI_LINE_RATE, $linePrice);
        $raw = [
            'folder_source' => 'helmi_titanium',
            'filename' => $filename,
            'path' => $real,
            'mtime' => $mtime,
            'size' => $size,
            'line_length_cm' => $lineLengthCm,
        ];

        $pendingByPath->execute([$real]);
        $row = $pendingByPath->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $savedWorkName = trim((string)($row['work_name'] ?? '')) ?: $workName;
            $savedDeadline = $row['deadline'] ?: $deadline;
            $savedNotes = trim((string)($row['notes'] ?? '')) ?: $notes;
            $savedThickness = $row['thickness_mm'] !== null ? (float)$row['thickness_mm'] : $thickness;
            if ($savedThickness <= 0) $savedThickness = HELMI_DEFAULT_THICKNESS;
            $oldLineRate = (int)($row['line_rate'] ?? HELMI_LINE_RATE) ?: HELMI_LINE_RATE;
            $oldLinePrice = (int)($row['line_price'] ?? 0);
            $oldAutoLinePrice = (int)round((float)($row['line_length_cm'] ?? 0) * $oldLineRate);
            $savedLinePrice = ($oldLinePrice <= 0 || $oldLinePrice === $oldAutoLinePrice) ? $linePrice : $oldLinePrice;
            $savedDesignFee = max(0, (int)($row['design_fee'] ?? 0));
            $oldTotal = (float)($row['total_price'] ?? 0);
            $oldAutoTotal = $oldLinePrice + $savedDesignFee;
            $savedTotal = ($oldTotal <= 0 || abs($oldTotal - $oldAutoTotal) < 0.01) ? ($savedLinePrice + $savedDesignFee) : $oldTotal;
            $savedItems = helmiItemPayload($savedWorkName, $lineLengthCm, $savedThickness, HELMI_LINE_RATE, $savedLinePrice);

            $pdo->prepare("UPDATE ExternalJobRequests SET
                external_id=?, customer_name=?, customer_phone=?, sales_name=?, work_name=?, material_type=?, bahan_dari=?,
                deadline=?, notes=?, items_json=?, raw_payload=?, source_type='helmi_folder', dxf_hash=?, dxf_mtime=?,
                line_length_cm=?, thickness_mm=?, line_rate=?, line_price=?, total_price=?,
                updated_at=NOW()
                WHERE id=?")
                ->execute([
                    $externalId, HELMI_CUSTOMER_NAME, HELMI_CUSTOMER_PHONE, HELMI_SALES_NAME, $savedWorkName, HELMI_MATERIAL, HELMI_BAHAN_DARI,
                    $savedDeadline, $savedNotes, json_encode($savedItems, JSON_UNESCAPED_UNICODE), json_encode($raw, JSON_UNESCAPED_UNICODE),
                    $hash, $mtime, $lineLengthCm, $savedThickness, HELMI_LINE_RATE, $savedLinePrice, $savedTotal, (int)$row['id'],
                ]);
            $updated++;
            $rows[] = (int)$row['id'];
            continue;
        }

        try {
            $pdo->prepare("INSERT INTO ExternalJobRequests
                (source_id, source_name, source_type, external_id, customer_name, customer_phone, customer_address,
                 sales_name, work_name, material_type, bahan_dari, dxf_path, dxf_hash, dxf_mtime,
                 line_length_cm, thickness_mm, line_rate, line_price, design_fee, total_price,
                 deadline, notes, items_json, raw_payload)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([
                    (int)$source['id'], HELMI_SOURCE_NAME, 'helmi_folder', $externalId, HELMI_CUSTOMER_NAME, HELMI_CUSTOMER_PHONE, null,
                    HELMI_SALES_NAME, $workName, HELMI_MATERIAL, HELMI_BAHAN_DARI, $real, $hash, $mtime,
                    $lineLengthCm, $thickness, HELMI_LINE_RATE, $linePrice, 0, $linePrice,
                    $deadline, $notes, json_encode($items, JSON_UNESCAPED_UNICODE), json_encode($raw, JSON_UNESCAPED_UNICODE),
                ]);
            $created++;
            $rows[] = (int)$pdo->lastInsertId();
        } catch (PDOException $e) {
            if ((string)$e->getCode() === '23000') { $skipped++; continue; }
            throw $e;
        }
    }

    $imported = 0;
    $importFailed = 0;
    $jobIds = [];
    $orders = [];
    $errors = [];
    foreach (array_values(array_unique($rows)) as $requestId) {
        try {
            $pdo->beginTransaction();
            $result = importExternalJob($pdo, (int)$requestId, $jwt, false);
            $pdo->commit();
            $imported++;
            if (!empty($result['job_id'])) $jobIds[] = (int)$result['job_id'];
            if (!empty($result['order_number'])) $orders[] = $result['order_number'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $importFailed++;
            $errors[] = ['id' => (int)$requestId, 'message' => $e->getMessage()];
        }
    }

    if ($created || $updated || $imported || $importFailed) {
        notifySSE('external_job_request_changed', [
            'action' => 'helmi_scan',
            'created' => $created,
            'updated' => $updated,
            'imported' => $imported,
            'failed' => $importFailed,
        ]);
    }
    return [
        'created' => $created,
        'updated' => $updated,
        'skipped' => $skipped,
        'imported' => $imported,
        'import_failed' => $importFailed,
        'ids' => $rows,
        'job_ids' => $jobIds,
        'order_numbers' => $orders,
        'errors' => $errors,
        'folder' => $dirs['production'],
    ];
}

function generateExternalOrderNumber(PDO $pdo): string {
    $today = date('Ymd');
    $prefix = 'JO-' . $today . '-';
    $stmt = $pdo->prepare("SELECT order_number FROM JobDetails WHERE order_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $seq = $last ? ((int)substr($last, -3) + 1) : 1;
    return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
}

function generateExternalPublicKey(PDO $pdo): string {
    $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
    do {
        $key = '';
        for ($i = 0; $i < 7; $i++) $key .= $chars[random_int(0, strlen($chars) - 1)];
        $chk = $pdo->prepare("SELECT COUNT(*) FROM JobDetails WHERE public_key = ?");
        $chk->execute([$key]);
    } while ((int)$chk->fetchColumn() > 0);
    return $key;
}

function addExternalJobHistory(PDO $pdo, int $jobId, ?string $from, string $to, string $by, string $note): void {
    $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
                   VALUES (?,?,?,?,?,NOW())")
        ->execute([$jobId, $from, $to, $by, $note]);
}

function normalizeExternalRow(array $r): array {
    $r['id'] = (int)$r['id'];
    $r['source_id'] = (int)$r['source_id'];
    $r['filename'] = !empty($r['dxf_path']) ? basename((string)$r['dxf_path']) : null;
    $r['dxf_mtime'] = isset($r['dxf_mtime']) ? (int)$r['dxf_mtime'] : null;
    $r['line_length_cm'] = isset($r['line_length_cm']) ? (float)$r['line_length_cm'] : 0;
    $r['thickness_mm'] = $r['thickness_mm'] !== null ? (float)$r['thickness_mm'] : null;
    $r['line_rate'] = isset($r['line_rate']) ? (int)$r['line_rate'] : HELMI_LINE_RATE;
    $r['line_price'] = isset($r['line_price']) ? (int)$r['line_price'] : 0;
    $r['design_fee'] = isset($r['design_fee']) ? (int)$r['design_fee'] : 0;
    $r['total_price'] = isset($r['total_price']) ? (float)$r['total_price'] : 0;
    $r['imported_job_id'] = isset($r['imported_job_id']) ? (int)$r['imported_job_id'] : null;
    $r['imported_sq_id'] = isset($r['imported_sq_id']) ? (int)$r['imported_sq_id'] : null;
    $r['items'] = $r['items_json'] ? json_decode($r['items_json'], true) : [];
    $r['attachments'] = $r['attachments_json'] ? json_decode($r['attachments_json'], true) : [];
    unset($r['items_json'], $r['attachments_json'], $r['raw_payload']);
    return $r;
}

function generateExternalSqNumber(PDO $pdo): string {
    $today = date('Ymd');
    $prefix = 'SQ-' . $today . '-';
    $stmt = $pdo->prepare("SELECT quote_number FROM SalesQuotations WHERE quote_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $seq = $last ? ((int)substr($last, -3) + 1) : 1;
    return $prefix . str_pad($seq, 3, '0', STR_PAD_LEFT);
}

function extRawPayload(array $req): array {
    $raw = json_decode((string)($req['raw_payload'] ?? ''), true);
    return is_array($raw) ? $raw : [];
}

function extPick(array $src, array $keys, $default = null) {
    foreach ($keys as $k) {
        if (array_key_exists($k, $src) && $src[$k] !== null && $src[$k] !== '') return $src[$k];
    }
    return $default;
}

function extNum($value): float {
    if ($value === null || $value === '') return 0.0;
    if (is_string($value)) {
        $s = trim($value);
        if (str_contains($s, ',')) {
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        } else {
            $s = preg_replace('/(?<=\d)\.(?=\d{3}(\D|$))/', '', $s);
        }
        $value = preg_replace('/[^\d.\-]+/', '', $s);
    }
    return (float)$value;
}

function extNormalizeSqItems(array $req, array $raw): array {
    $items = json_decode((string)($req['items_json'] ?? ''), true);
    if (!is_array($items)) $items = [];
    if (isset($items['items']) && is_array($items['items'])) $items = $items['items'];
    if (!$items && isset($raw['items']) && is_array($raw['items'])) $items = $raw['items'];
    if (!$items && isset($raw['produk']) && is_array($raw['produk'])) $items = $raw['produk'];

    $out = [];
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $p = extNum(extPick($it, ['panjang', 'length', 'p', 'P']));
        $l = extNum(extPick($it, ['lebar', 'tinggi', 'height', 'width', 'l', 't', 'L', 'T']));
        $tebal = extNum(extPick($it, ['tebal', 'thickness', 'tb', 'tbl']));
        $qty = max(1, (int)round(extNum(extPick($it, ['qty', 'jumlah', 'quantity', 'pcs'], 1))));
        if ($p <= 0 && $l <= 0 && trim((string)extPick($it, ['name', 'nama', 'title'], '')) !== '') {
            $out[] = [
                'panjang' => '',
                'lebar' => '',
                'tebal' => $tebal ?: '',
                'qty' => $qty,
                'opsi' => extPick($it, ['opsi'], 'bahan'),
                'harga_m2' => extNum(extPick($it, ['harga_m2', 'price_m2'])),
                'harga_pcs' => extNum(extPick($it, ['harga_pcs', 'price', 'unit_price'])),
                'total' => extNum(extPick($it, ['total', 'subtotal'])),
                'catatan' => trim((string)extPick($it, ['catatan', 'notes', 'name', 'nama', 'title'], '')),
            ];
            continue;
        }
        if ($p <= 0 || $l <= 0) continue;
        $hargaM2 = extNum(extPick($it, ['harga_m2', 'price_m2']));
        $hargaPcs = extNum(extPick($it, ['harga_pcs', 'price', 'unit_price']));
        $total = extNum(extPick($it, ['total', 'subtotal']));
        if ($hargaPcs <= 0 && $hargaM2 > 0) $hargaPcs = round(($p * $l / 10000) * $hargaM2);
        if ($total <= 0 && $hargaPcs > 0) $total = round($hargaPcs * $qty);
        $out[] = [
            'panjang' => $p,
            'lebar' => $l,
            'tebal' => $tebal ?: '',
            'qty' => $qty,
            'opsi' => extPick($it, ['opsi'], 'bahan'),
            'harga_m2' => $hargaM2 ?: '',
            'harga_pcs' => $hargaPcs ?: 0,
            'total' => $total ?: 0,
            'catatan' => trim((string)extPick($it, ['catatan', 'notes', 'description'], '')),
        ];
    }
    return $out;
}

function extNormalizeAttachments(array $req, array $raw): array {
    $attachments = json_decode((string)($req['attachments_json'] ?? ''), true);
    if (!is_array($attachments)) $attachments = [];
    if (!$attachments && isset($raw['attachments']) && is_array($raw['attachments'])) $attachments = $raw['attachments'];
    if (!$attachments && isset($raw['files']) && is_array($raw['files'])) $attachments = $raw['files'];
    $out = [];
    foreach ($attachments as $att) {
        if (is_string($att)) {
            $url = trim($att);
        } elseif (is_array($att)) {
            $url = trim((string)extPick($att, ['url', 'path', 'file_url', 'src'], ''));
        } else {
            $url = '';
        }
        if ($url !== '') $out[] = $url;
    }
    return array_values(array_unique($out));
}

function createSqFromExternalRequest(PDO $pdo, int $id, array $jwt): array {
    $stmt = $pdo->prepare("SELECT * FROM ExternalJobRequests WHERE id = ? LIMIT 1 FOR UPDATE");
    $stmt->execute([$id]);
    $req = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$req) jErr('Request tidak ditemukan', 404);
    if ($req['status'] === 'IMPORTED') jErr('Request ini sudah diproses', 409);
    if ($req['status'] === 'REJECTED') jErr('Request ini sudah ditolak', 409);
    if (($req['source_type'] ?? '') === 'helmi_folder') jErr('Helmi Titanium memakai tombol Jadikan Job', 422);

    $raw = extRawPayload($req);
    $items = extNormalizeSqItems($req, $raw);
    $attachments = extNormalizeAttachments($req, $raw);
    $qtyTotal = 0;
    $itemTotal = 0.0;
    foreach ($items as $it) {
        $qtyTotal += max(1, (int)($it['qty'] ?? 1));
        $itemTotal += extNum($it['total'] ?? 0);
    }
    $totalPrice = extNum($req['total_price'] ?? 0);
    if ($totalPrice <= 0) $totalPrice = $itemTotal;

    $sourceLabel = trim((string)($req['source_name'] ?? 'API'));
    $extId = trim((string)($req['external_id'] ?? ''));
    $mitraName = is_array($raw['mitra'] ?? null) ? trim((string)($raw['mitra']['name'] ?? $raw['mitra']['nama'] ?? '')) : trim((string)($raw['mitra_name'] ?? ''));
    $noteParts = [];
    if (!empty($req['notes'])) $noteParts[] = trim((string)$req['notes']);
    $noteParts[] = 'Sumber: ' . $sourceLabel . ($extId !== '' ? ' #' . $extId : '') . ' (request ID ' . $id . ')';
    if ($mitraName !== '') $noteParts[] = 'Mitra: ' . $mitraName;
    if (!empty($req['deadline'])) $noteParts[] = 'Deadline diminta: ' . $req['deadline'];

    $actor = $jwt['name'] ?? $jwt['username'] ?? 'admin';
    $salesName = trim((string)($req['sales_name'] ?? '')) ?: $actor;
    $material = trim((string)($req['material_type'] ?? '')) ?: trim((string)extPick($raw, ['material_type', 'material', 'bahan'], ''));
    $bahanDari = trim((string)($req['bahan_dari'] ?? '')) ?: trim((string)extPick($raw, ['bahan_dari', 'bahan_from', 'source_material'], 'pelanggan'));
    $ukuran = [
        'items' => $items,
        'motif_tipe' => trim((string)extPick($raw, ['motif_tipe', 'motif', 'jenis_motif'], 'standar')) ?: 'standar',
        'source' => 'external_job_request',
        'source_name' => $sourceLabel,
        'external_request_id' => $id,
    ];

    $now = date('Y-m-d H:i:s');
    $quoteNumber = generateExternalSqNumber($pdo);
    $pdo->prepare(
        "INSERT INTO SalesQuotations
         (quote_number, sales_name, customer_name, customer_phone, customer_address, material_type,
          bahan_dari, ukuran_items, qty_total, total_price, extra_charges, diskon, notes, referensi_motif,
          status, createdAt, updatedAt)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
    )->execute([
        $quoteNumber,
        $salesName,
        $req['customer_name'],
        $req['customer_phone'],
        $req['customer_address'] ?? null,
        $material ?: null,
        $bahanDari ?: null,
        json_encode($ukuran, JSON_UNESCAPED_UNICODE),
        $qtyTotal,
        $totalPrice,
        null,
        0,
        implode("\n", $noteParts),
        $attachments ? json_encode($attachments, JSON_UNESCAPED_UNICODE) : null,
        'PENAWARAN',
        $now,
        $now,
    ]);
    $sqId = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE ExternalJobRequests
                   SET status='IMPORTED', imported_sq_id=?, reviewed_by=?, reviewed_at=NOW(), updated_at=NOW()
                   WHERE id=?")
        ->execute([$sqId, $actor, $id]);
    if (function_exists('shopLinkSqFromExternalRequest')) {
        shopLinkSqFromExternalRequest($id, $sqId);
    }

    notifySSE('external_job_request_changed', ['action' => 'created_sq', 'id' => $id, 'sqId' => $sqId]);
    notifySSE('sq_changed', ['action' => 'created', 'id' => $sqId]);

    return ['sq_id' => $sqId, 'quote_number' => $quoteNumber];
}

function importExternalJob(PDO $pdo, int $id, array $jwt, bool $jsonErrors = true): array {
    $fail = function(string $msg, int $code = 400) use ($jsonErrors): void {
        if ($jsonErrors) jErr($msg, $code);
        throw new RuntimeException($msg, $code);
    };

    $stmt = $pdo->prepare("SELECT * FROM ExternalJobRequests WHERE id = ? LIMIT 1 FOR UPDATE");
    $stmt->execute([$id]);
    $req = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$req) $fail('Request tidak ditemukan', 404);
    if ($req['status'] === 'IMPORTED') $fail('Request ini sudah dijadikan job', 409);
    if ($req['status'] === 'REJECTED') $fail('Request ini sudah ditolak', 409);
    if (($req['source_type'] ?? '') !== 'helmi_folder') $fail('Import otomatis baru tersedia untuk Helmi Titanium', 422);

    $dxfPath = (string)($req['dxf_path'] ?? '');
    $realDxf = realpath($dxfPath);
    $dirs = ensureHelmiFolders();
    $prodReal = realpath($dirs['production']);
    if (!$realDxf || !$prodReal || !is_file($realDxf)) $fail('File DXF tidak ditemukan di folder Produksi Helmi', 404);
    if (!str_starts_with($realDxf, rtrim($prodReal, '/') . '/')) $fail('Path DXF di luar folder Produksi Helmi', 400);

    $lineLength = (float)($req['line_length_cm'] ?? 0);
    if ($lineLength <= 0) {
        $lineLength = dxfLengthCm($realDxf);
        if ($lineLength <= 0) $fail('Panjang garis DXF belum bisa dihitung', 422);
    }
    $thickness = $req['thickness_mm'] !== null ? (float)$req['thickness_mm'] : 0;
    if ($thickness <= 0) $thickness = HELMI_DEFAULT_THICKNESS;

    $lineRate = (int)($req['line_rate'] ?? HELMI_LINE_RATE) ?: HELMI_LINE_RATE;
    $designFee = max(0, (int)($req['design_fee'] ?? 0));
    $linePrice = max(0, (int)($req['line_price'] ?? round($lineLength * $lineRate)));
    $totalPrice = max(0, (float)($req['total_price'] ?? 0));
    if ($totalPrice <= 0) $totalPrice = $linePrice + $designFee;
    if ($totalPrice < $designFee) $designFee = 0;
    $lineSubtotal = max(0, (int)round($totalPrice - $designFee));

    $workName = trim((string)($req['work_name'] ?? '')) ?: helmiWorkName(basename($realDxf));
    $notes = trim((string)($req['notes'] ?? '')) ?: ($workName . ' - panjang garis ' . number_format($lineLength, 2, '.', '') . ' cm');
    $items = helmiItemPayload($workName, $lineLength, $thickness, $lineRate, $lineSubtotal);
    $extraCharges = $designFee > 0
        ? [[
            'name' => 'Biaya Desain',
            'amount' => $designFee,
            'note' => 'Helmi Titanium',
            'included' => true,
        ]]
        : [];
    $deadline = $req['deadline'] ?: date('Y-m-d', strtotime('+2 days'));
    $actor = $jwt['name'] ?? $jwt['username'] ?? 'system';
    $now = date('Y-m-d H:i:s');
    $orderNum = generateExternalOrderNumber($pdo);
    $publicKey = generateExternalPublicKey($pdo);

    $pdo->prepare(
        "INSERT INTO JobDetails
         (public_key, order_number, sales_name, assistant_name,
          customer_name, customer_phone, customer_email, customer_address,
          job_name, material_type, bahan_dari, ukuran_items, qty_total, priority,
          status, date_in, deadline, total_price, extra_charges, diskon, dp_amount, is_paid,
          notes, catatan_produksi, createdAt, updatedAt)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
    )->execute([
        $publicKey,
        $orderNum,
        HELMI_SALES_NAME,
        null,
        HELMI_CUSTOMER_NAME,
        HELMI_CUSTOMER_PHONE,
        null,
        null,
        HELMI_MATERIAL . ' total 1pcs - ' . HELMI_CUSTOMER_NAME,
        HELMI_MATERIAL,
        HELMI_BAHAN_DARI,
        json_encode($items, JSON_UNESCAPED_UNICODE),
        1,
        'normal',
        'ANTRI_CUTTING',
        date('Y-m-d'),
        $deadline,
        $totalPrice,
        $extraCharges ? json_encode($extraCharges, JSON_UNESCAPED_UNICODE) : null,
        0,
        0,
        0,
        $notes,
        'Import Helmi Titanium: file DXF sudah matang dan langsung masuk Antri Cutting.',
        $now,
        $now,
    ]);

    $jobId = (int)$pdo->lastInsertId();
    addExternalJobHistory($pdo, $jobId, null, 'ANTRI_CUTTING', $actor, 'Import Helmi Titanium dari folder Produksi');

    $folder = createFiberFolder($pdo, $jobId, HELMI_SALES_NAME, HELMI_CUSTOMER_NAME, '', HELMI_CUSTOMER_PHONE);
    if (!$folder || !is_dir($folder)) throw new RuntimeException('Gagal membuat folder job untuk Helmi');

    $move = moveDxfToJobFolder($pdo, $realDxf, $jobId, $orderNum);
    if (!$move || empty($move['newPath'])) throw new RuntimeException('Gagal memindahkan DXF ke folder job');
    $finalDxf = $move['newPath'];

    $pdo->prepare("INSERT IGNORE INTO FiberDxfAlerts (dxf_path) VALUES (?)")->execute([$finalDxf]);
    if ($finalDxf !== $realDxf) {
        $pdo->prepare("INSERT IGNORE INTO FiberDxfAlerts (dxf_path) VALUES (?)")->execute([$realDxf]);
    }

    $pdo->prepare("UPDATE ExternalJobRequests
                   SET status='IMPORTED', imported_job_id=?, reviewed_by=?, reviewed_at=NOW(),
                       thickness_mm=?, items_json=?, updated_at=NOW()
                   WHERE id=?")
        ->execute([$jobId, $actor, $thickness, json_encode($items, JSON_UNESCAPED_UNICODE), $id]);

    notifySSE('external_job_request_changed', ['action' => 'imported', 'id' => $id, 'jobId' => $jobId]);
    notifySSE('job_changed', ['action' => 'created', 'id' => $jobId, 'status' => 'ANTRI_CUTTING']);
    notifySSE('fiber_changed', ['action' => 'helmi_imported', 'jobId' => $jobId, 'path' => $finalDxf]);

    try { enqueueJobIntegrationSync($pdo, $jobId, true, false); } catch (Exception $e) {}
    try { syncClientOmset($pdo, $jobId); } catch (Exception $e) {}

    return [
        'job_id' => $jobId,
        'order_number' => $orderNum,
        'folder_path' => dirname($finalDxf),
        'dxf_path' => $finalDxf,
        'moved' => (bool)($move['moved'] ?? false),
        'renamed' => (bool)($move['renamed'] ?? false),
    ];
}

$method = $_SERVER['REQUEST_METHOD'];
$pdo = getDB();
ensureTables($pdo);
ensureDefaultSources($pdo);

if ($method === 'POST' && !isset($_GET['sources']) && !isset($_GET['action']) && !isset($_GET['scan'])) {
    $source = sourceFromKey($pdo);
    if (!$source) jErr('API key sumber job tidak valid', 401);
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) jErr('Body JSON tidak valid');
    $p = normalizePayload($body);
    if (!$p['customer_name'] || !$p['customer_phone'] || !$p['work_name']) {
        jErr('customer_name, customer_phone, dan work_name wajib diisi');
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO ExternalJobRequests
            (source_id, source_name, source_type, external_id, customer_name, customer_phone, customer_address,
             sales_name, work_name, material_type, bahan_dari, deadline, notes, items_json, attachments_json, raw_payload, total_price)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute([
            (int)$source['id'],
            $source['name'],
            $source['source_type'] ?? 'api',
            $p['external_id'],
            $p['customer_name'],
            $p['customer_phone'],
            $p['customer_address'],
            $p['sales_name'],
            $p['work_name'],
            $p['material_type'],
            $p['bahan_dari'],
            $p['deadline'],
            $p['notes'],
            $p['items'] === null ? null : json_encode($p['items'], JSON_UNESCAPED_UNICODE),
            $p['attachments'] === null ? null : json_encode($p['attachments'], JSON_UNESCAPED_UNICODE),
            json_encode($body, JSON_UNESCAPED_UNICODE),
            $p['total_price'],
        ]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') jErr('external_id sudah pernah diterima dari sumber ini', 409);
        jErr('Gagal menyimpan request: ' . $e->getMessage(), 500);
    }
    $id = (int)$pdo->lastInsertId();
    notifySSE('external_job_request_changed', ['action' => 'created', 'id' => $id]);
    jOk(['id' => $id, 'status' => 'PENDING']);
}

$jwt = requireDashboardAuth($pdo);
$isAdmin = hasPerm($jwt, ['job_admin']);
$isFinance = hasPerm($jwt, ['job_finance']);
if (!$isAdmin && !$isFinance) jErr('Akses ditolak', 403);

if ($method === 'POST' && isset($_GET['scan']) && strtolower((string)($_GET['source'] ?? '')) === 'helmi') {
    try {
        $forceScan = isset($_GET['force']) && in_array(strtolower((string)$_GET['force']), ['1', 'true', 'yes'], true);
        jOk(scanHelmiFolder($pdo, $jwt, $forceScan));
    } catch (Throwable $e) {
        jErr('Scan Helmi gagal: ' . $e->getMessage(), 500);
    }
}

if ($method === 'GET' && isset($_GET['stats'])) {
    $count = (int)$pdo->query("SELECT COUNT(*) FROM ExternalJobRequests WHERE status = 'PENDING'")->fetchColumn();
    jOk(['count' => $count, 'breakdown' => ['PENDING' => $count]]);
}

if ($method === 'GET' && isset($_GET['sources'])) {
    if (!$isAdmin) jErr('Hanya admin', 403);
    $rows = $pdo->query("SELECT id, name, slug, source_type, api_key, folder_path, is_active, created_at, updated_at FROM ExternalJobSources ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['is_active'] = (int)$r['is_active'];
    }
    jOk(['data' => $rows, 'endpoint' => '/japi/external-job-api.php']);
}

if ($method === 'GET' && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    if (!$id) jErr('id wajib ada');
    $stmt = $pdo->prepare("SELECT * FROM ExternalJobRequests WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) jErr('Request tidak ditemukan', 404);
    jOk(['data' => normalizeExternalRow($row)]);
}

if ($method === 'GET' && isset($_GET['requests'])) {
    $status = strtoupper(trim((string)($_GET['status'] ?? 'PENDING')));
    $valid = ['PENDING','IMPORTED','REJECTED','ALL'];
    if (!in_array($status, $valid, true)) $status = 'PENDING';
    $sourceFilter = strtolower(trim((string)($_GET['source'] ?? '')));
    $sql = "SELECT * FROM ExternalJobRequests";
    $where = [];
    $vals = [];
    if ($status !== 'ALL') {
        $where[] = "status = ?";
        $vals[] = $status;
    }
    if ($sourceFilter === 'helmi') {
        $where[] = "source_type = 'helmi_folder'";
    }
    if ($where) $sql .= " WHERE " . implode(' AND ', $where);
    $sql .= " ORDER BY CASE status WHEN 'PENDING' THEN 0 ELSE 1 END, created_at ASC, id ASC LIMIT 200";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($vals);
    $rows = array_map('normalizeExternalRow', $stmt->fetchAll(PDO::FETCH_ASSOC));
    jOk(['data' => $rows]);
}

if ($method === 'POST' && isset($_GET['sources'])) {
    if (!$isAdmin) jErr('Hanya admin', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $name = trim((string)($body['name'] ?? ''));
    if ($name === '') jErr('Nama sumber wajib diisi');
    $slugBase = slugifySource($body['slug'] ?? $name);
    $slug = $slugBase;
    $i = 2;
    while (true) {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM ExternalJobSources WHERE slug = ?");
        $chk->execute([$slug]);
        if ((int)$chk->fetchColumn() === 0) break;
        $slug = $slugBase . '-' . $i++;
    }
    $key = randomApiKey();
    $pdo->prepare("INSERT INTO ExternalJobSources (name, slug, source_type, api_key, is_active, created_by) VALUES (?,?,?,?,?,?)")
        ->execute([$name, $slug, 'api', $key, !empty($body['is_active']) ? 1 : 1, (int)($jwt['id'] ?? 0) ?: null]);
    jOk(['source' => [
        'id' => (int)$pdo->lastInsertId(),
        'name' => $name,
        'slug' => $slug,
        'source_type' => 'api',
        'api_key' => $key,
        'is_active' => 1,
    ]]);
}

if ($method === 'POST' && isset($_GET['id'], $_GET['action'])) {
    $id = (int)$_GET['id'];
    $action = (string)$_GET['action'];
    if (!$id) jErr('id wajib ada');

    if ($action === 'update') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $stmt = $pdo->prepare("SELECT * FROM ExternalJobRequests WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) jErr('Request tidak ditemukan', 404);
        if ($row['status'] !== 'PENDING') jErr('Hanya request pending yang bisa diedit', 422);

        $workName = trim((string)($body['work_name'] ?? $row['work_name']));
        $notes = trim((string)($body['notes'] ?? $row['notes']));
        $deadline = trim((string)($body['deadline'] ?? $row['deadline']));
        if ($deadline !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) jErr('Format deadline harus YYYY-MM-DD');
        $thickness = array_key_exists('thickness_mm', $body) && $body['thickness_mm'] !== '' ? (float)$body['thickness_mm'] : ($row['thickness_mm'] !== null ? (float)$row['thickness_mm'] : null);
        if (($row['source_type'] ?? '') === 'helmi_folder' && (!$thickness || $thickness <= 0)) $thickness = HELMI_DEFAULT_THICKNESS;
        $designFee = max(0, (int)preg_replace('/\D+/', '', (string)($body['design_fee'] ?? $row['design_fee'] ?? 0)));
        $linePrice = max(0, (int)preg_replace('/\D+/', '', (string)($body['line_price'] ?? $row['line_price'] ?? 0)));
        if ($linePrice <= 0) $linePrice = (int)round((float)$row['line_length_cm'] * ((int)$row['line_rate'] ?: HELMI_LINE_RATE));
        $totalPrice = array_key_exists('total_price', $body)
            ? max(0, (float)preg_replace('/[^\d.]+/', '', str_replace(',', '.', (string)$body['total_price'])))
            : (float)$row['total_price'];
        if ($totalPrice <= 0 || !array_key_exists('total_price', $body)) $totalPrice = $linePrice + $designFee;

        $items = helmiItemPayload($workName ?: helmiWorkName((string)$row['work_name']), (float)$row['line_length_cm'], $thickness, (int)$row['line_rate'], $linePrice);
        $pdo->prepare("UPDATE ExternalJobRequests SET work_name=?, deadline=?, notes=?, thickness_mm=?, line_price=?, design_fee=?, total_price=?, items_json=?, reviewed_by=?, updated_at=NOW() WHERE id=?")
            ->execute([$workName, $deadline ?: null, $notes ?: null, $thickness, $linePrice, $designFee, $totalPrice, json_encode($items, JSON_UNESCAPED_UNICODE), $jwt['name'] ?? $jwt['username'] ?? 'user', $id]);
        notifySSE('external_job_request_changed', ['action' => 'updated', 'id' => $id]);
        $stmt->execute([$id]);
        jOk(['data' => normalizeExternalRow($stmt->fetch(PDO::FETCH_ASSOC))]);
    }

    if ($action === 'import') {
        try {
            $pdo->beginTransaction();
            $result = importExternalJob($pdo, $id, $jwt);
            $pdo->commit();
            jOk($result);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jErr('Gagal import: ' . $e->getMessage(), 500);
        }
    }

    if (in_array($action, ['create_sq', 'sq', 'jadikan_sq'], true)) {
        try {
            $pdo->beginTransaction();
            $result = createSqFromExternalRequest($pdo, $id, $jwt);
            $pdo->commit();
            jOk($result);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jErr('Gagal membuat SQ: ' . $e->getMessage(), 500);
        }
    }

    if (!in_array($action, ['reject', 'restore'], true)) jErr('Action tidak dikenal');
    $status = $action === 'reject' ? 'REJECTED' : 'PENDING';
    $pdo->prepare("UPDATE ExternalJobRequests SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
        ->execute([$status, $jwt['name'] ?? $jwt['username'] ?? 'admin', $id]);
    notifySSE('external_job_request_changed', ['action' => $action, 'id' => $id]);
    jOk(['id' => $id, 'status' => $status]);
}

jErr('Method not allowed', 405);
