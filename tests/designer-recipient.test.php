<?php

require_once dirname(__DIR__) . '/app/WhatsApp/DesignerRecipient.php';

/** Caption: assertion kecil membuat kegagalan kontrak tujuan WA mudah dibaca saat troubleshooting. */
function recipientAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$group = draftDesignerRecipient('group', '120363000000000@g.us');
recipientAssert($group['number'] === '120363000000000@g.us', 'Nomor grup harus berasal dari pengaturan.');
recipientAssert($group['requires_reference'] === true, 'Pengiriman grup tetap wajib membawa referensi.');

$joko = draftDesignerRecipient('joko', 'nomor-grup-tidak-dipakai');
recipientAssert($joko['name'] === 'Joko', 'Nama penerima langsung harus Joko.');
recipientAssert($joko['number'] === '6285236812882', 'Nomor Joko harus tetap 6285236812882.');
recipientAssert($joko['requires_reference'] === false, 'Pesan Joko tetap dapat dikirim saat referensi belum ada.');

$configured = draftDesignerRecipient('joko', 'nomor-grup-tidak-dipakai', '120363999999999@g.us');
recipientAssert($configured['number'] === '120363999999999@g.us', 'Tujuan Desainer BCM harus mengikuti config server.');
$emptyConfigured = draftDesignerRecipient('joko', 'nomor-grup-tidak-dipakai', '');
recipientAssert($emptyConfigured['number'] === '', 'Config kosong harus memicu validasi endpoint, bukan memakai nomor tersembunyi.');

try {
    draftDesignerRecipient('nomor-bebas', 'group');
    throw new RuntimeException('Mode tujuan bebas seharusnya ditolak.');
} catch (InvalidArgumentException $error) {
    recipientAssert(str_contains($error->getMessage(), 'tidak dikenal'), 'Pesan mode tidak valid harus jelas.');
}

echo "designer-recipient: tujuan Joko memakai config server dengan default aman\n";
