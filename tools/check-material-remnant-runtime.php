<?php
declare(strict_types=1);

/**
 * Smoke test runtime Galeri Sisa Bahan.
 *
 * Caption troubleshooting: pengujian membuat satu kartu khusus, menjalankan
 * lifecycle webhook dan edit produksi, lalu menghapus hanya artefak tes itu.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/db.php';

/** Caption assertion: error menyebut kontrak runtime yang benar-benar gagal. */
function remnantRuntimeAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

/** Caption JWT: token satu menit hanya dipakai lokal selama smoke test. */
function remnantRuntimeJwt(array $permissions): string
{
    $encode = static fn(array $value): string => rtrim(strtr(base64_encode(json_encode($value)), '+/', '-_'), '=');
    $header = $encode(['alg' => 'HS256', 'typ' => 'JWT']);
    $payload = $encode([
        'id' => 0,
        'name' => 'Material Remnant Runtime Test',
        'permissions' => $permissions,
        'exp' => time() + 60,
    ]);
    $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $header . '.' . $payload, JWT_SECRET, true)), '+/', '-_'), '=');
    return $header . '.' . $payload . '.' . $signature;
}

/** Caption HTTP: status, header, JSON, dan bitmap diperiksa tanpa mencetak token. */
function remnantRuntimeRequest(string $method, string $url, array $headers = [], ?string $body = null): array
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
    preg_match('/\s(\d{3})\s/', (string)($responseHeaders[0] ?? ''), $statusMatch);
    $status = (int)($statusMatch[1] ?? 0);
    $json = json_decode((string)$responseBody, true);
    return [
        'status' => $status,
        'headers' => $responseHeaders,
        'body' => $responseBody === false ? '' : $responseBody,
        'json' => is_array($json) ? $json : null,
    ];
}

