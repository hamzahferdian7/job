<?php

require_once dirname(__DIR__) . '/app/Design/CustomerDesignApproval.php';

use App\Design\CustomerDesignApproval;

/** Caption unit: parser persetujuan diuji tanpa database dan tanpa mengirim WhatsApp nyata. */
function designApprovalAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

foreach (['SETUJU', 'SeTuJu!', 'oke SETUJU', 'setuju MAS', 'STJ', 'Oke stj', 'sTjU mas', 'STJ JO-20261117-001'] as $message) {
    designApprovalAssert(CustomerDesignApproval::parse($message)['matched'], "Pesan sah ditolak: {$message}");
}

foreach (['tidak setuju', 'kurang setuju', 'tak setuju', 'belum setuju', 'BLM STJ', 'TDK stju', 'gk STJ', 'krg stj', 'bkn stj', 'saya sudah setuju', 'setujunya', 'stjx', 'setuju untuk desain ini'] as $message) {
    designApprovalAssert(!CustomerDesignApproval::parse($message)['matched'], "Pesan berisiko diterima: {$message}");
}

$withReference = CustomerDesignApproval::parse('STJ JO-20261117-001');
designApprovalAssert($withReference['reference'] === 'jo-20261117-001', 'Nomor order harus diambil sebagai kata kedua.');
designApprovalAssert(
    CustomerDesignApproval::referenceMatches($withReference['reference'], 'JO-20261117-001'),
    'Nomor order dengan tanda hubung harus cocok utuh.'
);
designApprovalAssert(CustomerDesignApproval::parse('SETUJU STJ')['reference'] === null, 'Singkatan persetujuan tidak boleh dianggap nomor order.');
designApprovalAssert(
    !CustomerDesignApproval::referenceMatches('JO-20261117-002', 'JO-20261117-001'),
    'Nomor order berbeda tidak boleh disetujui.'
);

echo "design-approval: parser singkat, negasi, dan referensi Nota terkunci\n";
