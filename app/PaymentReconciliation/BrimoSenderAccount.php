<?php
declare(strict_types=1);

namespace App\PaymentReconciliation;

require_once __DIR__ . '/WebhookInput.php';

/** Caption: gunakan hanya kolom identitas pengirim yang dipisahkan BRImo dari keterangan transfer. */
final class BrimoSenderAccount
{
    private const BANK_CODES = [
        'BRI' => '002', 'RAKYAT INDONESIA' => '002', 'MANDIRI' => '008', 'BNI' => '009',
        'NEGARA INDONESIA' => '009', 'DANAMON' => '011', 'PERMATA' => '013', 'PERMATABANK' => '013',
        'BCA' => '014', 'CENTRAL ASIA' => '014', 'MAYBANK' => '016', 'PANIN' => '019',
        'CIMB NIAGA' => '022', 'UOB' => '023', 'OCBC' => '028', 'CITIBANK' => '031', 'DBS' => '046',
        'STANDARD CHARTERED' => '050', 'HSBC INDONESIA' => '087', 'MAYAPADA' => '097',
        'BJB' => '110', 'DKI' => '111',
        'JATENG' => '113', 'JATIM' => '114', 'MUAMALAT' => '147', 'SINARMAS' => '153',
        'BTN' => '200', 'TABUNGAN NEGARA' => '200', 'SMBC INDONESIA' => '213', 'JENIUS' => '213', 'MEGA' => '426',
        'BSI' => '451', 'SYARIAH INDONESIA' => '451', 'HANA' => '484', 'HANA BANK' => '484',
        'NEO COMMERCE' => '490', 'BCA DIGITAL' => '501', 'BLU BY BCA DIGITAL' => '501', 'NOBU' => '503',
        'MEGA SYARIAH' => '506', 'INA' => '513', 'PANIN DUBAI SYARIAH' => '517', 'PRIMA MASTER' => '520',
        'SAHABAT SAMPOERNA' => '523', 'OKE' => '526', 'SEABANK' => '535', 'JAGO' => '542',
        'HIBANK' => '553', 'VICTORIA' => '566', 'ALLO BANK' => '567',
    ];

    /** Caption: saldo otomatis memerlukan notifikasi kredit asli yang cocok dengan rekening tujuan perangkat. */
    public static function fromCredit(array $bank): ?array
    {
        $last4 = (string)($bank['bank_account_last4'] ?? '');
        if (($bank['source'] ?? '') !== 'brimo' || ($bank['transaction_type'] ?? '') !== 'CR'
            || empty($bank['listener_id']) || (float)($bank['amount'] ?? 0) <= 0
            || !in_array($bank['parse_method'] ?? '', ['REGEX', 'PAYLOAD'], true)
            || !preg_match('/^[0-9]{4}$/D', $last4)) {
            return null;
        }

        $body = trim((string)$bank['raw_text']);
        // Caption MacroDroid: Isi adalah salinan utama. Judul dan Lengkap tidak bisa menambahkan data sumber.
        if (preg_match('/\AJudul\h*:[^|]*\|\h*Isi\h*:\h*/iu', $body, $wrapper)) {
            $body = preg_split('/\|\h*Lengkap\h*:/iu', substr($body, strlen($wrapper[0])), 2)[0];
        }
        $body = preg_split('/\b(?:KET(?:ERANGAN)?\.?|Berita)\h*:/iu', $body, 2)[0];
        if (!preg_match(
            '/\A(?:Sobat\h+BRI!\s*)?Dana\h+Rp\h*([0-9][0-9.,]*)\h+masuk\h+ke\h+rekening\h+([0-9xX* .-]+)\h+pada\h+(\d{2})\/(\d{2})\/(\d{4})\h+(\d{2}:\d{2}:\d{2})(.*)\z/isu',
            trim($body),
            $parts
        )) {
            return null;
        }
        [, $printedAmount, $recipient, $day, $month, $year, $clock, $fields] = $parts;
        $recipient = preg_replace('/[ .-]+/', '', $recipient);
        if (!str_ends_with($recipient, $last4) || "$year-$month-$day $clock" !== (string)$bank['transaction_at']
            || WebhookInput::amount($printedAmount) !== (float)$bank['amount']) {
            return null;
        }

        // Caption: metadata harus berupa kolom berlabel. Nomor terpotong dan label yang muncul ganda ditahan.
        $sender = [];
        $fields = trim($fields, " \t\r\n.;|");
        foreach (preg_split('/\s*(?:\R|[|;])\s*/u', $fields) as $field) {
            if (!preg_match('/\A(?:No\.?\h+)?(Bank|Rekening|Nama)\h+(?:Pengirim|Asal|Sumber)\h*:\h*(.+)\z/iu', trim($field), $match)) {
                return null;
            }
            $key = strtolower($match[1]);
            if (isset($sender[$key])) return null;
            $sender[$key] = trim($match[2]);
        }
        $bankName = preg_replace('/^BANK\h+/u', '', mb_strtoupper($sender['bank'] ?? ''));
        $bankCode = preg_match('/^[0-9]{3}$/D', $bankName) ? $bankName : (self::BANK_CODES[$bankName] ?? '');
        $number = preg_replace('/[ .-]+/', '', $sender['rekening'] ?? '');
        if ($bankCode === '' || !preg_match('/^[0-9]{8,20}$/D', $number) || ($bankCode === '002' && $recipient === $number)) {
            return null;
        }
        return ['bank_code' => $bankCode, 'number' => $number, 'holder' => $sender['nama'] ?? ''];
    }

    /** Caption: bila notifikasi juga memberi nama, perbedaan ejaan substantif memerlukan pemeriksaan. */
    public static function holderKey(string $name): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtoupper($name));
    }
}
