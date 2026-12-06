<?php
declare(strict_types=1);

use App\WhatsApp\QuoteIntakeMessage as Message;
use App\WhatsApp\QuoteIntakeStore as Intake;

require_once dirname(__DIR__) . '/app/WhatsApp/QuoteIntakeMessage.php';
require_once dirname(__DIR__) . '/app/WhatsApp/QuoteIntakeStore.php';

function checkIntake(bool $success, string $message): void
{
    if (!$success) throw new RuntimeException($message);
}

/** Caption: contoh sintetis meniru dua bentuk pemicu dari chat tanpa membawa nama/nomor sungguhan. */
$opening = 'Baik, Kak. Tim kami akan cek rincian ini untuk penawaran';
$first = $opening . ".\nRincian: grill 50 x 70 cm, 2 lembar, tebal 1,2mm bahan galvanis (hitam habis), motif seperti foto. Estimasi sekitar Rp262rb/pcs, total 2 pcs sekitar Rp525rb.";
$repeat = $opening . " dan dibuatkan nota resminya.\nRincian: grill 50 × 70 cm x 2 pcs, tebal 1,2mm galvanis, motif seperti foto. Estimasi sekitar Rp525rb.";
$event = static fn (int $id, string $body, string $direction = 'out'): array => [
    'id' => $id, 'session_id' => 'main', 'direction' => $direction, 'is_group' => 0,
    'timestamp' => '2026-12-03 10:42:00', 'message_id' => 'true_199000000000002@lid_fixture' . $id,
    'to_number' => '199000000000002@lid', 'from_number' => '199000000000002@lid', 'body' => $body,
];

checkIntake(Message::isSignal($event(1, $first)) && Message::isSignal($event(2, $repeat)), 'Dua variasi pemicu harus terbaca.');
checkIntake(!Message::isSignal($event(3, $first, 'in')), 'Kutipan pelanggan tidak memicu intake.');
checkIntake(!Message::isSignal($event(3, 'Instruksi: ' . $first)), 'Salinan instruksi di chat admin tidak memicu intake.');
checkIntake(!Message::isSignal(array_replace($event(3, $first), ['is_group'=>1])), 'Percakapan grup tidak memicu intake.');
$identity = Message::identity($event(1, $first));
checkIntake($identity['key'] === '199000000000002@lid' && $identity['phone'] === '', 'LID tidak boleh dijadikan nomor.');
$summary = Message::summary($first);
$item = $summary['items'][0] ?? [];
checkIntake(($item['length'] ?? null) === 50.0 && ($item['height'] ?? null) === 70.0, 'Ukuran 50 × 70 cm harus dipertahankan.');
checkIntake(($item['thickness'] ?? null) === 1.2 && $item['material'] === 'Galvanis' && $item['quantity'] === 2, 'Spesifikasi percakapan salah.');
checkIntake($summary['uses_photo'] && str_contains($summary['estimate'], 'Rp525rb'), 'Indikator foto dan estimasi harus masuk review.');
checkIntake(Message::revisionQuantity('Revisi, jumlahnya jadi 3 pcs') === 3, 'Revisi pelanggan harus terdeteksi.');
checkIntake(Message::revisionQuantity('Jumlahnya jadi 3') === 3, 'Jumlah eksplisit boleh tidak menyebut pcs.');
checkIntake(Message::revisionQuantity('Kalau 3 pcs berapa?') === null && Message::revisionQuantity('Makasih, Kak') === null, 'Pertanyaan dan ucapan biasa tidak mengubah jumlah.');
checkIntake(Message::delivery('Ambil') === 'PICKUP', 'Pilihan pengambilan harus dikenali.');
checkIntake(Message::summary($opening . ".\nGrill 50 x 70, 2 lembar")['items'] === [], 'Ukuran tanpa satuan tidak boleh ditebak.');

// Caption: kepemilikan bahan memerlukan pernyataan pasti, termasuk saat pelanggan mengoreksinya.
foreach ([
    'Bahannya dari saya sendiri, Kak.' => 'pelanggan',
    'Saya bawa sendiri platnya, berapa ongkos potong?' => 'pelanggan',
    'Bahannya bawa sendiri ya kak.' => 'pelanggan',
    'Tidak usah dicat, kami sediakan bahan sendiri ya.' => 'pelanggan',
    'Awalnya bahan dari saya. Jadinya pakai bahan dari bengkel aja.' => 'perusahaan',
    'Saya pakai bahan dari BCM.' => 'perusahaan',
    'Kalau bahan dari saya berapa?' => '',
    'Apakah bahannya dari saya' => '',
    'Bahan bukan dari saya.' => '',
    'Saya tidak bawa bahan sendiri.' => '',
    'Galvanis 1,2 mm aja, Kak.' => '',
    'Jasa potong saja.' => '',
    'Saya bawa foto motifnya.' => '',
] as $chat => $wanted) {
    checkIntake(Message::materialSource($chat) === $wanted, "Sumber bahan salah untuk chat uji: {$chat}");
}

