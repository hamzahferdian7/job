<?php
declare(strict_types=1);

/**
 * API Galeri Sisa Bahan.
 *
 * Caption akses: admin dan produksi memakai JWT dashboard, sedangkan mesin
 * XC3000S hanya boleh masuk lewat token webhook khusus yang tidak ditaruh di Git.
 */
ob_start();
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/MaterialRemnant/MaterialRemnantService.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Webhook-Token');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/** Caption respons: buffer dibersihkan agar warning PHP tidak merusak JSON frontend. */
function remnantError(string $message, int $code = 400): void
{
    ob_clean();
    http_response_code($code);
    echo json_encode(['error' => $message, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Caption respons: format sukses seragam memudahkan troubleshooting webhook dan UI. */
function remnantOk(array $data = [], int $code = 200): void
{
    ob_clean();
    http_response_code($code);
    echo json_encode(array_merge(['success' => true], $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Caption JWT: signature dan masa berlaku diverifikasi sebelum permission dibaca. */
function remnantVerifyJwt(string $token)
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

/** Caption permission: format array/string JWT dinormalisasi sekali untuk semua pemeriksaan role. */
function remnantPermissions(array $jwt): array
{
    $permissions = $jwt['permissions'] ?? [];
    if (is_string($permissions)) $permissions = json_decode($permissions, true) ?: [$permissions];
    return is_array($permissions) ? $permissions : [];
}

/** Caption role: hanya tim yang menangani stok fisik dapat melihat atau mengubah galeri. */
function remnantRequireDashboard(PDO $pdo): array
{
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $match)) remnantError('Token tidak ada.', 401);
    $jwt = remnantVerifyJwt($match[1]);
    if (!$jwt) remnantError('Token tidak valid.', 401);
    if (!array_intersect(remnantPermissions($jwt), ['job_admin', 'job_produksi'])) remnantError('Akses hanya untuk admin dan tim produksi.', 403);
    enforceInternetAccess($pdo, $jwt);
    return $jwt;
}

/** Caption instalasi: hanya admin boleh menulis bridge ke folder Fiber yang targetnya dikunci server. */
function remnantRequireAdmin(array $jwt): void
{
    if (!in_array('job_admin', remnantPermissions($jwt), true)) {
        remnantError('Hanya admin yang bisa memasang bridge XC3000S.', 403);
    }
}

/** Caption webhook: token config langsung atau hash database sama-sama diverifikasi secara konstan. */
function remnantRequireWebhookToken(PDO $pdo): void
{
    $serverToken = trim((string)MATERIAL_REMNANT_WEBHOOK_TOKEN);
    $provided = trim((string)($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? ''));
    if ($provided === '') {
        $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(.+)$/i', $auth, $match)) $provided = trim($match[1]);
    }
    if ($provided === '') remnantError('Token webhook tidak valid.', 401);
    if ($serverToken !== '') {
        if (!hash_equals($serverToken, $provided)) remnantError('Token webhook tidak valid.', 401);
        return;
    }
    $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key`='material_remnant_webhook_token_hash' LIMIT 1");
    $stmt->execute();
    $storedHash = strtolower(trim((string)($stmt->fetchColumn() ?: '')));
    if (!preg_match('/^[a-f0-9]{64}$/', $storedHash)) remnantError('Webhook galeri belum dikonfigurasi di server.', 503);
    if (!hash_equals($storedHash, hash('sha256', $provided))) remnantError('Token webhook tidak valid.', 401);
}

/** Caption input: JSON dan FormData dinormalisasi agar gambar dapat diunggah tanpa endpoint kedua. */
function remnantInput(): array
{
    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'multipart/form-data')) return $_POST;
    $raw = file_get_contents('php://input');
    $body = json_decode($raw ?: '{}', true);
    if (!is_array($body)) remnantError('Payload JSON tidak valid.', 422);
    return $body;
}

/** Caption schema ringan: polling presence hanya menjalankan migrasi bila tabel/kolom memang belum tersedia. */
function remnantWithSchemaFallback(MaterialRemnantService $service, callable $callback)
{
    try {
        return $callback();
    } catch (PDOException $e) {
        if (!in_array((string)$e->getCode(), ['42S02', '42S22'], true)) throw $e;
        $service->ensureSchema();
        return $callback();
    }
}

/** Caption storage: hanya bitmap aman yang disimpan; nama asli tidak pernah menjadi nama file server. */
function remnantStoreImageBytes(string $bytes, string $originalName, ?string $claimedMime = null): array
{
    if ($bytes === '' || strlen($bytes) > 10 * 1024 * 1024) remnantError('Gambar wajib berukuran maksimal 10 MB.', 422);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: $claimedMime ?: '';
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) remnantError('Format gambar harus JPG, PNG, atau WebP.', 422);

    $relativeDir = '/designs/material-remnants/' . date('Y/m');
    $absoluteDir = JOB_ROOT . $relativeDir;
    if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0775, true) && !is_dir($absoluteDir)) {
        remnantError('Folder gambar galeri tidak dapat dibuat.', 500);
    }
    @chmod($absoluteDir, 0775);
    $filename = date('Ymd-His') . '-' . bin2hex(random_bytes(10)) . '.' . $extensions[$mime];
    $absolutePath = $absoluteDir . '/' . $filename;
    if (file_put_contents($absolutePath, $bytes, LOCK_EX) === false) remnantError('Gambar galeri gagal disimpan.', 500);
    @chmod($absolutePath, 0664);
    return [$relativeDir . '/' . $filename, MaterialRemnantService::text($originalName, 255) ?: $filename];
}

/** Caption upload browser: error PHP diterjemahkan menjadi pesan operator yang singkat. */
function remnantStoreUploadedImage(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, null];
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) remnantError('Upload gambar gagal (kode ' . (int)$file['error'] . ').', 422);
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) remnantError('File upload tidak sah.', 422);
    $bytes = file_get_contents($tmp);
    if ($bytes === false) remnantError('Gambar upload tidak dapat dibaca.', 422);
    return remnantStoreImageBytes($bytes, (string)($file['name'] ?? 'galeri-bahan'), (string)($file['type'] ?? ''));
}

/** Caption bridge: screenshot PowerShell berbentuk base64 diproses dengan aturan yang sama seperti upload browser. */
function remnantStoreBase64Image(array &$payload): array
{
    $encoded = trim((string)($payload['preview_base64'] ?? ''));
    if ($encoded === '') return [null, null];
    $claimedMime = (string)($payload['preview_mime'] ?? 'image/png');
    if (preg_match('#^data:([^;]+);base64,(.+)$#s', $encoded, $match)) {
        $claimedMime = $match[1];
        $encoded = $match[2];
    }
    if (strlen($encoded) > 14 * 1024 * 1024) remnantError('Payload screenshot terlalu besar.', 413);
    $bytes = base64_decode($encoded, true);
    if ($bytes === false) remnantError('Base64 screenshot tidak valid.', 422);
    unset($payload['preview_base64']);
    return remnantStoreImageBytes($bytes, (string)($payload['preview_name'] ?? 'xc3000s.png'), $claimedMime);
}

/** Caption frame berjalan: satu file per mesin ditimpa atomik agar preview web tidak memenuhi storage. */
function remnantStoreMachineCapture(array &$payload): string
{
    $encoded = trim((string)($payload['preview_base64'] ?? ''));
    if ($encoded === '') remnantError('Tangkapan layar mesin wajib ada.', 422);
    $claimedMime = (string)($payload['preview_mime'] ?? 'image/jpeg');
    if (preg_match('#^data:([^;]+);base64,(.+)$#s', $encoded, $match)) {
        $claimedMime = $match[1];
        $encoded = $match[2];
    }
    if (strlen($encoded) > 14 * 1024 * 1024) remnantError('Payload tangkapan mesin terlalu besar.', 413);
    $bytes = base64_decode($encoded, true);
    if ($bytes === false || $bytes === '') remnantError('Base64 tangkapan mesin tidak valid.', 422);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: $claimedMime;
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) remnantError('Format tangkapan mesin harus JPG, PNG, atau WebP.', 422);
    unset($payload['preview_base64']);

    $relativeDir = '/designs/material-remnants/live';
    $absoluteDir = JOB_ROOT . $relativeDir;
    if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0775, true) && !is_dir($absoluteDir)) {
        remnantError('Folder preview mesin tidak dapat dibuat.', 500);
    }
    @chmod($absoluteDir, 0775);
    $machine = MaterialRemnantService::text($payload['machine_name'] ?? 'XC3000S', 120) ?: 'XC3000S';
    $filename = hash('sha256', strtolower($machine)) . '.' . $extensions[$mime];
    $absolute = $absoluteDir . '/' . $filename;
    $temporary = $absolute . '.tmp-' . bin2hex(random_bytes(6));
    if (file_put_contents($temporary, $bytes, LOCK_EX) === false) remnantError('Preview mesin gagal ditulis.', 500);
    @chmod($temporary, 0664);
    if (!rename($temporary, $absolute)) {
        @unlink($temporary);
        remnantError('Preview mesin gagal dipasang.', 500);
    }
    @chmod($absolute, 0664);
    return $relativeDir . '/' . $filename;
}

/** Caption otomatis: nomor JO mengisi metadata yang sudah ada tanpa menimpa data eksplisit dari operator/mesin. */
function remnantEnrichFromJob(PDO $pdo, array $payload): array
{
    $order = MaterialRemnantService::text($payload['job_order_number'] ?? '', 100);
    $matchMethod = $order !== '' ? 'EXPLICIT_JO' : '';
    $haystack = trim((string)($payload['source_file'] ?? $payload['file_path'] ?? $payload['value'] ?? ''));
    $sourceName = basename(str_replace('\\', '/', $haystack));
    $machineName = MaterialRemnantService::text($payload['machine_name'] ?? '', 120);

    if ($order === '' && $machineName !== '') {
        // Caption kesinambungan sesi: heartbeat Normal cutting boleh tidak
        // membawa nama file, tetapi relasi lama hanya dipakai untuk file sama.
        $savedStmt = $pdo->prepare('SELECT current_job_order, source_file FROM MaterialRemnantMachineState WHERE machine_name=? LIMIT 1');
        $savedStmt->execute([$machineName]);
        $saved = $savedStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $savedOrder = trim((string)($saved['current_job_order'] ?? ''));
        $savedSource = basename(str_replace('\\', '/', (string)($saved['source_file'] ?? '')));
        if ($savedOrder !== '' && ($sourceName === '' || ($savedSource !== '' && strcasecmp($sourceName, $savedSource) === 0))) {
            $order = $savedOrder;
            $payload['job_order_number'] = $order;
            $matchMethod = 'SAVED_MACHINE_SESSION';
        }
    }

    if ($order === '') {
        if ($haystack !== '') {
            // Caption kandidat produksi: hanya JO di sekitar konversi/cutting yang
            // boleh menempel otomatis ke mesin; nomor pendek wajib cocok utuh.
            $recent = $pdo->query(
                "SELECT j.id, j.order_number, j.file_dxf, MAX(ff.folder_path) AS fiber_folder
                 FROM JobDetails j
                 LEFT JOIN FiberFolders ff ON ff.job_id=j.id
                 WHERE j.status IN ('SVG_TO_DXF','ANTRI_CUTTING','PROSES_CUTTING','FINISHING')
                 GROUP BY j.id, j.order_number, j.file_dxf, j.status, j.updatedAt
                 ORDER BY FIELD(j.status,'PROSES_CUTTING','ANTRI_CUTTING','SVG_TO_DXF','FINISHING'), j.updatedAt DESC, j.id DESC
                 LIMIT 300"
            )->fetchAll(PDO::FETCH_ASSOC);
            usort($recent, static fn($left, $right) => strlen((string)($right['order_number'] ?? '')) <=> strlen((string)($left['order_number'] ?? '')));
            foreach ($recent as $candidateRow) {
                $candidate = trim((string)($candidateRow['order_number'] ?? ''));
                $pattern = $candidate !== '' ? '/(?<![A-Z0-9])' . preg_quote($candidate, '/') . '(?![A-Z0-9])/i' : '';
                if ($pattern !== '' && preg_match($pattern, $haystack)) {
                    $order = (string)$candidate;
                    $payload['job_order_number'] = $order;
                    $matchMethod = 'SOURCE_FILE_JO';
                    break;
                }
            }

            if ($order === '' && preg_match('/\.dxf$/i', $sourceName)) {
                // Caption nama DXF: file lama yang belum berawalan JO dicocokkan
                // ke folder Fiber terdaftar; satu nama di dua job dianggap ambigu.
                $fiberRoot = realpath(FIBER_BASE);
                $fileMatches = [];
                foreach ($recent as $candidateRow) {
                    foreach (array_unique(array_filter([$candidateRow['fiber_folder'] ?? '', $candidateRow['file_dxf'] ?? ''])) as $candidatePath) {
                        $resolved = realpath((string)$candidatePath);
                        if (!$fiberRoot || !$resolved || !str_starts_with($resolved, rtrim($fiberRoot, '/') . '/')) continue;
                        if (is_file($resolved) && strcasecmp(basename($resolved), $sourceName) === 0) {
                            $fileMatches[(int)$candidateRow['id']] = (string)$candidateRow['order_number'];
                            continue;
                        }
                        if (!is_dir($resolved)) continue;
                        foreach (glob(rtrim($resolved, '/') . '/*.dxf') ?: [] as $dxfPath) {
                            if (strcasecmp(basename($dxfPath), $sourceName) === 0) {
                                $fileMatches[(int)$candidateRow['id']] = (string)$candidateRow['order_number'];
                                break;
                            }
                        }
                    }
                }
                if (count($fileMatches) === 1) {
                    $order = trim((string)reset($fileMatches));
                    $payload['job_order_number'] = $order;
                    $matchMethod = 'FIBER_DXF_EXACT';
                }
            }
        }
    }
    if ($order === '') {
        $state = strtoupper(MaterialRemnantService::text($payload['machine_state'] ?? '', 50));
        $event = strtoupper(MaterialRemnantService::text($payload['last_event_type'] ?? $payload['event'] ?? '', 50));
        $isCutting = str_contains($state, 'CUTTING') || $state === 'PAUSE' || in_array($event, ['START', 'CONTINUE', 'PAUSE'], true);
        if ($isCutting) {
            // Caption fallback aman: tanpa nama file, pencocokan hanya dilakukan
            // bila tepat satu JO sedang berada di Proses Cutting.
            $active = $pdo->query(
                "SELECT order_number FROM JobDetails
                 WHERE status='PROSES_CUTTING'
                 ORDER BY updatedAt DESC, id DESC LIMIT 2"
            )->fetchAll(PDO::FETCH_COLUMN);
            if (count($active) === 1 && trim((string)$active[0]) !== '') {
                $order = trim((string)$active[0]);
                $payload['job_order_number'] = $order;
                $matchMethod = 'ONLY_CUTTING_JOB';
            }
        }
    }
    if ($order === '') return $payload;

    $stmt = $pdo->prepare("SELECT id, customer_name, order_number, status, material_type, bahan_dari, ukuran_items
                           FROM JobDetails WHERE order_number=? AND status!='DELETE' LIMIT 1");
    $stmt->execute([$order]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) return $payload;
    $payload['job_order_number'] = (string)$job['order_number'];
    $payload['matched_job_id'] = (int)$job['id'];
    $payload['matched_job_status'] = (string)$job['status'];
    $payload['job_match_method'] = $matchMethod ?: 'EXACT_JO';
    if (trim((string)($payload['customer_name'] ?? '')) === '') $payload['customer_name'] = $job['customer_name'] ?? '';
    if (trim((string)($payload['material_type'] ?? '')) === '') $payload['material_type'] = $job['material_type'] ?? '';
    if (trim((string)($payload['material_owner'] ?? '')) === '') {
        $owner = strtolower(trim((string)($job['bahan_dari'] ?? '')));
        $payload['material_owner'] = match ($owner) {
            'perusahaan' => 'Barokah CNC Madura',
            'pelanggan' => (string)($job['customer_name'] ?? 'Pelanggan'),
            'campuran' => 'Campuran perusahaan dan pelanggan',
            default => $owner,
        };
    }
    if (empty($payload['thickness_mm'])) {
        $items = json_decode((string)($job['ukuran_items'] ?? ''), true);
        $first = is_array($items) ? (($items['items'][0] ?? null) ?: ($items[0] ?? null)) : null;
        if (is_array($first) && !empty($first['tebal'])) $payload['thickness_mm'] = $first['tebal'];
    }
    return $payload;
}

/** Caption gambar privat: browser mengambil bitmap dengan JWT, bukan URL publik di folder designs. */
function remnantServeImage(PDO $pdo, int $id): void
{
    $stmt = $pdo->prepare('SELECT preview_path, updated_at FROM MaterialRemnants WHERE id=? AND deleted_at IS NULL LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $relative = (string)($row['preview_path'] ?? '');
    $root = realpath(JOB_ROOT . '/designs/material-remnants');
    $absolute = $relative !== '' ? realpath(JOB_ROOT . $relative) : false;
    if (!$root || !$absolute || !str_starts_with($absolute, $root . DIRECTORY_SEPARATOR) || !is_file($absolute)) {
        remnantError('Gambar tidak ditemukan.', 404);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($absolute) ?: 'application/octet-stream';
    ob_clean();
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($absolute));
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    readfile($absolute);
    exit;
}

/** Caption preview privat: tangkapan mesin hanya dapat dibuka admin/produksi dengan JWT Dashboard. */
function remnantServeMachineCapture(MaterialRemnantService $service, ?string $machineName = null): void
{
    $relative = $service->machinePreviewPath($machineName);
    $root = realpath(JOB_ROOT . '/designs/material-remnants/live');
    $absolute = $relative ? realpath(JOB_ROOT . $relative) : false;
    if (!$root || !$absolute || !str_starts_with($absolute, $root . DIRECTORY_SEPARATOR) || !is_file($absolute)) {
        remnantError('Tangkapan mesin belum tersedia.', 404);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($absolute) ?: 'application/octet-stream';
    ob_clean();
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($absolute));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($absolute);
    exit;
}

/**
 * Caption deployment: source yang telah dites dipasang secara atomik oleh
 * www-data ke lokasi Fiber tetap; path request pengguna tidak pernah dipakai.
 */
function remnantInstallBridge(PDO $pdo): array
{
    $sourceRoot = realpath(JOB_ROOT . '/scripts/windows');
    $fiberRoot = realpath(FIBER_BASE);
    if (!$sourceRoot) throw new RuntimeException('Folder source scripts/windows tidak dapat dibaca oleh layanan web.', 500);
    if (!$fiberRoot) throw new RuntimeException('Folder Fiber tidak dapat dibaca oleh layanan web.', 500);

    $dashboardDirectory = FIBER_BASE . '/SYSTEM JOB DASHBOARD';
    $legacyPropertyDirectory = $dashboardDirectory . '/Galeri Bahan';
    $propertyDirectory = $dashboardDirectory . '/Property';
    // Caption migrasi folder: rename mempertahankan seluruh token/file XC lama dan hanya berjalan bila target baru belum ada.
    if (!is_dir($propertyDirectory) && is_dir($legacyPropertyDirectory) && !rename($legacyPropertyDirectory, $propertyDirectory)) {
        throw new RuntimeException('Folder Galeri Bahan gagal diganti menjadi Property.', 500);
    }
    $targetDirectory = $propertyDirectory . '/XC3000S Monitor';
    if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0775, true) && !is_dir($targetDirectory)) {
        throw new RuntimeException('Folder Property tidak dapat dibuat oleh layanan web.', 500);
    }
    // Caption permission Fiber: setgid mempertahankan grup www-data pada setiap pembaruan paket dan secret lokal.
    @chmod($targetDirectory, 02775);
    $targetRoot = realpath($targetDirectory);
    if (!$targetRoot || !str_starts_with($targetRoot, $fiberRoot . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('Target bridge berada di luar folder Fiber.', 500);
    }

    $files = [
        'xc3000s.ps1' => 'xc3000s.ps1',
        'xc3000s_operator.py' => 'xc3000s_operator.py',
        'UPDATE OTOMATIS DAN JALANKAN.vbs' => 'UPDATE OTOMATIS DAN JALANKAN.vbs',
    ];
    $artifacts = [];
    foreach ($files as $sourceRelative => $targetName) {
        $source = realpath($sourceRoot . '/' . $sourceRelative);
        $allowedSource = $sourceRoot;
        if (!$source || !$allowedSource || !str_starts_with($source, $allowedSource . DIRECTORY_SEPARATOR) || !is_file($source)) {
            throw new RuntimeException('Artefak bridge tidak lengkap: ' . $targetName, 500);
        }
        $contents = file_get_contents($source);
        if ($contents === false || $contents === '') throw new RuntimeException('Artefak bridge tidak dapat dibaca: ' . $targetName, 500);
        $artifacts[] = ['name' => $targetName, 'contents' => $contents];
    }

    // Caption konsistensi: seluruh source divalidasi sebelum file pertama diganti agar kegagalan tidak menghasilkan paket setengah.
    $installed = [];
    foreach ($artifacts as $artifact) {
        $target = $targetRoot . '/' . $artifact['name'];
        $temporary = $targetRoot . '/.' . $artifact['name'] . '.tmp-' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, $artifact['contents'], LOCK_EX) === false) {
            throw new RuntimeException('Gagal menulis sementara: ' . $artifact['name'], 500);
        }
        @chmod($temporary, 0644);
        if (!rename($temporary, $target)) {
            @unlink($temporary);
            throw new RuntimeException('Gagal memasang: ' . $artifact['name'], 500);
        }
        @chmod($target, 0644);
        $installed[] = [
            'name' => $artifact['name'],
            'path' => $target,
            'sha256' => hash_file('sha256', $target),
            'size' => filesize($target),
        ];
    }

    // Caption penyederhanaan paket: launcher lama dihapus setelah tiga artefak
    // pengganti berhasil dipasang agar tombol operator hanya tersisa satu.
    foreach (['JALANKAN MONITOR.bat', 'JALANKAN MONITOR TANPA JENDELA.vbs'] as $obsoleteName) {
        $obsoletePath = $targetRoot . '/' . $obsoleteName;
        if (is_file($obsoletePath) && !unlink($obsoletePath)) {
            throw new RuntimeException('Launcher lama tidak dapat dihapus: ' . $obsoleteName, 500);
        }
    }

    // Caption secret: token tetap terpisah mode 0660; database hanya menyimpan hash token.
    $tokenFile = $targetRoot . '/.xc3000s-webhook-token';
    $webhookToken = trim((string)MATERIAL_REMNANT_WEBHOOK_TOKEN);
    $storedHashStmt = $pdo->prepare("SELECT value FROM Settings WHERE `key`='material_remnant_webhook_token_hash' LIMIT 1");
    $storedHashStmt->execute();
    $storedHash = strtolower(trim((string)($storedHashStmt->fetchColumn() ?: '')));
    if ($webhookToken === '' && is_file($tokenFile)) {
        $candidate = trim((string)file_get_contents($tokenFile));
        if ($candidate !== '' && preg_match('/^[a-f0-9]{64}$/', $storedHash) && hash_equals($storedHash, hash('sha256', $candidate))) {
            $webhookToken = $candidate;
        }
    }
    if ($webhookToken === '') {
        $webhookToken = bin2hex(random_bytes(32));
        $storedHash = hash('sha256', $webhookToken);
        $pdo->prepare(
            "INSERT INTO Settings (`key`, value, createdAt, updatedAt)
             VALUES ('material_remnant_webhook_token_hash', ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()"
        )->execute([$storedHash]);
    }
    $tokenTemporary = $targetRoot . '/.xc3000s-webhook-token.tmp-' . bin2hex(random_bytes(6));
    if (file_put_contents($tokenTemporary, $webhookToken . "\n", LOCK_EX) === false) {
        throw new RuntimeException('Token lokal XC3000S tidak dapat ditulis.', 500);
    }
    @chmod($tokenTemporary, 0660);
    if (!rename($tokenTemporary, $tokenFile)) {
        @unlink($tokenTemporary);
        throw new RuntimeException('Token lokal XC3000S tidak dapat dipasang.', 500);
    }
    @chmod($tokenFile, 0660);

    return [
        'directory' => $targetRoot,
        'files' => $installed,
        'token_file' => $tokenFile,
        'token_configured' => true,
    ];
}

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$isWebhookRequest = isset($_GET['webhook']);
$isWebhook = $method === 'POST' && $isWebhookRequest;
$isHeartbeat = $isWebhook && isset($_GET['heartbeat']);
$isCapture = $isWebhook && isset($_GET['capture']);
// Caption performa: presence/capture memakai fallback skema sehingga tidak perlu
// menjalankan seluruh pemeriksaan migrasi Dashboard pada setiap denyut mesin.
$isPresenceRead = $method === 'GET' && (string)($_GET['action'] ?? '') === 'machine-status';
$pdo = getDB(!($isPresenceRead || $isHeartbeat || $isCapture));
$service = new MaterialRemnantService($pdo);

try {
    // Caption health mesin: UI operator menguji URL/token tanpa membuat kartu atau histori palsu.
    if ($method === 'GET' && $isWebhookRequest && isset($_GET['health'])) {
        remnantRequireWebhookToken($pdo);
        remnantOk([
            'machine_api' => 'Galeri Sisa Bahan siap menerima event XC3000S.',
            'server_time' => gmdate('c'),
            'api_version' => 1,
        ]);
    }
    // Caption preview web: frame terbaru memperbarui presence tanpa membuat kartu galeri atau event cutting baru.
    if ($isCapture) {
        remnantRequireWebhookToken($pdo);
        $capturePayload = remnantInput();
        $previewPath = remnantStoreMachineCapture($capturePayload);
        $machine = remnantWithSchemaFallback(
            $service,
            fn() => $service->recordMachineCapture($capturePayload, $previewPath)
        );
        notifySSE('material_remnant_machine_changed', [
            // Caption realtime: state lengkap mencegah setiap layar meminta ulang endpoint presence.
            'machine' => $machine,
            'machine_name' => $machine['machine_name'] ?? 'XC3000S',
            'status' => $machine['status'] ?? 'OFFLINE',
            'preview_updated_at' => $machine['preview_updated_at'] ?? null,
        ]);
        remnantOk(['machine' => $machine]);
    }
    // Caption heartbeat mesin: presence real-time tidak boleh membuat kartu galeri atau event cutting baru.
    if ($isHeartbeat) {
        remnantRequireWebhookToken($pdo);
        $heartbeatPayload = remnantEnrichFromJob($pdo, remnantInput());
        $machine = remnantWithSchemaFallback($service, fn() => $service->recordMachineHeartbeat($heartbeatPayload));
        notifySSE('material_remnant_machine_changed', [
            // Caption realtime: browser menerima hasil heartbeat tanpa query kedua ke PHP/MySQL.
            'machine' => $machine,
            'machine_name' => $machine['machine_name'] ?? 'XC3000S',
            'status' => $machine['status'] ?? 'OFFLINE',
        ]);
        remnantOk(['machine' => $machine]);
    }
    if ($isWebhook) {
        remnantRequireWebhookToken($pdo);
        $service->ensureSchema();
        $payload = remnantInput();
        $payload = remnantEnrichFromJob($pdo, $payload);
        [$previewPath, $previewName] = remnantStoreBase64Image($payload);
        $result = $service->ingestWebhook($payload, $previewPath, $previewName);
        notifySSE('material_remnant_changed', ['id' => (int)($result['item']['id'] ?? 0), 'event' => $payload['event'] ?? 'UNKNOWN']);
        remnantOk($result, $result['duplicate'] ? 200 : 201);
    }

    if ($isWebhookRequest) {
        remnantError('Metode atau aksi webhook tidak didukung.', 405);
    }

    $jwt = remnantRequireDashboard($pdo);
    if ($method === 'POST' && ($_GET['action'] ?? '') === 'install-bridge') {
        remnantRequireAdmin($jwt);
        remnantOk(['installation' => remnantInstallBridge($pdo)]);
    }
    if ($method === 'GET') {
        if (($_GET['action'] ?? '') === 'machine-status') {
            $machineName = isset($_GET['machine_name']) ? (string)$_GET['machine_name'] : null;
            $machine = remnantWithSchemaFallback($service, fn() => $service->machineStatus($machineName));
            remnantOk(['machine' => $machine]);
        }
        if (($_GET['action'] ?? '') === 'machine-preview') {
            $service->ensureSchema();
            $machineName = isset($_GET['machine_name']) ? (string)$_GET['machine_name'] : null;
            remnantServeMachineCapture($service, $machineName);
        }
        if (($_GET['action'] ?? '') === 'job-suggestions') {
            // Caption pencarian: kandidat JO hanya dibuka untuk pengguna Dashboard yang telah lolos JWT.
            $query = MaterialRemnantService::text($_GET['q'] ?? '', 120);
            remnantOk(['data' => $service->suggestJobs($query)]);
        }
        $service->ensureSchema();
        if (($_GET['action'] ?? '') === 'image') {
            $id = (int)($_GET['id'] ?? 0);
            if ($id < 1) remnantError('ID gambar wajib ada.', 422);
            remnantServeImage($pdo, $id);
        }
        $id = (int)($_GET['id'] ?? 0);
        if ($id > 0) {
            $item = $service->find($id);
            if (!$item) remnantError('Data sisa bahan tidak ditemukan.', 404);
            remnantOk(['item' => $item]);
        }
        remnantOk(['data' => $service->list($_GET)]);
    }

    if ($method === 'POST') {
        $service->ensureSchema();
        if (($_GET['action'] ?? '') === 'stock-status') {
            // Caption aksi galeri: perubahan pemakaian tidak melewati form sehingga ukuran dan foto kartu tetap utuh.
            $payload = remnantInput();
            $id = (int)($payload['id'] ?? 0);
            if ($id < 1) remnantError('ID sisa bahan wajib ada.', 422);
            $item = $service->changeStockStatus($id, (string)($payload['stock_status'] ?? ''), $jwt);
            notifySSE('material_remnant_changed', ['id' => (int)$item['id'], 'event' => 'STOCK_STATUS']);
            remnantOk(['item' => $item]);
        }
        $payload = remnantEnrichFromJob($pdo, remnantInput());
        [$previewPath, $previewName] = isset($_FILES['preview'])
            ? remnantStoreUploadedImage($_FILES['preview'])
            : [null, null];
        $item = $service->saveManual($payload, $jwt, $previewPath, $previewName);
        notifySSE('material_remnant_changed', ['id' => (int)$item['id'], 'event' => 'MANUAL_UPDATE']);
        remnantOk(['item' => $item], (int)($payload['id'] ?? 0) > 0 ? 200 : 201);
    }

    remnantError('Method not allowed.', 405);
} catch (InvalidArgumentException $e) {
    remnantError($e->getMessage(), 422);
} catch (RuntimeException $e) {
    $code = (int)$e->getCode();
    remnantError($e->getMessage(), $code >= 400 && $code <= 599 ? $code : 500);
} catch (Throwable $e) {
    error_log('material-remnants: ' . $e->getMessage());
    remnantError('Galeri sisa bahan sedang bermasalah. Periksa log server.', 500);
}
