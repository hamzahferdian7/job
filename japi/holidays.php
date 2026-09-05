<?php
/**
 * CRUD /japi/holidays
 * GET    → list all holidays (optional ?year=2026)
 * POST   → add holiday {date, name, recurring}
 * DELETE → ?id=N delete holiday
 * GET/POST ?schedule=1 → baca/simpan jam penjemputan dan jadwal lembur
 * GET/POST ?delivery_schedule=1 → baca/simpan hari dan jam armada pengantaran
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig      = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    if (!hash_equals($expected, $sig)) return false;
    $payload  = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && $payload['exp'] < time())) return false;
    return $payload;
}

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
$user = verifyJwt($m[1], JWT_SECRET);
if (!$user) jsonErr('Token tidak valid', 401);

$pdo = getDB();
enforceInternetAccess($pdo, $user);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (isset($_GET['delivery_schedule'])) {
        echo json_encode(['schedule' => deliveryScheduleFromDatabase($pdo)], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (isset($_GET['schedule'])) {
        echo json_encode(['schedule' => readyPickupScheduleFromDatabase($pdo)], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $year = $_GET['year'] ?? null;
    if ($year) {
        // Return holidays for specific year (including recurring from any year)
        $stmt = $pdo->prepare("SELECT id, date, name, recurring FROM Holidays WHERE YEAR(date) = ? OR recurring = 1 ORDER BY date");
        $stmt->execute([$year]);
    } else {
        $stmt = $pdo->query("SELECT id, date, name, recurring FROM Holidays ORDER BY date DESC");
    }
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// POST and DELETE require admin
$isAdmin = ($user['role'] ?? '') === 'ADMIN';
if (!$isAdmin) jsonErr('Hanya admin yang bisa mengelola hari libur', 403);

if ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);

    if (isset($_GET['delivery_schedule'])) {
        // Caption: hari armada disimpan terpusat agar form dan pesan pelanggan selalu sama.
        $schedule = deliveryNormalizeSchedule(is_array($body['schedule'] ?? null) ? $body['schedule'] : []);
        $pdo->prepare(
            "INSERT INTO Settings (`key`, value, createdAt, updatedAt)
             VALUES (?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE value = VALUES(value), updatedAt = NOW()"
        )->execute([
            DELIVERY_SCHEDULE_SETTING_KEY,
            json_encode($schedule, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        notifySSE('delivery_schedule_changed', []);
        echo json_encode(['ok' => true, 'schedule' => $schedule], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (isset($_GET['schedule'])) {
        // Caption: simpan satu dokumen jadwal tervalidasi agar UI dan pengirim WA selalu sejalan.
        $schedule = readyPickupNormalizeSchedule(is_array($body['schedule'] ?? null) ? $body['schedule'] : []);
        $pdo->prepare(
            "INSERT INTO Settings (`key`, value, createdAt, updatedAt)
             VALUES (?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE value = VALUES(value), updatedAt = NOW()"
        )->execute([
            READY_PICKUP_SCHEDULE_SETTING_KEY,
            json_encode($schedule, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        notifySSE('pickup_schedule_changed', []);
        echo json_encode(['ok' => true, 'schedule' => $schedule], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $date = trim($body['date'] ?? '');
    $name = trim($body['name'] ?? '');
    $recurring = !empty($body['recurring']) ? 1 : 0;

    if (!$date || !$name) jsonErr('Tanggal dan nama libur wajib diisi');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) jsonErr('Format tanggal harus YYYY-MM-DD');

    $stmt = $pdo->prepare("INSERT INTO Holidays (date, name, recurring) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE name = VALUES(name), recurring = VALUES(recurring)");
    $stmt->execute([$date, $name, $recurring]);
    $id = $pdo->lastInsertId();
    notifySSE('holidays_changed', []);

    echo json_encode(['ok' => true, 'id' => (int)$id, 'date' => $date, 'name' => $name, 'recurring' => $recurring]);
    exit;
}

if ($method === 'DELETE') {
    $id = $_GET['id'] ?? null;
    if (!$id) jsonErr('ID libur wajib diisi');
    $stmt = $pdo->prepare("DELETE FROM Holidays WHERE id = ?");
    $stmt->execute([$id]);
    notifySSE('holidays_changed', []);
    echo json_encode(['ok' => true]);
    exit;
}

jsonErr('Method not allowed', 405);
