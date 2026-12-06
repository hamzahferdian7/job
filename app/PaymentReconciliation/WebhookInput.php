<?php

namespace App\PaymentReconciliation;

use DateTimeImmutable;
use DateTimeZone;

/** Caption adapter: variasi payload provider dinormalisasi sebelum aturan bisnis dijalankan. */
final class WebhookInput
{
    private const MAX_TEXT_LENGTH = 8000;

    /** Caption BRImo: MacroDroid boleh mengirim teks mentah; keputusan kredit dibuat sesudah token perangkat dikenali. */
    public static function brimo(array $payload): array
    {
        $source = strtolower(trim((string)($payload['source'] ?? '')));
        if ($source !== 'brimo') {
            throw new PaymentReconciliationException('source wajib bernilai brimo.');
        }

        $rawText = self::text($payload['raw_text'] ?? '');
        if ($rawText === '') throw new PaymentReconciliationException('raw_text BRImo wajib diisi.');

        $amountValue = $payload['amount'] ?? null;
        $amount = ($amountValue === null || $amountValue === '') ? 0.0 : self::amount($amountValue);
        $type = strtoupper(self::text($payload['type'] ?? '', 16));

        return [
            'source' => 'brimo',
            'external_id' => self::text($payload['event_id'] ?? $payload['external_id'] ?? '', 190) ?: null,
            'amount' => $amount,
            'type' => $type,
            'timestamp' => self::timestamp($payload['timestamp'] ?? null),
            'raw_text' => $rawText,
        ];
    }

    /** Caption WA: field umum Fonnte, WABlas, Evolution, dan bridge lokal dipetakan ke satu bentuk. */
    public static function whatsapp(array $payload): array
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $key = is_array($data['key'] ?? null) ? $data['key'] : [];
        $message = is_array($data['message'] ?? null) ? $data['message'] : [];
        $imageMessage = is_array($message['imageMessage'] ?? null) ? $message['imageMessage'] : [];
        $media = is_array($payload['media'] ?? null) ? $payload['media'] : [];

