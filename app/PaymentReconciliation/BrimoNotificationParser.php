<?php

namespace App\PaymentReconciliation;

/**
 * Caption bisnis: notifikasi mentah dibaca dengan aturan lokal lebih dahulu;
 * OpenRouter hanya dipakai saat nominal atau arah transaksi masih meragukan.
 */
final class BrimoNotificationParser
{
    private const MIN_AI_CONFIDENCE = 0.85;

    /** Caption notifikasi susulan: waktu yang tercetak pada kredit lebih akurat daripada waktu notifikasi muncul di HP. */
    public static function creditClock(string $text, string $notificationAt): string
    {
        if (!preg_match('/\bmasuk\s+ke\s+rekening\s+[0-9x* .-]+\s+pada\s+(\d{2})\/(\d{2})\/(\d{4})\s+(\d{2}):(\d{2}):(\d{2})\b/iu', $text, $parts)) {
            return $notificationAt;
        }
        [, $day, $month, $year, $hour, $minute, $second] = $parts;
        if (!checkdate((int)$month, (int)$day, (int)$year) || (int)$hour > 23 || (int)$minute > 59 || (int)$second > 59) {
            return $notificationAt;
        }
        $transactionAt = "$year-$month-$day $hour:$minute:$second";
        return strtotime($transactionAt) <= strtotime($notificationAt) + 60 ? $transactionAt : $notificationAt;
    }

    /** Caption hasil: notifikasi yang tidak pasti tetap boleh diarsipkan, tetapi tidak boleh masuk pencocokan. */
    public function parse(array $input, ?callable $fallback = null): array
    {
        $rawText = trim((string)($input['raw_text'] ?? ''));
        $providedType = strtoupper(trim((string)($input['type'] ?? '')));
        $providedAmount = (float)($input['amount'] ?? 0);
        $creditTypes = ['CR', 'CREDIT', 'MASUK'];
        $debitTypes = ['DB', 'DEBIT', 'KELUAR'];
        $detectedAmount = $providedAmount > 0 ? $providedAmount : WebhookInput::amountFromText($rawText);

        // Caption setor tunai: dana milik pemilik rekening tidak boleh dianggap transfer pelanggan walau payload menandainya sebagai kredit.
        if (preg_match('/\b(?:setor(?:an)?\s+tunai|cash\s+deposit)\b/iu', $rawText) === 1) {
            return $this->cashDeposit($detectedAmount);
        }

        // Caption pengeluaran: Top Up DANA bukan pembayaran pelanggan walau notifikasi membawa nominal kredit.
        if (preg_match('/\btransaksi\s+top\s*up\s+dana\b/iu', $rawText) === 1) {
            return $this->ignored('DB', 'REGEX', 1.0, 'Top Up DANA adalah pengeluaran pemilik rekening; tidak masuk pencocokan pelanggan.', $detectedAmount);
        }

        // Caption rekening sendiri: pola "Transfer dari ...rekening listener" adalah dana keluar menuju rekening lain.
        $listenerLast4 = preg_replace('/\D+/', '', (string)($input['listener_bank_account_last4'] ?? ''));
        if (strlen($listenerLast4) === 4 && $this->isOwnAccountOutgoingTransfer($rawText, $listenerLast4)) {
            return $this->ignored('DB', 'REGEX', 1.0, 'Transfer keluar dari rekening listener sendiri; tidak masuk pencocokan pelanggan.', $detectedAmount);
        }

        if (in_array($providedType, $debitTypes, true)) {
            return $this->ignored('DB', 'PAYLOAD', 1.0, 'Payload menyatakan transaksi keluar/debit.', $detectedAmount);
        }
        if (in_array($providedType, $creditTypes, true) && $providedAmount > 0) {
            return $this->credit($providedAmount, 'PAYLOAD', 1.0, 'Nominal dan arah kredit tersedia pada payload.');
        }

        $hasCreditSignal = preg_match(
            '/\b(?:dana|uang|transfer|transaksi)?\s*(?:masuk|diterima|menerima|kredit|credit|credited)\b|\bCR\b/iu',
            $rawText
        ) === 1;
        $hasDebitSignal = preg_match(
            '/\b(?:dana|uang|transfer|transaksi)?\s*(?:keluar|dikirim|mengirim|debit|debited)\b|\bDB\b|\bpembayaran\s+berhasil\b/iu',
            $rawText
        ) === 1;
        if ($hasDebitSignal && !$hasCreditSignal) {
            return $this->ignored('DB', 'REGEX', 0.98, 'Teks notifikasi menunjukkan transaksi keluar/debit.', $detectedAmount);
        }

        $amount = $detectedAmount;
        $creditKnown = in_array($providedType, $creditTypes, true) || $hasCreditSignal;
        if ($creditKnown && $amount > 0) {
            return $this->credit($amount, 'REGEX', 0.98, 'Arah kredit dan nominal ditemukan oleh parser lokal.');
        }

        $aiResult = $fallback ? $fallback($rawText) : $this->openRouter($rawText);
        return $this->normalizeAiResult($aiResult, $detectedAmount);
    }

