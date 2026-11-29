<?php
declare(strict_types=1);

namespace App\Identity;

use RuntimeException;

/** Caption: tujuan email tetap dari server dan SMTP wajib mengenkripsi koneksi. */
final class DashboardRecoveryMailer
{
    public function __construct(private string $url, private string $username, private string $password,
        private string $from, private string $recipient)
    {
        if (!function_exists('curl_init') || !preg_match('~^smtps?://[a-z0-9.-]+:[0-9]{1,5}$~iD', $url)
            || !filter_var($from, FILTER_VALIDATE_EMAIL) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || $username === '' || $password === '') {
            throw new RuntimeException('Pengirim OTP belum dikonfigurasi.');
        }
    }

    /** Caption: kode hanya diterima ketika relay SMTP mengonfirmasi pengiriman. */
    public function send(string $code): void
    {
        $message = implode("\r\n", [
            'Date: ' . date(DATE_RFC2822),
            "From: Dashboard BCM <{$this->from}>",
            "To: <{$this->recipient}>",
            'Subject: Kode pemulihan admin Dashboard BCM',
            'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', '',
            "Kode pemulihan admin Dashboard BCM: $code",
            'Kode berlaku 10 menit dan hanya bisa dipakai sekali.',
            'Abaikan email ini jika Anda tidak meminta reset. Jangan teruskan kode.', '',
        ]);
        $cursor = 0;
        $curl = curl_init($this->url);
        curl_setopt_array($curl, [
            CURLOPT_USERNAME => $this->username,
            CURLOPT_PASSWORD => $this->password,
            CURLOPT_MAIL_FROM => '<' . $this->from . '>',
            CURLOPT_MAIL_RCPT => ['<' . $this->recipient . '>'],
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_UPLOAD => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_READFUNCTION => static function ($handle, $stream, int $length) use ($message, &$cursor): string {
                $part = substr($message, $cursor, $length);
                $cursor += strlen($part);
                return $part;
            },
        ]);
        $result = curl_exec($curl);
        $response = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($curl);
        curl_close($curl);
        if ($result === false || $response < 200 || $response >= 300) {
            throw new RuntimeException('Relay menolak pengiriman OTP. Status SMTP ' . $response, $error);
        }
    }
}
