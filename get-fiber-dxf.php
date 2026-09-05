<?php
ob_start();
require_once __DIR__ . '/db.php';
/**
 * Scan folder fiber untuk DXF files
 * GET /get-fiber-dxf.php
 * Auth: Bearer JWT
 *
 * Returns:
 *   matched   : file yg ada di dalam folder yg terdaftar di FiberFolders (terhubung ke nota)
 *   unmatched : file DXF yg TIDAK ada di folder manapun dalam FiberFolders → "file nyasar"
 *               Konsep: garapan yg tidak memiliki nota/invoice
 */


// WA config tidak dipakai di sini (notifikasi nyasar hanya via dashboard admin)

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function jsonErr($msg, $code = 400) { ob_clean(); http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function jsonOk($data)              { ob_clean(); echo json_encode(array_merge(['success' => true], $data)); exit; }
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

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m)) jsonErr('Token tidak ada', 401);
$payload = verifyJwt($m[1], JWT_SECRET);
if (!$payload) jsonErr('Token tidak valid', 401);

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) { jsonErr('DB error', 500); }
enforceInternetAccess($pdo, $payload);

// Ambil semua fiber folders dari DB → buat set path (sudah terdaftar → bukan nyasar)
$folders = $pdo->query(
    "SELECT ff.id, ff.job_id, ff.folder_path, ff.finance_name,
            jo.order_number, jo.customer_name, jo.status
     FROM FiberFolders ff
     LEFT JOIN JobDetails jo ON jo.id = ff.job_id"
)->fetchAll(PDO::FETCH_ASSOC);

// Build map: folder_path (normalized, no trailing slash) → job info
$folderMap = [];
foreach ($folders as $f) {
    $folderMap[rtrim($f['folder_path'], '/')] = $f;
}

// Load semua order numbers untuk auto-match by filename
$allJobs = $pdo->query(
    "SELECT id, order_number, customer_name, sales_name, status, ukuran_items, total_price, material_type, bahan_dari, qty_total
     FROM JobDetails
     WHERE order_number IS NOT NULL AND order_number != ''"
)->fetchAll(PDO::FETCH_ASSOC);
$orderMap = [];
foreach ($allJobs as $aj) {
    $orderMap[strtolower(trim($aj['order_number']))] = $aj;
}
$autoMatchedCount = 0;

// Hanya tampilkan file nyasar yang muncul sejak 2026-02-25 00:00:00
$cutoff = mktime(0, 0, 0, 2, 25, 2026);

// Load path yang sudah diarsipkan → dikecualikan dari unmatched
$archivedPaths = [];
try {
    $archRows = $pdo->query("SELECT dxf_path FROM FiberDxfAlerts WHERE archived = 1")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($archRows as $p) $archivedPaths[$p] = true;
} catch (PDOException $e) { /* lanjut tanpa filter */ }

// Inbox sumber job eksternal tidak dihitung sebagai "file nyasar".
$externalInboxPrefixes = [];
$helmiInbox = FIBER_BASE . '/SYSTEM JOB DASHBOARD/HELMI TITANIUM/Produksi';
$helmiReal = realpath($helmiInbox);
if ($helmiReal) $externalInboxPrefixes[] = rtrim($helmiReal, '/') . '/';

// Scan semua file di FIBER_BASE secara rekursif
$matched   = [];
$unmatched = [];