/** Caption cleanup: query dikunci ke external_key acak dan gambar harus berada di folder galeri khusus. */
function remnantRuntimeCleanup(PDO $pdo, string $externalKey): void
{
    $stmt = $pdo->prepare('SELECT id, preview_path FROM MaterialRemnants WHERE external_key=? LIMIT 1');
    $stmt->execute([$externalKey]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $stateStmt = $pdo->prepare('SELECT latest_preview_path FROM MaterialRemnantMachineState WHERE external_key=? LIMIT 1');
    $stateStmt->execute([$externalKey]);
    $machinePreviewPath = (string)($stateStmt->fetchColumn() ?: '');
    $id = (int)($row['id'] ?? 0);
    $previewPath = (string)($row['preview_path'] ?? '');
    $pdo->beginTransaction();
    try {
        if ($id > 0) $pdo->prepare('DELETE FROM MaterialRemnantEvents WHERE material_remnant_id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM MaterialRemnantMachineState WHERE external_key=?')->execute([$externalKey]);
        if ($id > 0) $pdo->prepare('DELETE FROM MaterialRemnants WHERE id=? AND external_key=?')->execute([$id, $externalKey]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    foreach (array_unique(array_filter([$previewPath, $machinePreviewPath])) as $storedPath) {
        $root = realpath(JOB_ROOT . '/designs/material-remnants');
        $absolute = realpath(JOB_ROOT . $storedPath);
        if ($root && $absolute && str_starts_with($absolute, $root . DIRECTORY_SEPARATOR) && is_file($absolute)) {
            @unlink($absolute);
        }
    }
}

$baseUrl = rtrim(getenv('MATERIAL_REMNANT_RUNTIME_URL') ?: 'http://127.0.0.1:3003', '/');
$apiUrl = $baseUrl . '/japi/material-remnants.php';
$tokenPath = FIBER_BASE . '/SYSTEM JOB DASHBOARD/Property/XC3000S Monitor/.xc3000s-webhook-token';
$webhookToken = is_file($tokenPath) ? trim((string)file_get_contents($tokenPath)) : '';
remnantRuntimeAssert(strlen($webhookToken) >= 32, 'Token webhook runtime belum terpasang.');

$pdo = getDB();
$externalKey = 'runtime-audit-' . bin2hex(random_bytes(12));
$adminJwt = remnantRuntimeJwt(['job_admin']);
$productionJwt = remnantRuntimeJwt(['job_produksi']);
$financeJwt = remnantRuntimeJwt(['job_finance']);
$itemId = 0;

try {
    // Caption health UI: koneksi token diuji tanpa membuat kartu atau histori audit baru.
    $beforeHealthCount = (int)$pdo->query('SELECT COUNT(*) FROM MaterialRemnants')->fetchColumn();
    $health = remnantRuntimeRequest('GET', $apiUrl . '?webhook=1&health=1', ['X-Webhook-Token' => $webhookToken]);
    remnantRuntimeAssert($health['status'] === 200 && ($health['json']['success'] ?? false) === true, 'Health webhook UI operator gagal.');
    remnantRuntimeAssert((int)$pdo->query('SELECT COUNT(*) FROM MaterialRemnants')->fetchColumn() === $beforeHealthCount, 'Health webhook membuat kartu yang tidak diminta.');
    $healthDenied = remnantRuntimeRequest('GET', $apiUrl . '?webhook=1&health=1', ['X-Webhook-Token' => 'token-salah-yang-tidak-boleh-diterima']);
    remnantRuntimeAssert($healthDenied['status'] === 401, 'Health webhook menerima token yang salah.');

    // Caption presence: heartbeat mengubah warna indikator dan membawa No. JO tanpa membuat kartu galeri palsu.
    $presenceBase = [
        'machine_name' => 'RUNTIME-AUDIT',
        'external_key' => $externalKey,
        'cut_session_id' => $externalKey,
        'source_file' => 'RUNTIME-AUDIT-JO.dxf',
        'job_order_number' => 'RUNTIME-AUDIT-JO',
        'app_version' => 'runtime-test',
        'processing_percent' => 32.33,
        'processing_source' => 'XC_UIA',
        'processing_elapsed_seconds' => 501,
        'selected_object_count' => 246,
        'pierce_total' => 246,
        'completed_object_count' => 79,
        'visual_part_total' => 10,
        'visual_part_completed' => 2,
        'visual_part_active' => 1,
        'visual_part_pending' => 7,
        'visual_counter_confidence' => 0.99,
        'shape_count_method' => 'XC_PROGRESS+CANVAS',
        'shape_count_estimated' => true,
        'last_control_action' => 'START',
        'last_control_at' => '2026-09-13T11:29:30+07:00',
        'control_history' => [
            ['action' => 'START', 'at' => '2026-09-13T11:20:00+07:00'],
            ['action' => 'PAUSE', 'at' => '2026-09-13T11:29:30+07:00'],
            ['action' => 'CONTINUE', 'at' => '2026-09-13T11:30:00+07:00'],
        ],
        'xc_connected' => true,
        'connected_window_title' => 'RUNTIME-AUDIT.dxf - 2.4.24720.25133',
        'connected_window_width_px' => 675,
        'connected_window_height_px' => 1001,
        'connected_window_process_id' => 4242,
        'connected_window_candidates' => 3,
        'connected_window_strategy' => 'PROCESS_ROOT',
    ];
    foreach ([
        ['AUTO_IDLE', 'IDLE'],
        ['SEDANG CUTTING', 'CUTTING'],
        ['PAUSE', 'PAUSED'],
        ['ALARM', 'ALARM'],
    ] as [$machineState, $expectedStatus]) {
        $heartbeat = remnantRuntimeRequest('POST', $apiUrl . '?webhook=1&heartbeat=1', [
            'X-Webhook-Token' => $webhookToken,
            'Content-Type' => 'application/json',
        ], json_encode(array_merge($presenceBase, ['machine_state' => $machineState])));
        remnantRuntimeAssert(
            $heartbeat['status'] === 200,
            'Heartbeat mesin gagal diterima: HTTP ' . $heartbeat['status'] . ' ' . mb_substr((string)$heartbeat['body'], 0, 500)
        );
        remnantRuntimeAssert(($heartbeat['json']['machine']['status'] ?? '') === $expectedStatus, 'Warna/status heartbeat ' . $machineState . ' salah.');
        remnantRuntimeAssert(($heartbeat['json']['machine']['job_order_number'] ?? '') === 'RUNTIME-AUDIT-JO', 'Heartbeat kehilangan relasi No. JO.');
        remnantRuntimeAssert((int)($heartbeat['json']['machine']['visual_part_completed'] ?? -1) === 2, 'Counter bentuk selesai hilang dari heartbeat.');
        remnantRuntimeAssert((int)($heartbeat['json']['machine']['visual_part_total'] ?? -1) === 10, 'Total bentuk nesting hilang dari heartbeat.');
        remnantRuntimeAssert((int)($heartbeat['json']['machine']['completed_object_count'] ?? -1) === 79, 'Counter object/piercing terproses salah.');
        remnantRuntimeAssert((float)($heartbeat['json']['machine']['processing_percent'] ?? -1) === 32.33, 'Persentase Processing XC berubah di server.');
        remnantRuntimeAssert((int)($heartbeat['json']['machine']['processing_elapsed_seconds'] ?? -1) === 501, 'Waktu Processing XC hilang dari heartbeat.');
        remnantRuntimeAssert(($heartbeat['json']['machine']['last_control_action'] ?? '') === 'START', 'Tombol terakhir XC hilang dari heartbeat.');
        remnantRuntimeAssert(($heartbeat['json']['machine']['shape_count_estimated'] ?? false) === true, 'Penanda angka perkiraan hilang dari heartbeat.');
        remnantRuntimeAssert(($heartbeat['json']['machine']['xc_connected'] ?? false) === true, 'Status koneksi aplikasi XC hilang dari heartbeat.');
        remnantRuntimeAssert(count($heartbeat['json']['machine']['control_history'] ?? []) === 3, 'Riwayat tombol XC hilang dari heartbeat.');
        remnantRuntimeAssert(($heartbeat['json']['machine']['connected_window_strategy'] ?? '') === 'PROCESS_ROOT', 'Strategi pemilihan jendela XC hilang dari heartbeat.');
        remnantRuntimeAssert((int)($heartbeat['json']['machine']['connected_window_height_px'] ?? 0) === 1001, 'Ukuran jendela XC hilang dari diagnosis heartbeat.');
    }
    remnantRuntimeAssert((int)$pdo->query('SELECT COUNT(*) FROM MaterialRemnants')->fetchColumn() === $beforeHealthCount, 'Heartbeat membuat kartu galeri yang tidak diminta.');

    // Caption preview headless: frame terbaru tersimpan tunggal, privat, dan tidak membuat kartu galeri.
    $capture = remnantRuntimeRequest('POST', $apiUrl . '?webhook=1&capture=1', [
        'X-Webhook-Token' => $webhookToken,
        'Content-Type' => 'application/json',
    ], json_encode(array_merge($presenceBase, [
        'machine_state' => 'SEDANG CUTTING',
        'preview_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        'preview_mime' => 'image/png',
        'preview_name' => 'runtime-machine-preview.png',
    ])));
    remnantRuntimeAssert($capture['status'] === 200, 'Tangkapan headless gagal diterima server.');
    remnantRuntimeAssert(($capture['json']['machine']['has_preview'] ?? false) === true, 'Status mesin tidak menandai preview tersedia.');
    remnantRuntimeAssert((int)$pdo->query('SELECT COUNT(*) FROM MaterialRemnants')->fetchColumn() === $beforeHealthCount, 'Tangkapan headless membuat kartu galeri palsu.');
    $machinePreview = remnantRuntimeRequest('GET', $apiUrl . '?action=machine-preview&machine_name=RUNTIME-AUDIT', ['Authorization' => 'Bearer ' . $productionJwt]);
    remnantRuntimeAssert($machinePreview['status'] === 200 && preg_match('/^Content-Type:\s*image\//mi', implode("\n", $machinePreview['headers'])) === 1, 'Preview mesin privat tidak dapat dibaca tim produksi.');
    $machinePreviewDenied = remnantRuntimeRequest('GET', $apiUrl . '?action=machine-preview&machine_name=RUNTIME-AUDIT', ['Authorization' => 'Bearer ' . $financeJwt]);
    remnantRuntimeAssert($machinePreviewDenied['status'] === 403, 'Preview mesin dapat dibaca role di luar admin/produksi.');

    $pdo->prepare("UPDATE MaterialRemnantMachineState SET updated_at=DATE_SUB(NOW(), INTERVAL 30 SECOND) WHERE machine_name='RUNTIME-AUDIT'")->execute();
    $offlineStatus = remnantRuntimeRequest('GET', $apiUrl . '?action=machine-status&machine_name=RUNTIME-AUDIT', ['Authorization' => 'Bearer ' . $productionJwt]);
    remnantRuntimeAssert($offlineStatus['status'] === 200 && ($offlineStatus['json']['machine']['status'] ?? '') === 'OFFLINE', 'Heartbeat basi tidak berubah menjadi abu-abu/offline.');
    $restorePresence = remnantRuntimeRequest('POST', $apiUrl . '?webhook=1&heartbeat=1', [
        'X-Webhook-Token' => $webhookToken,
        'Content-Type' => 'application/json',
    ], json_encode(array_merge($presenceBase, ['machine_state' => 'AUTO_IDLE'])));
    remnantRuntimeAssert(($restorePresence['json']['machine']['status'] ?? '') === 'IDLE', 'Status idle gagal dipulihkan setelah tes offline.');

    // Caption fixture: PNG 1×1 cukup membuktikan upload dan endpoint gambar privat tanpa data pelanggan.
    $basePayload = [
        'external_key' => $externalKey,
        'cut_session_id' => $externalKey,
        'machine_name' => 'RUNTIME-AUDIT',
        'source_file' => 'RUNTIME-AUDIT-JO.dxf',
        'customer_name' => 'RUNTIME AUDIT ONLY',
        'job_order_number' => 'RUNTIME-AUDIT-JO',
        'material_owner' => 'RUNTIME TEST',
        'material_type' => 'Galvanis',
        'thickness_mm' => 1.2,
        'geometry_json' => [
            'coordinate_unit' => 'cm',
            'sheet' => ['width' => 120, 'height' => 240],
            'available_regions' => [['points' => [[0, 0], [120, 0], [120, 97], [0, 97]]]],
        ],
    ];

    $loadedPayload = array_merge($basePayload, [
        'event_id' => hash('sha256', $externalKey . '|FILE_LOADED'),
        'event' => 'FILE_LOADED',
        'value' => 'RUNTIME-AUDIT-JO.dxf',
        'timestamp' => gmdate('c'),
        'preview_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        'preview_mime' => 'image/png',
        'preview_name' => 'runtime-audit.png',
    ]);
    $loaded = remnantRuntimeRequest('POST', $apiUrl . '?webhook=1', [
        'X-Webhook-Token' => $webhookToken,
        'Content-Type' => 'application/json',
    ], json_encode($loadedPayload));
    remnantRuntimeAssert($loaded['status'] === 201, 'FILE_LOADED webhook harus menghasilkan HTTP 201.');
    $itemId = (int)($loaded['json']['item']['id'] ?? 0);
    remnantRuntimeAssert($itemId > 0, 'Webhook tidak mengembalikan ID kartu.');
    remnantRuntimeAssert(($loaded['json']['item']['cutting_state'] ?? '') === 'NOT_CUT', 'FILE_LOADED harus berstatus belum cutting.');

    $duplicate = remnantRuntimeRequest('POST', $apiUrl . '?webhook=1', [
        'X-Webhook-Token' => $webhookToken,
        'Content-Type' => 'application/json',
    ], json_encode($loadedPayload));
    remnantRuntimeAssert($duplicate['status'] === 200 && ($duplicate['json']['duplicate'] ?? false) === true, 'Retry event harus idempoten.');

    // Caption ukuran pywinauto: hasil deteksi boleh memperbarui dimensi tanpa menunggu edit galeri.
    $selectionPayload = array_merge($basePayload, [
        'event_id' => hash('sha256', $externalKey . '|SELECTION'),
        'event' => 'SELECTION',
        'value' => '7 objects, Size: 118.5x236.25 cm',
        'raw_log' => 'Have select 7 object. Size: 1185,2362.5 mm',
        'sheet_width_cm' => 118.5,
        'sheet_height_cm' => 236.25,
        'usable_width_cm' => 118.5,
        'usable_height_cm' => 236.25,
        'timestamp' => gmdate('c'),
    ]);
    $selection = remnantRuntimeRequest('POST', $apiUrl . '?webhook=1', [
        'X-Webhook-Token' => $webhookToken,
        'Content-Type' => 'application/json',
    ], json_encode($selectionPayload));
    remnantRuntimeAssert($selection['status'] === 201, 'SELECTION ukuran pywinauto gagal diterima.');
    remnantRuntimeAssert((float)($selection['json']['item']['sheet_width_cm'] ?? 0) === 118.5, 'Lebar hasil deteksi tidak masuk kartu.');
    remnantRuntimeAssert((float)($selection['json']['item']['sheet_height_cm'] ?? 0) === 236.25, 'Panjang hasil deteksi tidak masuk kartu.');

    foreach ([['START', 'CUTTING'], ['FINISH', 'CUT']] as [$event, $expectedState]) {
        $payload = array_merge($basePayload, [
            'event_id' => hash('sha256', $externalKey . '|' . $event),
            'event' => $event,
            'value' => $event === 'FINISH' ? 'Completed in 1s' : 'PRESSED',
            'timestamp' => gmdate('c'),
        ]);
        $result = remnantRuntimeRequest('POST', $apiUrl . '?webhook=1', [
            'X-Webhook-Token' => $webhookToken,
            'Content-Type' => 'application/json',
        ], json_encode($payload));
        remnantRuntimeAssert($result['status'] === 201, $event . ' webhook harus menghasilkan HTTP 201.');
        remnantRuntimeAssert(($result['json']['item']['cutting_state'] ?? '') === $expectedState, $event . ' menghasilkan status cutting yang salah.');
        remnantRuntimeAssert((float)($result['json']['item']['sheet_width_cm'] ?? 0) === 118.5, $event . ' menimpa lebar hasil deteksi.');
        remnantRuntimeAssert((float)($result['json']['item']['sheet_height_cm'] ?? 0) === 236.25, $event . ' menimpa panjang hasil deteksi.');
    }

    $productionList = remnantRuntimeRequest('GET', $apiUrl . '?q=RUNTIME-AUDIT-JO', ['Authorization' => 'Bearer ' . $productionJwt]);
    remnantRuntimeAssert($productionList['status'] === 200, 'Tim produksi harus dapat membuka galeri.');
    remnantRuntimeAssert(count($productionList['json']['data'] ?? []) === 1, 'Kartu runtime tidak ditemukan pada daftar produksi.');
    remnantRuntimeAssert(($productionList['json']['data'][0]['nesting_ready'] ?? false) === true, 'Kontur selesai cutting harus siap nesting.');

    $financeList = remnantRuntimeRequest('GET', $apiUrl, ['Authorization' => 'Bearer ' . $financeJwt]);
    remnantRuntimeAssert($financeList['status'] === 403, 'Role selain admin/produksi tidak boleh membuka galeri.');

    $image = remnantRuntimeRequest('GET', $apiUrl . '?action=image&id=' . $itemId, ['Authorization' => 'Bearer ' . $productionJwt]);
    remnantRuntimeAssert($image['status'] === 200 && str_starts_with($image['body'], "\x89PNG"), 'Gambar privat tidak dapat dibaca produksi.');
    $forbiddenImage = remnantRuntimeRequest('GET', $apiUrl . '?action=image&id=' . $itemId, ['Authorization' => 'Bearer ' . $financeJwt]);
    remnantRuntimeAssert($forbiddenImage['status'] === 403, 'Gambar privat bocor ke role lain.');

    $editPayload = [
        'id' => $itemId,
        'customer_name' => 'RUNTIME AUDIT ONLY',
        'job_order_number' => 'RUNTIME-AUDIT-JO',
        'material_owner' => 'RUNTIME TEST',
        'material_type' => 'Galvanis',
        'thickness_mm' => 1.2,
        'sheet_width_cm' => 120,
        'sheet_height_cm' => 240,
        'usable_width_cm' => 60,
        'usable_height_cm' => 120,
        'waste_edge_cm' => 5,
        'stock_status' => 'PARTIAL',
        'cutting_state' => 'CUT',
        'note' => 'Tes runtime, wajib dibersihkan.',
    ];
    $edited = remnantRuntimeRequest('POST', $apiUrl, [
        'Authorization' => 'Bearer ' . $productionJwt,
        'Content-Type' => 'application/json',
    ], json_encode($editPayload));
    remnantRuntimeAssert($edited['status'] === 200, 'Tim produksi gagal mengedit sisa bahan.');
    remnantRuntimeAssert(($edited['json']['item']['stock_status'] ?? '') === 'PARTIAL', 'Tepian 5 cm tidak mempertahankan keputusan sebagian.');
    remnantRuntimeAssert((float)($edited['json']['item']['remaining_area_pct'] ?? -1) === 25.0, 'Area sisa runtime harus 25%.');
    remnantRuntimeAssert(($edited['json']['item']['nesting_ready'] ?? false) === true, 'Edit metadata menghapus kesiapan/kontur nesting.');

    $adminList = remnantRuntimeRequest('GET', $apiUrl . '?q=RUNTIME-AUDIT-JO', ['Authorization' => 'Bearer ' . $adminJwt]);
    remnantRuntimeAssert($adminList['status'] === 200 && count($adminList['json']['data'] ?? []) === 1, 'Admin harus melihat hasil edit produksi.');

    echo "Runtime galeri: counter bentuk/object, agent headless, preview privat, presence XC, relasi JO, webhook, edit 5 cm, dan nesting lulus.\n";
} finally {
    remnantRuntimeCleanup($pdo, $externalKey);
}
