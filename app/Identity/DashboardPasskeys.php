<?php
declare(strict_types=1);

namespace App\Identity;

use DomainException;
use lbuchs\WebAuthn\WebAuthn;
use PDO;
use Throwable;

/** Caption: kredensial terikat ke akun Dashboard dan batal setelah password akun diganti. */
final class DashboardPasskeys
{
    private const ROLES = ['job_admin', 'job_finance', 'job_produksi', 'job_finishing'];
    private const LIMIT = 10;
    private const LOGIN_ERROR = 'Passkey tidak bisa dipakai. Coba lagi atau masuk dengan password.';
    private WebAuthn $webAuthn;

    public function __construct(private PDO $pdo, private string $origin, string $rpId, private string $secret)
    {
        $this->webAuthn = new WebAuthn('Dashboard BCM', $rpId, ['none'], true);
    }

    /** Caption: origin aplikasi berasal dari konfigurasi, termasuk port bila dipakai. */
    public static function relyingParty(string $origin): ?array
    {
        $url = parse_url($origin);
        $host = $url['host'] ?? '';
        $authority = $host . (isset($url['port']) ? ':' . $url['port'] : '');
        if ($host === '' || $origin !== 'https://' . $authority
            || $host !== strtolower($host) || filter_var($host, FILTER_VALIDATE_IP)
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }
        return ['origin' => $origin, 'authority' => $authority, 'rpId' => $host];
    }

