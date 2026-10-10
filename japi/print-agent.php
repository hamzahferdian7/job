<?php
declare(strict_types=1);

/**
 * API antrean dan aplikasi Windows BCM Print Agent.
 *
 * Caption akses: pengguna Dashboard memakai JWT sesuai hak cetaknya, sedangkan
 * komputer kantor memakai token perangkat khusus yang hanya disimpan sebagai
 * hash di database dan sebagai file secret di folder Property.
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/PrintAgent/PrintQueueService.php';
require_once dirname(__DIR__) . '/app/Order/NotaPriceGuard.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Print-Agent-Key, X-Print-Agent-Token');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/** Caption respons: warning PHP tidak boleh merusak JSON yang dibaca dashboard atau agent Windows. */
function printAgentError(string $message, int $code = 400): void
{
    ob_clean();
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $message, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Caption respons sukses: envelope tetap sama untuk polling, enqueue, dan callback status. */
function printAgentOk(array $payload = [], int $code = 200): void
{
    ob_clean();
    http_response_code($code);
    echo json_encode(array_merge(['success' => true], $payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Caption JWT: signature dan waktu kedaluwarsa diperiksa sebelum hak cetak dievaluasi. */
function printAgentVerifyJwt(string $token)
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $signature = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $signature)) return false;
    $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
    if (!$payload || (isset($payload['exp']) && (int)$payload['exp'] < time())) return false;
    return $payload;
}

/** Caption dashboard: semua akun harus autentik; endpoint enqueue tetap mengulang pemeriksaan role terhadap sumber dokumen. */
function printAgentRequireDashboard(PDO $pdo): array
{
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $match)) printAgentError('Token Dashboard tidak ada.', 401);
    $jwt = printAgentVerifyJwt($match[1]);
    if (!$jwt) printAgentError('Token Dashboard tidak valid.', 401);
    enforceInternetAccess($pdo, $jwt);
    return $jwt;
}

/** Caption input: payload non-object ditolak agar status dan ID tidak ditafsirkan secara ambigu. */
function printAgentInput(): array
{
    $body = json_decode(file_get_contents('php://input') ?: '{}', true);
    if (!is_array($body)) printAgentError('Payload JSON tidak valid.', 422);
    return $body;
}

/** Caption token header: secret tidak pernah diterima lewat query string sehingga tidak tercatat di access log URL. */
function printAgentRequireMachine(PrintQueueService $service): array
{
    $key = trim((string)($_SERVER['HTTP_X_PRINT_AGENT_KEY'] ?? ''));
    $token = trim((string)($_SERVER['HTTP_X_PRINT_AGENT_TOKEN'] ?? ''));
    return $service->authenticateAgent($key, $token);
}

/** Caption file atomik: paket Fiber tidak pernah terlihat setengah terpasang saat www-data memperbaruinya. */
function printAgentAtomicWrite(string $targetRoot, string $name, string $contents, int $mode): array
{
    $target = $targetRoot . DIRECTORY_SEPARATOR . $name;
    $temporary = $targetRoot . DIRECTORY_SEPARATOR . '.' . $name . '.tmp-' . bin2hex(random_bytes(6));
    if (file_put_contents($temporary, $contents, LOCK_EX) === false) {
        throw new RuntimeException('Gagal menulis sementara: ' . $name, 500);
    }
    @chmod($temporary, $mode);
    if (!rename($temporary, $target)) {
        @unlink($temporary);
        throw new RuntimeException('Gagal memasang file: ' . $name, 500);
    }
    @chmod($target, $mode);
    return [
        'name' => $name,
        'path' => $target,
        'sha256' => hash_file('sha256', $target),
        'size' => filesize($target),
    ];
}