if (!in_array('--mysql', $argv, true)) {
    echo "WA Intake: parser pemicu dan revisi lulus.\n";
    exit;
}

// Caption: tabel sementara menutupi nama tabel produksi hanya pada koneksi pengujian ini.
require_once dirname(__DIR__) . '/db.php';
$pdo = getDB(false);
$store = new Intake($pdo);
$store->ensureSchema(true);
$summary['name'] = 'Kontak Uji';
checkIntake($store->apply($event(100, $first), $identity, $summary), 'Pesan pertama harus membuat intake.');
$start = $store->recent()[0];
$id = $start['id'];
checkIntake($start['revision'] === 1 && $start['quantity'] === 2 && $store->count() === 1, 'Intake awal salah.');
checkIntake(!$store->apply($event(100, $first), $identity, $summary), 'Replay ID pesan harus idempoten.');
checkIntake(!$store->apply($event(101, $first), $identity, $summary), 'Ringkasan identik tidak menaikkan revisi.');
$store->apply($event(102, $repeat), $identity, Message::summary($repeat));
checkIntake($store->count() === 1 && $store->recent()[0]['id'] === $id, 'Variasi pemicu tidak boleh membuat duplikat.');
$beforeRevision = (int)$store->detail($id)['revision'];
$customer = 'Revisi, jumlahnya jadi 3 pcs';
$store->apply($event(103, $customer, 'in'), $identity, null, ['quantity' => Message::revisionQuantity($customer)]);
$updated = $store->detail($id);
checkIntake((int)$updated['revision'] === $beforeRevision + 1 && $updated['items'][0]['quantity'] === 3 && !empty($updated['estimate_stale']),
    'Revisi harus mengubah jumlah pada ID lama dan menandai estimasi.');
$store->apply($event(104, $repeat), $identity, Message::summary($repeat));
checkIntake($store->count() === 1 && $store->detail($id)['items'][0]['quantity'] === 3, 'Ringkasan AI lama tidak boleh menimpa jumlah pelanggan.');

$materialRevision = (int)$store->detail($id)['revision'];
$customerMaterial = 'Bahannya dari saya sendiri.';
checkIntake($store->apply($event(105, $customerMaterial, 'in'), $identity, null, ['bahan_dari' => Message::materialSource($customerMaterial)]), 'Sumber bahan dari chat harus memperbarui intake.');
$store->apply($event(106, $repeat), $identity, Message::summary($repeat));
checkIntake($store->count() === 1 && $store->detail($id)['bahan_dari'] === 'pelanggan' && (int)$store->detail($id)['revision'] === $materialRevision + 1,
    'Balasan AI ulang harus mempertahankan pilihan bahan dan revisi yang sama.');
$companyMaterial = 'Jadinya bahan dari BCM.';
$store->apply($event(107, $companyMaterial, 'in'), $identity, null, ['bahan_dari' => Message::materialSource($companyMaterial)]);
checkIntake($store->detail($id)['bahan_dari'] === 'perusahaan', 'Perubahan eksplisit kembali ke bahan BCM harus tersimpan.');

$pdo->beginTransaction();
$locked = $store->lockForQuote($id);
checkIntake((int)$locked['revision'] !== $beforeRevision, 'Editor yang dibuka sebelum revisi harus ditolak.');
$store->convert($id, 654321, 'Sales Uji');
$pdo->commit();
$pdo->beginTransaction();
$saved = $store->lockForQuote($id);
$pdo->commit();
checkIntake($saved['state'] === 'CONVERTED' && (int)$saved['converted_sq_id'] === 654321, 'Percobaan menyimpan ulang harus menemukan SQ yang sama.');
checkIntake(!$store->apply($event(108, $repeat), $identity, Message::summary($repeat)) && $store->count() === 0, 'Intake yang dikonversi tidak boleh muncul lagi karena balasan lama.');
$fresh = Message::summary($first) + ['new_work' => 109];
checkIntake($store->apply($event(110, $first), $identity, $fresh) && $store->count() === 1 && $store->recent()[0]['id'] !== $id,
    'Pelanggan yang jelas meminta pekerjaan baru harus bisa masuk lagi.');
checkIntake(!isset($store->detail($store->recent()[0]['id'])['bahan_dari']), 'Pesanan baru harus punya sumber bahan sendiri.');
echo "WA Intake: MariaDB lulus untuk pemicu ganda, revisi jumlah dan sumber bahan, serta konversi idempoten.\n";