    /** Caption: identitas admin/role dibaca ulang dari DB saat sesi atau passkey dipakai. */
    public function account(int $id, bool $lock = false): array
    {
        $query = 'SELECT id, name, username, password_hash, permissions FROM DashboardUsers WHERE id = ?';
        $stmt = $this->pdo->prepare($query . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$id]);
        $user = $stmt->fetch();
        $roles = json_decode($user['permissions'] ?? '[]', true);
        if (!$user || !is_array($roles) || !array_intersect(self::ROLES, $roles)) {
            throw new DomainException('Akun ini tidak punya akses Dashboard.', 403);
        }
        return $user;
    }

    /** Caption: label perangkat dan waktu pakai membantu pengguna memilih passkey yang perlu dicabut. */
    public function list(array $user): array
    {
        $stmt = $this->pdo->prepare('SELECT id, label, created_at, last_used_at FROM DashboardPasskeys
            WHERE user_id = ? AND password_binding = ? ORDER BY id DESC');
        $stmt->execute([$user['id'], $this->passwordBinding($user)]);
        return $stmt->fetchAll();
    }

    /** Caption: passkey discoverable membuka pemilih akun tanpa mengetik username. */
    public function beginLogin(): array
    {
        $options = $this->webAuthn->getGetArgs([], 90, true, true, true, true, true, true);
        return [$options->publicKey, $this->webAuthn->getChallenge()->getBinaryString()];
    }

    /** Caption: verifikasi password menghalangi pendaftaran dari token sesi yang bocor. */
    public function beginRegistration(array $user, array $body): array
    {
        $this->verifyPassword($user, $body);
        $label = trim(is_string($body['label'] ?? null) ? $body['label'] : '');
        if ($label === '' || mb_strlen($label) > 60 || preg_match('/\p{C}/u', $label)) {
            throw new DomainException('Isi nama passkey hingga 60 karakter.', 422);
        }
        $stmt = $this->pdo->prepare('SELECT credential_id FROM DashboardPasskeys WHERE user_id = ? AND password_binding = ?');
        $binding = $this->passwordBinding($user);
        $stmt->execute([$user['id'], $binding]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $this->checkLimit(count($ids));
        $options = $this->webAuthn->getCreateArgs(
            $this->userHandle($user), $user['username'], $user['name'] ?: $user['username'], 90, true, true, null, $ids
        );
        return [$options->publicKey, [
            'challenge' => $this->webAuthn->getChallenge()->getBinaryString(),
            'id' => (int)$user['id'],
            'binding' => $binding,
            'label' => $label,
        ]];
    }

    /** Caption: penguncian akun menyelaraskan pendaftaran dengan reset password dan batas jumlah passkey. */
    public function finishRegistration(array $user, array $state, array $body): void
    {
        $id = (int)$user['id'];
        if ($state['id'] !== $id) {
            throw new DomainException('Akun berbeda dari awal pendaftaran.', 403);
        }
        $clientData = $this->clientData($body);
        $result = $this->webAuthn->processCreate(
            $clientData, self::binary($body, 'attestationObject', 16384), $state['challenge'], true, true
        );
        $rawId = self::binary($body, 'id', 1023);
        if (!hash_equals($result->credentialId, $rawId)) {
            throw new DomainException('Identitas passkey tidak cocok.', 422);
        }

        $this->pdo->beginTransaction();
        try {
            $current = $this->account($id, true);
            $binding = $this->passwordBinding($current);
            if (!hash_equals($state['binding'], $binding)) {
                throw new DomainException('Password sudah berubah. Ulangi pendaftaran.', 409);
            }
            $stmt = $this->pdo->prepare('DELETE FROM DashboardPasskeys WHERE user_id = ? AND password_binding <> ?');
            $stmt->execute([$id, $binding]);
            $this->checkLimit(count($this->list($current)));
            $stmt = $this->pdo->prepare('INSERT INTO DashboardPasskeys
                (credential_hash, credential_id, public_key, sign_count, user_id, password_binding, label)
                VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([hash('sha256', $rawId), $rawId, $result->credentialPublicKey,
                $result->signatureCounter ?? 0, $id, $binding, $state['label']]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Caption: counter dan pencabutan memakai urutan kunci yang sama agar login ganda tetap konsisten. */
    public function finishLogin(string $challenge, array $body): array
    {
        $clientData = $this->clientData($body);
        $rawId = self::binary($body, 'id', 1023);
        $handle = self::binary($body, 'userHandle', 64);
        $authenticatorData = self::binary($body, 'authenticatorData', 2048);
        $signature = self::binary($body, 'signature', 2048);

        $key = hash('sha256', $rawId);
        $stmt = $this->pdo->prepare('SELECT user_id FROM DashboardPasskeys WHERE credential_hash = ?');
        $stmt->execute([$key]);
        $id = (int)$stmt->fetchColumn();
        if (!$id) {
            throw new DomainException(self::LOGIN_ERROR, 401);
        }

        $this->pdo->beginTransaction();
        try {
            $user = $this->account($id, true);
            $stmt = $this->pdo->prepare('SELECT id, credential_id, public_key, sign_count, password_binding
                FROM DashboardPasskeys WHERE credential_hash = ? AND user_id = ? FOR UPDATE');
            $stmt->execute([$key, $id]);
            $credential = $stmt->fetch();
            if (!$credential || !hash_equals($credential['credential_id'], $rawId)
                || !hash_equals($this->userHandle($user), $handle)
                || !hash_equals($this->passwordBinding($user), $credential['password_binding'])) {
                throw new DomainException(self::LOGIN_ERROR, 401);
            }

            $this->webAuthn->processGet($clientData, $authenticatorData, $signature, $credential['public_key'],
                $challenge, (int)$credential['sign_count'], true, true);
            $stmt = $this->pdo->prepare('UPDATE DashboardPasskeys SET sign_count = ?, last_used_at = NOW() WHERE id = ?');
            $stmt->execute([$this->webAuthn->getSignatureCounter() ?? 0, $credential['id']]);
            $this->pdo->commit();
            return $user;
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Caption: pencabutan hanya menghapus kredensial yang masih berlaku dari akun sendiri. */
    public function revoke(array $user, array $body): void
    {
        $this->verifyPassword($user, $body);
        $id = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) {
            throw new DomainException('Pilih passkey yang akan dicabut.', 422);
        }
        $stmt = $this->pdo->prepare('DELETE FROM DashboardPasskeys WHERE id = ? AND user_id = ? AND password_binding = ?');
        $stmt->execute([$id, $user['id'], $this->passwordBinding($user)]);
    }

    /** Caption: pemeriksaan aplikasi membatasi origin persis dan menolak pemanggil lintas situs. */
    private function clientData(array $body): string
    {
        $raw = self::binary($body, 'clientDataJSON', 4096);
        $data = json_decode($raw, true);
        if (($data['origin'] ?? null) !== $this->origin || ($data['crossOrigin'] ?? false) !== false
            || array_key_exists('topOrigin', $data) || ($data['tokenBinding']['status'] ?? '') === 'present') {
            throw new DomainException('Buka Dashboard langsung dari alamat resminya.', 403);
        }
        return $raw;
    }

    /** Caption: batasi ukuran tiap field sebelum verifier memproses JSON, CBOR, dan tanda tangan. */
    private static function binary(array $body, string $field, int $max): string
    {
        $encoded = $body[$field] ?? null;
        if (!is_string($encoded) || strlen($encoded) > (int)ceil($max * 4 / 3) || !preg_match('/^[A-Za-z0-9_-]+$/D', $encoded)) {
            throw new DomainException('Data passkey tidak valid.', 422);
        }
        $raw = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($raw === false || $raw === '' || strlen($raw) > $max || rtrim(strtr(base64_encode($raw), '+/', '-_'), '=') !== $encoded) {
            throw new DomainException('Data passkey tidak valid.', 422);
        }
        return $raw;
    }

    private function verifyPassword(array $user, array $body): void
    {
        $password = $body['password'] ?? null;
        if (!is_string($password) || strlen($password) > 4096 || !password_verify($password, $user['password_hash'])) {
            // Status 401 khusus sesi yang habis agar salah mengetik password tidak memicu logout.
            throw new DomainException('Password akun tidak cocok.', 422);
        }
    }

    /** Caption: ID akun internal tidak dikirim ke pengelola passkey perangkat. */
    private function userHandle(array $user): string
    {
        return hash_hmac('sha256', 'bcm/passkey/user/' . $user['id'], $this->secret, true);
    }

    /** Caption: reset password oleh admin juga membatalkan semua passkey lama tanpa mengubah endpoint reset. */
    private function passwordBinding(array $user): string
    {
        return hash_hmac('sha256', 'bcm/passkey/password/' . $user['password_hash'], $this->secret);
    }

    private function checkLimit(int $count): void
    {
        if ($count >= self::LIMIT) {
            throw new DomainException('Cabut satu passkey sebelum menambah yang baru.', 409);
        }
    }
}
