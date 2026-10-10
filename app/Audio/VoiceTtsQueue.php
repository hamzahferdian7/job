<?php

namespace App\Audio;

use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/TtsAudioGenerator.php';

/**
 * Caption bisnis: antrean ini memindahkan unduhan TTS dari PHP-FPM ke worker
 * sehingga pengiriman pengumuman tidak menahan request dashboard lain.
 */
final class VoiceTtsQueue
{
    private bool $schemaReady = false;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $voiceDirectory,
        private readonly ?TtsAudioGenerator $generator = null
    ) {
    }

    /** Caption skema: kolom status ditambahkan kompatibel tanpa mengubah pesan suara lama yang sudah siap. */
    public function ensureSchema(): void
    {
        if ($this->schemaReady) return;

        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS VoiceMessages (
    id INT NOT NULL AUTO_INCREMENT,
    author VARCHAR(100) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    message_type VARCHAR(20) NOT NULL DEFAULT 'audio',
    text_message TEXT NULL,
    tts_rate FLOAT NOT NULL DEFAULT 1,
    tts_pitch FLOAT NOT NULL DEFAULT 1,
    duration FLOAT NOT NULL DEFAULT 0,
    processing_status VARCHAR(20) NOT NULL DEFAULT 'READY',
    processing_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    processing_error VARCHAR(500) NULL,
    available_at DATETIME NULL,
    processing_started_at DATETIME NULL,
    ready_at DATETIME NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_voice_processing (processing_status, is_active, available_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $columns = [
            'message_type' => "VARCHAR(20) NOT NULL DEFAULT 'audio'",
            'text_message' => 'TEXT NULL',
            'tts_rate' => 'FLOAT NOT NULL DEFAULT 1',
            'tts_pitch' => 'FLOAT NOT NULL DEFAULT 1',
            'processing_status' => "VARCHAR(20) NOT NULL DEFAULT 'READY'",
            'processing_attempts' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'processing_error' => 'VARCHAR(500) NULL',
            'available_at' => 'DATETIME NULL',
            'processing_started_at' => 'DATETIME NULL',
            'ready_at' => 'DATETIME NULL',
        ];
        foreach ($columns as $name => $definition) {
            $statement = $this->pdo->prepare('SHOW COLUMNS FROM VoiceMessages LIKE ?');
            $statement->execute([$name]);
            if (!$statement->fetch(PDO::FETCH_ASSOC)) {
                $this->pdo->exec("ALTER TABLE VoiceMessages ADD COLUMN `{$name}` {$definition}");
            }
        }

        // Caption indeks: worker mencari satu TTS siap proses tanpa memindai histori voice note.
        $indexes = array_column(
            $this->pdo->query('SHOW INDEX FROM VoiceMessages')->fetchAll(PDO::FETCH_ASSOC),
            'Key_name'
        );
        if (!in_array('idx_voice_processing', $indexes, true)) {
            $this->pdo->exec(
                'CREATE INDEX idx_voice_processing ON VoiceMessages (processing_status, is_active, available_at, id)'
            );
        }
        $this->schemaReady = true;
    }

    /** Caption enqueue: endpoint web hanya menulis baris lokal dan segera mengembalikan status antrean. */
    public function enqueue(
        string $author,
        string $text,
        float $rate = 1.0,
        float $pitch = 1.0,
        float $duration = 0.0
    ): array {
        $this->ensureSchema();
        $statement = $this->pdo->prepare(<<<'SQL'
INSERT INTO VoiceMessages
    (author, file_path, message_type, text_message, tts_rate, tts_pitch, duration,
     processing_status, processing_attempts, available_at)
VALUES (?, '', 'tts', ?, ?, ?, ?, 'PENDING', 0, NOW())
SQL);
        $statement->execute([$author, $text, $rate, $pitch, $duration]);
        return [
            'id' => (int)$this->pdo->lastInsertId(),
            'author' => $author,
            'message_type' => 'tts',
            'text_message' => $text,
            'tts_rate' => $rate,
            'tts_pitch' => $pitch,
            'duration' => $duration,
            'processing_status' => 'PENDING',
        ];
    }

    /** Caption claim: transaksi pendek memastikan hanya satu worker memproses satu pengumuman. */
    public function claimNext(): ?array
    {
        $this->ensureSchema();
        $this->pdo->exec(<<<'SQL'
UPDATE VoiceMessages
SET processing_status='PENDING', processing_started_at=NULL,
    processing_error='Worker sebelumnya berhenti; pekerjaan diulang', available_at=NOW()
WHERE processing_status='PROCESSING'
  AND processing_started_at < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
  AND is_active=1
SQL);

        $this->pdo->beginTransaction();
        try {
            $row = $this->pdo->query(<<<'SQL'
SELECT *
FROM VoiceMessages
WHERE processing_status='PENDING'
  AND message_type='tts'
  AND is_active=1
  AND COALESCE(available_at, created_at) <= NOW()
ORDER BY COALESCE(available_at, created_at) ASC, id ASC
LIMIT 1
FOR UPDATE
SQL)->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $this->pdo->commit();
                return null;
            }

            $update = $this->pdo->prepare(<<<'SQL'
UPDATE VoiceMessages
SET processing_status='PROCESSING', processing_attempts=processing_attempts+1,
    processing_started_at=NOW(), processing_error=NULL
WHERE id=? AND processing_status='PENDING' AND is_active=1
SQL);
            $update->execute([(int)$row['id']]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('TTS berubah sebelum worker mengambil antrean.');
            }
            $this->pdo->commit();
            $row['processing_status'] = 'PROCESSING';
            $row['processing_attempts'] = (int)($row['processing_attempts'] ?? 0) + 1;
            return $row;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Caption instalasi file: MP3 dipindah atomik agar browser tidak pernah membaca file setengah jadi. */
    public function complete(array $row, string $audio): string
    {
        if (strlen($audio) < 500) throw new RuntimeException('Hasil audio TTS terlalu kecil.');
        $directory = rtrim($this->voiceDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!is_dir($directory) && !mkdir($directory, 02775, true) && !is_dir($directory)) {
            throw new RuntimeException('Folder voice-messages tidak dapat dibuat.');
        }

        $filename = sprintf('tts_%d_%d.mp3', (int)$row['id'], time());
        $path = $directory . $filename;
        $temporary = $path . '.tmp.' . getmypid();
        if (file_put_contents($temporary, $audio, LOCK_EX) === false) {
            throw new RuntimeException('Audio TTS tidak dapat ditulis.');
        }
        chmod($temporary, 0644);
        if (!rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Audio TTS tidak dapat dipasang secara atomik.');
        }
        chmod($path, 0644);

        $statement = $this->pdo->prepare(<<<'SQL'
UPDATE VoiceMessages
SET file_path=?, processing_status='READY', processing_error=NULL,
    processing_started_at=NULL, ready_at=NOW()
WHERE id=? AND processing_status='PROCESSING' AND is_active=1
SQL);
        $statement->execute([$path, (int)$row['id']]);
        if ($statement->rowCount() !== 1) {
            @unlink($path);
            throw new RuntimeException('Pesan TTS dibatalkan sebelum audio selesai dibuat.');
        }
        return $path;
    }

    /** Caption retry: gangguan internet diberi jeda bertingkat dan berhenti setelah lima percobaan. */
    public function fail(array $row, Throwable $error): string
    {
        $attempts = max(1, (int)($row['processing_attempts'] ?? 1));
        $status = $attempts >= 5 ? 'FAILED' : 'PENDING';
        $delay = self::retryDelay($attempts);
        $message = function_exists('mb_substr')
            ? mb_substr(trim($error->getMessage()) ?: get_class($error), 0, 500)
            : substr(trim($error->getMessage()) ?: get_class($error), 0, 500);
        $statement = $this->pdo->prepare(<<<'SQL'
UPDATE VoiceMessages
SET processing_status=?, processing_error=?, processing_started_at=NULL,
    available_at=DATE_ADD(NOW(), INTERVAL ? SECOND)
WHERE id=? AND processing_status='PROCESSING'
SQL);
        $statement->execute([$status, $message, $delay, (int)$row['id']]);
        return $status;
    }

    /** Caption backoff: fungsi murni ini menjaga batas retry konsisten dan mudah dites. */
    public static function retryDelay(int $attempts): int
    {
        return min(300, 2 ** min(8, max(1, $attempts)));
    }

    /** Caption siklus worker: satu pekerjaan menghasilkan event hanya setelah MP3 benar-benar siap. */
    public function processOne(): bool
    {
        $row = $this->claimNext();
        if (!$row) return false;
        try {
            $generator = $this->generator ?? new TtsAudioGenerator();
            $path = $this->complete($row, $generator->fetchMp3((string)$row['text_message']));
            if (function_exists('notifySSE')) {
                \notifySSE('voice_changed', [
                    'action' => 'created',
                    'id' => (int)$row['id'],
                    'type' => 'tts',
                ]);
            }
            return true;
        } catch (Throwable $error) {
            $status = $this->fail($row, $error);
            error_log(sprintf('TTS voice #%d gagal (%s): %s', (int)$row['id'], $status, $error->getMessage()));
            if ($status === 'FAILED' && function_exists('notifySSE')) {
                \notifySSE('voice_tts_failed', [
                    'id' => (int)$row['id'],
                    'author' => (string)$row['author'],
                    'error' => 'Audio TTS gagal dibuat setelah beberapa percobaan.',
                ]);
            }
            return true;
        }
    }

    /** Caption health: status hanya memuat hitungan teknis tanpa membocorkan isi pengumuman. */
    public function health(): array
    {
        $this->ensureSchema();
        $row = $this->pdo->query(<<<'SQL'
SELECT
    SUM(processing_status='PENDING' AND is_active=1) AS pending,
    SUM(processing_status='PROCESSING' AND is_active=1) AS processing,
    SUM(processing_status='FAILED' AND is_active=1) AS failed,
    MAX(processing_attempts) AS max_attempts,
    MIN(CASE WHEN processing_status='PENDING' AND is_active=1 THEN created_at END) AS oldest_pending_at
FROM VoiceMessages
SQL)->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'pending' => (int)($row['pending'] ?? 0),
            'processing' => (int)($row['processing'] ?? 0),
            'failed' => (int)($row['failed'] ?? 0),
            'max_attempts' => (int)($row['max_attempts'] ?? 0),
            'oldest_pending_at' => $row['oldest_pending_at'] ?? null,
        ];
    }
}
