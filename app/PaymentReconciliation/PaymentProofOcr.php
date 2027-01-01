<?php

namespace App\PaymentReconciliation;

use DateTimeImmutable;
use DateTimeZone;

/** Caption OCR: kegagalan pembaca disimpan sebagai antrean terlihat, bukan dianggap pembayaran sah. */
final class PaymentProofOcr
{
    /** Caption hasil: nominal eksplisit provider hanya dipakai setelah token webhook lolos. */
    public function read(array $input, ?array $storedMedia): array
    {
        // Pernyataan rencana, pembatalan dan penolakan bukan bukti, meski provider mengirim nominal.
        if (($input['message_type'] ?? '') === 'TEXT') {
            $text = (string)($input['message_text'] ?? '');
            if (preg_match('/\b(?:belum|blm|gagal|batal|dibatalkan|pending|tertunda|nanti|besok|tidak|gak|nggak|gk)\b|\?/iu', $text)
                || !preg_match('/\b(?:tf|transfer|bayar|pembayaran|transaksi|kirim)\b/iu', $text)
                || !preg_match('/\b(?:sudah|sdh|udah|telah|berhasil|sukses|terkirim|diterima)\b/iu', $text)) {
                return ['is_payment_proof' => false, 'amount' => 0.0, 'engine' => 'TEXT'];
            }
        }
        $explicit = (float)($input['explicit_amount'] ?? 0);
        if ($explicit > 0) return [
            'is_payment_proof' => true,
            'amount' => $explicit,
            'transaction_at' => null,
            'reference_number' => self::referenceNumber((string)($input['reference_number'] ?? '')),
            'raw_text' => 'Nominal dari payload provider',
            'engine' => 'PROVIDER',
            'error' => null,
        ];

        if (($input['message_type'] ?? '') === 'TEXT') {
            $amount = WebhookInput::amountFromText((string)($input['message_text'] ?? ''));
            return $amount > 0
                ? ['is_payment_proof' => true, 'amount' => $amount, 'transaction_at' => null, 'reference_number' => null, 'raw_text' => (string)$input['message_text'], 'engine' => 'TEXT', 'error' => null]
                : ['is_payment_proof' => null, 'amount' => 0.0, 'transaction_at' => null, 'reference_number' => null, 'raw_text' => (string)$input['message_text'], 'engine' => 'TEXT', 'error' => 'Nominal tidak ditemukan pada pesan.'];
        }

        $path = (string)($storedMedia['path'] ?? '');
        $mime = (string)($storedMedia['mime'] ?? 'image/jpeg');
        if ($path === '' || !is_file($path)) return ['is_payment_proof' => null, 'amount' => 0.0, 'transaction_at' => null, 'reference_number' => null, 'raw_text' => '', 'engine' => 'NONE', 'error' => 'File bukti tidak tersedia untuk OCR.'];

        $messageAt = (string)($input['timestamp'] ?? date('Y-m-d H:i:s'));
        $localText = $this->runTesseract($path);
        if ($localText !== null) {
            $localResult = self::parseLocalText($localText, $messageAt);
            /** Caption fallback: OCR lokal hanya menerima bukti jelas; seluruh keraguan diputuskan AI vision. */
            if (($localResult['is_payment_proof'] ?? null) === true) return $localResult;
        }

        $waConfig = is_file(SETTINGS_FILE) ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: []) : [];
        $apiKey = trim((string)(getenv('OPENROUTER_API_KEY') ?: ($waConfig['openrouter_key'] ?? '')));
        if ($apiKey === '') return ['is_payment_proof' => null, 'amount' => 0.0, 'transaction_at' => null, 'reference_number' => self::referenceNumber($localText ?? ''), 'raw_text' => $localText ?? '', 'engine' => 'TESSERACT', 'error' => 'OPENROUTER_API_KEY belum dikonfigurasi.'];

