<?php
declare(strict_types=1);
require_once __DIR__.'/JobQris.php';

/** Kode singkat hanya membuka pilihan nominal. Semua status dan angka dibaca ulang dari Job. */
final class SqPaymentLink
{
    public const BASE = 'https://job.barokahcncmadura.my.id/p/';
    private const LETTERS = 'BCDFGHJKLMNPQRSTVWXYZ';

    /** Nomor yang dimask di layar asisten tidak boleh dipakai sebagai identitas pembayaran. */
    private static function phone(string $value): string
    {
        $number = preg_replace('/\D/', '', $value);
        if (str_starts_with($number,'0')) $number = '62'.substr($number,1);
        if (str_starts_with($number,'8')) $number = '62'.$number;
        return preg_match('/^628\d{7,12}$/D',$number) ? $number : '';
    }

    private static function owner(array $sq): string
    {
        return trim((string)($sq['assist_for_sales'] ?? '')) ?: trim((string)$sq['sales_name']);
    }

    /** Kaitkan kode dengan versi penawaran dan nomor lengkap tanpa menyimpan nomor di tabel tautan. */
    private static function binding(array $sq, string $phone): string
    {
        $net = (int)($sq['total_price'] - ($sq['diskon'] ?? 0));
        $signature = BcmQris::token($sq, self::owner($sq), $net);
        if (!$signature) throw new RuntimeException('Kunci pembayaran SQ belum tersedia.');
        return hash_hmac('sha256', 'p1|'.$phone, $signature);
    }

    /** Setelah dicabut, sisakan kode saja agar tautan di chat lama tidak menunjuk tagihan orang lain. */
    public static function retire(PDO $db, int $id): void
    {
        $db->prepare('UPDATE SqPaymentLinks SET sq_id=NULL,binding=NULL WHERE sq_id=?')->execute([$id]);
    }

