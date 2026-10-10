<?php
declare(strict_types=1);

/**
 * Smoke test runtime API BCM Print Agent tanpa mengirim pekerjaan ke printer.
 *
 * Caption keselamatan: tes hanya berjalan bila tidak ada antrean aktif, memakai
 * satu snapshot HTML bertanda runtime, mensimulasikan callback agent melalui
 * API, lalu menghapus hanya queue/event tes dan memulihkan presence agent.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Order/NotaPriceGuard.php';
require_once dirname(__DIR__) . '/app/PrintAgent/PrintQueueService.php';

use App\Order\NotaPriceGuard;

/** Caption assertion runtime: setiap kegagalan menyebut titik kontrak yang benar-benar rusak. */
function printRuntimeAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

/** Caption JWT lokal: token satu menit hanya dipakai ke endpoint localhost selama smoke test. */
function printRuntimeJwt(array $payload): string
{
    $encode = static fn(array $value): string => rtrim(strtr(base64_encode(json_encode($value)), '+/', '-_'), '=');
    $header = $encode(['alg' => 'HS256', 'typ' => 'JWT']);
    $body = $encode(array_merge($payload, ['exp' => time() + 60]));
    $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $header . '.' . $body, JWT_SECRET, true)), '+/', '-_'), '=');
    return $header . '.' . $body . '.' . $signature;
}

/** Caption HTTP runtime: status dan body dikembalikan tanpa pernah mencetak JWT atau token agent. */
function printRuntimeRequest(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $headerLines = [];
    foreach ($headers as $name => $value) $headerLines[] = $name . ': ' . $value;
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headerLines) . "\r\n",
        'content' => $body ?? '',
        'ignore_errors' => true,
        'timeout' => 15,
    ]]);
    $responseBody = file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header ?? [];
    preg_match('/\s(\d{3})\s/', (string)($responseHeaders[0] ?? ''), $match);
    return [
        'status' => (int)($match[1] ?? 0),
        'headers' => $responseHeaders,
        'body' => $responseBody === false ? '' : $responseBody,
        'json' => json_decode($responseBody === false ? '' : $responseBody, true),
    ];
}

$pdo = getDB(false);
$service = new PrintQueueService($pdo);
$service->ensureSchema();
$activeCount = (int)$pdo->query("SELECT COUNT(*) FROM PrintQueue WHERE status IN ('QUEUED','CLAIMED','PRINTING')")->fetchColumn();
printRuntimeAssert($activeCount === 0, 'Smoke test dihentikan karena terdapat antrean cetak aktif.');