if (is_dir(FIBER_BASE)) {
    $rit = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(FIBER_BASE, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($rit as $file) {
        if (!$file->isFile()) continue;
        $ext = strtolower($file->getExtension());
        // Only process DXF and image files
        if (!in_array($ext, ['dxf', 'jpg', 'jpeg', 'png'])) continue;

        $fullPath = $file->getPathname();
        $dirPath  = rtrim($file->getPath(), '/');
        $filename = $file->getFilename();
        $realFile = $file->getRealPath() ?: $fullPath;

        // Skip hidden files
        if ($filename[0] === '.') continue;

        // Skip DXF yang memang sedang menunggu diproses oleh API/folder job.
        $isExternalInbox = false;
        foreach ($externalInboxPrefixes as $prefix) {
            if (str_starts_with($realFile, $prefix)) { $isExternalInbox = true; break; }
        }
        if ($isExternalInbox) continue;

        // Skip file yang sudah di-unlink (archived=1 di FiberDxfAlerts)
        if (isset($archivedPaths[$fullPath])) continue;

	        // Jika filename memuat JO exact, itu lebih kuat daripada folder_path.
	        // Satu folder customer bisa dipakai beberapa nota, jadi mapping folder saja bisa salah.
	        $fnJO = null;
	        $jobInfo = null;
	        if ($ext === 'dxf') {
	            $fnLower = strtolower($filename);
	            if (preg_match('/jo-\d{8}-\d{3}/', $fnLower, $fnMatch)) $fnJO = $fnMatch[0];
	        }
	        if ($fnJO && isset($orderMap[$fnJO])) {
	            $aj = $orderMap[$fnJO];
	            $pdo->prepare("UPDATE JobDetails SET file_dxf = ? WHERE id = ? AND (file_dxf IS NULL OR file_dxf = '')")
	                ->execute([$dirPath, $aj['id']]);
	            if ($aj['status'] === 'SVG_TO_DXF') {
                    $detailState = clientDxfDetailState($aj);
                    if (empty($detailState['is_client_dxf']) || !empty($detailState['complete'])) {
                        $upd = $pdo->prepare("UPDATE JobDetails SET status='ANTRI_CUTTING', updatedAt=NOW() WHERE id=? AND status='SVG_TO_DXF'");
                        $upd->execute([$aj['id']]);
                        if ($upd->rowCount() > 0) {
                            $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt) VALUES (?,?,?,?,?,NOW())")
                                ->execute([$aj['id'], 'SVG_TO_DXF', 'ANTRI_CUTTING', 'system', 'DXF filename exact match -> otomatis Antri Cutting']);
                            $aj['status'] = 'ANTRI_CUTTING';
                            notifySSE('job_changed', ['action' => 'status', 'id' => $aj['id'], 'status' => 'ANTRI_CUTTING']);
                            shopNotifyWaGroupForJob($pdo, (int)$aj['id'], 'status', [
                                'from_status' => 'SVG_TO_DXF',
                                'to_status' => 'ANTRI_CUTTING',
                                'actor' => 'system',
                                'note' => 'DXF filename exact match otomatis Antri Cutting',
                            ]);
                        }
                    }
	            }
	            $jobInfo = [
	                'job_id'        => $aj['id'],
	                'folder_path'   => $dirPath,
	                'finance_name'  => $aj['sales_name'] ?? '',
	                'order_number'  => $aj['order_number'],
	                'customer_name' => $aj['customer_name'],
	                'status'        => $aj['status'],
	            ];
	        }

	        // Cek apakah file ini ada di dalam salah satu folder terdaftar
	        foreach ($folderMap as $fp => $info) {
	            if ($jobInfo) break;
	            if ($dirPath === $fp || strpos($dirPath . '/', $fp . '/') === 0) {
	                $jobInfo = $info;
	                break;
	            }
	        }

        // File di folder terdaftar = milik job folder itu (tidak diubah)
        // Proteksi auto-match ada di bawah (hanya untuk file yang belum punya folder)

        // Auto-match: jika belum cocok dan file DXF, cek nama file mengandung order_number
        // PROTEKSI: hanya match jika filename mengandung EXACT order number (bukan substring)
	        if (!$jobInfo && $ext === 'dxf') {
	            foreach ($orderMap as $orderNum => $aj) {
                // Hanya match jika filename JO = order number (exact, bukan partial)
                if ($fnJO && $fnJO === $orderNum) {
                    // Auto-match ditemukan! Pindahkan DXF ke folder SVG yang benar
                    $moveResult = moveDxfToJobFolder($pdo, $fullPath, $aj['id'], $aj['order_number']);
                    if ($moveResult) {
                        // Update path runtime jika file dipindahkan
                        $fullPath  = $moveResult['newPath'];
                        $dirPath   = rtrim(dirname($fullPath), '/');
                        $filename  = basename($fullPath);
                        if ($moveResult['moved']) $autoMatchedCount++;
                    } else {
                        // Fallback: register folder DXF saat ini (lama) jika move gagal
                        try {
                            $chk = $pdo->prepare("SELECT id FROM FiberFolders WHERE job_id=?");
                            $chk->execute([$aj['id']]);
                            if (!$chk->fetchColumn()) {
	                                $pdo->prepare("INSERT INTO FiberFolders (job_id, folder_path, finance_name, created_at)
	                                               VALUES (?,?,?,NOW())")
                                    ->execute([$aj['id'], $dirPath, $aj['sales_name'] ?? '']);
                            }
                            $pdo->prepare("UPDATE JobDetails SET file_dxf=?, updatedAt=NOW() WHERE id=?")
                                ->execute([$dirPath, $aj['id']]);
                            $autoMatchedCount++;
                        } catch (PDOException $e) { /* lanjut */ }
                    }

                    // Auto-advance: SVG_TO_DXF → ANTRI_CUTTING saat DXF terhubung
                    if ($aj['status'] === 'SVG_TO_DXF') {
                        $detailState = clientDxfDetailState($aj);
                        if (empty($detailState['is_client_dxf']) || !empty($detailState['complete'])) {
                            $upd = $pdo->prepare("UPDATE JobDetails SET status='ANTRI_CUTTING', updatedAt=NOW() WHERE id=? AND status='SVG_TO_DXF'");
                            $upd->execute([$aj['id']]);
                            if ($upd->rowCount() > 0) {
	                            $pdo->prepare("INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt) VALUES (?,?,?,?,?,NOW())")
	                                ->execute([$aj['id'], 'SVG_TO_DXF', 'ANTRI_CUTTING', 'system', 'DXF auto-match -> otomatis Antri Cutting']);
                                $aj['status'] = 'ANTRI_CUTTING';
                                notifySSE('job_changed', ['action' => 'status', 'id' => $aj['id'], 'status' => 'ANTRI_CUTTING']);
                                shopNotifyWaGroupForJob($pdo, (int)$aj['id'], 'status', [
                                    'from_status' => 'SVG_TO_DXF',
                                    'to_status' => 'ANTRI_CUTTING',
                                    'actor' => 'system',
                                    'note' => 'DXF auto-match otomatis Antri Cutting',
                                ]);
                            }
                        }
                    }

                    // Tambahkan ke folderMap runtime agar sibling files di folder ini ikut matched
                    $folderMap[$dirPath] = [
                        'job_id'        => $aj['id'],
                        'folder_path'   => $dirPath,
                        'finance_name'  => $aj['sales_name'] ?? '',
                        'order_number'  => $aj['order_number'],
                        'customer_name' => $aj['customer_name'],
                        'status'        => $aj['status'],
                    ];
                    $jobInfo = $folderMap[$dirPath];
                    break;
                }
            }
        }

        if ($jobInfo && !empty($jobInfo['order_number'])) {
            // Matched — terhubung ke nota
            $matched[] = [
                'id'            => $jobInfo['id'] ?? null, // FiberFolders record ID (untuk unlink)
                'path'          => $fullPath,
                'filename'      => $filename,
                'dir'           => $dirPath,
                'size'          => $file->getSize(),
                'mtime'         => $file->getMTime(),
                'job_id'        => $jobInfo['job_id'],
                'order_number'  => $jobInfo['order_number'],
                'customer_name' => $jobInfo['customer_name'],
                'status'        => $jobInfo['status'],
                'finance_name'  => $jobInfo['finance_name'] ?? '',
            ];
        } elseif ($ext === 'dxf' && $file->getMTime() >= $cutoff && !isset($archivedPaths[$fullPath])) {
            // Unmatched (nyasar) — hanya file DXF sejak cutoff date, belum diarsipkan
            // File ini ada di /home/barokah/fiber/ tapi tidak terhubung ke nota apapun
            $unmatched[] = [
                'path'     => $fullPath,
                'filename' => $filename,
                'dir'      => $dirPath,
                'size'     => $file->getSize(),
                'mtime'    => $file->getMTime(),
            ];
        }
        // Image files di luar folder terdaftar → diabaikan (tidak masuk nyasar)
    }
}

// Catat file nyasar baru di FiberDxfAlerts (untuk tracking, tanpa kirim WA)
$newCount = 0;
foreach ($unmatched as $u) {
    try {
        $check = $pdo->prepare("SELECT id FROM FiberDxfAlerts WHERE dxf_path = ?");
        $check->execute([$u['path']]);
        if (!$check->fetchColumn()) {
            $pdo->prepare("INSERT IGNORE INTO FiberDxfAlerts (dxf_path) VALUES (?)")->execute([$u['path']]);
            $newCount++;
        }
    } catch (PDOException $e) { /* lanjut */ }
}

if ($autoMatchedCount > 0 || $newCount > 0) {
    notifySSE('fiber_changed', [
        'action'       => 'scan_changed',
        'auto_matched' => $autoMatchedCount,
        'new_nyasar'   => $newCount,
    ]);
}

jsonOk([
    'matched'      => $matched,
    'unmatched'    => $unmatched,
    'new_nyasar'   => $newCount,
    'auto_matched' => $autoMatchedCount,
]);