/** Caption pembaruan agent: watchdog hanya dapat mengambil artefak bernama tetap dan menerima checksum untuk verifikasi lokal. */
function printAgentServeUpdateFile(string $name): void
{
    $allowed = ['bcm_print_agent.py', 'bcm_print_agent_watchdog.py', 'bcm_print_agent.ps1', 'README.txt'];
    if (!in_array($name, $allowed, true)) printAgentError('File pembaruan Print Agent tidak diizinkan.', 404);
    $root = realpath(JOB_ROOT . '/scripts/windows/print-agent');
    $source = $root ? realpath($root . DIRECTORY_SEPARATOR . $name) : false;
    if (!$root || !$source || !str_starts_with($source, $root . DIRECTORY_SEPARATOR) || !is_file($source)) {
        printAgentError('File pembaruan Print Agent tidak tersedia.', 404);
    }
    $contents = file_get_contents($source);
    if ($contents === false || $contents === '') printAgentError('File pembaruan Print Agent kosong.', 500);
    ob_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . strlen($contents));
    header('X-File-SHA256: ' . hash('sha256', $contents));
    header('Cache-Control: private, no-store, no-transform');
    header('X-Content-Type-Options: nosniff');
    echo $contents;
    exit;
}

/**
 * Caption deployment: admin memasang paket siap klik ke lokasi tetap
 * Property/BCM Print Agent; path dari request tidak pernah dijadikan target.
 */
