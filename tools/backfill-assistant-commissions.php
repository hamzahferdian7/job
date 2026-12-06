<?php
/**
 * Pulihkan komisi yang belum tercatat dari Nota lunas milik asisten.
 *
 * Mode awal hanya menampilkan pratinjau. Tambahkan --apply setelah jumlah dan
 * nominal diperiksa. Status historis memakai batas bulan tanpa mengarang
 * tanggal pencairan yang tidak tersedia pada sumber data.
 *
 * Contoh:
 * php tools/backfill-assistant-commissions.php --users=JOKO,Rifki --paid-through=2026-10
 * php tools/backfill-assistant-commissions.php --users=JOKO,Rifki --paid-through=2026-10 --apply
 */

require_once dirname(__DIR__) . '/db.php';

$options = getopt('', ['users:', 'paid-through:', 'apply']);
$userInput = trim((string)($options['users'] ?? ''));
$paidThrough = trim((string)($options['paid-through'] ?? ''));
$apply = array_key_exists('apply', $options);

if ($userInput === '' || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $paidThrough)) {
    fwrite(STDERR, "Gunakan --users=Nama1,Nama2 --paid-through=YYYY-MM [--apply]\n");
    exit(2);
}

$users = array_values(array_unique(array_filter(array_map(
    static fn(string $name): string => mb_strtolower(trim($name), 'UTF-8'),
    explode(',', $userInput)
))));
if (!$users) {
    fwrite(STDERR, "Daftar pengguna komisi kosong.\n");
    exit(2);
}

$cutoff = (new DateTimeImmutable($paidThrough . '-01 00:00:00'))
    ->modify('+1 month')
    ->format('Y-m-d H:i:s');
$pdo = getDB(false);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$userPlaceholders = implode(',', array_fill(0, count($users), '?'));

/** Caption kandidat: hanya Nota DEAL yang lunas, punya config, dan belum memiliki komisi aktif. */
function missingCommissionRows(PDO $pdo, array $users, string $placeholders): array
{
    $sql = "SELECT DISTINCT
                du.id AS user_id, du.name AS user_name,
                cc.type AS commission_type, cc.value AS commission_value, cc.max_amount,
                sq.id AS sq_id, j.id AS job_id, j.total_price, j.diskon,
                COALESCE((SELECT MAX(p.created_at) FROM Payments p WHERE p.job_id = j.id), j.updatedAt, j.createdAt) AS settled_at
            FROM SalesQuotations sq
            JOIN JobDetails j ON j.id = sq.converted_jo_id
            JOIN DashboardUsers du ON (
                LOWER(TRIM(du.name)) = LOWER(TRIM(COALESCE(NULLIF(sq.assistant_name, ''), NULLIF(sq.sales_name, ''))))
                OR LOWER(TRIM(du.username)) = LOWER(TRIM(COALESCE(NULLIF(sq.assistant_name, ''), NULLIF(sq.sales_name, ''))))
            )
            JOIN CommissionConfig cc ON cc.user_id = du.id AND cc.value > 0
            LEFT JOIN Commissions c ON c.job_id = j.id AND c.user_id = du.id AND c.status != 'cancelled'
            WHERE sq.status = 'DEAL'
              AND j.is_paid = 1
              AND c.id IS NULL
              AND (LOWER(TRIM(du.name)) IN ($placeholders) OR LOWER(TRIM(du.username)) IN ($placeholders))
            ORDER BY settled_at, j.id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([...$users, ...$users]);
    return $stmt->fetchAll();
}