        $bytes = file_get_contents($path);
        if ($bytes === false || $bytes === '') return ['is_payment_proof' => null, 'amount' => 0.0, 'transaction_at' => null, 'reference_number' => self::referenceNumber($localText ?? ''), 'raw_text' => $localText ?? '', 'engine' => 'TESSERACT', 'error' => 'File bukti tidak dapat dibaca.'];
        $prompt = 'Klasifikasikan gambar ini. Jawab JSON saja dengan format '
            . '{"is_payment_proof":true,"amount":10123,"transaction_at":"YYYY-MM-DD HH:MM:SS","reference_number":"123ABC"}. '
            . 'is_payment_proof hanya true jika gambar benar-benar bukti transaksi pembayaran yang sudah dilakukan. '
            . 'Penawaran harga, invoice, instruksi transfer, foto produk, gambar desain, pagar, percakapan, dan gambar biasa harus false. '
            . 'Jika true, amount harus nominal transfer angka bulat tanpa pemisah. transaction_at harus waktu transaksi yang benar-benar terlihat pada gambar, '
            . 'atau null bila tidak terlihat. reference_number harus nomor referensi transaksi yang terlihat, atau null. Jangan menebak waktu atau referensi. Zona waktu WIB. Waktu pesan WA sebagai konteks tanggal: '
            . $messageAt . '. Jika bukan bukti pembayaran, amount harus 0 dan transaction_at harus null.';
        $request = [
            'model' => PAYMENT_OCR_MODEL,
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $prompt],
                    ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . base64_encode($bytes)]],
                ],
            ]],
            'max_tokens' => 128,
            'temperature' => 0,
        ];

        $handle = curl_init('https://openrouter.ai/api/v1/chat/completions');
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($request, JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 35,
        ]);
        $response = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);
        if ($response === false || $status < 200 || $status >= 300) {
            error_log('[payment-proof-ocr] HTTP ' . $status . ' ' . $curlError);
            return ['is_payment_proof' => null, 'amount' => 0.0, 'transaction_at' => null, 'reference_number' => self::referenceNumber($localText ?? ''), 'raw_text' => $localText ?? '', 'engine' => 'AI', 'error' => 'Layanan OCR tidak memberi respons sukses.'];
        }

        $decoded = json_decode((string)$response, true);
        $rawText = trim((string)($decoded['choices'][0]['message']['content'] ?? ''));
        return self::parseModelResponse($rawText, $messageAt);
    }

    /** Caption OCR hemat: teks bukti yang jelas selesai secara lokal; hanya hasil meragukan diteruskan ke AI vision. */
    public static function parseLocalText(string $rawText, string $messageAt): array
    {
        $normalized = mb_strtolower(preg_replace('/\s+/u', ' ', trim($rawText)) ?? '');
        $amount = WebhookInput::amountFromText($rawText);
        $referenceNumber = self::referenceNumber($rawText);
        $hasPaymentContext = preg_match('/\b(?:transfer|transaksi|pembayaran|rekening|nominal|dana|qris|virtual account|va)\b/u', $normalized) === 1;
        $hasCompletion = preg_match('/\b(?:berhasil|sukses|selesai|diterima|terkirim|approved|completed)\b/u', $normalized) === 1;
        $hasReceiptMarker = preg_match('/\b(?:bukti transfer|detail transaksi|nomor referensi|no\.? referensi|id transaksi|transaction id)\b/u', $normalized) === 1;
        $isProof = $amount > 0 && (($hasPaymentContext && $hasCompletion) || $hasReceiptMarker);
        if ($isProof) {
            return [
                'is_payment_proof' => true,
                'amount' => $amount,
                'transaction_at' => self::extractTransactionAt($rawText, $messageAt),
                'reference_number' => $referenceNumber,
                'raw_text' => mb_substr($rawText, 0, 500),
                'engine' => 'TESSERACT',
                'error' => null,
            ];
        }

        return [
            'is_payment_proof' => null,
            'amount' => 0.0,
            'transaction_at' => null,
            'reference_number' => $referenceNumber,
            'raw_text' => mb_substr($rawText, 0, 500),
            'engine' => 'TESSERACT',
            'error' => 'OCR lokal belum dapat memastikan bukti pembayaran; klasifikasi dilanjutkan ke AI.',
        ];
    }

    /** Caption parser OCR: JSON berpagar Markdown dibersihkan dan waktu di luar tujuh hari ditolak. */
    public static function parseModelResponse(string $rawText, string $messageAt): array
    {
        $jsonText = $rawText;
        if (preg_match('/\{[\s\S]*\}/', $rawText, $match)) $jsonText = $match[0];
        $decoded = json_decode($jsonText, true);
        $amount = is_array($decoded)
            ? WebhookInput::amount($decoded['amount'] ?? 0)
            : WebhookInput::amount($rawText);
        $proofValue = is_array($decoded) && array_key_exists('is_payment_proof', $decoded)
            ? $decoded['is_payment_proof']
            : null;
        $isPaymentProof = null;
        if (is_bool($proofValue)) {
            $isPaymentProof = $proofValue;
        } elseif (is_scalar($proofValue)) {
            $normalizedProof = strtolower(trim((string)$proofValue));
            if (in_array($normalizedProof, ['1', 'true', 'yes'], true)) $isPaymentProof = true;
            elseif (in_array($normalizedProof, ['0', 'false', 'no'], true)) $isPaymentProof = false;
        } elseif ($amount > 0) {
            $isPaymentProof = true;
        }
        $transactionAt = is_array($decoded)
            ? self::normalizeTransactionAt($decoded['transaction_at'] ?? null, $messageAt)
            : null;
        $referenceNumber = is_array($decoded)
            ? self::referenceNumber((string)($decoded['reference_number'] ?? ''))
            : self::referenceNumber($rawText);

        if ($isPaymentProof === false) {
            return [
                'is_payment_proof' => false,
                'amount' => 0.0,
                'transaction_at' => null,
                'reference_number' => $referenceNumber,
                'raw_text' => mb_substr($rawText, 0, 500),
                'engine' => 'AI',
                'error' => null,
            ];
        }

        return $isPaymentProof === true && $amount > 0
            ? [
                'is_payment_proof' => true,
                'amount' => $amount,
                'transaction_at' => $transactionAt,
                'reference_number' => $referenceNumber,
                'raw_text' => mb_substr($rawText, 0, 500),
                'engine' => 'AI',
                'error' => null,
            ]
            : [
                'is_payment_proof' => null,
                'amount' => 0.0,
                'transaction_at' => null,
                'reference_number' => $referenceNumber,
                'raw_text' => mb_substr($rawText, 0, 500),
                'engine' => 'AI',
                'error' => 'OCR tidak menemukan nominal transfer.',
            ];
    }

    /** Caption referensi: variasi label OCR dinormalisasi agar satu transaksi hanya membentuk satu bukti. */
    public static function referenceNumber(string $text): ?string
    {
        $candidate = '';
        if (preg_match(
            '/(?:no(?:mor)?\.?\s*(?:ref(?:erensi)?|reference)|id\s*transaksi|transaction\s*id)\s*[:#-]?\s*([A-Z0-9][A-Z0-9\/-]{4,40})/iu',
            $text,
            $match
        )) {
            $candidate = (string)$match[1];
        } elseif (preg_match('/^\s*([A-Z0-9][A-Z0-9\/-]{4,63})\s*$/iu', $text, $match)) {
            $candidate = (string)$match[1];
        } else {
            return null;
        }
        $normalized = preg_replace('/[^A-Z0-9]/', '', strtoupper($candidate)) ?? '';
        return strlen($normalized) >= 5 && strlen($normalized) <= 64 ? $normalized : null;
    }

    /** Caption OCR: kemiripan hanya untuk referensi panjang dengan satu aksara yang mudah tertukar. */
    public static function referenceMatchesWithOcrVariation(string $first, string $second): bool
    {
        if (strlen($first) < 12 || strlen($first) !== strlen($second) || levenshtein($first, $second) !== 1) return false;
        $characters = ['O' => '0', 'I' => '1', 'L' => '1', 'S' => '5', 'B' => '8', 'Z' => '2'];
        return strtr($first, $characters) === strtr($second, $characters);
    }

    /** Caption proses lokal: argumen array mencegah path gambar diterjemahkan sebagai perintah shell. */
    private function runTesseract(string $path): ?string
    {
        $binary = trim((string)PAYMENT_TESSERACT_BINARY);
        if ($binary === '' || !is_executable($binary) || !function_exists('proc_open')) return null;
        $command = [$binary, $path, 'stdout', '-l', (string)PAYMENT_TESSERACT_LANG, '--psm', '6'];
        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($command, $descriptorSpec, $pipes);
        if (!is_resource($process)) return null;
        fclose($pipes[0]);
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            error_log('[payment-proof-ocr] Tesseract gagal: ' . mb_substr(trim($stderr), 0, 240));
            return null;
        }
        return trim($stdout);
    }

    /** Caption waktu lokal: hanya pasangan tanggal dan jam pada teks bukti dipakai sebagai waktu transaksi. */
    private static function extractTransactionAt(string $text, string $messageAt): ?string
    {
        $patterns = [
            '/\b(\d{1,2}[\/-]\d{1,2}[\/-]\d{2,4})[^\d]{1,12}(\d{1,2}:\d{2}(?::\d{2})?)\b/u',
            '/\b(\d{1,2}\s+(?:jan(?:uari)?|feb(?:ruari)?|mar(?:et)?|apr(?:il)?|mei|jun(?:i)?|jul(?:i)?|agu(?:stus)?|sep(?:tember)?|okt(?:ober)?|nov(?:ember)?|des(?:ember)?),?\s+\d{4})[^\d]{1,12}(\d{1,2}:\d{2}(?::\d{2})?)\b/iu',
        ];
        foreach ($patterns as $pattern) {
            if (!preg_match($pattern, $text, $match)) continue;
            $candidate = self::normalizeDatePart($match[1]) . ' ' . $match[2];
            $normalized = self::normalizeTransactionAt($candidate, $messageAt);
            if ($normalized !== null) return $normalized;
        }
        return null;
    }

    /** Caption nama bulan: OCR berbahasa Indonesia dinormalisasi agar DateTime dapat membaca tanggalnya. */
    private static function englishMonth(string $value): string
    {
        return str_ireplace(
            ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember', 'Agu', 'Okt', 'Des'],
            ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'Aug', 'Oct', 'Dec'],
            $value
        );
    }

    /** Caption tanggal angka: format Indonesia DD/MM/YYYY diubah eksplisit agar tidak tertukar dengan format Amerika. */
    private static function normalizeDatePart(string $value): string
    {
        if (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{2}|\d{4})$/', trim($value), $match)) {
            $year = strlen($match[3]) === 2 ? 2000 + (int)$match[3] : (int)$match[3];
            return sprintf('%04d-%02d-%02d', $year, (int)$match[2], (int)$match[1]);
        }
        return self::englishMonth(str_replace(',', '', $value));
    }

    /** Caption waktu OCR: hanya waktu eksplisit yang dekat dengan waktu pesan boleh menjadi dasar pencocokan. */
    private static function normalizeTransactionAt(mixed $value, string $messageAt): ?string
    {
        if (!is_string($value) || trim($value) === '') return null;
        $timezone = new DateTimeZone('Asia/Jakarta');
        try {
            $transaction = new DateTimeImmutable(trim($value), $timezone);
            $message = new DateTimeImmutable($messageAt, $timezone);
        } catch (\Throwable) {
            return null;
        }
        if (abs($message->getTimestamp() - $transaction->getTimestamp()) > 7 * 86400) return null;
        return $transaction->setTimezone($timezone)->format('Y-m-d H:i:s');
    }
}