    /** Gunakan kode yang sama untuk cetak, PDF, dan kirim ulang. Indeks unik menangani tab bersamaan. */
    public static function url(PDO $db, int $id, ?array $snapshot = null): ?string
    {
        $db->beginTransaction();
        try {
            $read = $db->prepare('SELECT id,quote_number,createdAt,status,converted_jo_id,customer_phone,
                sales_name,assist_for_sales,total_price,diskon FROM SalesQuotations WHERE id=? FOR UPDATE');
            $read->execute([$id]);
            $sq = $read->fetch(PDO::FETCH_ASSOC);
            if (!$sq || !JobQris::offer($db,$sq) || !($phone=self::phone((string)$sq['customer_phone']))) {
                $db->commit();
                return null;
            }
            // Cegah pengiriman ke nomor lama jika sales lain baru mengubah SQ.
            if ($snapshot && (self::phone((string)$snapshot['customer_phone']) !== $phone
                || self::owner($snapshot) !== self::owner($sq)
                || paymentNetTotal($snapshot) !== paymentNetTotal($sq))) {
                throw new RuntimeException('Penawaran berubah. Buka kembali RAB sebelum dikirim.');
            }
            $binding = self::binding($sq,$phone);
            $get = $db->prepare('SELECT code,binding FROM SqPaymentLinks WHERE sq_id=?');
            $get->execute([$id]);
            $previous = $get->fetch(PDO::FETCH_ASSOC);
            if ($previous && hash_equals($binding,$previous['binding'])) {
                $db->commit();
                return self::BASE.$previous['code'];
            }
            if ($previous) self::retire($db,$id);
            $insert = $db->prepare('INSERT INTO SqPaymentLinks (code,sq_id,binding) VALUES (?,?,?)');
            for ($i=0; $i<32; $i++) {
                $code = '';
                for ($j=0; $j<3; $j++) $code .= self::LETTERS[random_int(0,strlen(self::LETTERS)-1)];
                $code .= substr($phone,-3);
                try {
                    $insert->execute([$code,$id,$binding]);
                    $db->commit();
                    return self::BASE.$code;
                } catch (PDOException $e) {
                    if (($e->errorInfo[1] ?? 0) !== 1062) throw $e;
                }
            }
            throw new RuntimeException('Kode pembayaran belum tersedia.');
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /** Hanya webhook WhatsApp terautentikasi. Nomor lengkap dan SQ wajib cocok sebelum menerbitkan QR. */
    public static function chat(PDO $db, array $input): ?array
    {
        $code = $input['code'] ?? null;
        $phone = $input['sender'] ?? null;
        $choice = $input['choice'] ?? null;
        if (!is_string($code) || !preg_match('/^[BCDFGHJKLMNPQRSTVWXYZ]{3}[0-9]{3}$/D', $code)
            || !is_string($phone) || !preg_match('/^628[0-9]{7,12}$/D', $phone)
            || !in_array($choice, ['dp','full','other','amount'], true)) return null;

        // Gunakan satu snapshot agar pergantian nomor atau konversi JO tidak mencampur dua penawaran.
        $db->beginTransaction();
        try {
            $stmt = $db->prepare('SELECT s.customer_phone,s.quote_number FROM SqPaymentLinks l
                JOIN SalesQuotations s ON s.id=l.sq_id WHERE l.code=? AND s.status=\'PENAWARAN\'');
            $stmt->execute([$code]);
            $sq = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$sq || self::phone((string)$sq['customer_phone']) !== $phone) return null;
            $offer = self::resolve($db,$code);
            if (!isset($offer['token'])) return null;
            $result = ['quote'=>$sq['quote_number'], 'min'=>$offer['min'], 'max'=>$offer['max']];
            $amount = match ($choice) {
                'dp' => (string)$offer['min'],
                'full' => (string)$offer['net'],
                'amount' => $input['amount'] ?? null,
                default => null,
            };
            $qr = is_string($amount) ? BcmQris::choose($offer['net'], $amount) : null;
            return $result + ['qr'=>$qr];
        } finally {
            $db->rollBack();
        }
    }

    /** JO aktif hanya boleh menagih sisa terkini. Tautan lama tidak mengesahkan pembayaran. */
    public static function resolve(PDO $db,string $code): ?array
    {
        if (!preg_match('/^[BCDFGHJKLMNPQRSTVWXYZ]{3}\d{3}$/D',$code) || !JobQris::available()) return null;
        $read = $db->prepare('SELECT l.binding, s.id,s.quote_number,s.createdAt,s.status,s.converted_jo_id,
            s.customer_phone,s.sales_name,s.assist_for_sales,s.total_price,s.diskon
            FROM SqPaymentLinks l JOIN SalesQuotations s ON s.id=l.sq_id WHERE l.code=?');
        $read->execute([$code]);
        $sq=$read->fetch(PDO::FETCH_ASSOC);
        if (!$sq) return null;
        $phone=self::phone((string)$sq['customer_phone']);
        if (!$phone || !JobQris::eligible(self::owner($sq)) || !hash_equals($sq['binding'],self::binding($sq,$phone))) return null;
        if ($sq['status'] === 'PENAWARAN') {
            $offer = JobQris::offer($db,$sq);
            if (!$offer) return null;
            // Token formulir hanya sah untuk jalur pendek ini dan nilai penawaran yang masih aktif.
            $offer['token'] = hash_hmac('sha256',$code,$sq['binding']);
            return $offer;
        }
        if ($sq['status'] !== 'DEAL' || empty($sq['converted_jo_id'])) return null;
        $read = $db->prepare('SELECT id,customer_phone,sales_name,status,is_paid,total_price,diskon,dp_amount
            FROM JobDetails WHERE id=?');
        $read->execute([$sq['converted_jo_id']]);
        $job=$read->fetch(PDO::FETCH_ASSOC);
        if (!$job || !JobQris::eligible((string)$job['sales_name']) || $job['is_paid']
            || self::phone((string)$job['customer_phone']) !== $phone
            || !in_array($job['status'],['DP_MASUK','PROSES_DESAIN','REVIEW_DESAIN','PROSES_POTONG','PROSES_BENDING',
                'PROSES_PERAKITAN','PROSES_PENGECATAN','SIAP_JEMPUT','DIANTAR'],true)) return null;
        $paid=paymentPaidSum($db,(int)$job['id']);
        if ($paid < 0 || $paid !== (float)$job['dp_amount']) return null;
        $remaining=paymentNetTotal($job)-$paid;
        if ($remaining<1 || $remaining>10000000 || floor($remaining)!==$remaining) return null;
        $qr=BcmQris::forAmount($remaining);
        return $qr ? ['remaining'=>(int)$remaining,'qr'=>$qr] : null;
    }
}
