<?php
declare(strict_types=1);

namespace App\WhatsApp;

use DomainException;
use PDO;
use Throwable;

/** Caption: antrean ringkas untuk sales/admin, dengan tujuan chat hanya pada satu detail yang dibuka. */
final class QuoteIntakeStore
{
    public function __construct(private PDO $pdo) {}

    public static function canReview(array $jwt): bool
    {
        $permissions = $jwt['permissions'] ?? [];
        if (is_string($permissions)) $permissions = json_decode($permissions, true);
        return is_array($permissions) && (in_array('job_admin', $permissions, true) || in_array('job_finance', $permissions, true));
    }

    /** Caption: migrasi dijalankan worker sebelum transaksi, termasuk saat memasang timer pertama. */
    public function ensureSchema(bool $temporary = false): void
    {
        $table = $temporary ? 'TEMPORARY TABLE' : 'TABLE';
        $this->pdo->exec("CREATE {$table} IF NOT EXISTS WhatsAppQuoteIntakes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            session_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            chat_key VARCHAR(90) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            phone VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
            first_message_id BIGINT UNSIGNED NOT NULL,
            latest_message_id BIGINT UNSIGNED NOT NULL,
            latest_message_at DATETIME NOT NULL,
            revision INT UNSIGNED NOT NULL DEFAULT 1,
            state ENUM('REVIEW','CONVERTED') NOT NULL DEFAULT 'REVIEW',
            snapshot JSON NOT NULL,
            converted_sq_id INT UNSIGNED NULL,
            reviewed_by VARCHAR(120) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_wa_intake_source (session_id, first_message_id),
            UNIQUE KEY uq_wa_intake_sq (converted_sq_id),
            KEY idx_wa_intake_peer (session_id, chat_key, id),
            KEY idx_wa_intake_phone (session_id, phone, id),
            KEY idx_wa_intake_state (state, updated_at, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->pdo->exec("CREATE {$table} IF NOT EXISTS WhatsAppQuoteIntakeCursor (
            session_id VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            message_id BIGINT UNSIGNED NOT NULL,
            scanned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function count(): int
    {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM WhatsAppQuoteIntakes WHERE state='REVIEW'")->fetchColumn();
    }

    /** Caption: chat biasa tidak perlu memuat histori bila belum punya intake aktif. */
    public function hasRecentOpen(string $session, array $identity, string $asOf): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM WhatsAppQuoteIntakes
            WHERE session_id=? AND chat_key=? AND state='REVIEW' AND latest_message_at>=DATE_SUB(?, INTERVAL 2 DAY) LIMIT 1");
        $stmt->execute([$session, $identity['key'], $asOf]);
        if ($stmt->fetchColumn()) return true;
        if (!$identity['phone']) return false;
        $stmt = $this->pdo->prepare("SELECT 1 FROM WhatsAppQuoteIntakes
            WHERE session_id=? AND phone=? AND state='REVIEW' AND latest_message_at>=DATE_SUB(?, INTERVAL 2 DAY) LIMIT 1");
        $stmt->execute([$session, $identity['phone'], $asOf]);
        return (bool)$stmt->fetchColumn();
    }

    public function recent(): array
    {
        $rows = $this->pdo->query("SELECT id, revision, snapshot, updated_at FROM WhatsAppQuoteIntakes
            WHERE state='REVIEW' ORDER BY updated_at DESC, id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            $snapshot = self::decode($row['snapshot']);
            $first = $snapshot['items'][0] ?? [];
            return [
                'id' => (int)$row['id'], 'revision' => (int)$row['revision'],
                'name' => $snapshot['name'] ?? '', 'product' => $first['product'] ?? '',
                'length' => $first['length'] ?? null, 'height' => $first['height'] ?? null,
                'quantity' => $first['quantity'] ?? null, 'updated_at' => $row['updated_at'],
            ];
        }, $rows);
    }

    public function detail(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT id, phone, session_id, chat_key, revision, state, snapshot, converted_sq_id FROM WhatsAppQuoteIntakes WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new DomainException('Calon SQ WhatsApp tidak ditemukan.', 404);
        $snapshot = self::decode($row['snapshot']);
        unset($snapshot['customer_quantity']);
        unset($row['snapshot']);
        return $row + $snapshot;
    }

    /** Caption: row lock berbagi transaksi dengan INSERT SQ supaya klik ganda mengembalikan SQ yang sama. */
    public function lockForQuote(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT id, revision, state, converted_sq_id FROM WhatsAppQuoteIntakes WHERE id=? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new DomainException('Calon SQ WhatsApp tidak ditemukan.', 404);
        return $row;
    }

    public function convert(int $id, int $sqId, string $reviewer): void
    {
        $stmt = $this->pdo->prepare("UPDATE WhatsAppQuoteIntakes SET state='CONVERTED', converted_sq_id=?, reviewed_by=?, updated_at=NOW()
            WHERE id=? AND state='REVIEW'");
        $stmt->execute([$sqId, $reviewer, $id]);
        if ($stmt->rowCount() !== 1) throw new DomainException('Status calon SQ berubah. Muat ulang WA Intake.', 409);
    }

    public function cursor(string $session): ?int
    {
        $stmt = $this->pdo->prepare('SELECT message_id FROM WhatsAppQuoteIntakeCursor WHERE session_id=?');
        $stmt->execute([$session]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (int)$value;
    }

    public function checkpoint(string $session, int $id): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO WhatsAppQuoteIntakeCursor (session_id,message_id) VALUES (?,?)
            ON DUPLICATE KEY UPDATE message_id=GREATEST(message_id,VALUES(message_id)), scanned_at=NOW()');
        $stmt->execute([$session, $id]);
    }

    /** Caption: pesan berulang hanya memajukan posisi baca; revisi nyata mengubah satu intake dan nomor versinya. */
    public function apply(array $message, array $identity, ?array $signal, array $changes = []): bool
    {
        if (!$identity['key'] || (!$signal && !$changes)) return false;
        $session = $message['session_id'];
        $messageId = (int)$message['id'];
        $phone = $identity['phone'] ?: null;
        $this->pdo->beginTransaction();
        try {
            $lookup = $this->pdo->prepare('SELECT * FROM WhatsAppQuoteIntakes
                WHERE session_id=? AND chat_key=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
            $lookup->execute([$session, $identity['key']]);
            $row = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!$row && $phone !== null) {
                $lookup = $this->pdo->prepare('SELECT * FROM WhatsAppQuoteIntakes
                    WHERE session_id=? AND phone=? ORDER BY id DESC LIMIT 1 FOR UPDATE');
                $lookup->execute([$session, $phone]);
                $row = $lookup->fetch(PDO::FETCH_ASSOC);
            }
            // Caption: pesan susulan setelah terbit tidak boleh membuat penawaran ganda.
            $newWork = $signal && !empty($signal['new_work'])
                && (!$row || (int)$signal['new_work'] > (int)$row['latest_message_id']);
            if ($row && ($messageId <= (int)$row['latest_message_id'] || ($row['state'] === 'CONVERTED' && !$newWork))) {
                $this->pdo->commit();
                return false;
            }
            if ((!$row || $newWork) && (!$signal || empty($signal['items']))) {
                $this->pdo->commit();
                return false;
            }
            if (!$signal && strtotime($message['timestamp']) - strtotime($row['latest_message_at']) > 172800) {
                $this->pdo->commit();
                return false;
            }
            if ($newWork) $row = false;
            $original = $row ? self::decode($row['snapshot']) : [];
            $snapshot = self::merge($original, $signal, $changes);
            $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $changed = json_encode($original, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) !== $json
                || ($phone !== null && $phone !== ($row['phone'] ?? null));
            if ($row) {
                $stmt = $this->pdo->prepare('UPDATE WhatsAppQuoteIntakes
                    SET phone=COALESCE(?,phone), latest_message_id=?, latest_message_at=?, snapshot=?,
                        revision=revision+?, updated_at=IF(?,NOW(),updated_at) WHERE id=?');
                $stmt->execute([$phone, $messageId, $message['timestamp'], $json, (int)$changed, (int)$changed, $row['id']]);
            } else {
                $stmt = $this->pdo->prepare('INSERT INTO WhatsAppQuoteIntakes
                    (session_id,chat_key,phone,first_message_id,latest_message_id,latest_message_at,snapshot) VALUES (?,?,?,?,?,?,?)');
                $stmt->execute([$session, $identity['key'], $phone, $messageId, $messageId, $message['timestamp'], $json]);
            }
            $this->pdo->commit();
            return $changed;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Caption: jumlah eksplisit pelanggan menang jika AI mengulang estimasi atau jumlah lama. */
    private static function merge(array $snapshot, ?array $signal, array $changes): array
    {
        if ($signal) {
            unset($signal['uses_photo'], $signal['new_work']);
            foreach ($signal as $field => $value) {
                if ($value === '' || $value === [] || $value === null) continue;
                if ($field === 'items' && count($value) === count($snapshot['items'] ?? [])) {
                    foreach ($value as $index => &$item) {
                        $previous = $snapshot['items'][$index];
                        if (($previous['length'] ?? null) == $item['length'] && ($previous['height'] ?? null) == $item['height']) {
                            $item = array_replace($previous, array_filter($item, static fn ($field) => $field !== null && $field !== ''));
                        }
                    }
                    unset($item);
                }
                $snapshot[$field] = $value;
            }
        }
        if (isset($changes['quantity']) && count($snapshot['items'] ?? []) === 1) {
            if (($snapshot['items'][0]['quantity'] ?? null) !== $changes['quantity'] && !empty($snapshot['estimate'])) {
                $snapshot['estimate_stale'] = true;
            }
            $snapshot['customer_quantity'] = $changes['quantity'];
        } elseif (isset($changes['quantity'])) {
            // Caption: angka dari chat dengan beberapa item ditampilkan untuk review tanpa memilih baris secara otomatis.
            $snapshot['quantity_for_review'] = $changes['quantity'];
            $snapshot['estimate_stale'] = true;
        }
        if (isset($snapshot['customer_quantity']) && count($snapshot['items'] ?? []) === 1) {
            if (($snapshot['items'][0]['quantity'] ?? null) !== $snapshot['customer_quantity'] && !empty($snapshot['estimate'])) {
                $snapshot['estimate_stale'] = true;
            }
            $snapshot['items'][0]['quantity'] = $snapshot['customer_quantity'];
        }
        foreach (['delivery', 'address'] as $key) {
            if (!empty($changes[$key])) $snapshot[$key] = $changes[$key];
        }
        // Caption: sumber bahan yang sudah dinyatakan tetap tersimpan ketika balasan AI tidak mengulangnya.
        if (in_array($changes['bahan_dari'] ?? '', ['perusahaan', 'pelanggan'], true)) {
            $snapshot['bahan_dari'] = $changes['bahan_dari'];
        }
        return $snapshot;
    }

    private static function decode(string $value): array
    {
        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }
}
