<?php

require_once dirname(__DIR__) . '/app/Design/CustomerDesignApproval.php';
require_once dirname(__DIR__) . '/app/Design/ProductionDeliveryService.php';

use App\Design\CustomerDesignApproval;
use App\Design\ProductionDeliveryService;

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

// Transport palsu memeriksa isi pesan terpisah dan ketergantungan antreannya.
$pdo = new class extends PDO {
    public function __construct() {}
};
$sent = [];
$service = new ProductionDeliveryService($pdo, ['base_url' => 'https://job.example/'],
    static function ($url, $key, $endpoint, $payload, $context, $session) use (&$sent): array {
        $sent[] = [$endpoint, $payload, $session];
        return ['ok' => true];
    });
$tracking = new ReflectionMethod($service, 'sendApprovalTracking');
$submission = ['order_number' => 'JO-UJI', 'public_key' => 'uji+1'];
$message = 'Pantau Progres Pesanan anda di link ini https://job.example/tracking.php?key=uji%2B1';
$tracking->invoke($service, '', '', 'sales', '12025550100', '', $submission, ['ok' => true], null, null);
$tracking->invoke($service, '', '', 'main', '12025550101', "Titipkan ke sales\n\n", $submission,
    ['buffered' => true, 'pending_id' => 17], null, null);
designApprovalAssert($sent === [
    ['/send-message', ['number' => '12025550100', 'message' => $message, '_strict_session' => true], 'sales'],
    ['/send-message', ['number' => '12025550101', 'message' => "Titipkan ke sales\n\n" . $message,
        '_strict_session' => true, '_after_wa_pending_id' => 17], 'main'],
], 'Pesan tracking harus terpisah, memakai rute balasan, dan mengantre setelah balasan cutting.');

echo "design-approval: parser, referensi Nota, dan pesan tracking terpisah lulus\n";
