<?php
/**
 * Price List API
 *
 * GET    /japi/prices/       → list all prices (any authenticated user)
 * POST   /japi/prices/       → add new price (admin only)
 * PUT    /japi/prices/?id=X  → update price (admin only)
 * DELETE /japi/prices/?id=X  → delete price (admin only)
 */
require_once dirname(__DIR__) . '/db.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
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

function requireAuth() {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) jsonErr('Token tidak ada', 401);
    $jwt = verifyJwt($m[1], JWT_SECRET);
    if (!$jwt) jsonErr('Token tidak valid', 401);
    return $jwt;
}

function hasPermission($jwt, array $roles) {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    foreach ($roles as $r) { if (in_array($r, $perms)) return true; }
    return false;
}

function ensurePricingBetaTables(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS PriceListBeta (
        id INT NOT NULL AUTO_INCREMENT,
        material VARCHAR(100) NOT NULL,
        tebal DECIMAL(5,1) NOT NULL,
        jasa_standar INT NOT NULL DEFAULT 0,
        jasa_rumit INT NOT NULL DEFAULT 0,
        bahan_standar INT NOT NULL DEFAULT 0,
        bahan_rumit INT NOT NULL DEFAULT 0,
        harga_bahan_modal INT NOT NULL DEFAULT 0,
        transport INT NOT NULL DEFAULT 0,
        waste_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
        laba_standar_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
        laba_rumit_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
        round_to INT NOT NULL DEFAULT 10000,
        tanggal_kulakan DATE NULL,
        supplier VARCHAR(150) NULL,
        catatan TEXT NULL,
        createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_material_tebal_beta (material, tebal)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS PriceHistory (
        id INT NOT NULL AUTO_INCREMENT,
        batch_id VARCHAR(40) NOT NULL,
        material VARCHAR(100) NOT NULL,
        tebal DECIMAL(5,1) NOT NULL,
        old_jasa_standar INT NULL,
        old_jasa_rumit INT NULL,
        old_bahan_standar INT NULL,
        old_bahan_rumit INT NULL,
        new_jasa_standar INT NOT NULL DEFAULT 0,
        new_jasa_rumit INT NOT NULL DEFAULT 0,
        new_bahan_standar INT NOT NULL DEFAULT 0,
        new_bahan_rumit INT NOT NULL DEFAULT 0,
        harga_bahan_modal INT NOT NULL DEFAULT 0,
        transport INT NOT NULL DEFAULT 0,
        waste_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
        laba_standar_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
        laba_rumit_pct DECIMAL(6,2) NOT NULL DEFAULT 0,
        round_to INT NOT NULL DEFAULT 10000,
        tanggal_kulakan DATE NULL,
        supplier VARCHAR(150) NULL,
        catatan TEXT NULL,
        applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_price_history_material_tebal (material, tebal),
        KEY idx_price_history_batch (batch_id),
        KEY idx_price_history_applied_at (applied_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function cleanBetaPayload(array $body): array {
    $tanggal = trim((string)($body['tanggal_kulakan'] ?? ''));
    if ($tanggal !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) $tanggal = '';
    return [
        'material' => trim((string)($body['material'] ?? '')),
        'tebal' => (float)($body['tebal'] ?? 0),
        'jasa_standar' => max(0, (int)($body['jasa_standar'] ?? 0)),
        'jasa_rumit' => max(0, (int)($body['jasa_rumit'] ?? 0)),
        'bahan_standar' => max(0, (int)($body['bahan_standar'] ?? 0)),
        'bahan_rumit' => max(0, (int)($body['bahan_rumit'] ?? 0)),
        'harga_bahan_modal' => max(0, (int)($body['harga_bahan_modal'] ?? 0)),
        'transport' => max(0, (int)($body['transport'] ?? 0)),
        'waste_pct' => max(0, min(100, (float)($body['waste_pct'] ?? 0))),
        'laba_standar_pct' => max(0, min(300, (float)($body['laba_standar_pct'] ?? 0))),
        'laba_rumit_pct' => max(0, min(300, (float)($body['laba_rumit_pct'] ?? 0))),
        'round_to' => max(0, (int)($body['round_to'] ?? 10000)),
        'tanggal_kulakan' => $tanggal ?: null,
        'supplier' => trim((string)($body['supplier'] ?? '')),
        'catatan' => trim((string)($body['catatan'] ?? '')),
    ];
}

function insertOrUpdateBeta(PDO $pdo, array $data, ?int $id = null): array {
    if ($data['material'] === '') jsonErr('Material wajib diisi');
    if ($data['tebal'] <= 0) jsonErr('Tebal harus > 0');
    if ($id) {
        $stmt = $pdo->prepare("UPDATE PriceListBeta SET
            material=?, tebal=?, jasa_standar=?, jasa_rumit=?, bahan_standar=?, bahan_rumit=?,
            harga_bahan_modal=?, transport=?, waste_pct=?, laba_standar_pct=?, laba_rumit_pct=?,
            round_to=?, tanggal_kulakan=?, supplier=?, catatan=?
            WHERE id=?");
        $stmt->execute([
            $data['material'], $data['tebal'], $data['jasa_standar'], $data['jasa_rumit'],
            $data['bahan_standar'], $data['bahan_rumit'], $data['harga_bahan_modal'],
            $data['transport'], $data['waste_pct'], $data['laba_standar_pct'], $data['laba_rumit_pct'],
            $data['round_to'], $data['tanggal_kulakan'], $data['supplier'], $data['catatan'], $id,
        ]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO PriceListBeta
            (material, tebal, jasa_standar, jasa_rumit, bahan_standar, bahan_rumit,
             harga_bahan_modal, transport, waste_pct, laba_standar_pct, laba_rumit_pct,
             round_to, tanggal_kulakan, supplier, catatan)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE
             jasa_standar=VALUES(jasa_standar), jasa_rumit=VALUES(jasa_rumit),
             bahan_standar=VALUES(bahan_standar), bahan_rumit=VALUES(bahan_rumit),
             harga_bahan_modal=VALUES(harga_bahan_modal), transport=VALUES(transport),
             waste_pct=VALUES(waste_pct), laba_standar_pct=VALUES(laba_standar_pct),
             laba_rumit_pct=VALUES(laba_rumit_pct), round_to=VALUES(round_to),
             tanggal_kulakan=VALUES(tanggal_kulakan), supplier=VALUES(supplier),
             catatan=VALUES(catatan), updatedAt=NOW()");
        $stmt->execute([
            $data['material'], $data['tebal'], $data['jasa_standar'], $data['jasa_rumit'],
            $data['bahan_standar'], $data['bahan_rumit'], $data['harga_bahan_modal'],
            $data['transport'], $data['waste_pct'], $data['laba_standar_pct'], $data['laba_rumit_pct'],
            $data['round_to'], $data['tanggal_kulakan'], $data['supplier'], $data['catatan'],
        ]);
        $id = (int)$pdo->lastInsertId();
        if (!$id) {
            $find = $pdo->prepare("SELECT id FROM PriceListBeta WHERE material=? AND tebal=?");
            $find->execute([$data['material'], $data['tebal']]);
            $id = (int)$find->fetchColumn();
        }
    }
    $row = $pdo->prepare("SELECT * FROM PriceListBeta WHERE id=?");
    $row->execute([$id]);
    return $row->fetch(PDO::FETCH_ASSOC) ?: [];
}

$method = $_SERVER['REQUEST_METHOD'];
$jwt    = requireAuth();
$pdo    = getDB();
$id     = (int)($_GET['id'] ?? 0);
enforceInternetAccess($pdo, $jwt);
ensurePricingBetaTables($pdo);

// GET — beta price list
if ($method === 'GET') {
    if (isset($_GET['beta'])) {
        $stmt = $pdo->query("SELECT * FROM PriceListBeta ORDER BY material ASC, tebal ASC");
        echo json_encode(['data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    if (isset($_GET['history'])) {
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 60)));
        $stmt = $pdo->query("SELECT * FROM PriceHistory ORDER BY applied_at DESC, id DESC LIMIT {$limit}");
        echo json_encode(['data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        exit;
    }

    $stmt = $pdo->query("SELECT * FROM PriceList ORDER BY material ASC, tebal ASC");
    $prices = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Include payment tolerance settings
    $tolPct = $pdo->query("SELECT value FROM Settings WHERE `key`='payment_tolerance_pct' LIMIT 1")->fetchColumn();
    $tolMax = $pdo->query("SELECT value FROM Settings WHERE `key`='payment_tolerance_max' LIMIT 1")->fetchColumn();
    // Fallback: cek key lama 'payment_tolerance_min'
    if ($tolMax === false) $tolMax = $pdo->query("SELECT value FROM Settings WHERE `key`='payment_tolerance_min' LIMIT 1")->fetchColumn();

    $pricingRaw = $pdo->query("SELECT value FROM Settings WHERE `key`='pricing_calc_components' LIMIT 1")->fetchColumn();
    $pricingComponents = [];
    if ($pricingRaw !== false && $pricingRaw !== '') {
        $decoded = json_decode($pricingRaw, true);
        if (is_array($decoded)) $pricingComponents = $decoded;
    }

    echo json_encode([
        'data' => $prices,
        'tolerance' => [
            'pct' => $tolPct !== false ? (int)$tolPct : 10,
            'max' => $tolMax !== false ? (int)$tolMax : 50000,
        ],
        'pricing' => $pricingComponents,
    ]);
    exit;
}

// POST — add stable/beta price or apply beta (admin only)
if ($method === 'POST') {
    if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);
    $body     = json_decode(file_get_contents('php://input'), true) ?: [];

    if (isset($_GET['beta'])) {
        $row = insertOrUpdateBeta($pdo, cleanBetaPayload($body));
        notifySSE('prices_changed', []);
        echo json_encode($row);
        exit;
    }

    if (isset($_GET['seed_beta'])) {
        $material = trim((string)($body['material'] ?? $_GET['material'] ?? ''));
        $sql = "SELECT * FROM PriceList" . ($material !== '' ? " WHERE material = ?" : "") . " ORDER BY material ASC, tebal ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($material !== '' ? [$material] : []);
        $stableRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($stableRows as $r) {
            insertOrUpdateBeta($pdo, [
                'material' => $r['material'],
                'tebal' => (float)$r['tebal'],
                'jasa_standar' => (int)$r['harga_jasa_reseller'],
                'jasa_rumit' => (int)$r['harga_jasa'],
                'bahan_standar' => (int)$r['harga_bahan_reseller'],
                'bahan_rumit' => (int)$r['harga_bahan'],
                'harga_bahan_modal' => 0,
                'transport' => 0,
                'waste_pct' => 0,
                'laba_standar_pct' => 0,
                'laba_rumit_pct' => 0,
                'round_to' => 10000,
                'tanggal_kulakan' => null,
                'supplier' => '',
                'catatan' => 'Disalin dari harga stabil',
            ]);
        }
        notifySSE('prices_changed', []);
        echo json_encode(['success' => true, 'count' => count($stableRows)]);
        exit;
    }

    if (isset($_GET['apply_beta'])) {
        $material = trim((string)($body['material'] ?? ''));
        if ($material === '') jsonErr('Material wajib dipilih');
        $rowsStmt = $pdo->prepare("SELECT * FROM PriceListBeta WHERE material=? ORDER BY tebal ASC");
        $rowsStmt->execute([$material]);
        $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) jsonErr('Belum ada harga beta untuk material ini');

        $batchId = 'PB-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $pdo->beginTransaction();
        try {
            $findStable = $pdo->prepare("SELECT * FROM PriceList WHERE material=? AND tebal=? FOR UPDATE");
            $updateStable = $pdo->prepare("UPDATE PriceList SET harga_jasa=?, harga_jasa_reseller=?, harga_bahan=?, harga_bahan_reseller=? WHERE id=?");
            $insertStable = $pdo->prepare("INSERT INTO PriceList (material, tebal, harga_jasa, harga_jasa_reseller, harga_bahan, harga_bahan_reseller) VALUES (?,?,?,?,?,?)");
            $insertHistory = $pdo->prepare("INSERT INTO PriceHistory
                (batch_id, material, tebal,
                 old_jasa_standar, old_jasa_rumit, old_bahan_standar, old_bahan_rumit,
                 new_jasa_standar, new_jasa_rumit, new_bahan_standar, new_bahan_rumit,
                 harga_bahan_modal, transport, waste_pct, laba_standar_pct, laba_rumit_pct,
                 round_to, tanggal_kulakan, supplier, catatan, applied_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())");

            foreach ($rows as $r) {
                $findStable->execute([$r['material'], $r['tebal']]);
                $old = $findStable->fetch(PDO::FETCH_ASSOC);
                if ($old) {
                    $updateStable->execute([
                        (int)$r['jasa_rumit'], (int)$r['jasa_standar'],
                        (int)$r['bahan_rumit'], (int)$r['bahan_standar'],
                        (int)$old['id'],
                    ]);
                } else {
                    $insertStable->execute([
                        $r['material'], $r['tebal'],
                        (int)$r['jasa_rumit'], (int)$r['jasa_standar'],
                        (int)$r['bahan_rumit'], (int)$r['bahan_standar'],
                    ]);
                }
                $insertHistory->execute([
                    $batchId, $r['material'], $r['tebal'],
                    $old ? (int)$old['harga_jasa_reseller'] : null,
                    $old ? (int)$old['harga_jasa'] : null,
                    $old ? (int)$old['harga_bahan_reseller'] : null,
                    $old ? (int)$old['harga_bahan'] : null,
                    (int)$r['jasa_standar'], (int)$r['jasa_rumit'],
                    (int)$r['bahan_standar'], (int)$r['bahan_rumit'],
                    (int)$r['harga_bahan_modal'], (int)$r['transport'],
                    (float)$r['waste_pct'], (float)$r['laba_standar_pct'], (float)$r['laba_rumit_pct'],
                    (int)$r['round_to'], $r['tanggal_kulakan'], $r['supplier'], $r['catatan'],
                ]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            jsonErr('Apply gagal: ' . $e->getMessage());
        }
        notifySSE('prices_changed', []);
        echo json_encode(['success' => true, 'batch_id' => $batchId, 'count' => count($rows)]);
        exit;
    }

    $material = trim($body['material'] ?? '');
    $tebal    = floatval($body['tebal'] ?? 0);
    $jasa     = intval($body['harga_jasa'] ?? 0);
    $jasaR    = intval($body['harga_jasa_reseller'] ?? 0);
    $bahan    = intval($body['harga_bahan'] ?? 0);
    $bahanR   = intval($body['harga_bahan_reseller'] ?? 0);
    if (!$material) jsonErr('Material wajib diisi');
    if ($tebal <= 0) jsonErr('Tebal harus > 0');

    try {
        $pdo->prepare("INSERT INTO PriceList (material, tebal, harga_jasa, harga_jasa_reseller, harga_bahan, harga_bahan_reseller) VALUES (?,?,?,?,?,?)")
            ->execute([$material, $tebal, $jasa, $jasaR, $bahan, $bahanR]);
        $newId = (int)$pdo->lastInsertId();
        notifySSE('prices_changed', []);
        $stmt  = $pdo->prepare("SELECT * FROM PriceList WHERE id = ?");
        $stmt->execute([$newId]);
        echo json_encode($stmt->fetch(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        if ($e->getCode() == 23000) jsonErr('Kombinasi material + tebal sudah ada');
        jsonErr('Database error: ' . $e->getMessage());
    }
    exit;
}

// PUT — update price OR save tolerance settings (admin only)
if ($method === 'PUT') {
    if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    if (isset($_GET['beta'])) {
        if (!$id) jsonErr('id wajib ada');
        $row = insertOrUpdateBeta($pdo, cleanBetaPayload($body), $id);
        notifySSE('prices_changed', []);
        echo json_encode($row);
        exit;
    }

    // Special: save pricing calculator components
    if (isset($_GET['pricing'])) {
        $components = $body['components'] ?? [];
        if (!is_array($components)) jsonErr('Data pricing tidak valid');

        $clean = [];
        foreach ($components as $key => $cfg) {
            if (!is_string($key) || !is_array($cfg)) continue;
            $clean[$key] = [
                'materialCost' => max(0, intval($cfg['materialCost'] ?? 0)),
                'wastePct' => max(0, min(100, floatval($cfg['wastePct'] ?? 0))),
                'transport' => max(0, intval($cfg['transport'] ?? 0)),
                'marginUmum' => max(0, min(300, floatval($cfg['marginUmum'] ?? 0))),
                'marginReseller' => max(0, min(300, floatval($cfg['marginReseller'] ?? 0))),
                'roundTo' => max(0, intval($cfg['roundTo'] ?? 10000)),
                'useCalc' => !empty($cfg['useCalc']),
            ];
        }

        $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
        $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt) VALUES ('pricing_calc_components', ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE value=?, updatedAt=NOW()")
            ->execute([$json, $json]);
        notifySSE('prices_changed', []);
        echo json_encode(['success' => true, 'pricing' => $clean]);
        exit;
    }

    // Special: save tolerance settings
    if (isset($_GET['tolerance'])) {
        $pct = max(0, min(50, intval($body['pct'] ?? 10)));
        $max = max(0, intval($body['max'] ?? 50000));
        $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt) VALUES ('payment_tolerance_pct', ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE value=?, updatedAt=NOW()")->execute([$pct, $pct]);
        $pdo->prepare("INSERT INTO Settings (`key`, value, createdAt, updatedAt) VALUES ('payment_tolerance_max', ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE value=?, updatedAt=NOW()")->execute([$max, $max]);
        notifySSE('prices_changed', []);
        echo json_encode(['success' => true, 'pct' => $pct, 'max' => $max]);
        exit;
    }

    if (!$id) jsonErr('id wajib ada');
    $sets = []; $vals = [];
    if (isset($body['material']))    { $sets[] = 'material = ?';    $vals[] = trim($body['material']); }
    if (isset($body['tebal']))       { $sets[] = 'tebal = ?';       $vals[] = floatval($body['tebal']); }
    if (isset($body['harga_jasa']))           { $sets[] = 'harga_jasa = ?';           $vals[] = intval($body['harga_jasa']); }
    if (isset($body['harga_jasa_reseller']))  { $sets[] = 'harga_jasa_reseller = ?';  $vals[] = intval($body['harga_jasa_reseller']); }
    if (isset($body['harga_bahan']))          { $sets[] = 'harga_bahan = ?';          $vals[] = intval($body['harga_bahan']); }
    if (isset($body['harga_bahan_reseller'])) { $sets[] = 'harga_bahan_reseller = ?'; $vals[] = intval($body['harga_bahan_reseller']); }
    if (!$sets) jsonErr('Tidak ada field yang diupdate');
    $vals[] = $id;
    $pdo->prepare("UPDATE PriceList SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
    notifySSE('prices_changed', []);
    $stmt = $pdo->prepare("SELECT * FROM PriceList WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) jsonErr('Harga tidak ditemukan', 404);
    echo json_encode($row);
    exit;
}

// DELETE — delete price (admin only)
if ($method === 'DELETE') {
    if (!hasPermission($jwt, ['job_admin'])) jsonErr('Akses ditolak', 403);
    if (!$id) jsonErr('id wajib ada');
    if (isset($_GET['beta'])) {
        $pdo->prepare("DELETE FROM PriceListBeta WHERE id = ?")->execute([$id]);
        notifySSE('prices_changed', []);
        echo json_encode(['success' => true]);
        exit;
    }
    $pdo->prepare("DELETE FROM PriceList WHERE id = ?")->execute([$id]);
    notifySSE('prices_changed', []);
    echo json_encode(['success' => true]);
    exit;
}

jsonErr('Method not allowed', 405);