        $provider = strtolower(self::text(
            $payload['provider'] ?? $payload['channel'] ?? $payload['source'] ?? 'whatsapp',
            40
        ));
        $direction = strtolower(self::text($payload['direction'] ?? 'in', 16));
        $fromMe = filter_var($key['fromMe'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($fromMe || in_array($direction, ['out', 'outgoing', 'sent'], true)) $direction = 'out';
        else $direction = 'in';

        $sender = $payload['sender']
            ?? $payload['from']
            ?? $payload['phone']
            ?? $payload['wa_number']
            ?? $key['remoteJid']
            ?? $data['sender']
            ?? '';
        $phone = self::phone(self::text($sender, 64));
        // Caption: beberapa provider menaruh asal grup di envelope meski sender berisi nomor anggota.
        $isGroup = filter_var($payload['is_group'] ?? $payload['isGroup'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || self::text($payload['group_id'] ?? $payload['groupId'] ?? '', 80) !== '';
        foreach ([$key['remoteJid'] ?? '', $payload['from'] ?? '', $sender,
            $payload['event_id'] ?? $payload['message_id'] ?? $payload['id'] ?? ''] as $identity) {
            $isGroup = $isGroup || preg_match('/@g\.us(?:$|_)/i', self::text($identity, 190)) === 1;
        }

        $messageText = self::text(
            $payload['message']
                ?? $payload['text']
                ?? $payload['caption']
                ?? $data['body']
                ?? $message['conversation']
                ?? $imageMessage['caption']
                ?? ''
        );
        $base64 = self::text(
            $media['data']
                ?? $media['base64']
                ?? $payload['media_base64']
                ?? $payload['base64']
                ?? $data['base64']
                ?? '',
            14 * 1024 * 1024
        );
        $mediaUrl = self::text(
            $media['url']
                ?? $payload['media_url']
                ?? $payload['url']
                ?? $payload['file']
                ?? $imageMessage['url']
                ?? '',
            2000
        );
        $mime = strtolower(self::text(
            $media['mimetype']
                ?? $media['mime_type']
                ?? $payload['mimetype']
                ?? $payload['mime_type']
                ?? $imageMessage['mimetype']
                ?? 'image/jpeg',
            100
        ));
        $declaredType = strtolower(self::text(
            $payload['type'] ?? $payload['message_type'] ?? $data['messageType'] ?? '',
            40
        ));
        $messageType = ($base64 !== '' || $mediaUrl !== '' || str_contains($declaredType, 'image'))
            ? 'IMAGE'
            : 'TEXT';

        $timestamp = $payload['timestamp']
            ?? $payload['message_timestamp']
            ?? $data['messageTimestamp']
            ?? $data['timestamp']
            ?? null;
        $explicitAmount = $payload['ocr_amount'] ?? $payload['amount'] ?? null;

        return [
            'provider' => $provider ?: 'whatsapp',
            'external_id' => self::text(
                $payload['event_id']
                    ?? $payload['message_id']
                    ?? $payload['id']
                    ?? $key['id']
                    ?? $data['id']
                    ?? '',
                190
            ) ?: null,
            'direction' => $direction,
            'is_group' => $isGroup,
            'sender_phone' => $phone,
            'message_type' => $messageType,
            'message_text' => $messageText,
            'timestamp' => self::timestamp($timestamp),
            'media_base64' => $base64,
            'media_url' => $mediaUrl,
            'media_mime' => $mime,
            'media_name' => self::text($payload['filename'] ?? $media['filename'] ?? 'bukti-transfer', 190),
            'explicit_amount' => $explicitAmount === null || $explicitAmount === '' ? null : self::amount($explicitAmount),
        ];
    }

    /** Caption nomor: pencocokan memakai identitas penuh format 62 agar pelanggan tidak tertukar. */
    public static function phone(string $phone): string
    {
        $phone = trim($phone);
        if (str_contains($phone, '@') && !preg_match('/^\d+@(?:c\.us|s\.whatsapp\.net)$/i', $phone)) return '';
        $phone = preg_replace('/@.+$/', '', $phone);
        $digits = preg_replace('/\D+/', '', (string)$phone);
        if (str_starts_with($digits, '0')) $digits = '62' . substr($digits, 1);
        elseif (str_starts_with($digits, '8')) $digits = '62' . $digits;
        elseif (str_starts_with($digits, '620')) $digits = '62' . substr($digits, 3);
        if (!preg_match('/^62[0-9]{8,13}$/', $digits)) return '';
        return $digits;
    }

    /** Caption nominal: pemisah rupiah dibuang tanpa mengubah nilai integer IDR. */
    public static function amount($value): float
    {
        if (!is_scalar($value) || is_bool($value)) return 0.0;
        if (is_int($value) || is_float($value)) $amount = (float)$value;
        else {
            $raw = trim((string)$value);
            if ($raw === '') return 0.0;
            // Caption pecahan: akhiran dua digit adalah sen, bukan dua digit tambahan pada rupiah.
            $raw = preg_replace('/[.,][0-9]{2}\s*$/', '', $raw);
            $digits = preg_replace('/[^0-9]/', '', $raw);
            $amount = $digits === '' ? 0.0 : (float)$digits;
        }
        if (!is_finite($amount) || $amount < 0 || $amount > 999999999999.99) return 0.0;
        return round($amount, 2);
    }

    /** Caption pesan: angka hanya dipercaya bila berdekatan dengan konteks nominal atau mata uang. */
    public static function amountFromText(string $text): float
    {
        $patterns = [
            '/(?:rp\.?|idr)\s*[:=]?\s*([0-9][0-9.,]{2,})/iu',
            '/(?:nominal|jumlah|transfer(?:\s+sebesar)?|tf)\s*[:=]?\s*(?:rp\.?\s*)?([0-9][0-9.,]{2,})/iu',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $match)) {
                $amount = self::amount($match[1]);
                if ($amount > 0) return $amount;
            }
        }
        return 0.0;
    }

    /** Caption waktu: epoch maupun tanggal teks disimpan seragam pada zona Asia/Jakarta. */
    public static function timestamp($value): string
    {
        $timezone = new DateTimeZone('Asia/Jakarta');
        if ($value === null || $value === '') return (new DateTimeImmutable('now', $timezone))->format('Y-m-d H:i:s');
        if (is_numeric($value)) {
            $epoch = (float)$value;
            if ($epoch > 9999999999) $epoch /= 1000;
            if ($epoch <= 0) throw new PaymentReconciliationException('Timestamp webhook tidak valid.');
            return (new DateTimeImmutable('@' . (int)$epoch))->setTimezone($timezone)->format('Y-m-d H:i:s');
        }
        try {
            $date = new DateTimeImmutable(trim((string)$value), $timezone);
        } catch (\Throwable $error) {
            throw new PaymentReconciliationException('Timestamp webhook tidak valid.');
        }
        return $date->setTimezone($timezone)->format('Y-m-d H:i:s');
    }

    /** Caption batas input: teks panjang dipotong agar log webhook tidak memenuhi database. */
    private static function text($value, int $limit = self::MAX_TEXT_LENGTH): string
    {
        if (!is_scalar($value) && $value !== null) return '';
        $text = trim((string)$value);
        return mb_substr($text, 0, $limit);
    }
}
