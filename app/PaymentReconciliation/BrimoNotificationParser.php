<?php

namespace App\PaymentReconciliation;

/**
 * Caption bisnis: notifikasi mentah dibaca dengan aturan lokal lebih dahulu;
 * OpenRouter hanya dipakai saat nominal atau arah transaksi masih meragukan.
 */
final class BrimoNotificationParser
{
    private const MIN_AI_CONFIDENCE = 0.85;

    /** Caption hasil: notifikasi yang tidak pasti tetap boleh diarsipkan, tetapi tidak boleh masuk pencocokan. */
    public function parse(array $input, ?callable $fallback = null): array
    {
        $rawText = trim((string)($input['raw_text'] ?? ''));
        $providedType = strtoupper(trim((string)($input['type'] ?? '')));
        $providedAmount = (float)($input['amount'] ?? 0);
        $creditTypes = ['CR', 'CREDIT', 'MASUK'];
        $debitTypes = ['DB', 'DEBIT', 'KELUAR'];

        // Caption setor tunai: dana milik pemilik rekening tidak boleh dianggap transfer pelanggan walau payload menandainya sebagai kredit.
        if (preg_match('/\b(?:setor(?:an)?\s+tunai|cash\s+deposit)\b/iu', $rawText) === 1) {
            $amount = $providedAmount > 0 ? $providedAmount : WebhookInput::amountFromText($rawText);
            return $this->cashDeposit($amount);
        }

        if (in_array($providedType, $debitTypes, true)) {
            return $this->ignored('DB', 'PAYLOAD', 1.0, 'Payload menyatakan transaksi keluar/debit.');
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
            return $this->ignored('DB', 'REGEX', 0.98, 'Teks notifikasi menunjukkan transaksi keluar/debit.');
        }

        $amount = $providedAmount > 0 ? $providedAmount : WebhookInput::amountFromText($rawText);
        $creditKnown = in_array($providedType, $creditTypes, true) || $hasCreditSignal;
        if ($creditKnown && $amount > 0) {
            return $this->credit($amount, 'REGEX', 0.98, 'Arah kredit dan nominal ditemukan oleh parser lokal.');
        }

        $aiResult = $fallback ? $fallback($rawText) : $this->openRouter($rawText);
        return $this->normalizeAiResult($aiResult);
    }

    private function normalizeAiResult(array $result): array
    {
        if (!empty($result['error'])) {
            return $this->ignored('CR', 'FAILED', 0.0, (string)$result['error']);
        }
        $confidence = max(0.0, min(1.0, (float)($result['confidence'] ?? 0)));
        $amount = WebhookInput::amount($result['amount'] ?? null);
        $isCredit = filter_var($result['is_credit'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $reason = mb_substr(trim((string)($result['reason'] ?? '')), 0, 300);
        if (!$isCredit) {
            return $this->ignored('DB', 'AI', $confidence, $reason ?: 'AI menilai notifikasi bukan dana masuk.');
        }
        if ($amount <= 0 || $confidence < self::MIN_AI_CONFIDENCE) {
            return $this->ignored('CR', 'FAILED', $confidence, $reason ?: 'Hasil AI belum cukup yakin untuk rekonsiliasi.');
        }
        return $this->credit($amount, 'AI', $confidence, $reason ?: 'Nominal dan arah kredit disimpulkan oleh AI.');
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

    private function ignored(string $type, string $method, float $confidence, string $note): array
    {
        return [
            'is_credit' => false,
            'transaction_type' => $type === 'DB' ? 'DB' : 'CR',
            'amount' => 0.0,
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
