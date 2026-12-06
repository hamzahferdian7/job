<?php
declare(strict_types=1);

namespace App\PaymentReconciliation;

use PDO;
use PDOException;
use RuntimeException;

require_once __DIR__ . '/BrimoSenderAccount.php';

/** Caption: keputusan deposit dan pembayaran Mitra disimpan dalam transaksi MySQL yang sama. */
final class MitraDepositRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ensureSchema(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS BrimoMitraDeposits (
    bank_transaction_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    mitra_user_id INT NOT NULL,
    mitra_name VARCHAR(120) NOT NULL,
    mitra_payment_id INT NOT NULL UNIQUE,
    recorded_by VARCHAR(120) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    /** Caption: akun pelanggan langsung juga bisa punya mapping Mitra, sehingga role dan tipe diperiksa. */
    public function activePartners(): array
    {
        return $this->pdo->query(<<<'SQL'
SELECT u.id, u.nama AS name
FROM mitra.users u
INNER JOIN mitra.mitra_tables mt ON mt.user_id=u.id
WHERE u.is_active=1 AND u.role='mitra' AND mt.table_type IN ('standard','dxf','simple')
ORDER BY u.nama, u.id
SQL)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Caption: kunci verifikasi saat mencatat agar pencabutan dan deposit tidak saling mendahului. */
    public function verifiedSender(array $bank): ?array
    {
        $sender = BrimoSenderAccount::fromCredit($bank);
        if ($sender === null) return null;

        try {
            $stmt = $this->pdo->prepare(<<<'SQL'
SELECT id, user_id, account_holder
FROM mitra.sender_accounts
WHERE bank_code=? AND active_account_number=? AND verified_at<=?
FOR UPDATE
SQL);
            $stmt->execute([$sender['bank_code'], $sender['number'], $bank['transaction_at']]);
        } catch (PDOException $error) {
            // Caption deployment: bila migrasi Mitra belum dipasang, antrean rekonsiliasi biasa tetap tersedia.
            if ((int)($error->errorInfo[1] ?? 0) === 1146) return null;
            throw $error;
        }
        $verified = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$verified) return null;
        $verified['last4'] = substr($sender['number'], -4);
        $verified['holder_conflict'] = $sender['holder'] !== ''
            && BrimoSenderAccount::holderKey($sender['holder']) !== BrimoSenderAccount::holderKey($verified['account_holder']);
        return $verified;
    }

    /** Caption: nominal dan tanggal berasal dari bank. Saldo tidak boleh digandakan dengan transaksi Mitra terdahulu. */
    public function record(array $bank, int $partnerId, string $actor): array
    {
        if (!$this->pdo->inTransaction()) throw new RuntimeException('Deposit BRImo harus memakai transaksi aktif.');
        $validPartner = $this->pdo->prepare(<<<'SQL'
SELECT u.nama
FROM mitra.users u
INNER JOIN mitra.mitra_tables mt ON mt.user_id=u.id
WHERE u.id=? AND u.is_active=1 AND u.role='mitra' AND mt.table_type IN ('standard','dxf','simple')
LIMIT 1 FOR UPDATE
SQL);
        $validPartner->execute([$partnerId]);
        $name = trim((string)$validPartner->fetchColumn());
        if ($name === '') throw new PaymentReconciliationException('Akun Mitra sudah tidak tersedia.', 409);

        $bankId = (int)$bank['id'];
        $timestamp = (string)$bank['transaction_at'];
        $day = substr($timestamp, 0, 10);
        $time = substr($timestamp, 11, 8);
        $sourceId = 'brimo:' . $bankId;
        // Caption: pembayaran manual lama mungkin tidak mencatat jam, sehingga kandidat senilai pada hari itu perlu dicek.
        $duplicate = $this->pdo->prepare(<<<'SQL'
SELECT id FROM mitra.pembayaran
WHERE source_message_id=?
   OR (user_id=? AND jenis='transfer' AND tanggal=? AND jumlah=?
       AND (source_transfer_time IS NULL OR ABS(TIME_TO_SEC(TIMEDIFF(source_transfer_time, ?))) <= 60))
LIMIT 1 FOR UPDATE
SQL);
        $duplicate->execute([$sourceId, $partnerId, $day, $bank['amount'], $time]);
        if ($duplicate->fetchColumn()) {
            throw new PaymentReconciliationException('Ada pembayaran Mitra dengan nominal dan waktu yang serupa. Periksa riwayat Mitra.', 409);
        }
        $insert = $this->pdo->prepare(<<<'SQL'
INSERT INTO mitra.pembayaran
    (user_id, garapan_id, jenis, tanggal, jumlah, filename, catatan, source_channel, source_message_id, source_transfer_time)
VALUES (?, NULL, 'transfer', ?, ?, NULL, ?, 'brimo', ?, ?)
SQL);
        $insert->execute([$partnerId, $day, $bank['amount'], 'Rekonsiliasi BRImo #' . $bankId, $sourceId, $time]);
        $paymentId = (int)$this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO BrimoMitraDeposits (bank_transaction_id, mitra_user_id, mitra_name, mitra_payment_id, recorded_by) VALUES (?,?,?,?,?)'
        )->execute([$bankId, $partnerId, $name, $paymentId, mb_substr($actor, 0, 120)]);
        return ['mitra_payment_id' => $paymentId, 'mitra_name' => $name];
    }
}
