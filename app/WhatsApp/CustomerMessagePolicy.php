<?php
declare(strict_types=1);

const CUSTOMER_MESSAGE_HELMI_PHONE = '6281999017895';
const CUSTOMER_MESSAGE_KIND_NOTA = 'nota';
const CUSTOMER_MESSAGE_KIND_REVIEW = 'review';

/** Caption: nomor pelanggan diseragamkan agar aturan khusus tidak bergantung pada tanda baca. */
function customerMessageNormalizePhone(?string $value): string
{
    $phone = preg_replace('/\D/', '', (string)$value) ?: '';
    if (str_starts_with($phone, '0')) return '62' . substr($phone, 1);
    if (str_starts_with($phone, '8')) return '62' . $phone;
    return $phone;
}

/** Caption: identitas khusus Helmi dikunci ke nomor resmi agar pelanggan bernama sama tidak ikut terblokir. */
function customerMessageIsHelmi(array $job): bool
{
    return hash_equals(
        CUSTOMER_MESSAGE_HELMI_PHONE,
        customerMessageNormalizePhone($job['customer_phone'] ?? '')
    );
}

/** Caption: Helmi tetap menerima notifikasi operasional, tetapi tidak menerima Nota dan promo ulasan. */
function customerMessageAllowed(array $job, string $kind): bool
{
    if (!customerMessageIsHelmi($job)) return true;
    return !in_array($kind, [CUSTOMER_MESSAGE_KIND_NOTA, CUSTOMER_MESSAGE_KIND_REVIEW], true);
}

/**
 * Caption: antrean lama dikenali dari penanda baru maupun isi/context lama,
 * sehingga Nota atau promo Helmi yang tertunda tidak terkirim saat WA pulih.
 */
function customerMessagePendingBlocked(array $row, array $payload): bool
{
    $text = implode("\n", [
        (string)($row['context'] ?? ''),
        (string)($payload['message'] ?? ''),
        (string)($payload['caption'] ?? ''),
    ]);
    $targetPhone = customerMessageNormalizePhone($payload['number'] ?? '');
    $textDigits = preg_replace('/\D/', '', $text) ?: '';
    $relatesToHelmi = hash_equals(CUSTOMER_MESSAGE_HELMI_PHONE, $targetPhone)
        || str_contains($textDigits, CUSTOMER_MESSAGE_HELMI_PHONE);
    if (!$relatesToHelmi) return false;

    $kind = trim((string)($payload['_customer_message_kind'] ?? ''));
    if ($kind === '') {
        $lower = strtolower($text);
        if (str_contains($lower, 'nota')) {
            $kind = CUSTOMER_MESSAGE_KIND_NOTA;
        } elseif (
            str_contains($lower, 'bintang 5')
            || str_contains($lower, 'voucher diskon')
            || str_contains($lower, 'g.page/r/cqqzbh8y67a1ebm/review')
        ) {
            $kind = CUSTOMER_MESSAGE_KIND_REVIEW;
        }
    }

    return in_array($kind, [CUSTOMER_MESSAGE_KIND_NOTA, CUSTOMER_MESSAGE_KIND_REVIEW], true);
}