function printAgentInstallPackage(PrintQueueService $service): array
{
    $sourceRoot = realpath(JOB_ROOT . '/scripts/windows/print-agent');
    $fiberRoot = realpath(FIBER_BASE);
    if (!$sourceRoot || !$fiberRoot) throw new RuntimeException('Source Print Agent atau folder Fiber tidak tersedia.', 500);
    $targetDirectory = FIBER_BASE . '/SYSTEM JOB DASHBOARD/Property/BCM Print Agent';
    if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0775, true) && !is_dir($targetDirectory)) {
        throw new RuntimeException('Folder Property/BCM Print Agent tidak dapat dibuat.', 500);
    }
    @chmod(dirname($targetDirectory), 02775);
    @chmod($targetDirectory, 02775);
    $targetRoot = realpath($targetDirectory);
    if (!$targetRoot || !str_starts_with($targetRoot, $fiberRoot . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('Target Print Agent berada di luar folder Fiber.', 500);
    }

    $sourceFiles = [
        'bcm_print_agent.py',
        'bcm_print_agent_watchdog.py',
        'bcm_print_agent.ps1',
        'INSTALL DAN JALANKAN.bat',
        'README.txt',
    ];
    $artifacts = [];
    foreach ($sourceFiles as $name) {
        $source = realpath($sourceRoot . DIRECTORY_SEPARATOR . $name);
        if (!$source || !str_starts_with($source, $sourceRoot . DIRECTORY_SEPARATOR) || !is_file($source)) {
            throw new RuntimeException('Artefak Print Agent tidak lengkap: ' . $name, 500);
        }
        $contents = file_get_contents($source);
        if ($contents === false || $contents === '') throw new RuntimeException('Artefak Print Agent kosong: ' . $name, 500);
        $artifacts[$name] = $contents;
    }

    $agentKey = 'printer-kantor';
    $displayName = 'Printer Kantor';
    $tokenFile = $targetRoot . '/.bcm-print-agent-token';
    $token = is_file($tokenFile) ? trim((string)file_get_contents($tokenFile)) : '';
    if (strlen($token) < 32) $token = bin2hex(random_bytes(32));
    $service->provisionAgent($agentKey, $displayName, $token);
    $config = json_encode([
        'api_url' => 'https://job.barokahcncmadura.my.id/japi/print-agent.php',
        'agent_key' => $agentKey,
        'display_name' => $displayName,
        'token_file' => '.bcm-print-agent-token',
        'printer_name' => '',
        'edge_path' => '',
        'sumatra_path' => '',
        'poll_interval_seconds' => 3,
        'request_timeout_seconds' => 25,
        'spool_timeout_seconds' => 600,
        'keep_completed_files' => false,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

    $installed = [];
    foreach ($artifacts as $name => $contents) {
        // Caption izin SMB: launcher dan PowerShell perlu bit eksekusi agar Windows tidak menolak file dari drive Y:.
        $mode = in_array($name, ['INSTALL DAN JALANKAN.bat', 'bcm_print_agent.ps1'], true) ? 0755 : 0644;
        $installed[] = printAgentAtomicWrite($targetRoot, $name, $contents, $mode);
    }
    $installed[] = printAgentAtomicWrite($targetRoot, 'bcm-print-agent.json', $config, 0644);
    printAgentAtomicWrite($targetRoot, '.bcm-print-agent-token', $token . "\n", 0660);

    return [
        'directory' => $targetRoot,
        'windows_directory' => 'Y:\\SYSTEM JOB DASHBOARD\\Property\\BCM Print Agent',
        'launcher' => 'INSTALL DAN JALANKAN.bat',
        'latest_version' => PrintQueueService::LATEST_AGENT_VERSION,
        'files' => $installed,
        'token_configured' => true,
        'instruction' => 'Buka folder di komputer kantor lalu klik dua kali INSTALL DAN JALANKAN.bat.',
    ];
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = strtolower(trim((string)($_GET['action'] ?? '')));
$pdo = getDB(false);
$service = new PrintQueueService($pdo);

try {
    // Caption performa skema: satu SELECT ringan menggantikan DDL berulang pada polling dan klik dashboard.
    try {
        $pdo->query('SELECT a.watchdog_version, a.watchdog_seen_at, a.pending_command, a.command_result, q.lease_until, q.request_device_id, q.wake_requested_at, q.dismissed_at, q.dismissed_by FROM PrintAgents a LEFT JOIN PrintQueue q ON 1=0 LEFT JOIN PrintQueueEvents e ON 1=0 LIMIT 1');
    } catch (PDOException $schemaError) {
        if (!in_array((string)$schemaError->getCode(), ['42S02', '42S22'], true)) throw $schemaError;
        $service->ensureSchema();
    }
    if (isset($_GET['agent'])) {
        $agent = printAgentRequireMachine($service);
        if ($method === 'POST' && $action === 'presence') {
            $body = printAgentInput();
            printAgentOk(['presence' => $service->presence((int)$agent['id'], (string)($body['active_job_id'] ?? ''))]);
        }
        if ($method === 'POST' && $action === 'disconnect') {
            $disconnected = $service->disconnect((int)$agent['id']);
            notifySSE('print_agent_changed', ['agent_key' => $agent['agent_key'], 'online' => false]);
            printAgentOk(['presence' => $disconnected]);
        }
        if ($method === 'POST' && $action === 'command-poll') {
            $body = printAgentInput();
            printAgentOk(['control' => $service->pollCommand((int)$agent['id'], (string)($body['watchdog_version'] ?? ''))]);
        }
        if ($method === 'POST' && $action === 'command-ack') {
            $body = printAgentInput();
            $result = $service->acknowledgeCommand(
                (int)$agent['id'],
                (string)($body['command'] ?? ''),
                filter_var($body['success'] ?? false, FILTER_VALIDATE_BOOL),
                (string)($body['message'] ?? '')
            );
            notifySSE('print_agent_changed', ['agent_key' => $agent['agent_key'], 'command' => $result['command'], 'success' => $result['success']]);
            printAgentOk(['control' => $result]);
        }
        if ($method === 'GET' && $action === 'update-file') {
            printAgentServeUpdateFile((string)($_GET['name'] ?? ''));
        }
        if ($method === 'GET' && $action === 'health') {
            printAgentOk(['agent' => ['agent_key' => $agent['agent_key'], 'display_name' => $agent['display_name']], 'server_time' => gmdate('c')]);
        }
        if ($method === 'POST' && $action === 'heartbeat') {
            $heartbeat = $service->heartbeat((int)$agent['id'], printAgentInput());
            notifySSE('print_agent_changed', ['agent_key' => $agent['agent_key'], 'online' => true]);
            printAgentOk(['heartbeat' => $heartbeat]);
        }
        if ($method === 'POST' && $action === 'claim') {
            $job = $service->claimNext($agent);
            $service->touchAgent((int)$agent['id'], $job ? 'BUSY' : 'IDLE');
            if ($job) notifySSE('print_queue_changed', [
                'id' => $job['public_id'],
                'status' => 'CLAIMED',
                'requested_by_id' => $job['requested_by_id'],
                'request_device_id' => $job['request_device_id'],
            ]);
            printAgentOk(['job' => $job]);
        }
        if ($method === 'GET' && $action === 'document') {
            $document = $service->documentForAgent($agent, (string)($_GET['id'] ?? ''));
            ob_clean();
            // Caption integritas edge: snapshot dikirim sebagai biner agar CDN/proxy tidak menyuntik atau menulis ulang HTML.
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="bcm-print-document.html"');
            header('Content-Length: ' . strlen($document['html']));
            header('X-Document-SHA256: ' . $document['sha256']);
            header('Cache-Control: private, no-store, no-transform');
            header('X-Content-Type-Options: nosniff');
            echo $document['html'];
            exit;
        }
        if ($method === 'POST' && $action === 'status') {
            $body = printAgentInput();
            $queue = $service->updateFromAgent($agent, (string)($body['id'] ?? ''), (string)($body['status'] ?? ''), $body);
            $service->touchAgent((int)$agent['id'], in_array($queue['status'], ['CLAIMED', 'PRINTING'], true) ? 'BUSY' : ($queue['status'] === 'FAILED' ? 'ERROR' : 'IDLE'));
            notifySSE('print_queue_changed', [
                'id' => $queue['public_id'],
                'status' => $queue['status'],
                'requested_by_id' => $queue['requested_by_id'],
                'request_device_id' => $queue['request_device_id'],
                'last_error' => $queue['last_error'],
            ]);
            printAgentOk(['job' => $queue]);
        }
        printAgentError('Aksi Print Agent tidak didukung.', 405);
    }

    $jwt = printAgentRequireDashboard($pdo);
    if ($method === 'GET' && ($action === '' || $action === 'list')) {
        printAgentOk(['data' => $service->listQueue((int)($_GET['limit'] ?? 80)), 'agents' => $service->listAgents()]);
    }
    if ($method === 'GET' && $action === 'devices') {
        printAgentOk(['agents' => $service->listAgents()]);
    }
    if ($method === 'GET' && $action === 'events') {
        printAgentOk(['events' => $service->events((string)($_GET['id'] ?? ''))]);
    }
    if ($method === 'POST' && $action === 'enqueue') {
        $job = $service->enqueue(printAgentInput(), $jwt);
        notifySSE('print_queue_changed', [
            'id' => $job['public_id'],
            'status' => $job['status'],
            'requested_by_id' => $job['requested_by_id'],
            'requested_by_name' => $job['requested_by_name'],
            'request_device_id' => $job['request_device_id'],
            'wake_requested_at' => $job['wake_requested_at'],
        ]);
        printAgentOk(['job' => $job], 201);
    }
    if ($method === 'POST' && $action === 'install') {
        if (!in_array('job_admin', PrintQueueService::permissions($jwt), true)) printAgentError('Hanya admin yang dapat memasang BCM Print Agent.', 403);
        printAgentOk(['installation' => printAgentInstallPackage($service)]);
    }
    if ($method === 'POST' && $action === 'command') {
        if (!in_array('job_admin', PrintQueueService::permissions($jwt), true)) printAgentError('Hanya admin yang dapat mengontrol BCM Print Agent.', 403);
        $body = printAgentInput();
        $commandName = strtoupper(trim((string)($body['command'] ?? '')));
        $installation = $commandName === 'UPDATE' ? printAgentInstallPackage($service) : null;
        $command = $service->requestCommand((string)($body['agent_key'] ?? ''), $commandName, $jwt);
        notifySSE('print_agent_changed', ['agent_key' => $command['agent_key'], 'command' => $command['command'], 'pending' => true]);
        printAgentOk(['control' => $command, 'installation' => $installation]);
    }
    if ($method === 'POST' && in_array($action, ['cancel', 'retry', 'dismiss', 'confirm'], true)) {
        $job = $service->dashboardAction((string)($_GET['id'] ?? ''), $action, $jwt);
        notifySSE('print_queue_changed', [
            'id' => $job['public_id'],
            'status' => $job['status'],
            'requested_by_id' => $job['requested_by_id'],
            'request_device_id' => $job['request_device_id'],
        ]);
        printAgentOk(['job' => $job]);
    }
    printAgentError('Aksi antrean cetak tidak didukung.', 405);
} catch (InvalidArgumentException $error) {
    printAgentError($error->getMessage(), 422);
} catch (RuntimeException $error) {
    $code = (int)$error->getCode();
    printAgentError($error->getMessage(), $code >= 400 && $code <= 599 ? $code : 500);
} catch (Throwable $error) {
    error_log('print-agent: ' . $error->getMessage());
    printAgentError('Layanan BCM Print Agent bermasalah. Periksa log server.', 500);
}