$jobs = $pdo->query("SELECT id, order_number, ukuran_items FROM JobDetails WHERE status != 'DELETE' ORDER BY id DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
$job = null;
foreach ($jobs as $candidate) {
    if (!NotaPriceGuard::missingPriceRows($candidate['ukuran_items'] ?? '[]')) {
        $job = $candidate;
        break;
    }
}
printRuntimeAssert((bool)$job, 'Tidak ada Job lengkap yang aman dipakai untuk smoke test antrean.');

$runtimeAgentKey = 'printer-runtime-check';
$runtimePrinter = 'BCM Runtime - Tidak Ada Printer Fisik';
$agentToken = bin2hex(random_bytes(32));
$agentStmt = $pdo->prepare('SELECT * FROM PrintAgents WHERE agent_key=? LIMIT 1');
$agentStmt->execute([$runtimeAgentKey]);
$agentBefore = $agentStmt->fetch(PDO::FETCH_ASSOC);
$service->provisionAgent($runtimeAgentKey, 'Printer Runtime Check', $agentToken);
$agentStmt->execute([$runtimeAgentKey]);
$runtimeAgent = $agentStmt->fetch(PDO::FETCH_ASSOC);
printRuntimeAssert((bool)$runtimeAgent, 'Record agent runtime tidak dapat dibuat.');
$service->heartbeat((int)$runtimeAgent['id'], [
    'computer_name' => 'runtime-check',
    'app_version' => 'runtime-only',
    'default_printer' => $runtimePrinter,
    'printers' => [$runtimePrinter],
    'status' => 'IDLE',
]);

$baseUrl = rtrim(getenv('PRINT_AGENT_RUNTIME_URL') ?: 'http://127.0.0.1:3003', '/');
$apiUrl = $baseUrl . '/japi/print-agent.php';
$adminJwt = printRuntimeJwt(['id' => 0, 'name' => 'BCM Print Runtime', 'permissions' => ['job_admin'], 'role' => 'ADMIN']);
$dashboardHeaders = ['Authorization' => 'Bearer ' . $adminJwt, 'Content-Type' => 'application/json'];
$agentHeaders = [
    'X-Print-Agent-Key' => $runtimeAgentKey,
    'X-Print-Agent-Token' => $agentToken,
    'Content-Type' => 'application/json',
];
$publicId = '';

try {
    $presence = printRuntimeRequest('POST', $apiUrl . '?agent=1&action=presence', $agentHeaders, json_encode(['active_job_id' => '']));
    printRuntimeAssert($presence['status'] === 200 && ($presence['json']['presence']['online'] ?? false) === true, 'Absen ringan agent gagal.');

    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family:Arial}</style></head><body><h1>BCM PRINT RUNTIME</h1><p>Snapshot ini hanya menguji API dan tidak dikirim ke printer fisik.</p><script>throw new Error("harus dibuang")</script></body></html>';
    $enqueue = printRuntimeRequest('POST', $apiUrl . '?action=enqueue', $dashboardHeaders, json_encode([
        'source_kind' => 'JOB',
        'source_id' => (int)$job['id'],
        'document_type' => 'nota',
        'document_title' => 'BCM PRINT RUNTIME ' . ($job['order_number'] ?? ''),
        'document_html' => $html,
        'copies' => 1,
        'printer_name' => $runtimePrinter,
        'request_device_id' => '0123456789abcdef0123456789abcdef',
    ]));
    printRuntimeAssert($enqueue['status'] === 201 && ($enqueue['json']['success'] ?? false) === true, 'Endpoint enqueue gagal.');
    $publicId = (string)($enqueue['json']['job']['public_id'] ?? '');
    printRuntimeAssert((bool)preg_match('/^[a-f0-9]{32}$/', $publicId), 'Public ID enqueue tidak valid.');

    $claim = printRuntimeRequest('POST', $apiUrl . '?agent=1&action=claim', $agentHeaders, '{}');
    printRuntimeAssert($claim['status'] === 200 && ($claim['json']['job']['public_id'] ?? '') === $publicId, 'Agent tidak memperoleh queue runtime yang dibuat.');

    $document = printRuntimeRequest('GET', $apiUrl . '?agent=1&action=document&id=' . rawurlencode($publicId), $agentHeaders);
    printRuntimeAssert($document['status'] === 200 && str_contains($document['body'], 'BCM PRINT RUNTIME'), 'Agent gagal mengunduh snapshot HTML.');
    printRuntimeAssert(!str_contains(strtolower($document['body']), '<script'), 'Sanitasi runtime masih meloloskan script.');
    $checksumHeader = '';
    foreach ($document['headers'] as $header) if (stripos($header, 'X-Document-SHA256:') === 0) $checksumHeader = trim(substr($header, strlen('X-Document-SHA256:')));
    printRuntimeAssert(hash_equals(hash('sha256', $document['body']), $checksumHeader), 'Checksum response dokumen tidak cocok.');

    foreach ([
        ['PRINTING', 'Simulasi masuk spooler tanpa printer fisik.', false],
        ['PRINTING', 'Printer Runtime: Kertas habis atau salah dimasukkan.', true],
        ['PRINTING', 'Printer Runtime kembali siap. Proses cetak dilanjutkan.', false],
        ['COMPLETED', 'Simulasi selesai spooler tanpa printer fisik.', false],
    ] as [$status, $message, $printerError]) {
        $callback = printRuntimeRequest('POST', $apiUrl . '?agent=1&action=status', $agentHeaders, json_encode([
            'id' => $publicId,
            'status' => $status,
            'message' => $message,
            'agent_job_ref' => 'runtime-only.pdf',
            'printer_error' => $printerError,
        ]));
        printRuntimeAssert($callback['status'] === 200 && ($callback['json']['job']['status'] ?? '') === $status, "Callback {$status} gagal.");
        if ($printerError) printRuntimeAssert(str_contains((string)($callback['json']['job']['last_error'] ?? ''), 'Kertas habis'), 'Error printer aktif tidak tampil pada respons Dashboard.');
        if ($status === 'PRINTING' && !$printerError) printRuntimeAssert(empty($callback['json']['job']['last_error']), 'Error printer lama tidak bersih setelah kondisi pulih.');
    }

    $dismiss = printRuntimeRequest('POST', $apiUrl . '?action=dismiss&id=' . rawurlencode($publicId), $dashboardHeaders, '{}');
    printRuntimeAssert($dismiss['status'] === 200 && ($dismiss['json']['job']['status'] ?? '') === 'DISMISSED', 'Penutupan kartu proses runtime gagal.');
    $eventCountStmt = $pdo->prepare('SELECT COUNT(*) FROM PrintQueueEvents e JOIN PrintQueue q ON q.id=e.print_queue_id WHERE q.public_id=?');
    $eventCountStmt->execute([$publicId]);
    printRuntimeAssert((int)$eventCountStmt->fetchColumn() >= 5, 'Histori lifecycle runtime tidak lengkap.');

    $badToken = printRuntimeRequest('GET', $apiUrl . '?agent=1&action=health', [
        'X-Print-Agent-Key' => $runtimeAgentKey,
        'X-Print-Agent-Token' => 'token-salah-yang-tidak-boleh-diterima',
    ]);
    printRuntimeAssert($badToken['status'] === 401, 'API menerima token agent yang salah.');

    $wake = printRuntimeRequest('POST', $apiUrl . '?action=command', $dashboardHeaders, json_encode([
        'agent_key' => $runtimeAgentKey,
        'command' => 'WAKE',
    ]));
    printRuntimeAssert($wake['status'] === 200 && ($wake['json']['control']['command'] ?? '') === 'WAKE', 'Admin gagal mengantrekan perintah wake.');
    $poll = printRuntimeRequest('POST', $apiUrl . '?agent=1&action=command-poll', $agentHeaders, json_encode(['watchdog_version' => 'runtime-test']));
    printRuntimeAssert($poll['status'] === 200 && ($poll['json']['control']['command'] ?? '') === 'WAKE', 'Watchdog gagal mengambil perintah wake.');
    $ack = printRuntimeRequest('POST', $apiUrl . '?agent=1&action=command-ack', $agentHeaders, json_encode([
        'command' => 'WAKE',
        'success' => true,
        'message' => 'Simulasi wake tanpa membuka proses.',
    ]));
    printRuntimeAssert($ack['status'] === 200 && ($ack['json']['control']['acknowledged'] ?? false) === true, 'ACK watchdog gagal.');

    $updateFile = printRuntimeRequest('GET', $apiUrl . '?agent=1&action=update-file&name=bcm_print_agent.py', $agentHeaders);
    $updateChecksum = '';
    foreach ($updateFile['headers'] as $header) if (stripos($header, 'X-File-SHA256:') === 0) $updateChecksum = trim(substr($header, strlen('X-File-SHA256:')));
    printRuntimeAssert($updateFile['status'] === 200 && hash_equals(hash('sha256', $updateFile['body']), $updateChecksum), 'File remote update atau checksum tidak valid.');

    $salesJwt = printRuntimeJwt(['id' => 99, 'name' => 'Bukan Admin', 'permissions' => ['job_finance'], 'role' => 'SALES']);
    $deniedCommand = printRuntimeRequest('POST', $apiUrl . '?action=command', [
        'Authorization' => 'Bearer ' . $salesJwt,
        'Content-Type' => 'application/json',
    ], json_encode(['agent_key' => $runtimeAgentKey, 'command' => 'WAKE']));
    printRuntimeAssert($deniedCommand['status'] === 403, 'Role non-admin dapat mengontrol Print Agent.');

    $disconnect = printRuntimeRequest('POST', $apiUrl . '?agent=1&action=disconnect', $agentHeaders, '{}');
    printRuntimeAssert($disconnect['status'] === 200 && ($disconnect['json']['presence']['online'] ?? true) === false, 'Notifikasi tutup agent gagal.');
    $offlineStmt = $pdo->prepare('SELECT status, last_seen_at FROM PrintAgents WHERE agent_key=? LIMIT 1');
    $offlineStmt->execute([$runtimeAgentKey]);
    $offlineAgent = $offlineStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    printRuntimeAssert(($offlineAgent['status'] ?? '') === 'OFFLINE' && empty($offlineAgent['last_seen_at']), 'Server tidak menyimpan status offline langsung.');

    echo "print-agent-runtime: antrean, error, presence, offline langsung, wake admin, ACK, dan update checksum lulus\n";
} finally {
    if ($publicId !== '') {
        $idStmt = $pdo->prepare('SELECT id FROM PrintQueue WHERE public_id=? LIMIT 1');
        $idStmt->execute([$publicId]);
        $queueId = (int)($idStmt->fetchColumn() ?: 0);
        if ($queueId > 0) $pdo->prepare('DELETE FROM PrintQueueEvents WHERE print_queue_id=?')->execute([$queueId]);
        $pdo->prepare('DELETE FROM PrintQueue WHERE public_id=?')->execute([$publicId]);
    }
    if ($agentBefore) {
        $pdo->prepare(
            'UPDATE PrintAgents SET display_name=?, token_hash=?, computer_name=?, app_version=?, default_printer=?, printers_json=?, status=?,
             last_error=?, last_seen_at=?, created_at=?, updated_at=? WHERE id=?'
        )->execute([
            $agentBefore['display_name'], $agentBefore['token_hash'], $agentBefore['computer_name'], $agentBefore['app_version'], $agentBefore['default_printer'],
            $agentBefore['printers_json'], $agentBefore['status'], $agentBefore['last_error'],
            $agentBefore['last_seen_at'], $agentBefore['created_at'], $agentBefore['updated_at'], (int)$agentBefore['id'],
        ]);
    } elseif (!empty($runtimeAgent['id'])) {
        $pdo->prepare('DELETE FROM PrintAgents WHERE id=?')->execute([(int)$runtimeAgent['id']]);
    }
}
