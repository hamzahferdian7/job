<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function holidaySyncReply(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function holidaySyncDate(mixed $value): ?string
{
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        return null;
    }
    [$year, $month, $day] = array_map('intval', explode('-', $value));
    return checkdate($month, $day, $year) ? $value : null;
}

// Caption: integrasi kalender punya token khusus dan hanya dilayani dari server lokal.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)) {
    holidaySyncReply(403, ['error' => 'Integrasi kalender hanya melayani koneksi lokal.']);
}
$token = $jobCfg('JOB_HOLIDAY_TOKEN');
if ($token === '') {
    // Caption: file rahasia lokal menjaga token tetap di luar source dan environment PHP-FPM.
    $tokenFile = $jobCfg('JOB_HOLIDAY_TOKEN_FILE') ?: '/home/barokah/.barokah-credentials/izin-cepat-job-holiday.token';
    if (str_starts_with($tokenFile, '/') && is_file($tokenFile) && is_readable($tokenFile)) {
        $token = trim((string)file_get_contents($tokenFile, false, null, 0, 257));
    }
}
if (strlen($token) < 32 || strlen($token) > 256) {
    holidaySyncReply(503, ['error' => 'Token integrasi kalender belum dikonfigurasi.']);
}
$supplied = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
if ($supplied === '' || !hash_equals(hash('sha256', $token), hash('sha256', $supplied))) {
    holidaySyncReply(401, ['error' => 'Token integrasi kalender tidak valid.']);
}

$today = new DateTimeImmutable('today', new DateTimeZone('Asia/Jakarta'));
$earliest = $today->format('Y-m-d');
$latest = ((int)$today->format('Y') + 1) . '-12-31';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    holidaySyncReply(405, ['error' => 'Metode tidak didukung.']);
}

try {
    $pdo = getDB(false);
    if ($method === 'GET') {
        $from = holidaySyncDate($_GET['from'] ?? null);
        $through = holidaySyncDate($_GET['through'] ?? null);
        if ($from === null || $through === null || $from < $earliest || $through > $latest || $from > $through) {
            holidaySyncReply(422, ['error' => 'Rentang kalender di luar cakupan sinkronisasi.']);
        }
        // Caption: tanggal berulang dibaca sebagai penanda perlindungan, tanpa disalin ke Kerjoo.
        $query = $pdo->prepare('SELECT id, date, name, recurring FROM Holidays WHERE date BETWEEN ? AND ? OR recurring = 1 ORDER BY date');
        $query->execute([$from, $through]);
        holidaySyncReply(200, ['items' => $query->fetchAll()]);
    }

    $body = json_decode(file_get_contents('php://input', false, null, 0, 8193), true);
    if (!is_array($body) || !array_key_exists('name', $body) || !array_key_exists('expected', $body)) {
        holidaySyncReply(422, ['error' => 'Nama dan keadaan awal kalender wajib dikirim.']);
    }
    $date = holidaySyncDate($body['date'] ?? null);
    if ($date === null || $date < $earliest || $date > $latest) {
        holidaySyncReply(422, ['error' => 'Tanggal di luar cakupan sinkronisasi.']);
    }
    $name = $body['name'];
    if ($name !== null && (!is_string($name) || trim($name) === '' || preg_match('/^.{1,100}$/usD', $name) !== 1)) {
        holidaySyncReply(422, ['error' => 'Nama libur maksimal 100 karakter.']);
    }
    $name = $name === null ? null : trim($name);
    $expected = $body['expected'];
    if ($expected !== null && (!is_array($expected) || !is_int($expected['id'] ?? null) || $expected['id'] <= 0 || !is_string($expected['name'] ?? null))) {
        holidaySyncReply(422, ['error' => 'Keadaan awal kalender tidak valid.']);
    }
    if ($expected !== null) {
        $expected = ['id' => $expected['id'], 'name' => $expected['name']];
    }

    // Caption: kunci baris selama pemeriksaan agar perubahan admin Job tidak tertimpa setelah pratinjau.
    $pdo->beginTransaction();
    $select = $pdo->prepare("SELECT id, date, name, recurring FROM Holidays WHERE date = ? OR (recurring = 1 AND DATE_FORMAT(date, '%m-%d') = ?) FOR UPDATE");
    $select->execute([$date, substr($date, 5)]);
    $current = null;
    foreach ($select->fetchAll() as $row) {
        if ((int)$row['recurring'] === 1) {
            $pdo->rollBack();
            holidaySyncReply(409, ['error' => 'Tanggal ini dilindungi oleh libur berulang di Job.']);
        }
        $currentName = trim((string)$row['name']);
        $current = ['id' => (int)$row['id'], 'name' => $currentName !== '' ? $currentName : 'Hari libur'];
    }
    $currentName = $current['name'] ?? null;
    if ($currentName === $name) {
        $pdo->commit();
        holidaySyncReply(200, ['ok' => true, 'changed' => false]);
    }
    if ($expected !== $current) {
        $pdo->rollBack();
        holidaySyncReply(409, ['error' => 'Kalender Job berubah. Muat data terbaru.']);
    }
    if ($name === null) {
        $pdo->prepare('DELETE FROM Holidays WHERE id = ? AND date = ?')->execute([$current['id'], $date]);
    } elseif ($current === null) {
        $pdo->prepare('INSERT INTO Holidays (date, name, recurring) VALUES (?, ?, 0)')->execute([$date, $name]);
    } else {
        $pdo->prepare('UPDATE Holidays SET name = ? WHERE id = ? AND date = ?')->execute([$name, $current['id'], $date]);
    }
    $pdo->commit();

    // Caption: event yang sama menjaga tampilan kalender dan pengumuman Job ikut diperbarui.
    notifySSE('holidays_changed', []);
    holidaySyncReply(200, ['ok' => true, 'changed' => true]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[HolidaySync] Operasi kalender gagal (' . get_class($error) . ').');
    holidaySyncReply(500, ['error' => 'Job gagal memproses kalender libur.']);
}
