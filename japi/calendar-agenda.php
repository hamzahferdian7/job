<?php
/**
 * Calendar External Agenda API
 *
 * GET    /japi/calendar-agenda.php              -> list agenda external
 * GET    /japi/calendar-agenda.php?id=X          -> detail agenda + attachments
 * GET    /japi/calendar-agenda.php?settings=1    -> read create toggle
 * POST   /japi/calendar-agenda.php               -> create agenda
 * POST   /japi/calendar-agenda.php?settings=1    -> update create toggle (admin)
 * POST   /japi/calendar-agenda.php?id=X&action=update|complete|reopen
 * DELETE /japi/calendar-agenda.php?id=X          -> soft delete
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

const AGENDA_UPLOAD_DIR = __DIR__ . '/../designs/calendar-agenda';
const AGENDA_UPLOAD_URL = '/designs/calendar-agenda';
const NON_ADMIN_SETTING_KEY = 'calendar_agenda_non_admin_create_enabled';

function jErr(string $msg, int $code = 400): void {
    ob_clean();
    http_response_code($code);
    echo json_encode(['error' => $msg, 'message' => $msg]);
    exit;
}

function jOk(array $data = []): void {
    ob_clean();
    echo json_encode(array_merge(['success' => true], $data));
    exit;
}

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

function requireAuth() {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jErr('Token tidak ada', 401);
    $jwt = verifyJwt($m[1], JWT_SECRET);
    if (!$jwt) jErr('Token tidak valid', 401);
    return $jwt;
}

function permsOf($jwt): array {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    return is_array($perms) ? $perms : [];
}

function hasPerm($jwt, array $roles): bool {
    return (bool)array_intersect(permsOf($jwt), $roles);
}

function ensureTables(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS CalendarExternalAgendas (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        customer_name   VARCHAR(160) NOT NULL,
        customer_phone  VARCHAR(40) NOT NULL DEFAULT '',
        work_name       VARCHAR(200) NOT NULL,
        deadline        DATE NOT NULL,
        notes           TEXT NULL,
        status          ENUM('ACTIVE','DONE') NOT NULL DEFAULT 'ACTIVE',
        created_by      INT NULL,
        created_by_name VARCHAR(120) NULL,
        completed_at    DATETIME NULL,
        deleted_at      DATETIME NULL,
        created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_deadline (deadline),
        INDEX idx_status_deleted (status, deleted_at),
        INDEX idx_created_by (created_by)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS CalendarExternalAttachments (
        id            INT AUTO_INCREMENT PRIMARY KEY,
        agenda_id     INT NOT NULL,
        file_path     VARCHAR(255) NOT NULL,
        original_name VARCHAR(255) NULL,
        mime_type     VARCHAR(120) NULL,
        size_bytes    INT NOT NULL DEFAULT 0,
        uploaded_by   INT NULL,
        created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_agenda_id (agenda_id),
        CONSTRAINT fk_calendar_agenda_attachment
            FOREIGN KEY (agenda_id) REFERENCES CalendarExternalAgendas(id)
            ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensureAgendaColumn($pdo, 'customer_phone', "VARCHAR(40) NOT NULL DEFAULT '' AFTER customer_name");
}

function ensureAgendaColumn(PDO $pdo, string $column, string $definition): void {
    $stmt = $pdo->prepare("SHOW COLUMNS FROM CalendarExternalAgendas LIKE ?");
    $stmt->execute([$column]);
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE CalendarExternalAgendas ADD COLUMN {$column} {$definition}");
    }
}

function getSetting(PDO $pdo): bool {
    $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key` = ? LIMIT 1");
    $stmt->execute([NON_ADMIN_SETTING_KEY]);
    $value = $stmt->fetchColumn();
    return $value === false ? true : $value !== '0';
}

function ensureDefaultSetting(PDO $pdo): void {
    $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt)
                   VALUES (?, '1', NOW(), NOW())
                   ON DUPLICATE KEY UPDATE `key` = `key`")
        ->execute([NON_ADMIN_SETTING_KEY]);
}

function saveSetting(PDO $pdo, bool $enabled): void {
    $val = $enabled ? '1' : '0';
    $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt)
                   VALUES (?, ?, NOW(), NOW())
                   ON DUPLICATE KEY UPDATE value = VALUES(value), updatedAt = NOW()")
        ->execute([NON_ADMIN_SETTING_KEY, $val]);
}

function canCreateAgenda(PDO $pdo, $jwt): bool {
    if (hasPerm($jwt, ['job_admin'])) return true;
    if (!hasPerm($jwt, ['job_produksi', 'job_finance'])) return false;
    return getSetting($pdo);
}

function canMutateActive($jwt): bool {
    return hasPerm($jwt, ['job_admin', 'job_produksi', 'job_finance']);
}

function fetchAgenda(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare("SELECT * FROM CalendarExternalAgendas WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function normalizeAgenda(array $row, array $attachments = []): array {
    return [
        'id'              => (int)$row['id'],
        'customer_name'   => $row['customer_name'],
        'customer_phone'  => $row['customer_phone'] ?? '',
        'work_name'       => $row['work_name'],
        'deadline'        => $row['deadline'],
        'notes'           => $row['notes'] ?? '',
        'status'          => $row['status'],
        'created_by'      => isset($row['created_by']) ? (int)$row['created_by'] : null,
        'created_by_name' => $row['created_by_name'] ?? '',
        'completed_at'    => $row['completed_at'] ?? null,
        'created_at'      => $row['created_at'] ?? null,
        'updated_at'      => $row['updated_at'] ?? null,
        'attachments'     => $attachments,
    ];
}

function cleanPhone(string $phone): string {
    $phone = preg_replace('/\D+/', '', $phone);
    if (str_starts_with($phone, '0')) $phone = '62' . substr($phone, 1);
    return $phone;
}

function fetchAttachments(PDO $pdo, int $agendaId): array {
    $stmt = $pdo->prepare("SELECT id, file_path, original_name, mime_type, size_bytes, uploaded_by, created_at
                           FROM CalendarExternalAttachments WHERE agenda_id = ? ORDER BY id ASC");
    $stmt->execute([$agendaId]);
    return array_map(function ($r) {
        $r['id'] = (int)$r['id'];
        $r['size_bytes'] = (int)$r['size_bytes'];
        $r['uploaded_by'] = isset($r['uploaded_by']) ? (int)$r['uploaded_by'] : null;
        return $r;
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function uploadAttachments(PDO $pdo, int $agendaId, int $userId): void {
    if (empty($_FILES['attachments'])) return;
    if (!is_dir(AGENDA_UPLOAD_DIR)) @mkdir(AGENDA_UPLOAD_DIR, 0777, true);

    $files = $_FILES['attachments'];
    $count = is_array($files['name']) ? count($files['name']) : 1;
    $allowedExt = ['jpg','jpeg','png','webp','pdf','doc','docx','xls','xlsx'];
    $allowedMime = [
        'image/jpeg', 'image/png', 'image/webp', 'application/pdf',
        'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/octet-stream',
    ];

    for ($i = 0; $i < $count; $i++) {
        $name = is_array($files['name']) ? ($files['name'][$i] ?? '') : ($files['name'] ?? '');
        $tmp  = is_array($files['tmp_name']) ? ($files['tmp_name'][$i] ?? '') : ($files['tmp_name'] ?? '');
        $err  = is_array($files['error']) ? ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) : ($files['error'] ?? UPLOAD_ERR_NO_FILE);
        $size = is_array($files['size']) ? (int)($files['size'][$i] ?? 0) : (int)($files['size'] ?? 0);
        $type = is_array($files['type']) ? ($files['type'][$i] ?? '') : ($files['type'] ?? '');

        if ($err === UPLOAD_ERR_NO_FILE) continue;
        if ($err !== UPLOAD_ERR_OK || !$tmp) jErr('Attachment tidak valid');
        if ($size > 10 * 1024 * 1024) jErr('Attachment maksimal 10MB');

        $orig = basename($name ?: 'attachment');
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) jErr('Format attachment tidak didukung');
        if ($type && !in_array($type, $allowedMime, true)) jErr('Tipe attachment tidak didukung');

        $fname = 'agenda-' . $agendaId . '-' . date('Ymd-His') . '-' . substr(uniqid(), -6) . '.' . $ext;
        $dest = rtrim(AGENDA_UPLOAD_DIR, '/') . '/' . $fname;
        if (!move_uploaded_file($tmp, $dest)) jErr('Gagal menyimpan attachment', 500);
        @chmod($dest, 0644);
        if (str_starts_with((string)$type, 'image/')) {
            jobStampImageTimestamp($dest, 'Agenda Job');
        }

        $pdo->prepare("INSERT INTO CalendarExternalAttachments
            (agenda_id, file_path, original_name, mime_type, size_bytes, uploaded_by)
            VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$agendaId, AGENDA_UPLOAD_URL . '/' . $fname, $orig, $type, $size, $userId ?: null]);
    }
}

$method = $_SERVER['REQUEST_METHOD'];
$jwt = requireAuth();
$pdo = getDB();
enforceInternetAccess($pdo, $jwt);
ensureTables($pdo);
ensureDefaultSetting($pdo);

$id = (int)($_GET['id'] ?? 0);
$action = $_GET['action'] ?? '';

if (isset($_GET['settings'])) {
    if ($method === 'GET') {
        jOk(['settings' => ['non_admin_create_enabled' => getSetting($pdo)]]);
    }
    if ($method === 'POST') {
        if (!hasPerm($jwt, ['job_admin'])) jErr('Hanya admin yang bisa mengubah setting agenda', 403);
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        $enabled = array_key_exists('non_admin_create_enabled', $body)
            ? filter_var($body['non_admin_create_enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;
        if ($enabled === null) jErr('Nilai setting tidak valid');
        saveSetting($pdo, (bool)$enabled);
        notifySSE('calendar_agenda_changed', ['action' => 'settings']);
        jOk(['settings' => ['non_admin_create_enabled' => (bool)$enabled]]);
    }
    jErr('Method not allowed', 405);
}

if ($method === 'GET') {
    if ($id) {
        $row = fetchAgenda($pdo, $id);
        if (!$row) jErr('Agenda tidak ditemukan', 404);
        jOk(['agenda' => normalizeAgenda($row, fetchAttachments($pdo, $id))]);
    }
    $rows = $pdo->query("SELECT * FROM CalendarExternalAgendas WHERE deleted_at IS NULL ORDER BY deadline ASC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $data = array_map(fn($row) => normalizeAgenda($row), $rows);
    jOk(['data' => $data, 'settings' => ['non_admin_create_enabled' => getSetting($pdo)]]);
}

if ($method === 'POST') {
    $userId = (int)($jwt['id'] ?? 0);
    $userName = $jwt['name'] ?? $jwt['username'] ?? 'User';

    if ($id && $action) {
        $row = fetchAgenda($pdo, $id);
        if (!$row) jErr('Agenda tidak ditemukan', 404);

        $isAdmin = hasPerm($jwt, ['job_admin']);
        $isOwner = $userId && (int)$row['created_by'] === $userId;
        if ($action === 'update') {
            if (!$isAdmin && !$isOwner) jErr('Hanya admin atau pembuat agenda yang bisa edit', 403);
            $customer = trim($_POST['customer_name'] ?? '');
            $phone = cleanPhone($_POST['customer_phone'] ?? '');
            $work = trim($_POST['work_name'] ?? '');
            $deadline = trim($_POST['deadline'] ?? '');
            $notes = trim($_POST['notes'] ?? '');
            if (!$customer || !$phone || !$work || !$deadline) jErr('Nama pelanggan, No. HP, nama garapan, dan deadline wajib diisi');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) jErr('Format deadline tidak valid');
            $pdo->prepare("UPDATE CalendarExternalAgendas
                           SET customer_name = ?, customer_phone = ?, work_name = ?, deadline = ?, notes = ?
                           WHERE id = ?")
                ->execute([$customer, $phone, $work, $deadline, $notes, $id]);
            uploadAttachments($pdo, $id, $userId);
            notifySSE('calendar_agenda_changed', ['action' => 'updated', 'id' => $id]);
            $newRow = fetchAgenda($pdo, $id);
            jOk(['agenda' => normalizeAgenda($newRow, fetchAttachments($pdo, $id))]);
        }

        if ($action === 'complete' || $action === 'reopen') {
            if (!canMutateActive($jwt)) jErr('Akses ditolak', 403);
            if ($action === 'complete') {
                $pdo->prepare("UPDATE CalendarExternalAgendas SET status = 'DONE', completed_at = NOW() WHERE id = ?")->execute([$id]);
            } else {
                $pdo->prepare("UPDATE CalendarExternalAgendas SET status = 'ACTIVE', completed_at = NULL WHERE id = ?")->execute([$id]);
            }
            notifySSE('calendar_agenda_changed', ['action' => $action, 'id' => $id]);
            $newRow = fetchAgenda($pdo, $id);
            jOk(['agenda' => normalizeAgenda($newRow, fetchAttachments($pdo, $id))]);
        }

        jErr('Action tidak dikenal');
    }

    if (!canCreateAgenda($pdo, $jwt)) jErr('Pembuatan agenda non-admin sedang dinonaktifkan', 403);

    $customer = trim($_POST['customer_name'] ?? '');
    $phone = cleanPhone($_POST['customer_phone'] ?? '');
    $work = trim($_POST['work_name'] ?? '');
    $deadline = trim($_POST['deadline'] ?? '');
    $notes = trim($_POST['notes'] ?? '');
    if (!$customer || !$phone || !$work || !$deadline) jErr('Nama pelanggan, No. HP, nama garapan, dan deadline wajib diisi');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) jErr('Format deadline tidak valid');

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO CalendarExternalAgendas
            (customer_name, customer_phone, work_name, deadline, notes, created_by, created_by_name)
            VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$customer, $phone, $work, $deadline, $notes, $userId ?: null, $userName]);
        $newId = (int)$pdo->lastInsertId();
        uploadAttachments($pdo, $newId, $userId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jErr('Gagal menyimpan agenda: ' . $e->getMessage(), 500);
    }
    notifySSE('calendar_agenda_changed', ['action' => 'created', 'id' => $newId]);
    $row = fetchAgenda($pdo, $newId);
    jOk(['agenda' => normalizeAgenda($row, fetchAttachments($pdo, $newId))]);
}

if ($method === 'DELETE') {
    if (!$id) jErr('id wajib ada');
    $row = fetchAgenda($pdo, $id);
    if (!$row) jErr('Agenda tidak ditemukan', 404);
    $isAdmin = hasPerm($jwt, ['job_admin']);
    $isOwner = (int)($jwt['id'] ?? 0) && (int)$row['created_by'] === (int)($jwt['id'] ?? 0);
    if (!$isAdmin && !$isOwner) jErr('Hanya admin atau pembuat agenda yang bisa hapus', 403);
    $pdo->prepare("UPDATE CalendarExternalAgendas SET deleted_at = NOW() WHERE id = ?")->execute([$id]);
    notifySSE('calendar_agenda_changed', ['action' => 'deleted', 'id' => $id]);
    jOk(['deleted_id' => $id]);
}

jErr('Method not allowed', 405);
