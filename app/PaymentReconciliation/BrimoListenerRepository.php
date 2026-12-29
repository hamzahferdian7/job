<?php

namespace App\PaymentReconciliation;

require_once dirname(__DIR__) . '/Identity/OperationalIdentityRegistry.php';

use App\Identity\OperationalIdentityRegistry;
use PDO;

/**
 * Caption bisnis: satu listener BRImo mewakili satu HP dan satu rekening sales,
 * sedangkan biodata rekening tetap bersumber dari master WASales.
 */
final class BrimoListenerRepository
{
    private bool $schemaReady = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Caption startup: service boleh melewati DDL setelah versi skema terverifikasi pada Settings. */
    public function assumeSchemaReady(): void
    {
        $this->schemaReady = true;
    }

    /** Caption skema: token mentah tidak pernah disimpan; database hanya menyimpan hash dan petunjuk akhirnya. */
    public function ensureSchema(): void
    {
        if ($this->schemaReady) return;
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS BrimoListeners (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    wa_sales_id INT NOT NULL,
    listener_key VARCHAR(80) NOT NULL,
    device_label VARCHAR(120) NOT NULL,
    sales_identity_key VARCHAR(120) NOT NULL,
    sales_name VARCHAR(120) NOT NULL,
    token_hash CHAR(64) NULL,
    token_hint VARCHAR(12) NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    last_seen_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_brimo_listener_sales (wa_sales_id),
    UNIQUE KEY uq_brimo_listener_key (listener_key),
    UNIQUE KEY uq_brimo_listener_token (token_hash),
    KEY idx_brimo_listener_identity (sales_identity_key, enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $this->syncFromWaSales();
        $this->schemaReady = true;
    }

    /** Caption sinkronisasi: hanya sales yang sudah memiliki biodata rekening memperoleh slot perangkat BRImo. */
    public function syncFromWaSales(): void
    {
        $rows = $this->pdo->query(<<<'SQL'
SELECT id, session_id, label, user_name, phone, bank_name, bank_account, bank_holder
FROM WASales
WHERE COALESCE(bank_name,'') != ''
   OR COALESCE(bank_account,'') != ''
   OR COALESCE(bank_holder,'') != ''
ORDER BY id ASC
SQL)->fetchAll(PDO::FETCH_ASSOC);

        $statement = $this->pdo->prepare(<<<'SQL'
INSERT INTO BrimoListeners
    (wa_sales_id, listener_key, device_label, sales_identity_key, sales_name)
VALUES (?, ?, ?, ?, ?)
ON DUPLICATE KEY UPDATE
    device_label=CASE
        WHEN VALUES(sales_identity_key)='hamzahferdian'
         AND BrimoListeners.device_label IN ('HP BRImo Ferdian', 'HP BRImo Ferdian •••877')
        THEN VALUES(device_label)
        ELSE BrimoListeners.device_label
    END,
    sales_identity_key=VALUES(sales_identity_key),
    sales_name=VALUES(sales_name),
    updated_at=NOW()
SQL);
        foreach ($rows as $row) {
            $salesName = trim((string)($row['user_name'] ?? ''))
                ?: trim((string)($row['label'] ?? ''))
                ?: ('Sales #' . (int)$row['id']);
            $salesKey = \salesIdentityKey($salesName);
            if ($salesKey === '') continue;
            $phone = preg_replace('/\D+/', '', (string)($row['phone'] ?? ''));
            $phoneHint = $phone !== '' ? ' •••' . substr($phone, -3) : '';
            $identity = OperationalIdentityRegistry::find($salesKey);
            $deviceLabel = $identity
                ? 'HP BRImo ' . $identity['primary']['role'] . ' •••' . $identity['primary']['phone_hint']
                : 'HP BRImo ' . $salesName . $phoneHint;
            $statement->execute([
                (int)$row['id'],
                'brimo-wa-' . (int)$row['id'],
                $deviceLabel,
                $salesKey,
                $salesName,
            ]);
        }
    }

    /** Caption daftar: nomor rekening dan telepon hanya dikirim dalam bentuk empat/tiga digit terakhir. */
    public function list(?string $salesScope = null): array
    {
        $this->ensureSchema();
        $where = '';
        $params = [];
        if ($salesScope !== null && $salesScope !== '') {
            $where = 'WHERE bl.sales_identity_key=?';
            $params[] = $salesScope;
        }
        // Mutasi terakhir per perangkat tetap sama saat admin memfilter atau membatasi daftar.
        $statement = $this->pdo->prepare(<<<SQL
SELECT bl.id, bl.listener_key, bl.device_label, bl.sales_identity_key, bl.sales_name,
       (SELECT MAX(bt.transaction_at) FROM BankTransactions bt
        WHERE bt.listener_id = bl.id AND bt.source = 'brimo' AND bt.status <> 'DELETED') AS last_transaction_at,
       bl.token_hint, bl.enabled, bl.last_seen_at, bl.created_at, bl.updated_at,
       ws.label AS sales_label, ws.session_id, ws.phone, ws.bank_name, ws.bank_account, ws.bank_holder
FROM BrimoListeners bl
INNER JOIN WASales ws ON ws.id=bl.wa_sales_id
{$where}
ORDER BY bl.sales_name ASC, bl.id ASC
SQL);
        $statement->execute($params);
        return array_map([$this, 'publicRow'], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Caption autentikasi perangkat: token acak dicari lewat SHA-256 dan listener nonaktif selalu ditolak. */
    public function resolveToken(string $token): array
    {
        $this->ensureSchema();
        $token = trim($token);
        if (strlen($token) < 48) {
            throw new PaymentReconciliationException('Token perangkat BRImo tidak valid.', 401);
        }
        $statement = $this->pdo->prepare(<<<'SQL'
SELECT bl.id, bl.listener_key, bl.device_label, bl.sales_identity_key, bl.sales_name, bl.enabled,
       ws.bank_name, ws.bank_account, ws.bank_holder
FROM BrimoListeners bl
INNER JOIN WASales ws ON ws.id=bl.wa_sales_id
WHERE bl.token_hash=? AND bl.enabled=1
LIMIT 1
SQL);
        $statement->execute([hash('sha256', $token)]);
        $listener = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$listener) throw new PaymentReconciliationException('Token perangkat BRImo tidak valid atau sudah dinonaktifkan.', 401);
        $this->pdo->prepare('UPDATE BrimoListeners SET last_seen_at=NOW(), updated_at=NOW() WHERE id=?')
            ->execute([(int)$listener['id']]);
        return $this->publicRow($listener);
    }

    /** Caption rotasi: token baru hanya dikembalikan sekali kepada superadmin lalu yang lama langsung gugur. */
    public function rotateToken(int $listenerId, string $deviceLabel = ''): array
    {
        $this->ensureSchema();
        $listener = $this->find($listenerId);
        if (!$listener) throw new PaymentReconciliationException('Perangkat BRImo tidak ditemukan.', 404);

        $deviceLabel = trim($deviceLabel);
        if ($deviceLabel === '') $deviceLabel = (string)$listener['device_label'];
        $deviceLabel = mb_substr($deviceLabel, 0, 120);
        $token = 'brimo_' . bin2hex(random_bytes(32));
        $hint = substr($token, -6);
        $statement = $this->pdo->prepare(<<<'SQL'
UPDATE BrimoListeners
SET device_label=?, token_hash=?, token_hint=?, enabled=1, updated_at=NOW()
WHERE id=?
SQL);
        $statement->execute([$deviceLabel, hash('sha256', $token), $hint, $listenerId]);
        return [
            'listener' => $this->publicRow($this->find($listenerId) ?: []),
            'token' => $token,
        ];
    }

    /** Caption pemutus darurat: perangkat dapat dimatikan tanpa menghapus histori mutasi. */
    public function setEnabled(int $listenerId, bool $enabled): array
    {
        $this->ensureSchema();
        $listener = $this->find($listenerId);
        if (!$listener) throw new PaymentReconciliationException('Perangkat BRImo tidak ditemukan.', 404);
        if ($enabled && trim((string)($listener['token_hash'] ?? '')) === '') {
            throw new PaymentReconciliationException('Buat token perangkat sebelum mengaktifkannya.');
        }
        $this->pdo->prepare('UPDATE BrimoListeners SET enabled=?, updated_at=NOW() WHERE id=?')
            ->execute([$enabled ? 1 : 0, $listenerId]);
        return $this->publicRow($this->find($listenerId) ?: []);
    }

    private function find(int $listenerId): ?array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
SELECT bl.*, ws.label AS sales_label, ws.session_id, ws.phone,
       ws.bank_name, ws.bank_account, ws.bank_holder
FROM BrimoListeners bl
INNER JOIN WASales ws ON ws.id=bl.wa_sales_id
WHERE bl.id=?
LIMIT 1
SQL);
        $statement->execute([$listenerId]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function publicRow(array $row): array
    {
        $account = preg_replace('/\D+/', '', (string)($row['bank_account'] ?? ''));
        $phone = preg_replace('/\D+/', '', (string)($row['phone'] ?? ''));
        $salesKey = (string)($row['sales_identity_key'] ?? '');
        $identity = OperationalIdentityRegistry::find($salesKey);
        $deviceLabel = (string)($row['device_label'] ?? '');
        if ($identity && in_array($deviceLabel, ['', 'HP BRImo Ferdian', 'HP BRImo Ferdian •••877'], true)) {
            $deviceLabel = 'HP BRImo ' . $identity['primary']['role'] . ' •••' . $identity['primary']['phone_hint'];
        }
        return [
            'id' => (int)($row['id'] ?? 0),
            'listener_key' => (string)($row['listener_key'] ?? ''),
            'device_label' => $deviceLabel,
            'sales_identity_key' => $salesKey,
            'sales_name' => (string)($row['sales_name'] ?? ''),
            'sales_label' => (string)($row['sales_label'] ?? ''),
            'session_id' => (string)($row['session_id'] ?? ''),
            'phone_last3' => $phone === '' ? null : substr($phone, -3),
            'owner_name' => (string)($identity['owner_name'] ?? ($row['bank_holder'] ?? $row['sales_name'] ?? '')),
            'operational_identity' => $identity,
            'bank_name' => (string)($row['bank_name'] ?? ''),
            'bank_account_last4' => $account === '' ? null : substr($account, -4),
            'bank_holder' => (string)($row['bank_holder'] ?? ''),
            'enabled' => (int)($row['enabled'] ?? 0) === 1,
            'configured' => trim((string)($row['token_hint'] ?? '')) !== '',
            'token_hint' => trim((string)($row['token_hint'] ?? '')) ?: null,
            'last_seen_at' => $row['last_seen_at'] ?? null,
            'last_transaction_at' => $row['last_transaction_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }
}
