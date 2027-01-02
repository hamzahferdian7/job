<?php
declare(strict_types=1);

namespace App\PaymentReconciliation;

use PDO;
use DateTimeImmutable;
use DateTimeZone;

/** Notifikasi DANA tidak berisi RRN. Pasangan ambigu memerlukan pengesahan admin dari riwayat merchant. */
final class DanaBusiness
{
    private const DIGEST = '/opt/bcm-qris/dana-device.sha256';
    public const OWNER = 'hamzahferdian';

    /** Satukan empat makro dalam dua kategori, tanpa mengubah ID, pemicu, variabel atau kunci. */
    public static function combineMacros(string $bank, string $dana): array
    {
        $result = json_decode($bank, true, 512, JSON_THROW_ON_ERROR);
        $other = json_decode($dana, true, 512, JSON_THROW_ON_ERROR);
        $macros = array_merge($result['macroList'], $other['macroList']);
        $headers = ['X-Webhook-Token','X-Brimo-Voice','X-Dana-Device','X-Dana-Device'];
        if (count($result['macroList']) !== 2 || count($other['macroList']) !== 2
            || count(array_unique(array_column($macros,'m_GUID'))) !== 4) {
            throw new PaymentReconciliationException('Daftar makro tidak lengkap atau ID ganda.', 503);
        }
        foreach ($macros as $i => $macro) {
            $request = $macro['m_actionList'][$i === 1 ? 1 : 0]['requestConfig'] ?? [];
            if (($request['headerParams'][0]['paramName'] ?? '') !== $headers[$i] || empty($macro['m_enabled'])) {
                throw new PaymentReconciliationException('Periksa urutan dan status makro.', 503);
            }
            $macros[$i]['m_category'] = $i < 2 ? 'BRImo Hamzah' : 'DANA Hamzah';
        }
        $result['macroList'] = $macros;
        $result['timestamp'] = max($result['timestamp'], $other['timestamp']);
        return ['filename'=>'Hamzah-Ferdian-BRImo-DANA.mdr',
            'content'=>json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)];
    }

    /** Ambil ekspor privat tanpa rotasi. Tolak file lama bila salah satu makro sudah tidak cocok. */
    public static function downloadMacro(): array
    {
        $name = 'DANA-Bisnis-Hamzah.mdr';
        $file = dirname(self::DIGEST) . '/' . $name;
        $content = is_readable($file) ? file_get_contents($file) : false;
        $macros = json_decode((string)$content, true)['macroList'] ?? [];
        $error = new PaymentReconciliationException('Setelan DANA tidak tersedia. Periksa file dan kunci perangkat di server.', 503);
        if (!is_array($macros) || count($macros) !== 2) throw $error;
        foreach (['payment','ping'] as $index => $event) {
            $config = $macros[$index]['m_actionList'][0]['requestConfig'] ?? [];
            $header = $config['headerParams'][0] ?? [];
            if (($config['urlToOpen'] ?? '') !== 'https://job.barokahcncmadura.my.id/japi/webhooks/brimo.php?dana=' . $event
                || ($header['paramName'] ?? '') !== 'X-Dana-Device' || !is_string($header['paramValue'] ?? null)) throw $error;
            try {
                self::authorize($header['paramValue']);
            } catch (PaymentReconciliationException $e) {
                throw $error;
            }
        }
        return ['filename' => $name, 'content' => $content];
    }

    public static function authorize(string $token): void
    {
        $digest = is_readable(self::DIGEST) ? trim((string)file_get_contents(self::DIGEST)) : '';
        if (!$digest || !hash_equals($digest, hash('sha256', $token))) {
            throw new PaymentReconciliationException('Perangkat DANA tidak dikenal.', 401);
        }
    }

    /** HP terhubung tidak menjamin pengguna masih login DANA. Jangan mengubah status sesi saat ping. */
    public static function ping(PDO $db): void
    {
        $db->exec("INSERT INTO Settings (`key`,value,createdAt,updatedAt) VALUES ('dana_hamzah_ping',UNIX_TIMESTAMP(),NOW(),NOW())
            ON DUPLICATE KEY UPDATE value=UNIX_TIMESTAMP(),updatedAt=NOW()");
    }

    /** Admin menandai jeda. Ping HP atau satu notifikasi baru tidak boleh menghapus peringatan ini. */
    public static function review(PDO $db, bool $needed): void
    {
        $db->prepare("INSERT INTO Settings (`key`,value,createdAt,updatedAt) VALUES ('dana_hamzah_review',?,NOW(),NOW())
            ON DUPLICATE KEY UPDATE value=VALUES(value),updatedAt=NOW()")->execute([$needed ? '1' : '0']);
    }

    public static function health(PDO $db): array
    {
        $last = (int)$db->query("SELECT value FROM Settings WHERE `key`='dana_hamzah_ping'")->fetchColumn();
        return [
            'ping' => $last ? date('Y-m-d H:i:s', $last) : null,
            'review' => (bool)$db->query("SELECT value FROM Settings WHERE `key`='dana_hamzah_review'")->fetchColumn(),
            'recent' => $last > time() - 900,
            'notification' => $db->query("SELECT MAX(transaction_at) FROM BankTransactions WHERE source='dana' AND parse_method='NOTIF'")->fetchColumn(),
        ];
    }

    /** Terima hanya pembayaran merchant BCM, tanpa menyimpan teks notifikasi lain atau informasi OTP. */
    public static function parse(string $body): array
    {
        $lines = preg_split('/\R/u', trim($body), 3);
        if (count($lines) !== 3 || strcasecmp(trim($lines[1]), 'Pembayaran Masuk') !== 0
            || !preg_match('/^Rp\h*([1-9]\d{0,2}(?:\.\d{3})+|[1-9]\d{0,7})(?:,00)?\h+diterima di Barokah CNC Madura,\h*Service\.?$/iuD', trim($lines[2]), $m)) {
            throw new PaymentReconciliationException('Periksa notifikasi di riwayat DANA Bisnis.');
        }
        $amount = (int)str_replace('.', '', $m[1]);
        $stamp = trim($lines[0]);
        if (!preg_match('/^\d{10}(?:\d{3})?$/D', $stamp) || $amount > 10000000) {
            throw new PaymentReconciliationException('Periksa waktu atau nominal DANA.');
        }
        $seconds = (int)substr($stamp, 0, 10);
        if ($seconds > time()+300 || $seconds < time()-604800) throw new PaymentReconciliationException('Periksa jam HP dan riwayat DANA.');
        return [$amount, WebhookInput::timestamp($stamp), 'notif-' . $stamp];
    }

    /** Input terlewat saat HP mati atau DANA logout selalu memerlukan nomor referensi merchant. */
    public static function history(array $data): array
    {
        $rrn = (string)($data['rrn'] ?? '');
        $raw = (string)($data['at'] ?? '');
        $at = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $raw, new DateTimeZone('Asia/Jakarta'));
        $amount = (string)($data['amount'] ?? '');
        if (!preg_match('/^\d{12}$/D', $rrn) || !preg_match('/^[1-9]\d{0,7}$/D', $amount) || (int)$amount > 10000000
            || !$at || $at->format('Y-m-d\\TH:i') !== $raw || $at->getTimestamp() > time()+300) {
            throw new PaymentReconciliationException('Periksa nominal, waktu WIB dan 12 digit RRN di DANA Bisnis.');
        }
        return [(int)$amount, $at->format('Y-m-d H:i:s'), 'rrn-' . $rrn];
    }

    /** Fingerprint unik menahan pengiriman ulang. Status AMBIGUOUS tidak diproses sebagai kredit BRImo. */
    public static function receive(PDO $db, array $event): array
    {
        [$amount, $at, $id] = $event;
        $manual = str_starts_with($id, 'rrn-');
        $fingerprint = hash('sha256', 'dana|hamzah|' . $id);
        if ((int)$db->query("SELECT GET_LOCK('dashboard-bcm-payment-reconciliation', 8)")->fetchColumn() !== 1) {
            throw new PaymentReconciliationException('Rekonsiliasi sedang sibuk.', 503);
        }
        try {
            $stmt = $db->prepare("SELECT id,amount,transaction_at FROM BankTransactions WHERE source='dana' AND (fingerprint=? OR external_id=?) LIMIT 1");
            $stmt->execute([$fingerprint, $id]);
            if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ((int)$row['amount'] !== $amount || substr($row['transaction_at'],0,16) !== substr($at,0,16)) {
                    throw new PaymentReconciliationException('Referensi sudah dipakai untuk transaksi berbeda.',409);
                }
                return ['id'=>(int)$row['id'], 'duplicate'=>true];
            }
            if ($manual) {
                $pending = $db->prepare("SELECT id FROM BankTransactions WHERE source='dana' AND amount=? AND status IN ('AMBIGUOUS','MATCHED')
                    AND parse_method='NOTIF' AND ABS(TIMESTAMPDIFF(SECOND,transaction_at,?))<60 LIMIT 1");
                $pending->execute([$amount,$at]);
                if ($pending->fetchColumn()) throw new PaymentReconciliationException('Ada notifikasi dengan nominal dan waktu yang sama. Periksa daftar sebelum menambah transaksi.',409);
            }
            $stmt = $db->prepare("INSERT INTO BankTransactions
                (source,listener_key,listener_sales_key,bank_name,external_id,fingerprint,amount,transaction_type,transaction_at,raw_text,parse_method,status,match_note)
                VALUES ('dana','dana_hamzah',?,'DANA Bisnis',?,?,?,'CR',?,?,?,'AMBIGUOUS','Menunggu satu foto WhatsApp yang sesuai. Periksa riwayat jika ambigu.')");
            $stmt->execute([self::OWNER,$id,$fingerprint,$amount,$at,
                $manual ? 'Riwayat DANA Bisnis · RRN '.substr($id,4) : 'Pembayaran masuk · Barokah CNC Madura',
                $manual ? 'RIWAYAT' : 'NOTIF']);
            return ['id'=>(int)$db->lastInsertId(), 'duplicate'=>false];
        } finally {
            $db->query("SELECT RELEASE_LOCK('dashboard-bcm-payment-reconciliation')");
        }
    }

    /** Di dalam lock dan transaksi layanan. RRN yang sama tidak boleh membayar nota kedua. */
    public static function verify(PDO $db, array $bank, string $rrn): void
    {
        $id = 'rrn-' . $rrn;
        if (!preg_match('/^\d{12}$/D', $rrn) || $bank['listener_sales_key'] !== self::OWNER
            || $bank['status'] !== 'AMBIGUOUS' || ($bank['parse_method'] === 'RIWAYAT' && $bank['external_id'] !== $id)) {
            throw new PaymentReconciliationException('RRN harus sesuai riwayat DANA Bisnis Hamzah.');
        }
        $stmt = $db->prepare("SELECT id FROM BankTransactions WHERE source='dana' AND external_id=? AND id<>? LIMIT 1 FOR UPDATE");
        $stmt->execute([$id, $bank['id']]);
        if ($stmt->fetchColumn()) throw new PaymentReconciliationException('RRN DANA sudah dipakai. Periksa riwayat.',409);
        $db->prepare('UPDATE BankTransactions SET external_id=? WHERE id=?')->execute([$id,$bank['id']]);
    }
}
