<?php

require_once dirname(__DIR__) . '/app/WhatsApp/DraftSizeAccess.php';

/** Caption: assertion ringan memeriksa alfabet dan panjang capability tanpa menyentuh database produksi. */
function assertDraftSizeAccess(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

foreach (['BCD', 'B07', '999', '7K9'] as $validCode) {
    assertDraftSizeAccess(draftSizeAccessNormalizeCode($validCode) === $validCode, "{$validCode} harus valid.");
}
foreach (['A39', 'E10', 'bcD', 'BC', 'BCDF', 'B/C', 'B#K', 'T%&', 'Q@W'] as $invalidCode) {
    assertDraftSizeAccess(draftSizeAccessNormalizeCode($invalidCode) === '', "{$invalidCode} harus ditolak.");
}

for ($index = 0; $index < 250; $index++) {
    $code = draftSizeAccessGenerateCode();
    assertDraftSizeAccess(strlen($code) === 3, 'Kode acak harus tepat tiga karakter.');
    assertDraftSizeAccess(draftSizeAccessNormalizeCode($code) === $code, 'Kode acak harus memakai alfabet yang disetujui.');
}

echo "OK: capability download ukuran memakai tiga karakter acak yang valid.\n";