    private function normalizeAiResult(array $result, float $detectedAmount = 0.0): array
    {
        if (!empty($result['error'])) {
            return $this->ignored('CR', 'FAILED', 0.0, (string)$result['error'], $detectedAmount);
        }
        $confidence = max(0.0, min(1.0, (float)($result['confidence'] ?? 0)));
        $amount = WebhookInput::amount($result['amount'] ?? null);
        $auditAmount = $amount > 0 ? $amount : $detectedAmount;
        $isCredit = filter_var($result['is_credit'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $reason = mb_substr(trim((string)($result['reason'] ?? '')), 0, 300);
        if (!$isCredit) {
            return $this->ignored('DB', 'AI', $confidence, $reason ?: 'AI menilai notifikasi bukan dana masuk.', $auditAmount);
        }
        if ($amount <= 0 || $confidence < self::MIN_AI_CONFIDENCE) {
            return $this->ignored('CR', 'FAILED', $confidence, $reason ?: 'Hasil AI belum cukup yakin untuk rekonsiliasi.', $auditAmount);
        }
        return $this->credit($amount, 'AI', $confidence, $reason ?: 'Nominal dan arah kredit disimpulkan oleh AI.');
    }

    /** Caption arah dana: hanya pola sumber rekening sendiri yang dianggap keluar; rekening tujuan tidak digunakan. */
    private function isOwnAccountOutgoingTransfer(string $rawText, string $listenerLast4): bool
    {
        if (preg_match(
            '/\btransfer\s+dari\s+([x*0-9\s.\-]{4,48})\s+dengan\s+nomor\s+rekening\s+tujuan\b/iu',
            $rawText,
            $matches
        ) !== 1) {
            return false;
        }

        $sourceDigits = preg_replace('/\D+/', '', (string)($matches[1] ?? ''));
        return $sourceDigits !== '' && str_ends_with($sourceDigits, $listenerLast4);
    }

    /** Caption privasi: deretan digit panjang disamarkan sebelum teks dikirim ke penyedia AI. */
    private function openRouter(string $rawText): array
    {
        $config = is_file(SETTINGS_FILE)
            ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: [])
            : [];
        $apiKey = trim((string)(getenv('OPENROUTER_API_KEY') ?: ($config['openrouter_key'] ?? '')));
        if ($apiKey === '') return ['error' => 'Parser lokal gagal dan OPENROUTER_API_KEY belum tersedia.'];

        $redacted = mb_substr($rawText, 0, 1800);
        $redacted = preg_replace('/\b[0-9]{8,20}\b/u', '[DIGIT_PANJANG_DISAMARKAN]', $redacted);
        $request = [
            'model' => BRIMO_PARSER_MODEL,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => 'Klasifikasikan notifikasi bank BRImo Indonesia. Jangan menebak. is_credit hanya true jika dana masuk ke rekening. amount adalah rupiah bulat. Jawab JSON sesuai schema.',
                ],
                ['role' => 'user', 'content' => $redacted],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => 'brimo_notification',
                    'strict' => true,
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'is_credit' => ['type' => 'boolean'],
                            'amount' => ['type' => ['integer', 'null']],
                            'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                            'reason' => ['type' => 'string'],
                        ],
                        'required' => ['is_credit', 'amount', 'confidence', 'reason'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'max_tokens' => 120,
            'temperature' => 0,
        ];

        $handle = curl_init('https://openrouter.ai/api/v1/chat/completions');
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($request, JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 25,
        ]);
        $response = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);
        if ($response === false || $status < 200 || $status >= 300) {
            error_log('[brimo-parser] OpenRouter HTTP ' . $status . ' ' . $curlError);
            return ['error' => 'Parser AI tidak memberi respons sukses; notifikasi disimpan untuk pemeriksaan.'];
        }

        $decoded = json_decode((string)$response, true);
        $content = $decoded['choices'][0]['message']['content'] ?? '';
        if (!is_string($content)) return ['error' => 'Format jawaban parser AI tidak dikenali.'];
        $parsed = json_decode($content, true);
        return is_array($parsed) ? $parsed : ['error' => 'Jawaban parser AI bukan JSON yang sah.'];
    }

    private function credit(float $amount, string $method, float $confidence, string $note): array
    {
        return [
            'is_credit' => true,
            'transaction_type' => 'CR',
            'amount' => $amount,
            'parse_method' => $method,
            'parse_confidence' => $confidence,
            'parse_note' => mb_substr($note, 0, 500),
        ];
    }

    /** Caption audit: status diabaikan memblokir pencocokan, sedangkan nominal tetap tersedia untuk pemeriksaan manusia. */
    private function ignored(string $type, string $method, float $confidence, string $note, float $amount = 0.0): array
    {
        return [
            'is_credit' => false,
            'transaction_type' => $type === 'DB' ? 'DB' : 'CR',
            'amount' => max(0.0, $amount),
            'parse_method' => $method,
            'parse_confidence' => $confidence,
            'parse_note' => mb_substr($note, 0, 500),
        ];
    }

    /** Caption Trash: nominal setor tunai tetap disimpan untuk audit, tetapi tidak pernah masuk mesin pencocokan pelanggan. */
    private function cashDeposit(float $amount): array
    {
        return [
            'is_credit' => false,
            'soft_delete' => true,
            'transaction_type' => 'CR',
            'amount' => max(0.0, $amount),
            'parse_method' => 'REGEX',
            'parse_confidence' => 1.0,
            'parse_note' => 'Setor tunai pemilik rekening; disimpan di Trash dan tidak masuk pencocokan pelanggan.',
        ];
    }
}
