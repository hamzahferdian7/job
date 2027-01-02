<?php
declare(strict_types=1);

const CUSTOMER_MESSAGE_HELMI_PHONE = '6281999017895';
// Caption: nota lama tanpa penanda manual tetap mengikuti pembatasan otomatis saat dicoba ulang.
const CUSTOMER_MESSAGE_KIND_NOTA = 'nota';
const CUSTOMER_MESSAGE_KIND_NOTA_MANUAL = 'nota_manual';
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

/** Caption: pengecualian promo disimpan per nomor di pengaturan privat Job. */
function customerMessageAllowed(array $job, string $kind, ?PDO $pdo = null): bool
{
    if (customerMessageIsHelmi($job)) {
        return !in_array($kind, [CUSTOMER_MESSAGE_KIND_NOTA, CUSTOMER_MESSAGE_KIND_REVIEW], true);
    }
    if ($kind !== CUSTOMER_MESSAGE_KIND_REVIEW || $pdo === null) {
        return true;
    }
    $phone = customerMessageNormalizePhone($job['customer_phone'] ?? '');
    if ($phone === '') {
        return true;
    }
    $stmt = $pdo->prepare("SELECT 1 FROM Settings WHERE `key` = ? AND value = 'disabled' LIMIT 1");
    $stmt->execute(['customer_review_' . $phone]);
    return !$stmt->fetchColumn();
}

/** Caption: retry memeriksa penanda promo baru dan isi chat lama sebelum menyentuh gateway WA. */
function customerMessagePendingBlocked(array $row, array $payload, ?PDO $pdo = null): bool
{
    $text = implode("\n", [
        (string)($row['context'] ?? ''),
        (string)($payload['message'] ?? ''),
        (string)($payload['caption'] ?? ''),
    ]);
    $targetPhone = customerMessageNormalizePhone($payload['number'] ?? '');
    $textDigits = preg_replace('/\D/', '', $text) ?: '';
    if (str_contains($textDigits, CUSTOMER_MESSAGE_HELMI_PHONE)) {
        $targetPhone = CUSTOMER_MESSAGE_HELMI_PHONE;
    }

    $kind = trim((string)($payload['_customer_message_kind'] ?? ''));
    if ($kind === '') {
        $lower = strtolower($text);
        if (
            str_contains($lower, 'pesan ulasan')
            || str_contains($lower, 'bintang 5')
            || str_contains($lower, 'voucher diskon')
            || str_contains($lower, 'g.page/r/cqqzbh8y67a1ebm/review')
        ) {
            $kind = CUSTOMER_MESSAGE_KIND_REVIEW;
        } elseif (str_contains($lower, 'nota')) {
            $kind = CUSTOMER_MESSAGE_KIND_NOTA;
        }
    }

    return !customerMessageAllowed(['customer_phone' => $targetPhone], $kind, $pdo);
}