/** Caption nominal: pratinjau memakai aturan voucher, persentase, dan batas maksimum yang sama dengan transaksi asli. */
function commissionPreview(PDO $pdo, array $rows, string $cutoff): array
{
    $voucherService = new ReviewVoucherService($pdo);
    $summary = [];
    foreach ($rows as $row) {
        $base = ReviewVoucherService::commissionBase(
            (float)$row['total_price'],
            (float)($row['diskon'] ?? 0),
            $voucherService->companySubsidyForJob((int)$row['job_id'])
        );
        $value = (float)$row['commission_value'];
        $amount = $row['commission_type'] === 'percentage' ? round($base * $value / 100, 2) : $value;
        $maximum = (float)($row['max_amount'] ?? 0);
        if ($maximum > 0 && $amount > $maximum) $amount = $maximum;
        $status = (string)$row['settled_at'] < $cutoff ? 'paid' : 'earned';
        $month = substr((string)$row['settled_at'], 0, 7);
        $key = $row['user_name'] . '|' . $month . '|' . $status;
        if (!isset($summary[$key])) {
            $summary[$key] = [
                'user_name' => $row['user_name'],
                'month' => $month,
                'status' => $status,
                'notes' => 0,
                'commission_amount' => 0.0,
            ];
        }
        $summary[$key]['notes']++;
        $summary[$key]['commission_amount'] += $amount;
    }
    foreach ($summary as &$item) $item['commission_amount'] = round($item['commission_amount'], 2);
    unset($item);
    return array_values($summary);
}

$missing = missingCommissionRows($pdo, $users, $userPlaceholders);
$preview = commissionPreview($pdo, $missing, $cutoff);
$existingStmt = $pdo->prepare(
    "SELECT du.name AS user_name, COUNT(*) AS notes, SUM(c.commission_amount) AS commission_amount
     FROM Commissions c
     JOIN DashboardUsers du ON du.id = c.user_id
     WHERE c.status = 'earned'
       AND c.earned_at < ?
       AND (LOWER(TRIM(du.name)) IN ($userPlaceholders) OR LOWER(TRIM(du.username)) IN ($userPlaceholders))
     GROUP BY du.id, du.name
     ORDER BY du.name"
);
$existingStmt->execute([$cutoff, ...$users, ...$users]);

echo json_encode([
    'mode' => $apply ? 'apply' : 'preview',
    'paid_through' => $paidThrough,
    'missing_commissions' => $preview,
    'existing_pending_to_mark_paid' => $existingStmt->fetchAll(),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;

if (!$apply) exit(0);

try {
    $pdo->beginTransaction();
    $inserted = 0;
    $lockJob = $pdo->prepare('SELECT id FROM JobDetails WHERE id = ? FOR UPDATE');
    foreach ($missing as $row) {
        // Caption idempotensi: kunci Nota sebelum cek dan insert agar dua proses tidak membuat komisi ganda.
        $lockJob->execute([(int)$row['job_id']]);
        calculateCommission($pdo, (int)$row['job_id']);
        $find = $pdo->prepare(
            "SELECT id FROM Commissions
             WHERE job_id = ? AND user_id = ? AND status != 'cancelled'
             ORDER BY id DESC LIMIT 1"
        );
        $find->execute([(int)$row['job_id'], (int)$row['user_id']]);
        $commissionId = (int)$find->fetchColumn();
        if ($commissionId <= 0) {
            throw new RuntimeException('Komisi job #' . (int)$row['job_id'] . ' gagal dibuat');
        }
        $earnedAt = (string)$row['settled_at'];
        $periodWeek = (new DateTimeImmutable($earnedAt))->format('o-\WW');
        $status = $earnedAt < $cutoff ? 'paid' : 'earned';
        $update = $pdo->prepare(
            "UPDATE Commissions
             SET earned_at = ?, period_week = ?, status = ?, paid_at = NULL
             WHERE id = ?"
        );
        $update->execute([$earnedAt, $periodWeek, $status, $commissionId]);
        $inserted++;
    }

    /** Caption pencairan historis: status dibetulkan tanpa membuat tanggal bayar palsu. */
    $markPaid = $pdo->prepare(
        "UPDATE Commissions c
         JOIN DashboardUsers du ON du.id = c.user_id
         SET c.status = 'paid'
         WHERE c.status = 'earned'
           AND c.earned_at < ?
           AND (LOWER(TRIM(du.name)) IN ($userPlaceholders) OR LOWER(TRIM(du.username)) IN ($userPlaceholders))"
    );
    $markPaid->execute([$cutoff, ...$users, ...$users]);
    $markedPaid = $markPaid->rowCount();
    $pdo->commit();
    notifySSE('commissions_changed', []);

    echo json_encode([
        'success' => true,
        'inserted' => $inserted,
        'marked_paid' => $markedPaid,
        'paid_at' => null,
        'paid_at_note' => 'Tanggal pencairan historis tidak tersedia sehingga tidak dibuat-buat.',
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
