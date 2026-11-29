<?php
declare(strict_types=1);

namespace App\Identity;

use DomainException;
use PDO;
use RuntimeException;
use Throwable;

/** Caption: pemulihan berlaku untuk akun admin yang ditentukan server dan satu kode aktif setiap saat. */
final class DashboardAdminRecovery
{
    private const TTL = 600;
    private const REQUEST_LIMIT = 3;
    private const ATTEMPT_LIMIT = 5;

    public function __construct(private PDO $pdo, private string $username, private string $secret) {}

    /** Caption: batas kirim di DB berlaku lintas browser dan worker PHP. */
    public static function installSchema(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS DashboardAdminRecovery (
    account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    code_mac CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    password_binding CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    sent TINYINT UNSIGNED NOT NULL DEFAULT 0,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    expires_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
    next_request BIGINT UNSIGNED NOT NULL DEFAULT 0,
    window_start BIGINT UNSIGNED NOT NULL DEFAULT 0,
    request_count TINYINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
    }

    /** Caption: kode belum bisa dipakai saat SMTP berjalan dan transaksi DB sudah ditutup. */
    public function issue(callable $send): string
    {
        $requestId = bin2hex(random_bytes(32));
        $requestHash = hash('sha256', $requestId);
        $code = sprintf('%08d', random_int(0, 99999999));
        $now = time();

        $this->pdo->beginTransaction();
        try {
            $account = $this->account();
            $id = (int)$account['id'];
            $this->pdo->prepare('INSERT IGNORE INTO DashboardAdminRecovery (account_id) VALUES (?)')->execute([$id]);
            $state = $this->state($id);
            $currentWindow = (int)$state['window_start'];
            $count = (int)$state['request_count'];
            if ($currentWindow <= $now - 3600) {
                $currentWindow = $now;
                $count = 0;
            }
            if ($count >= self::REQUEST_LIMIT) {
                throw new DomainException('Batas pengiriman tercapai. Coba lagi nanti.', 429);
            }
            if ((int)$state['next_request'] > $now) {
                throw new DomainException('Tunggu satu menit sebelum meminta kode lagi.', 429);
            }
            $sql = 'UPDATE DashboardAdminRecovery SET request_hash=?, code_mac=?, password_binding=?,
                sent=0, attempts=0, expires_at=?, next_request=?, window_start=?, request_count=? WHERE account_id=?';
            $this->pdo->prepare($sql)->execute([$requestHash, $this->codeMac($requestId, $code),
                $this->binding($account), $now + self::TTL, $now + 60, $currentWindow, $count + 1, $id]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }

        $send($code);
        $update = $this->pdo->prepare('UPDATE DashboardAdminRecovery SET sent=1 WHERE account_id=? AND request_hash=?');
        $update->execute([$id, $requestHash]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Permintaan OTP sudah digantikan.');
        }
        return $requestId;
    }

    /** Caption: konsumsi kode dan penggantian password atomik agar satu kode hanya mengubah akun sekali. */
    public function reset(array $input): void
    {
        $requestId = $input['requestId'] ?? null;
        $code = $input['code'] ?? null;
        $password = $input['password'] ?? null;
        if (!is_string($requestId) || !preg_match('/^[a-f0-9]{64}$/D', $requestId)
            || !is_string($code) || !preg_match('/^[0-9]{8}$/D', $code)) {
            throw new DomainException('Masukkan kode email 8 digit atau minta kode baru.', 422);
        }
        if (!is_string($password) || strlen($password) > 72 || mb_strlen($password) < 12
            || str_contains($password, "\0") || $password !== ($input['confirm'] ?? null)) {
            throw new DomainException('Password harus cocok, minimal 12 karakter dan maksimal 72 byte.', 422);
        }

        $this->pdo->beginTransaction();
        try {
            $account = $this->account();
            $id = (int)$account['id'];
            $state = $this->state($id);
            if (!$state || !(int)$state['sent'] || (int)$state['expires_at'] <= time()
                || (int)$state['attempts'] >= self::ATTEMPT_LIMIT
                || !hash_equals((string)$state['request_hash'], hash('sha256', $requestId))
                || !hash_equals((string)$state['password_binding'], $this->binding($account))) {
                throw new DomainException('Kode sudah tidak berlaku. Minta kode baru.', 409);
            }
            $matches = hash_equals((string)$state['code_mac'], $this->codeMac($requestId, $code));
            if ($matches) {
                $this->pdo->prepare('UPDATE DashboardUsers SET password_hash=?, updated_at=NOW() WHERE id=?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
                // Hapus salinan lama dari tampilan kredensial. Password baru hanya disimpan sebagai hash.
                $this->pdo->prepare('DELETE FROM AdminInfo WHERE user_id=?')->execute([$id]);
                $this->pdo->prepare('UPDATE DashboardAdminRecovery SET request_hash=NULL, code_mac=NULL,
                    password_binding=NULL, sent=0, expires_at=0 WHERE account_id=?')->execute([$id]);
            } else {
                $this->pdo->prepare('UPDATE DashboardAdminRecovery SET attempts=attempts+1 WHERE account_id=?')->execute([$id]);
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
        if (!$matches) {
            throw new DomainException('Kode tidak cocok. Periksa email pemulihan.', 422);
        }
    }

    /** Caption: perubahan role atau password selama kode aktif membatalkan pemulihan. */
    private function account(): array
    {
        $query = $this->pdo->prepare('SELECT id, password_hash, permissions FROM DashboardUsers WHERE username=? LIMIT 1 FOR UPDATE');
        $query->execute([$this->username]);
        $row = $query->fetch();
        $permissions = json_decode($row['permissions'] ?? '[]', true);
        if (!$row || !is_array($permissions) || !in_array('job_admin', $permissions, true)) {
            throw new RuntimeException('Akun pemulihan admin tidak tersedia.');
        }
        return $row;
    }

    private function state(int $id): array|false
    {
        $query = $this->pdo->prepare('SELECT * FROM DashboardAdminRecovery WHERE account_id=? FOR UPDATE');
        $query->execute([$id]);
        return $query->fetch();
    }

    private function binding(array $account): string
    {
        return hash_hmac('sha256', 'bcm/recovery/password/' . $account['password_hash'], $this->secret);
    }

    private function codeMac(string $requestId, string $code): string
    {
        return hash_hmac('sha256', 'bcm/recovery/code/' . $requestId . '/' . $code, $this->secret);
    }
}
