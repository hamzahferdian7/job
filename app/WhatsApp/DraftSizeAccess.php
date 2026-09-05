<?php

const DRAFT_SIZE_ACCESS_ALPHABET = 'BCDFGHJKLMNPQRSTVWXYZ0123456789';
const DRAFT_SIZE_ACCESS_LENGTH = 3;

/**
 * Caption: tabel capability memisahkan kode pendek dari ID job, sedangkan tabel
 * percobaan membatasi enumerasi kode oleh akun atau alamat jaringan yang sama.
 */
function draftSizeAccessEnsureSchema(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) return;

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS DraftSizeAccessLinks (
            job_id INT NOT NULL PRIMARY KEY,
            access_code CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NULL,
            issued_history_id INT NOT NULL DEFAULT 0,
            issued_at DATETIME NULL,
            invalidated_at DATETIME NULL,
            invalidated_reason VARCHAR(50) NULL,
            UNIQUE KEY uniq_draft_size_access_code (access_code),
            KEY idx_draft_size_access_active (invalidated_at, issued_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS DraftSizeAccessAttempts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            actor_hash CHAR(64) NOT NULL,
            ip_hash CHAR(64) NOT NULL,
            attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_draft_size_attempt_actor (actor_hash, attempted_at),
            KEY idx_draft_size_attempt_ip (ip_hash, attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    $ensured = true;
}

/** Caption: hanya tiga karakter dari alfabet yang disetujui dianggap kode valid. */
function draftSizeAccessNormalizeCode(?string $code): string
{
    $code = trim((string)$code);
    if (strlen($code) !== DRAFT_SIZE_ACCESS_LENGTH) return '';
    return preg_match('/^[BCDFGHJKLMNPQRSTVWXYZ0-9]{3}$/D', $code) ? $code : '';
}

/** Caption: kode dibuat dengan random_int agar tidak mengikuti urutan ID maupun waktu. */
function draftSizeAccessGenerateCode(): string
{
    $alphabet = DRAFT_SIZE_ACCESS_ALPHABET;
    $lastIndex = strlen($alphabet) - 1;
    $code = '';
    for ($index = 0; $index < DRAFT_SIZE_ACCESS_LENGTH; $index++) {
        $code .= $alphabet[random_int(0, $lastIndex)];
    }
    return $code;
}

/**
 * Caption: penerbitan memakai kode aktif lama jika masih aman; job yang pernah
 * selesai sesudah penerbitan selalu memperoleh kode baru saat dikirim ulang.
 */
function draftSizeAccessIssue(PDO $pdo, int $jobId): string
{
    if ($jobId < 1) throw new InvalidArgumentException('ID job tidak valid.');
    draftSizeAccessEnsureSchema($pdo);

    $jobStmt = $pdo->prepare("SELECT status FROM JobDetails WHERE id=? LIMIT 1");
    $jobStmt->execute([$jobId]);
    $status = (string)($jobStmt->fetchColumn() ?: '');
    if ($status === '' || in_array($status, ['SELESAI', 'DELETE'], true)) {
        throw new RuntimeException('Link ukuran tidak dapat diterbitkan untuk status ini.');
    }

    $existingStmt = $pdo->prepare(
        "SELECT l.access_code,
                EXISTS(
                    SELECT 1 FROM JobOrderHistories h
                    WHERE h.job_order_id=l.job_id AND h.to_status='SELESAI'
                      AND h.id > l.issued_history_id
                ) AS completed_after_issue
         FROM DraftSizeAccessLinks l
         WHERE l.job_id=? AND l.invalidated_at IS NULL
         LIMIT 1"
    );
    $existingStmt->execute([$jobId]);
    $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
    if ($existing && empty($existing['completed_after_issue'])) {
        $normalized = draftSizeAccessNormalizeCode($existing['access_code'] ?? '');
        if ($normalized !== '') return $normalized;
    }

    $historyStmt = $pdo->prepare("SELECT COALESCE(MAX(id), 0) FROM JobOrderHistories WHERE job_order_id=?");
    $historyStmt->execute([$jobId]);
    $historyId = (int)$historyStmt->fetchColumn();
    $upsert = $pdo->prepare(
        "INSERT INTO DraftSizeAccessLinks
            (job_id, access_code, issued_history_id, issued_at, invalidated_at, invalidated_reason)
         VALUES (?, ?, ?, NOW(), NULL, NULL)
         ON DUPLICATE KEY UPDATE
            access_code=VALUES(access_code),
            issued_history_id=VALUES(issued_history_id),
            issued_at=NOW(),
            invalidated_at=NULL,
            invalidated_reason=NULL"
    );

    for ($attempt = 0; $attempt < 100; $attempt++) {
        $code = draftSizeAccessGenerateCode();
        try {
            $upsert->execute([$jobId, $code, $historyId]);
            return $code;
        } catch (PDOException $error) {
            if ((string)$error->getCode() !== '23000') throw $error;
        }
    }
    throw new RuntimeException('Ruang kode link ukuran sedang penuh.');
}

/** Caption: kode benar-benar dikosongkan agar tidak hidup kembali setelah demote status. */
function draftSizeAccessInvalidate(PDO $pdo, int $jobId, string $reason = 'SELESAI'): void
{
    if ($jobId < 1) return;
    draftSizeAccessEnsureSchema($pdo);
    $stmt = $pdo->prepare(
        "UPDATE DraftSizeAccessLinks
         SET access_code=NULL, invalidated_at=NOW(), invalidated_reason=?
         WHERE job_id=? AND access_code IS NOT NULL"
    );
    $stmt->execute([substr($reason, 0, 50), $jobId]);
}

/**
 * Caption: resolver hanya mengembalikan satu payload ukuran dan menolak kode
 * yang selesai, dihapus, atau memiliki riwayat Selesai setelah diterbitkan.
 */
function draftSizeAccessResolve(PDO $pdo, string $code): array
{
    draftSizeAccessEnsureSchema($pdo);
    $code = draftSizeAccessNormalizeCode($code);
    if ($code === '') return ['state' => 'invalid'];

    $stmt = $pdo->prepare(
        "SELECT l.job_id, l.issued_history_id,
                j.order_number, j.customer_name, j.ukuran_items, j.status,
                EXISTS(
                    SELECT 1 FROM JobOrderHistories h
                    WHERE h.job_order_id=l.job_id AND h.to_status='SELESAI'
                      AND h.id > l.issued_history_id
                ) AS completed_after_issue
         FROM DraftSizeAccessLinks l
         INNER JOIN JobDetails j ON j.id=l.job_id
         WHERE BINARY l.access_code=BINARY ? AND l.invalidated_at IS NULL
         LIMIT 1"
    );
    $stmt->execute([$code]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['state' => 'invalid'];

    if (in_array((string)$row['status'], ['SELESAI', 'DELETE'], true) || !empty($row['completed_after_issue'])) {
        draftSizeAccessInvalidate($pdo, (int)$row['job_id'], (string)$row['status'] ?: 'SELESAI');
        return ['state' => 'expired'];
    }

    return [
        'state' => 'ok',
        'job' => [
            'order_number' => (string)$row['order_number'],
            'customer_name' => (string)$row['customer_name'],
            'status' => (string)$row['status'],
            'ukuran_items' => (string)($row['ukuran_items'] ?? '{}'),
        ],
    ];
}

/** Caption: lima tebakan per akun atau lima belas per IP dalam 15 menit membatasi brute force. */
function draftSizeAccessRateLimited(PDO $pdo, string $actorHash, string $ipHash): bool
{
    draftSizeAccessEnsureSchema($pdo);
    $stmt = $pdo->prepare(
        "SELECT
            SUM(actor_hash=?) AS actor_attempts,
            SUM(ip_hash=?) AS ip_attempts
         FROM DraftSizeAccessAttempts
         WHERE attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    $stmt->execute([$actorHash, $ipHash]);
    $counts = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return (int)($counts['actor_attempts'] ?? 0) >= 5 || (int)($counts['ip_attempts'] ?? 0) >= 15;
}

/**
 * Caption: named lock membuat pemeriksaan dan pencatatan tebakan berjalan berurutan,
 * sehingga banjir request paralel tidak dapat melewati ambang rate limit.
 */
function draftSizeAccessAcquireGuards(PDO $pdo, string $actorHash, string $ipHash): array
{
    $locks = [
        'draft_size_ip_' . substr($ipHash, 0, 32),
        'draft_size_actor_' . substr($actorHash, 0, 29),
    ];
    $acquired = [];
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 3)');
    foreach ($locks as $lock) {
        $stmt->execute([$lock]);
        if ((int)$stmt->fetchColumn() !== 1) {
            draftSizeAccessReleaseGuards($pdo, $acquired);
            return [];
        }
        $acquired[] = $lock;
    }
    return $acquired;
}

/** Caption: guard dilepas eksplisit agar request sah tidak menunggu koneksi database ditutup. */
function draftSizeAccessReleaseGuards(PDO $pdo, array $locks): void
{
    if (!$locks) return;
    $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    foreach (array_reverse($locks) as $lock) {
        $stmt->execute([$lock]);
    }
}

/** Caption: hanya tebakan gagal yang dicatat; data akun dan IP disimpan sebagai hash. */
function draftSizeAccessRecordFailure(PDO $pdo, string $actorHash, string $ipHash): void
{
    draftSizeAccessEnsureSchema($pdo);
    $stmt = $pdo->prepare("INSERT INTO DraftSizeAccessAttempts (actor_hash, ip_hash) VALUES (?, ?)");
    $stmt->execute([$actorHash, $ipHash]);
    $pdo->exec("DELETE FROM DraftSizeAccessAttempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");
}
