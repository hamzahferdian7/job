<?php
header('Content-Type: application/json');
require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input || empty($input['image']) || empty($input['filename'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Image dan filename wajib']);
    exit;
}

$dir = __DIR__ . '/payment';
if (!is_dir($dir)) mkdir($dir, 0755, true);

// Extract base64
$base64 = preg_replace('/^data:image\/\w+;base64,/', '', $input['image']);
$filename = preg_replace('/[^a-zA-Z0-9\-_.]/', '', $input['filename']);
$filepath = $dir . '/' . $filename;

// Avoid overwrite
$counter = 1;
$ext = pathinfo($filename, PATHINFO_EXTENSION);
$name = pathinfo($filename, PATHINFO_FILENAME);
while (file_exists($filepath)) {
    $filepath = $dir . '/' . $name . '-' . $counter . '.' . $ext;
    $counter++;
}

$written = file_put_contents($filepath, base64_decode($base64));
if ($written === false) {
    http_response_code(500);
    echo json_encode(['error' => 'Gagal menyimpan gambar']);
    exit;
}
$stampContext = 'Bukti Job';
if (!empty($input['jobId'])) $stampContext .= ' #' . (int)$input['jobId'];
if (!empty($input['statusId'])) $stampContext .= ' ' . preg_replace('/[^A-Za-z0-9_\-]+/', '', (string)$input['statusId']);
jobStampImageTimestamp($filepath, $stampContext);
$savedUrl = '/payment/' . basename($filepath);

// Save to manifest so detail view can display proof by jobId
if (!empty($input['jobId'])) {
    $jobId = (int)$input['jobId'];
    $manifestPath = $dir . '/manifest.json';
    $manifest = file_exists($manifestPath) ? (json_decode(file_get_contents($manifestPath), true) ?: []) : [];
    if (!isset($manifest[$jobId])) $manifest[$jobId] = [];
    if (!in_array($savedUrl, $manifest[$jobId])) $manifest[$jobId][] = $savedUrl;
    file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT));
}

// Bukti dari form Nota ditempel ke Payments oleh japi/jobs setelah tombol Simpan.
// Endpoint ini hanya boleh menempel langsung untuk upload bukti timeline DP_MASUK.
$statusId = $input['statusId'] ?? '';
if (!empty($input['jobId']) && $statusId === 'DP_MASUK') {
    try {
            $pdo = getDB();
        $pdo->prepare("UPDATE Payments SET proof_url = ? WHERE job_id = ? AND proof_url IS NULL ORDER BY id DESC LIMIT 1")
            ->execute([$savedUrl, (int)$input['jobId']]);
        enqueueJobIntegrationSync($pdo, (int)$input['jobId'], false, true, true);
    } catch (Exception $e) { /* silent */ }
}

echo json_encode(['ok' => true, 'file' => basename($filepath), 'url' => $savedUrl]);
