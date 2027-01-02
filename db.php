<?php
/**
 * Shared database configuration untuk Dashboard BCM
 * Semua PHP file di /home/barokah/job/ require_once file ini.
 */

$JOB_LOCAL_CONFIG = [];
if (is_file(__DIR__ . '/config.local.php')) {
    $JOB_LOCAL_CONFIG = require __DIR__ . '/config.local.php';
    if (!is_array($JOB_LOCAL_CONFIG)) $JOB_LOCAL_CONFIG = [];
}
$jobCfg = static function (string $key, string $default = '') use ($JOB_LOCAL_CONFIG): string {
    $env = getenv($key);
    if ($env !== false && $env !== '') return $env;
    return (string)($JOB_LOCAL_CONFIG[$key] ?? $default);
};

define('DB_HOST',       $jobCfg('DB_HOST', 'localhost'));
define('DB_USER',       $jobCfg('DB_USER', 'root'));
define('DB_PASS',       $jobCfg('DB_PASS', ''));
define('DB_NAME',       $jobCfg('DB_NAME', 'Dashboard_BCM'));
define('JWT_SECRET',    $jobCfg('JWT_SECRET', 'change-me'));
define('SETTINGS_FILE',    __DIR__ . '/wa-config.json');
define('MSG_TEMPLATES_FILE', __DIR__ . '/msg-templates.json');
define('JOB_ROOT',      __DIR__);
define('FIBER_BASE',    '/home/barokah/fiber');
define('SHOP_DB_NAME',  $jobCfg('SHOP_DB_NAME', 'shop'));
define('CASHFLOW_JOB_SYNC_ENABLED', getenv('CASHFLOW_JOB_SYNC_ENABLED') !== 'false');
define('CASHFLOW_JOB_SYNC_URL', getenv('CASHFLOW_JOB_SYNC_URL') ?: 'http://127.0.0.1:3007/api/integrations.php?action=job-payment');
define('CASHFLOW_JOB_SYNC_KEY', getenv('CASHFLOW_INTEGRATION_API_KEY') ?: (getenv('CF_INTEGRATION_API_KEY') ?: $jobCfg('CASHFLOW_JOB_SYNC_KEY', '')));
define('CASHFLOW_JOB_SYNC_START_AT', getenv('CASHFLOW_JOB_SYNC_START_AT') ?: '2026-06-18 00:00:00');
// Caption konsumsi: URL internal Kerjo dapat dipindah tanpa membocorkan API key ke browser.
define('KERJO_CONSUMPTION_URL', $jobCfg('KERJO_CONSUMPTION_URL', 'http://127.0.0.1:3009/api/integrations/job/consumption'));
// Caption: token mesin dipisah dari JWT user dan wajib berasal dari environment/config lokal.
define('MATERIAL_REMNANT_WEBHOOK_TOKEN', $jobCfg('MATERIAL_REMNANT_WEBHOOK_TOKEN', ''));
// Caption keamanan: webhook WA memakai token mesin terpisah; token BRImo dikelola per perangkat di database.
define('WHATSAPP_PAYMENT_WEBHOOK_TOKEN', $jobCfg('WHATSAPP_PAYMENT_WEBHOOK_TOKEN', ''));
// Caption rekonsiliasi: jendela waktu dan host media dapat diubah tanpa mengedit source.
define('PAYMENT_MATCH_WINDOW_MINUTES', max(1, min(180, (int)$jobCfg('PAYMENT_MATCH_WINDOW_MINUTES', '30'))));
define('PAYMENT_PROOF_MEDIA_HOSTS', $jobCfg('PAYMENT_PROOF_MEDIA_HOSTS', ''));
define('PAYMENT_OCR_MODEL', $jobCfg('PAYMENT_OCR_MODEL', 'openai/gpt-4o-mini'));
// Caption OCR lokal: Tesseract menghemat token, sedangkan model vision hanya menangani hasil yang meragukan.
define('PAYMENT_TESSERACT_BINARY', $jobCfg('PAYMENT_TESSERACT_BINARY', '/usr/bin/tesseract'));
define('PAYMENT_TESSERACT_LANG', $jobCfg('PAYMENT_TESSERACT_LANG', 'ind+eng'));
// Caption biaya AI: model kecil hanya menjadi fallback saat parser lokal BRImo tidak yakin.
define('BRIMO_PARSER_MODEL', $jobCfg('BRIMO_PARSER_MODEL', 'openai/gpt-4o-mini'));
define('PAYMENT_RECONCILIATION_AUTO_CONVERT_QUOTES', !in_array(
    strtolower(trim((string)$jobCfg('PAYMENT_RECONCILIATION_AUTO_CONVERT_QUOTES', 'true'))),
    ['0', 'false', 'off', 'no'],
    true
));

date_default_timezone_set('Asia/Jakarta');

// Caption: helper jadwal dipusatkan agar kiriman langsung dan antrean WA memakai aturan yang sama.
require_once __DIR__ . '/app/WhatsApp/ReadyPickupSchedule.php';
require_once __DIR__ . '/app/WhatsApp/DeliverySchedule.php';
require_once __DIR__ . '/app/WhatsApp/JobStageUndo.php';
require_once __DIR__ . '/app/WhatsApp/QcProductionDelivery.php';
// Caption: pengecualian pesan pelanggan dipusatkan agar kiriman langsung dan antrean memakai aturan sama.
require_once __DIR__ . '/app/WhatsApp/CustomerMessagePolicy.php';
require_once __DIR__ . '/app/Order/MitraTempo.php';
// Caption: layanan voucher ulasan dipusatkan agar pesan, aturan akun, dan nominal selalu sama.
require_once __DIR__ . '/app/ReviewVoucher/ReviewVoucherService.php';
// Caption: nominal pelunasan edit Nota memakai satu rumus yang dapat diuji terpisah.
require_once __DIR__ . '/app/Order/PaymentSettlement.php';
// Caption: outbox memisahkan sinkronisasi integrasi dari worker PHP web.
require_once __DIR__ . '/app/Integration/JobIntegrationOutbox.php';
// Caption: penyimpanan idempotensi melindungi mutasi Nota dari retry/klik ganda.
require_once __DIR__ . '/app/Http/MutationIdempotencyStore.php';
// Caption pemisahan: kanal WA hanya membaca motif asli, bukan foto kerja +Mal.
require_once __DIR__ . '/app/Order/QuotationMalReference.php';

/**
 * Caption performa: endpoint baca berfrekuensi tinggi boleh melewati pemeriksaan
 * migrasi; endpoint bisnis tetap memastikan skema secara default.
 */
function getDB(bool $ensureSchema = true): PDO {
    static $pdo = null;
    static $schemaReady = false;
    if ($pdo === null) {
        $pdo = new PDO(
            "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
    if ($ensureSchema && !$schemaReady) {
        ensurePaymentMethodSchema($pdo);
        ensureStairDetailsSchema($pdo);
        ensureDeliverySchema($pdo);
        ensureReviewVoucherSchema($pdo);
        jobIntegrationOutbox($pdo)->ensureSchema();
        $schemaReady = true;
    }
    return $pdo;
}

/** Caption helper: satu instance outbox dipakai sepanjang request PHP yang sama. */
function jobIntegrationOutbox(PDO $pdo): \App\Integration\JobIntegrationOutbox {
    static $instances = [];
    $key = spl_object_id($pdo);
    if (!isset($instances[$key])) {
        $instances[$key] = new \App\Integration\JobIntegrationOutbox($pdo);
    }
    return $instances[$key];
}

/**
 * Caption enqueue: endpoint web hanya menulis pekerjaan lokal; worker terpisah
 * menjalankan kontrak Mitra/Cashflow yang sudah ada.
 */
function enqueueJobIntegrationSync(
    PDO $pdo,
    int $jobId,
    bool $mitra = true,
    bool $cashflow = true,
    bool $replaceCashflowAttachment = false
): void {
    $outbox = jobIntegrationOutbox($pdo);
    if ($mitra) {
        $outbox->enqueue($jobId, 'mitra');
        // Caption: serah terima tempo masuk ke Mitra tanpa menunggu worker kas.
        require_once __DIR__ . '/app/Order/TempoWebhook.php';
        TempoWebhook::schedule($pdo, $jobId);
    }
    if ($cashflow) $outbox->enqueue($jobId, 'cashflow', $replaceCashflowAttachment);
}

/** Caption hapus Cashflow: ID pembayaran tetap disimpan walau baris lokal sudah dihapus. */
function enqueueCashflowPaymentDelete(PDO $pdo, int $paymentId): void {
    jobIntegrationOutbox($pdo)->enqueue($paymentId, 'cashflow_delete');
}

/** Caption idempotensi: header kosong mempertahankan kompatibilitas klien lama. */
function beginMutationIdempotency(PDO $pdo, string $scope, string $requestBody): array {
    $key = trim((string)($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
    return idempotencyStore($pdo)->begin($scope, $key, $requestBody);
}

/** Caption replay: retry menerima respons sukses lama tanpa menjalankan mutasi ulang. */
function replayMutationIdempotency(array $claim): bool {
    if (empty($claim['completed'])) return false;
    http_response_code((int)($claim['http_status'] ?? 200));
    echo (string)($claim['response_body'] ?? '{}');
    return true;
}

/** Caption sibuk: request kedua mendapat jawaban cepat dan tidak memenuhi antrean PHP. */
function rejectProcessingMutationIdempotency(array $claim): bool {
    if (empty($claim['processing'])) return false;
    http_response_code(409);
    echo json_encode(['error' => 'Permintaan yang sama masih diproses. Tunggu hasil pertama.']);
    return true;
}

/** Caption selesai: respons disimpan untuk replay idempotensi selama 24 jam. */
function completeMutationIdempotency(PDO $pdo, array $claim, array $payload, int $httpStatus = 200): string {
    $json = json_encode($payload);
    if ($json === false) throw new RuntimeException('Respons idempotensi tidak dapat di-encode');
    idempotencyStore($pdo)->complete($claim, $httpStatus, $json);
    return $json;
}

/** Caption gagal: claim dilepas supaya retry setelah error tetap dimungkinkan. */
function releaseMutationIdempotency(PDO $pdo, array $claim): void {
    idempotencyStore($pdo)->release($claim);
}

/** Caption helper: instance idempotensi dibagi agar pemeriksaan skema tidak berulang dalam satu request. */
function idempotencyStore(PDO $pdo): \App\Http\MutationIdempotencyStore {
    static $stores = [];
    $key = spl_object_id($pdo);
    if (!isset($stores[$key])) {
        $stores[$key] = new \App\Http\MutationIdempotencyStore($pdo);
    }
    return $stores[$key];
}

/**
 * Caption: kontrak pengantaran ditambahkan secara kompatibel; nota lama tetap
 * PICKUP dan status baru hanya dipakai saat armada benar-benar berangkat.
 */
function ensureDeliverySchema(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) return;

    $jobSchema = $pdo->query('SHOW COLUMNS FROM JobDetails')->fetchAll(PDO::FETCH_ASSOC);
    $jobExisting = array_column($jobSchema, null, 'Field');
    $statusColumn = $jobExisting['status'] ?? null;
    if ($statusColumn && !str_contains((string)$statusColumn['Type'], "'DALAM_PENGANTARAN'")) {
        $pdo->exec("ALTER TABLE JobDetails MODIFY status ENUM('DP_MASUK','PROSES_DESAIN','REVIEW_DESAIN','SVG_TO_DXF','ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI','DELETE') NOT NULL DEFAULT 'DP_MASUK'");
    }

    $jobColumns = [
        'delivery_method' => "ENUM('PICKUP','DELIVERY') NOT NULL DEFAULT 'PICKUP'",
        'delivery_address' => 'TEXT NULL',
        'delivery_lat' => 'DECIMAL(10,7) NULL',
        'delivery_lng' => 'DECIMAL(10,7) NULL',
        'delivery_maps_url' => 'VARCHAR(1000) NULL',
        'delivery_scheduled_date' => 'DATE NULL',
        'delivery_load_checklist' => 'LONGTEXT NULL',
        'delivery_driver_id' => 'INT NULL',
        'delivery_driver_name' => 'VARCHAR(255) NULL',
        'delivery_started_at' => 'DATETIME NULL',
        'delivery_arrived_at' => 'DATETIME NULL',
        'delivery_proof_photo' => 'VARCHAR(500) NULL',
        'delivery_last_lat' => 'DECIMAL(10,7) NULL',
        'delivery_last_lng' => 'DECIMAL(10,7) NULL',
        'delivery_last_accuracy_m' => 'DECIMAL(9,2) NULL',
        'delivery_last_seen_at' => 'DATETIME NULL',
        'delivery_tracking_active' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ];
    foreach ($jobColumns as $name => $definition) {
        if (!isset($jobExisting[$name])) $pdo->exec("ALTER TABLE JobDetails ADD COLUMN `{$name}` {$definition}");
    }
    // Caption: indeks menjaga daftar armada tetap ringan ketika jumlah nota bertambah.
    $jobIndexes = array_column($pdo->query('SHOW INDEX FROM JobDetails')->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
    if (!in_array('idx_job_delivery_queue', $jobIndexes, true)) {
        $pdo->exec('CREATE INDEX idx_job_delivery_queue ON JobDetails (delivery_method, status, delivery_scheduled_date)');
    }
    // Caption performa dashboard: filter status/rentang dan kalender memakai
    // indeks khusus agar lazy-load tetap cepat saat histori Nota terus bertambah.
    if (!in_array('idx_job_status_created', $jobIndexes, true)) {
        $pdo->exec('CREATE INDEX idx_job_status_created ON JobDetails (status, createdAt)');
    }
    if (!in_array('idx_job_deadline_status', $jobIndexes, true)) {
        $pdo->exec('CREATE INDEX idx_job_deadline_status ON JobDetails (deadline, status)');
    }

    $sqColumns = [
        'delivery_method' => "ENUM('PICKUP','DELIVERY') NOT NULL DEFAULT 'PICKUP'",
        'delivery_address' => 'TEXT NULL',
        'delivery_lat' => 'DECIMAL(10,7) NULL',
        'delivery_lng' => 'DECIMAL(10,7) NULL',
        'delivery_maps_url' => 'VARCHAR(1000) NULL',
        'delivery_scheduled_date' => 'DATE NULL',
    ];
    $sqSchema = $pdo->query('SHOW COLUMNS FROM SalesQuotations')->fetchAll(PDO::FETCH_ASSOC);
    $sqExisting = array_column($sqSchema, null, 'Field');
    foreach ($sqColumns as $name => $definition) {
        if (!isset($sqExisting[$name])) $pdo->exec("ALTER TABLE SalesQuotations ADD COLUMN `{$name}` {$definition}");
    }
    // Caption performa SQ: satu indeks melayani hitungan dan daftar per status/rentang.
    $sqIndexes = array_column($pdo->query('SHOW INDEX FROM SalesQuotations')->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
    if (!in_array('idx_sq_status_created', $sqIndexes, true)) {
        $pdo->exec('CREATE INDEX idx_sq_status_created ON SalesQuotations (status, createdAt)');
    }
    $ensured = true;
}

function ensurePaymentMethodSchema(PDO $pdo): void {
    try {
        $col = $pdo->query("SHOW COLUMNS FROM Payments LIKE 'method'")->fetch(PDO::FETCH_ASSOC);
        $type = strtolower((string)($col['Type'] ?? ''));
        if ($col && (!str_contains($type, "'qris'") || !str_contains($type, "'tempo'"))) {
            $pdo->exec("ALTER TABLE Payments MODIFY method ENUM('transfer','tunai','qris','tempo') NOT NULL DEFAULT 'transfer'");
        }
    } catch (Throwable $e) {}
}

/**
 * Caption: instruksi tangga disimpan sebagai satu dokumen JSON, terpisah dari ukuran_items,
 * agar status checkbox dan sumber manual/otomatis dapat dipulihkan serta diaudit seperti QC.
 */
function ensureStairDetailsSchema(PDO $pdo): void {
    static $ensured = false;
    if ($ensured) return;
    foreach (['JobDetails', 'SalesQuotations'] as $table) {
        $column = $pdo->query("SHOW COLUMNS FROM `$table` LIKE 'stair_details'")->fetch(PDO::FETCH_ASSOC);
        if (!$column) $pdo->exec("ALTER TABLE `$table` ADD COLUMN `stair_details` JSON NULL AFTER `ukuran_items`");
    }
    $ensured = true;
}

/**
 * Default WA message templates.
 * Keys match what PHP files use; values may contain {placeholder} variables.
 */
function getMsgTemplateDefaults(): array {
    return [
        'draft_desainer' => [
            'label' => 'Desain ke Grup Desain',
            'vars'  => ['{nomor_order}','{nama_pelanggan}','{alamat}','{detail_ukuran}','{catatan}','{link_download_ukuran}','{nama_sales}'],
            'text'  => "📋 *DRAFT DESAIN BARU*\n━━━━━━━━━━━━━━━━━━━━\n🔖 *No. Order:* {nomor_order}\n{nama_pelanggan}-{alamat}\n\n*📐 Detail Ukuran:*\n{detail_ukuran}\n\n📝 *Catatan:*\n{catatan}\n\nDownload ukuran {link_download_ukuran}\n\n━━━━━━━━━━━━━━━━━━━━\n_Sales: {nama_sales}_",
        ],
        'instruksi_produksi' => [
            'label' => 'Instruksi ke Grup Produksi',
            'vars'  => ['{nomor_order}','{nama_pelanggan}','{alamat}','{material}','{status_bahan}','{deadline}','{detail_ukuran}','{peringatan}','{catatan}','{nama_sales}','{svg_info}'],
            'text'  => "🏭 *INSTRUKSI PRODUKSI — {nomor_order}*\n━━━━━━━━━━━━━━━━━━━━\n👤 *Pelanggan:* {nama_pelanggan} - {alamat}\n🔧 *Material:* {material}\n📦 *Bahan:* {status_bahan}\n📅 *Deadline:* {deadline}\n{peringatan}\n*📐 Detail Ukuran:*\n{detail_ukuran}\n\n📝 *Catatan:* {catatan}\n\n━━━━━━━━━━━━━━━━━━━━\n{svg_info}",
        ],
        'preview_pelanggan' => [
            'label' => 'Preview Desain ke Pelanggan',
            'vars'  => ['{nama_pelanggan}','{nomor_order}','{material}','{deadline}'],
            'text'  => "Halo *{nama_pelanggan}*, berikut preview desain Anda:\n\n🧾 *No. Order:* {nomor_order}\n🔧 *Material:* {material}\n📅 *Deadline:* {deadline}\n\nMohon dicek kembali ukuran, jumlah & motif. Balas pesan ini jika ada revisi atau ketik *SETUJU* jika sudah sesuai. 😊",
        ],
        'qc_selesai' => [
            'label' => 'Notif QC Selesai ke Grup Produksi',
            'vars'  => ['{nomor_order}','{nama_pelanggan}','{material}','{deadline}'],
            'text'  => "✅ *QC SELESAI — {nomor_order}*\n👤 *{nama_pelanggan}*\n🔧 {material}\n📅 Deadline: {deadline}\n\n📦 _Barang siap untuk dijemput._",
        ],
        'tanya_tagihan_besar' => [
            'label' => 'Tanya Tagihan Besar (>Rp 50rb) ke Grup Produksi',
            'vars'  => ['{nama_sales}','{nama_pelanggan}','{nomor_order}','{sisa_tagihan}'],
            'text'  => "*pertanyaan dari tim finishing kpd {nama_sales}.*\nplat atas nama {nama_pelanggan} dg nomor order {nomor_order} tercantum kekurangan pembayaran senilai {sisa_tagihan}. apakah sudah lunas? tolong segera konfirmasi",
        ],
        'tanya_tagihan_kecil' => [
            'label' => 'Tanya Tagihan Kecil (≤Rp 50rb) ke Grup Produksi',
            'vars'  => ['{nama_sales}','{nama_pelanggan}','{sisa_tagihan}'],
            'text'  => "*pertanyaan dari tim finishing kpd {nama_sales}.*\nplat atas nama {nama_pelanggan} tercantum kekurangan pembayaran senilai {sisa_tagihan}. apakah mau dijadikan diskon (dianggap lunas)?",
        ],
        'pelunasan_otomatis' => [
            'label' => 'Notif Pelunasan Otomatis ke Grup Produksi',
            'vars'  => ['{nama_pelanggan}','{nomor_order}','{sisa_tagihan}','{nama_sales}'],
            'text'  => "✅ *PELUNASAN TERDETEKSI OTOMATIS*\nPesanan atas nama *{nama_pelanggan}*\nNomor order: {nomor_order}\nSisa tagihan *{sisa_tagihan}* terdeteksi telah lunas via bukti TF.\n_(Dideteksi dari WA sales {nama_sales})_",
        ],
        'konfirmasi_jemput' => [
            'label' => 'Notif Pesanan Dijemput ke Grup Produksi',
            'vars'  => ['{nama_pelanggan}','{nomor_order}'],
            'text'  => "{nama_pelanggan} {nomor_order} sudah dijemput. Pesanan selesai",
        ],
        'notif_selesai_pelanggan' => [
            'label' => 'Notif Pesanan Selesai ke Pelanggan',
            'vars'  => ['{nomor_order}','{jadwal_jemput}'],
            'text'  => "✅ *Pesanan Selesai*\n📦 No. Order: *{nomor_order}*\n🚚 {jadwal_jemput}",
        ],
        'ulasan_selesai_pelanggan' => [
            'label' => 'Terima Kasih & Ulasan Google',
            'vars'  => ['{nomor_order}','{link_ulasan}'],
            'text'  => "🙏✨ *Terima kasih atas orderannya* ✨🙏\n\n🎉 Kami senang garapan *{nomor_order}* telah selesai.\n\n⭐⭐⭐⭐⭐ mohon bantu berikan ulasan serta bintang 5 di Google Maps ini :\n📍 {link_ulasan}",
        ],
        'voucher_ulasan_pelanggan' => [
            'label' => 'Informasi Voucher Ulasan Google',
            'vars'  => ['{nilai_voucher}'],
            'text'  => "🎁✨ Dapatkan *voucher diskon {nilai_voucher}* untuk garapan berikutnya! 🎉\n\n📸 dg cara kirim *screenshot ulasan* ke WhatsApp ini ya. 🙏",
        ],
        'kirim_sq' => [
            'label' => 'Surat Penawaran ke Pelanggan',
            'vars'  => ['{nomor_sq}','{nama_pelanggan}','{total_penawaran}'],
            'text'  => "📋 *SURAT PENAWARAN HARGA*\nNo: *{nomor_sq}*\n\nKepada Yth,\n*{nama_pelanggan}*\n\nTotal Penawaran: *{total_penawaran}*\n\n_Terima kasih atas kepercayaan Anda. 🙏_",
        ],
        'bukti_tf_sq' => [
            'label' => 'Notif Bukti TF dari Penawaran',
            'vars'  => ['{nomor_sq}','{nama_pelanggan}','{nominal}','{total_penawaran}','{nama_sales}'],
            'text'  => "📸 *BUKTI TF TERDETEKSI*\n━━━━━━━━━━━━━━━━━━━━\n🧾 *No. SQ:* {nomor_sq}\n👤 *Pelanggan:* {nama_pelanggan}\n💰 *Nominal:* {nominal}\n📋 *Total Penawaran:* {total_penawaran}\n\n_Otomatis terdeteksi dari WA {nama_sales}_",
        ],
        'kirim_tracking' => [
            'label' => 'Tracking Order ke Pelanggan',
            'vars'  => ['{nama_pelanggan}','{nomor_order}','{material}','{link_tracking}','{pembayaran}'],
            'text'  => "Halo *{nama_pelanggan}* 😊\nUntuk memudahkan kakak dalam mengecek alur proses produksi pesanan, kami kirimkan link tracking order:\n\n📦 *{nomor_order}*\n🔧 Material: {material}\n\n{pembayaran}\n\n🔗 *Link Tracking:*\n{link_tracking}\n\nSilakan dicek ya kak. Semoga bisa membantu kakak memantau progres pesanannya 🙏\n\n_Barokah CNC Madura_",
        ],
    ];
}

/**
 * Ambil teks template berdasarkan key, substitusikan variables, dan kembalikan string siap pakai.
 * $vars = ['nama_pelanggan' => 'Budi', 'sisa_tagihan' => 'Rp 250.000', ...]
 */
function getMsgTemplate(string $key, array $vars = []): string {
    $text = getRawMsgTemplate($key);
    foreach ($vars as $placeholder => $value) {
        $text = str_replace('{' . $placeholder . '}', (string)$value, $text);
    }
    return $text;
}

/**
 * Ambil teks template mentah sebelum placeholder diganti.
 */
function getRawMsgTemplate(string $key): string {
    $defaults  = getMsgTemplateDefaults();
    $saved     = [];
    if (file_exists(MSG_TEMPLATES_FILE)) {
        $saved = json_decode(file_get_contents(MSG_TEMPLATES_FILE), true) ?: [];
    }
    return $saved[$key]['text'] ?? $defaults[$key]['text'] ?? '';
}

function getWaSessionOrder(?string $preferredSession = null): array {
    $sessions = [];
    if ($preferredSession) $sessions[] = $preferredSession;
    $sessions[] = 'main';
    $sessions[] = 'sales1';

    try {
        $pdo = getDB();
        $rows = $pdo->query("SELECT session_id FROM WASales WHERE session_id IS NOT NULL AND session_id != '' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $sid) {
            if ($sid) $sessions[] = $sid;
        }
    } catch (Exception $e) { /* fallback bawaan tetap jalan */ }

    return array_values(array_unique(array_filter($sessions)));
}

function normalizeWaSalesName(?string $name): string {
    $name = strtolower(trim((string)$name));
    return preg_replace('/[^a-z0-9]+/', '', $name);
}

/**
 * Caption: variasi nama M. Hamzah Ferdian N disatukan untuk pencarian rekening,
 * tetapi pemilihan sesi WA tetap membedakan WA Utama dari Sales 1.
 * Kunci ini mencegah perbedaan penulisan nama memutus relasi rekening pada SQ.
 */
function salesIdentityKey(?string $name): string {
    $normalized = normalizeWaSalesName($name);
    if (in_array($normalized, ['hamzah', 'ferdian', 'hamzahferdian', 'mhamzahferdian', 'mhamzahferdiann'], true)) {
        return 'hamzahferdian';
    }
    return $normalized;
}

/**
 * Caption: rekening dicari dari master WA Sales dengan identitas yang sudah disatukan,
 * sehingga dokumen lama dan baru tetap memperoleh rekening sales yang benar.
 */
function findSalesBankInfo(PDO $pdo, ?string $salesName): ?array {
    $target = salesIdentityKey($salesName);
    if ($target === '') return null;

    $rows = $pdo->query(
        "SELECT user_name, label, session_id, bank_name, bank_account, bank_holder
         FROM WASales
         ORDER BY id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $row) {
        $identities = [
            salesIdentityKey($row['user_name'] ?? ''),
            salesIdentityKey($row['label'] ?? ''),
            salesIdentityKey($row['session_id'] ?? ''),
        ];
        if (!in_array($target, array_filter($identities), true)) continue;

        $bank = [
            'bank_name' => trim((string)($row['bank_name'] ?? '')),
            'bank_account' => trim((string)($row['bank_account'] ?? '')),
            'bank_holder' => trim((string)($row['bank_holder'] ?? '')),
        ];
        if ($bank['bank_name'] !== '' || $bank['bank_account'] !== '' || $bank['bank_holder'] !== '') {
            return $bank;
        }
    }

    return null;
}

function findWaSessionForSales(PDO $pdo, ?string $salesName): ?string {
    $salesName = trim((string)$salesName);
    if ($salesName === '') return null;

    try {
        $target = normalizeWaSalesName($salesName);
        if (in_array($target, ['webshop', 'shop', 'onlinestore'], true)) {
            return 'main';
        }
        if (in_array($target, ['mhamzahferdian', 'mhamzahferdiann'], true)) {
            return 'main';
        }
        $stmt = $pdo->prepare(
            "SELECT session_id
             FROM WASales
             WHERE session_id IS NOT NULL AND session_id != ''
               AND (
                   user_name = ?
                   OR LOWER(user_name) = LOWER(?)
                   OR session_id = ?
                   OR LOWER(session_id) = LOWER(?)
                   OR label = ?
                   OR LOWER(label) = LOWER(?)
               )
             LIMIT 1"
        );
        $stmt->execute([$salesName, $salesName, $salesName, $salesName, $salesName, $salesName]);
        $session = $stmt->fetchColumn();
        if ($session) return $session;

        // Patokan WA Sales:
        // - Hamzah Ferdian/admin memakai WA Utama (main), bukan Ferdian/sales1.
        // - Ferdian saja baru memakai sales1.
        $uStmt = $pdo->prepare(
            "SELECT permissions
             FROM DashboardUsers
             WHERE name = ? OR username = ? OR LOWER(name) = LOWER(?) OR LOWER(username) = LOWER(?)
             LIMIT 1"
        );
        $uStmt->execute([$salesName, $salesName, $salesName, $salesName]);
        $permsRaw = (string)($uStmt->fetchColumn() ?: '');
        $perms = json_decode($permsRaw, true);
        if ((is_array($perms) && in_array('job_admin', $perms, true)) || stripos($permsRaw, 'job_admin') !== false) {
            return 'main';
        }

        if ($target === '') return null;

        $rows = $pdo->query(
            "SELECT session_id, user_name, label
             FROM WASales
             WHERE session_id IS NOT NULL AND session_id != ''
             ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $names = [
                normalizeWaSalesName($row['user_name'] ?? ''),
                normalizeWaSalesName($row['label'] ?? ''),
                normalizeWaSalesName($row['session_id'] ?? ''),
            ];
            if (in_array($target, array_filter($names), true)) {
                return $row['session_id'] ?: null;
            }
        }
    } catch (Exception $e) { /* fallback ke urutan default */ }

    return null;
}

/**
 * Hitung dan catat komisi saat nota lunas.
 * Alur: Job lunas → cari SQ asal (converted_jo_id) → cari asisten/pembuat SQ → cek config → insert komisi.
 * Dipanggil dari tandai-lunas.php dan wa-payment-check.php.
 */
function calculateCommission(PDO $pdo, int $jobId): void {
    // 1. Ambil data job
    $jobStmt = $pdo->prepare("SELECT id, order_number, customer_name, total_price, diskon FROM JobDetails WHERE id = ?");
    $jobStmt->execute([$jobId]);
    $job = $jobStmt->fetch();
    if (!$job) return;

    // 2. Cari SQ yang converted_jo_id = jobId (nota ini berasal dari SQ)
    $sqStmt = $pdo->prepare("SELECT id, sales_name, assistant_name FROM SalesQuotations WHERE converted_jo_id = ? AND status = 'DEAL' LIMIT 1");
    $sqStmt->execute([$jobId]);
    $sq = $sqStmt->fetch();
    $commissionOwner = trim((string)($sq['assistant_name'] ?? '')) ?: trim((string)($sq['sales_name'] ?? ''));
    if (!$sq || $commissionOwner === '') return;

    // 3. Cari DashboardUsers berdasarkan asisten SQ; fallback lama tetap sales_name.
    $userStmt = $pdo->prepare("SELECT id, name, username FROM DashboardUsers WHERE name = ? OR username = ? LIMIT 1");
    $userStmt->execute([$commissionOwner, $commissionOwner]);
    $user = $userStmt->fetch();
    if (!$user) return;

    // 4. Cek CommissionConfig untuk user tersebut (skip jika tidak ada)
    $cfgStmt = $pdo->prepare("SELECT type, value, max_amount FROM CommissionConfig WHERE user_id = ?");
    $cfgStmt->execute([$user['id']]);
    $cfg = $cfgStmt->fetch();
    if (!$cfg || (float)$cfg['value'] <= 0) return;

    // 5. Cek duplikat (jangan double insert)
    $dupStmt = $pdo->prepare("SELECT id FROM Commissions WHERE job_id = ? AND user_id = ? AND status != 'cancelled' LIMIT 1");
    $dupStmt->execute([$jobId, $user['id']]);
    if ($dupStmt->fetch()) return;

    // Caption keuangan: voucher ulasan adalah subsidi perusahaan sehingga tidak mengurangi dasar komisi sales.
    $companyVoucherSubsidy = (new ReviewVoucherService($pdo))->companySubsidyForJob($jobId);

    // 6. Hitung komisi; diskon biasa tetap mengurangi dasar komisi, subsidi voucher perusahaan ditambahkan kembali.
    $totalPrice = ReviewVoucherService::commissionBase(
        (float)$job['total_price'],
        (float)($job['diskon'] ?? 0),
        $companyVoucherSubsidy
    );
    if ($totalPrice <= 0) return;

    $commType  = $cfg['type'];
    $commValue = (float)$cfg['value'];
    $commAmount = $commType === 'percentage'
        ? round($totalPrice * $commValue / 100, 2)
        : $commValue;

    // 6b. Cap komisi jika ada batas maksimal
    $maxAmount = $cfg['max_amount'] !== null ? (float)$cfg['max_amount'] : 0;
    if ($maxAmount > 0 && $commAmount > $maxAmount) {
        $commAmount = $maxAmount;
    }

    // 7. Tentukan ISO week period
    $periodWeek = date('o') . '-W' . date('W'); // e.g. "2026-W09"

    // 8. Insert ke Commissions
    $insStmt = $pdo->prepare(
        "INSERT INTO Commissions (user_id, user_name, job_id, sq_id, order_number, customer_name,
         total_price, commission_type, commission_value, commission_amount, status, earned_at, period_week)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'earned', NOW(), ?)"
    );
    $insStmt->execute([
        $user['id'], $user['name'] ?? $user['username'],
        $jobId, $sq['id'],
        $job['order_number'], $job['customer_name'],
        $totalPrice, $commType, $commValue, $commAmount,
        $periodWeek,
    ]);
}

function paymentNetTotal(array $job): float {
    return max(0.0, (float)($job['total_price'] ?? 0) - (float)($job['diskon'] ?? 0));
}

function paymentFmtRp(float $amount): string {
    return 'Rp ' . number_format(round($amount), 0, ',', '.');
}

function paymentPhoneDigits(?string $phone): string {
    return preg_replace('/\D/', '', (string)$phone);
}

function paymentPaidSum(PDO $pdo, int $jobId): float {
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM Payments WHERE job_id = ?");
    $stmt->execute([$jobId]);
    return (float)$stmt->fetchColumn();
}

function recalcJobPayment(PDO $pdo, int $jobId, bool $forcePaid = false): array {
    $totalPaid = paymentPaidSum($pdo, $jobId);

    $jStmt = $pdo->prepare("SELECT id, total_price, diskon, is_paid, dp_amount, customer_phone, date_in FROM JobDetails WHERE id = ? LIMIT 1");
    $jStmt->execute([$jobId]);
    $job = $jStmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) return ['job_id' => $jobId, 'paid' => $totalPaid, 'grand' => 0, 'is_paid' => 0];

    // Caption: penyuntingan nota tidak boleh mengosongkan alokasi dari Mitra.
    if (MitraTempo::applies($job)) {
        return ['job_id' => $jobId, 'paid' => (float)$job['dp_amount'], 'grand' => paymentNetTotal($job), 'is_paid' => (int)$job['is_paid']];
    }
    $grand = paymentNetTotal($job);
    $isPaid = ($grand > 0 && $totalPaid >= $grand) ? 1 : 0;
    if ($forcePaid && $grand > 0 && $totalPaid > 0) $isPaid = 1;

    $pdo->prepare("UPDATE JobDetails SET dp_amount = ?, is_paid = ?, updatedAt = NOW() WHERE id = ?")
        ->execute([$totalPaid, $isPaid, $jobId]);

    if ($isPaid) {
        try { calculateCommission($pdo, $jobId); } catch (Exception $e) { /* non-fatal */ }
    }
    try { syncClientOmset($pdo, $jobId); } catch (Exception $e) { /* non-fatal */ }

    return ['job_id' => $jobId, 'paid' => $totalPaid, 'grand' => $grand, 'is_paid' => $isPaid];
}

function findPaymentAllocationTargets(PDO $pdo, array $sourceJob): array {
    $sourceId = (int)($sourceJob['id'] ?? 0);
    $phone = paymentPhoneDigits($sourceJob['customer_phone'] ?? '');
    $name = trim((string)($sourceJob['customer_name'] ?? ''));
    if (!$sourceId || ($phone === '' && $name === '')) return [];

    $stmt = $pdo->prepare(
        "SELECT j.id, j.order_number, j.customer_name, j.customer_phone, j.date_in, j.status, j.deadline,
                j.total_price, j.diskon, j.dp_amount, j.is_paid,
                COALESCE(p.paid_sum,0) AS paid_sum
         FROM JobDetails j
         LEFT JOIN (
             SELECT job_id, COALESCE(SUM(amount),0) AS paid_sum
             FROM Payments
             GROUP BY job_id
         ) p ON p.job_id = j.id
         WHERE j.status != 'DELETE'
           AND j.id != ?
           AND (
               (? != '' AND REGEXP_REPLACE(COALESCE(j.customer_phone,''), '[^0-9]', '') = ?)
               OR
               (? != '' AND LOWER(TRIM(j.customer_name)) = LOWER(TRIM(?)))
           )"
    );
    $stmt->execute([$sourceId, $phone, $phone, $name, $name]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $rank = [
        'DALAM_PENGANTARAN' => 1,
        'SIAP_JEMPUT' => 1,
        'QC' => 2,
        'FINISHING' => 3,
        'PROSES_CUTTING' => 4,
        'ANTRI_CUTTING' => 5,
        'SVG_TO_DXF' => 6,
        'REVIEW_DESAIN' => 7,
        'PROSES_DESAIN' => 8,
        'DP_MASUK' => 9,
        'SELESAI' => 10,
    ];

    $targets = [];
    foreach ($rows as $row) {
        if (MitraTempo::applies($row)) continue;
        if ((int)($row['is_paid'] ?? 0) === 1) continue;
        $paid = (float)($row['paid_sum'] ?? 0);
        if ($paid <= 0 && (float)($row['dp_amount'] ?? 0) > 0) $paid = (float)$row['dp_amount'];
        $grand = paymentNetTotal($row);
        $sisa = max(0.0, $grand - $paid);
        if ($grand <= 0 || $sisa <= 0) continue;
        $row['_paid_calc'] = $paid;
        $row['_grand_calc'] = $grand;
        $row['_sisa_calc'] = $sisa;
        $row['_rank'] = $rank[$row['status']] ?? 99;
        $targets[] = $row;
    }

    usort($targets, function($a, $b) {
        $rankCmp = ($a['_rank'] <=> $b['_rank']);
        if ($rankCmp !== 0) return $rankCmp;
        $dateA = $a['deadline'] ?: '9999-12-31';
        $dateB = $b['deadline'] ?: '9999-12-31';
        $dateCmp = strcmp($dateA, $dateB);
        return $dateCmp !== 0 ? $dateCmp : ((int)$a['id'] <=> (int)$b['id']);
    });

    return $targets;
}

function cashflowJobNormalizeName(?string $name): string {
    $name = strtolower(trim((string)$name));
    $name = preg_replace('/\s+/', ' ', $name);
    return $name ?: '';
}

function cashflowJobSalesEligible(?string $salesName): bool {
    return in_array(cashflowJobNormalizeName($salesName), [
        'hamzah ferdian',
        'ferdian',
        'admin',
        'administrator',
    ], true);
}

function cashflowJobPaymentInScope(?string $createdAt): bool {
    $createdTs = strtotime((string)$createdAt);
    $startTs = strtotime(CASHFLOW_JOB_SYNC_START_AT);
    if ($createdTs === false || $startTs === false) return true;
    return $createdTs >= $startTs;
}

function cashflowJobLabel(array $row): string {
    $customer = trim((string)($row['customer_name'] ?? ''));
    $address = trim((string)($row['customer_address'] ?? ''));
    $label = trim($customer . ($customer && $address ? ' - ' : '') . $address);
    return $label !== '' ? $label : 'Tanpa Nama';
}

function cashflowJobProofPath(?string $proofUrl): ?string {
    $raw = trim((string)$proofUrl);
    if ($raw === '') return null;
    $path = parse_url($raw, PHP_URL_PATH) ?: $raw;
    if ($path === '') return null;
    if (!str_starts_with($path, '/')) $path = '/' . ltrim($path, '/');

    $root = realpath(JOB_ROOT);
    $real = realpath(JOB_ROOT . $path);
    if (!$root || !$real || !is_file($real)) return null;
    if (!str_starts_with($real, $root . DIRECTORY_SEPARATOR)) return null;
    return $real;
}

function jobStampImageTimestamp(string $path, string $context = '', ?int $timestamp = null): bool {
    if (!is_file($path) || !function_exists('imagecreatetruecolor')) return false;

    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = (string)@finfo_file($finfo, $path);
            @finfo_close($finfo);
        }
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if ($mime === '') {
        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => '',
        };
    }

    $src = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($path),
        'image/png' => @imagecreatefrompng($path),
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
        default => false,
    };
    if (!$src) return false;

    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($path);
        $orientation = (int)($exif['Orientation'] ?? 0);
        $rotated = null;
        if ($orientation === 3) $rotated = @imagerotate($src, 180, 0);
        if ($orientation === 6) $rotated = @imagerotate($src, -90, 0);
        if ($orientation === 8) $rotated = @imagerotate($src, 90, 0);
        if ($rotated) {
            imagedestroy($src);
            $src = $rotated;
        }
    }

    imagealphablending($src, true);
    imagesavealpha($src, true);

    $w = imagesx($src);
    $h = imagesy($src);
    if ($w < 40 || $h < 40) {
        imagedestroy($src);
        return false;
    }

    $label = trim(($context !== '' ? $context . ' | ' : '') . date('d/m/Y H:i:s', $timestamp ?: time()) . ' WIB');
    $fontPath = '';
    foreach ([
        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf',
    ] as $candidate) {
        if (is_file($candidate)) {
            $fontPath = $candidate;
            break;
        }
    }

    $margin = max(8, (int)round(min($w, $h) * 0.018));
    $padX = max(10, (int)round($w * 0.014));
    $padY = max(7, (int)round($h * 0.012));
    $maxTextW = max(20, $w - (($margin + $padX) * 2));

    if ($fontPath !== '' && function_exists('imagettftext')) {
        $fontSize = max(11, min(30, (int)round($w * 0.025)));
        do {
            $box = imagettfbbox($fontSize, 0, $fontPath, $label);
            $textW = $box ? abs($box[2] - $box[0]) : 0;
            $fontSize--;
        } while ($textW > $maxTextW && $fontSize > 10);
        $fontSize++;
        $box = imagettfbbox($fontSize, 0, $fontPath, $label);
        $textW = $box ? abs($box[2] - $box[0]) : min($maxTextW, strlen($label) * $fontSize);
        $textH = $box ? abs($box[7] - $box[1]) : $fontSize;
        $rectW = $textW + ($padX * 2);
        $rectH = $textH + ($padY * 2);
        $rectX1 = max($margin, $w - $rectW - $margin);
        $rectY1 = max($margin, $h - $rectH - $margin);
        $rectX2 = min($w - $margin, $rectX1 + $rectW);
        $rectY2 = min($h - $margin, $rectY1 + $rectH);
        $bg = imagecolorallocatealpha($src, 0, 0, 0, 45);
        $fg = imagecolorallocate($src, 255, 255, 255);
        imagefilledrectangle($src, $rectX1, $rectY1, $rectX2, $rectY2, $bg);
        imagettftext($src, $fontSize, 0, $rectX1 + $padX, $rectY2 - $padY - max(0, (int)($box[1] ?? 0)), $fg, $fontPath, $label);
    } else {
        $font = 5;
        $charW = imagefontwidth($font);
        $maxChars = max(8, (int)floor($maxTextW / max(1, $charW)));
        if (strlen($label) > $maxChars) $label = substr($label, 0, max(5, $maxChars - 3)) . '...';
        $textW = $charW * strlen($label);
        $textH = imagefontheight($font);
        $rectW = $textW + ($padX * 2);
        $rectH = $textH + ($padY * 2);
        $rectX1 = max($margin, $w - $rectW - $margin);
        $rectY1 = max($margin, $h - $rectH - $margin);
        $bg = imagecolorallocatealpha($src, 0, 0, 0, 45);
        $fg = imagecolorallocate($src, 255, 255, 255);
        imagefilledrectangle($src, $rectX1, $rectY1, $rectX1 + $rectW, $rectY1 + $rectH, $bg);
        imagestring($src, $font, $rectX1 + $padX, $rectY1 + $padY, $label, $fg);
    }

    $ok = match ($mime) {
        'image/jpeg' => imagejpeg($src, $path, 90),
        'image/png' => imagepng($src, $path, 6),
        'image/webp' => function_exists('imagewebp') ? imagewebp($src, $path, 90) : false,
        default => false,
    };
    imagedestroy($src);
    if ($ok) @chmod($path, 0644);
    return (bool)$ok;
}

function cashflowJobRequest(string $method, array $payload): array {
    if (!CASHFLOW_JOB_SYNC_ENABLED) return ['ok' => true, 'disabled' => true];
    if (!CASHFLOW_JOB_SYNC_KEY) return ['ok' => false, 'error' => 'Cashflow integration key kosong'];

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'timeout' => 8,
            'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\nAuthorization: Bearer " . CASHFLOW_JOB_SYNC_KEY . "\r\n",
            'content' => $json === false ? '{}' : $json,
        ],
    ]);

    $body = @file_get_contents(CASHFLOW_JOB_SYNC_URL, false, $context);
    $status = 0;
    foreach (($http_response_header ?? []) as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $m)) {
            $status = (int)$m[1];
            break;
        }
    }

    $decoded = is_string($body) ? json_decode($body, true) : null;
    if ($body === false || $status >= 400) {
        $err = is_array($decoded) ? ($decoded['error'] ?? json_encode($decoded, JSON_UNESCAPED_UNICODE)) : (string)$body;
        return ['ok' => false, 'status' => $status, 'error' => $err ?: 'Request gagal'];
    }

    return ['ok' => true, 'status' => $status, 'data' => $decoded ?: $body];
}

function deleteCashflowJobPayment(int $paymentId): bool {
    if ($paymentId <= 0) return true;
    $res = cashflowJobRequest('DELETE', [
        'payment_id' => $paymentId,
        'external_id' => 'job_payment_' . $paymentId,
    ]);
    if (empty($res['ok'])) {
        error_log('Cashflow job payment delete failed #' . $paymentId . ': ' . ($res['error'] ?? 'unknown'));
        return false;
    }
    return true;
}

function cashflowJobPaymentRows(PDO $pdo, int $jobId): array {
    $stmt = $pdo->prepare(
        "SELECT p.id AS payment_id, p.job_id, p.amount, p.method, p.proof_url, p.recorded_by, p.notes, p.created_at,
                j.order_number, j.sales_name, j.assistant_name, j.customer_name, j.customer_address,
                j.total_price, j.diskon, j.is_paid, j.status AS job_status
         FROM Payments p
         JOIN JobDetails j ON j.id = p.job_id
         WHERE p.job_id = ?
         ORDER BY p.created_at ASC, p.id ASC"
    );
    $stmt->execute([$jobId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function cashflowJobPaymentPayloads(PDO $pdo, int $jobId, bool $includeDeletes = true, bool $replaceAttachment = false): array {
    $rows = cashflowJobPaymentRows($pdo, $jobId);
    if (!$rows) return [];

    $job = $rows[0];
    $eligible = ($job['job_status'] ?? '') !== 'DELETE' && cashflowJobSalesEligible($job['sales_name'] ?? '');
    $positiveRows = array_values(array_filter($rows, fn($row) => (float)($row['amount'] ?? 0) > 0));
    $payloads = [];
    $cum = 0.0;
    $grand = max(0.0, (float)($job['total_price'] ?? 0) - (float)($job['diskon'] ?? 0));
    $totalPositive = count($positiveRows);

    foreach ($positiveRows as $idx => $row) {
        $paymentId = (int)$row['payment_id'];
        $inScope = cashflowJobPaymentInScope($row['created_at'] ?? null);
        if (!$eligible || !$inScope) {
            if ($includeDeletes) $payloads[] = ['delete' => true, 'payment_id' => $paymentId];
            continue;
        }

        $amount = (float)$row['amount'];
        $prev = $cum;
        $cum += $amount;
        $order = $idx + 1;
        $kind = 'Pembayaran ' . $order;
        if ($order === 1) {
            $kind = 'DP';
        } else {
            $reachesPaid = $grand > 0 && $cum >= ($grand - 0.01) && $prev < ($grand - 0.01);
            $forcedLatestPaid = (int)($job['is_paid'] ?? 0) === 1 && $idx === ($totalPositive - 1) && ($grand <= 0 || $prev < ($grand - 0.01));
            if ($reachesPaid || $forcedLatestPaid) $kind = 'Pelunasan';
        }

        $description = $kind . ' ' . cashflowJobLabel($row) . ' - ' . trim((string)($row['order_number'] ?? ''));
        $payload = [
            'payment_id' => $paymentId,
            'external_id' => 'job_payment_' . $paymentId,
            'job_id' => (int)$row['job_id'],
            'order_number' => $row['order_number'] ?? '',
            'customer_name' => $row['customer_name'] ?? '',
            'customer_address' => $row['customer_address'] ?? '',
            'sales_name' => $row['sales_name'] ?? '',
            'assistant_name' => $row['assistant_name'] ?? '',
            'kind' => $kind,
            'description' => $description,
            'amount' => $amount,
            'method' => $row['method'] ?? 'transfer',
            'paid_at' => $row['created_at'] ?? date('Y-m-d H:i:s'),
            'recorded_by' => $row['recorded_by'] ?: 'system',
            'notes' => $row['notes'] ?? '',
        ];
        if ($replaceAttachment) $payload['replace_attachment'] = true;

        $proofPath = cashflowJobProofPath($row['proof_url'] ?? null);
        if ($proofPath) $payload['proof_path'] = $proofPath;
        $payloads[] = $payload;
    }

    foreach ($rows as $row) {
        if ((float)($row['amount'] ?? 0) > 0) continue;
        if ($includeDeletes) {
            $payloads[] = ['delete' => true, 'payment_id' => (int)$row['payment_id']];
        }
    }

    return $payloads;
}

function syncCashflowJobPaymentsForJob(PDO $pdo, int $jobId, bool $replaceAttachment = false): bool {
    if ($jobId <= 0) return true;
    $success = true;
    try {
        foreach (cashflowJobPaymentPayloads($pdo, $jobId, true, $replaceAttachment) as $payload) {
            if (!empty($payload['delete'])) {
                if (!deleteCashflowJobPayment((int)$payload['payment_id'])) $success = false;
                continue;
            }
            $res = cashflowJobRequest('POST', $payload);
            if (empty($res['ok'])) {
                $success = false;
                error_log('Cashflow job payment sync failed #' . ($payload['payment_id'] ?? '-') . ': ' . ($res['error'] ?? 'unknown'));
            }
        }
    } catch (Throwable $e) {
        error_log('Cashflow job payment sync exception job #' . $jobId . ': ' . $e->getMessage());
        return false;
    }
    return $success;
}

function syncCashflowJobPaymentsForJobs(PDO $pdo, array $jobIds, bool $replaceAttachment = false): void {
    $jobIds = array_values(array_unique(array_filter(array_map('intval', $jobIds))));
    foreach ($jobIds as $jobId) syncCashflowJobPaymentsForJob($pdo, $jobId, $replaceAttachment);
}

function recordPaymentWithAllocation(
    PDO $pdo,
    int $jobId,
    float $amount,
    string $method = 'transfer',
    ?string $proofUrl = null,
    string $recordedBy = 'system',
    ?string $notes = null,
    bool $allocateOverflow = true,
    bool $forceSourcePaid = false
): array {
    if ($jobId <= 0 || $amount <= 0) {
        return ['source_payment_id' => null, 'source_amount' => 0, 'allocations' => [], 'unallocated' => $amount, 'affected_job_ids' => []];
    }
    $method = in_array($method, ['transfer', 'tunai', 'qris', 'tempo'], true) ? $method : 'transfer';
    $startedTx = !$pdo->inTransaction();
    if ($startedTx) $pdo->beginTransaction();

    try {
        $jobStmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? AND status != 'DELETE' LIMIT 1 FOR UPDATE");
        $jobStmt->execute([$jobId]);
        $sourceJob = $jobStmt->fetch(PDO::FETCH_ASSOC);
        if (!$sourceJob) throw new RuntimeException('Job tidak ditemukan');
        MitraTempo::requireLocal($sourceJob);

        $existingPaid = paymentPaidSum($pdo, $jobId);
        $sourceGrand = paymentNetTotal($sourceJob);
        $sourceSisa = max(0.0, $sourceGrand - $existingPaid);
        $sourceAmount = $allocateOverflow ? min($amount, $sourceSisa > 0 ? $sourceSisa : 0) : $amount;
        if (!$allocateOverflow && $sourceAmount <= 0) $sourceAmount = $amount;
        $remaining = max(0.0, $amount - $sourceAmount);

        $sourcePaymentId = null;
        $affected = [];
        $baseNote = trim((string)($notes ?? ''));
        if ($sourceAmount > 0) {
            $sourceNote = $baseNote ?: null;
            if ($remaining > 0) {
                $sourceNote = trim(($sourceNote ? $sourceNote . ' - ' : '') . 'Bagian nota ini ' . paymentFmtRp($sourceAmount) . ' dari TF ' . paymentFmtRp($amount));
            }
            $pdo->prepare("INSERT INTO Payments (job_id, amount, method, proof_url, recorded_by, notes) VALUES (?,?,?,?,?,?)")
                ->execute([$jobId, $sourceAmount, $method, $proofUrl, $recordedBy, $sourceNote]);
            $sourcePaymentId = (int)$pdo->lastInsertId();
            $affected[] = $jobId;
        }

        $allocations = [];
        if ($allocateOverflow && $remaining > 0) {
            foreach (findPaymentAllocationTargets($pdo, $sourceJob) as $target) {
                if ($remaining <= 0) break;
                $share = min($remaining, (float)$target['_sisa_calc']);
                if ($share <= 0) continue;
                $allocNote = 'Alokasi dari ' . ($sourceJob['order_number'] ?? ('job #' . $jobId)) . ' - TF total ' . paymentFmtRp($amount);
                if ($baseNote) $allocNote .= ' - ' . $baseNote;
                $pdo->prepare("INSERT INTO Payments (job_id, amount, method, proof_url, recorded_by, notes) VALUES (?,?,?,?,?,?)")
                    ->execute([(int)$target['id'], $share, $method, $proofUrl, $recordedBy, $allocNote]);
                $allocations[] = [
                    'job_id' => (int)$target['id'],
                    'order_number' => $target['order_number'],
                    'amount' => $share,
                ];
                $affected[] = (int)$target['id'];
                $remaining = max(0.0, $remaining - $share);
            }
        }

        if ($remaining > 0) {
            $saldoNote = trim(($baseNote ? $baseNote . ' - ' : '') . 'Saldo lebih pelanggan belum dialokasikan dari TF ' . paymentFmtRp($amount));
            $pdo->prepare("INSERT INTO Payments (job_id, amount, method, proof_url, recorded_by, notes) VALUES (?,?,?,?,?,?)")
                ->execute([$jobId, $remaining, $method, $proofUrl, $recordedBy, $saldoNote]);
            $affected[] = $jobId;
        }

        $affected = array_values(array_unique(array_filter(array_map('intval', $affected))));
        foreach ($affected as $affectedJobId) {
            recalcJobPayment($pdo, $affectedJobId, $forceSourcePaid && $affectedJobId === $jobId);
        }

        if ($startedTx) {
            $pdo->commit();
            foreach ($affected as $affectedJobId) {
                enqueueJobIntegrationSync($pdo, (int)$affectedJobId, false, true);
            }
        }
        return [
            'source_payment_id' => $sourcePaymentId,
            'source_amount' => $sourceAmount,
            'allocations' => $allocations,
            'unallocated' => $remaining,
            'affected_job_ids' => $affected,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Caption: pilihan Lunas dari form edit dicatat sebagai transaksi sebesar sisa
 * tagihan. Kunci baris mencegah dua klik bersamaan menghasilkan pembayaran ganda.
 */
function settleJobRemainingPayment(
    PDO $pdo,
    int $jobId,
    string $recordedBy,
    string $method = 'tunai',
    ?string $proofUrl = null,
    bool $syncCashflow = true
): array {
    $method = in_array($method, ['transfer', 'tunai', 'qris', 'tempo'], true) ? $method : 'tunai';
    $startedTx = !$pdo->inTransaction();
    if ($startedTx) $pdo->beginTransaction();

    try {
        $jobStmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? AND status != 'DELETE' LIMIT 1 FOR UPDATE");
        $jobStmt->execute([$jobId]);
        $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) throw new RuntimeException('Job tidak ditemukan');

        MitraTempo::requireLocal($job);
        $paidBefore = paymentPaidSum($pdo, $jobId);
        $remaining = \App\Order\PaymentSettlement::remainingAmount(
            (float)($job['total_price'] ?? 0),
            (float)($job['diskon'] ?? 0),
            $paidBefore
        );
        $allocation = [
            'source_payment_id' => null,
            'source_amount' => 0.0,
            'allocations' => [],
            'unallocated' => 0.0,
            'affected_job_ids' => [$jobId],
        ];

        if ($remaining > 0) {
            $allocation = recordPaymentWithAllocation(
                $pdo,
                $jobId,
                $remaining,
                $method,
                $proofUrl,
                $recordedBy,
                'Pelunasan dari Edit Nota',
                false,
                false
            );
        } elseif (paymentNetTotal($job) <= 0) {
            // Caption: diskon penuh boleh dikonfirmasi Lunas tanpa transaksi Rp0.
            $pdo->prepare("UPDATE JobDetails SET dp_amount = ?, is_paid = 1, updatedAt = NOW() WHERE id = ?")
                ->execute([$paidBefore, $jobId]);
            try { calculateCommission($pdo, $jobId); } catch (Throwable $error) { /* non-fatal */ }
            try { syncClientOmset($pdo, $jobId); } catch (Throwable $error) { /* non-fatal */ }
        } else {
            recalcJobPayment($pdo, $jobId);
        }

        if ($startedTx) {
            $pdo->commit();
            if ($syncCashflow && $remaining > 0) {
                enqueueJobIntegrationSync($pdo, $jobId, false, true);
            }
        }

        $allocation['settled_amount'] = $remaining;
        return $allocation;
    } catch (Throwable $error) {
        if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function redistributeExistingOverpayment(PDO $pdo, int $jobId, string $actor = 'system'): array {
    $startedTx = !$pdo->inTransaction();
    if ($startedTx) $pdo->beginTransaction();

    try {
        $jobStmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? AND status != 'DELETE' LIMIT 1 FOR UPDATE");
        $jobStmt->execute([$jobId]);
        $sourceJob = $jobStmt->fetch(PDO::FETCH_ASSOC);
        if (!$sourceJob) throw new RuntimeException('Job tidak ditemukan');
        MitraTempo::requireLocal($sourceJob);

        $paid = paymentPaidSum($pdo, $jobId);
        $grand = paymentNetTotal($sourceJob);
        $over = max(0.0, $paid - $grand);
        if ($over <= 0) {
            if ($startedTx) $pdo->commit();
            return ['moved' => 0, 'allocations' => [], 'affected_job_ids' => [$jobId], 'message' => 'Tidak ada lebih bayar'];
        }

        $latestStmt = $pdo->prepare("SELECT method, proof_url FROM Payments WHERE job_id = ? AND amount > 0 ORDER BY id DESC LIMIT 1");
        $latestStmt->execute([$jobId]);
        $latest = $latestStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $method = in_array($latest['method'] ?? '', ['transfer','tunai','qris','tempo'], true) ? $latest['method'] : 'transfer';
        $proofUrl = $latest['proof_url'] ?? null;

        $remaining = $over;
        $allocations = [];
        $affected = [$jobId];

        foreach (findPaymentAllocationTargets($pdo, $sourceJob) as $target) {
            if ($remaining <= 0) break;
            $share = min($remaining, (float)$target['_sisa_calc']);
            if ($share <= 0) continue;

            $outNote = 'Alokasi keluar ke ' . $target['order_number'] . ' dari lebih bayar ' . ($sourceJob['order_number'] ?? ('job #' . $jobId));
            $inNote = 'Alokasi dari lebih bayar ' . ($sourceJob['order_number'] ?? ('job #' . $jobId));

            $pdo->prepare("INSERT INTO Payments (job_id, amount, method, proof_url, recorded_by, notes) VALUES (?,?,?,?,?,?)")
                ->execute([$jobId, -$share, $method, $proofUrl, $actor, $outNote]);
            $pdo->prepare("INSERT INTO Payments (job_id, amount, method, proof_url, recorded_by, notes) VALUES (?,?,?,?,?,?)")
                ->execute([(int)$target['id'], $share, $method, $proofUrl, $actor, $inNote]);

            $allocations[] = [
                'job_id' => (int)$target['id'],
                'order_number' => $target['order_number'],
                'amount' => $share,
            ];
            $affected[] = (int)$target['id'];
            $remaining = max(0.0, $remaining - $share);
        }

        $affected = array_values(array_unique(array_map('intval', $affected)));
        foreach ($affected as $affectedJobId) recalcJobPayment($pdo, $affectedJobId);

        if ($startedTx) {
            $pdo->commit();
            foreach ($affected as $affectedJobId) {
                enqueueJobIntegrationSync($pdo, (int)$affectedJobId, false, true);
            }
        }
        return [
            'moved' => $over - $remaining,
            'remaining_overpay' => $remaining,
            'allocations' => $allocations,
            'affected_job_ids' => $affected,
        ];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * Cek apakah user boleh akses via internet (Cloudflare).
 * Admin selalu boleh. User lain cek Settings internet_user_{id} atau internet_designer_{id}.
 * Jika user di WiFi bengkel (IP publik sama dengan server) → izinkan walau via domain.
 * Deteksi internet: ada header CF-Connecting-IP (Cloudflare tunnel → port 3003, bukan port 80).
 * Default: boleh (true) jika belum ada setting.
 */
function checkInternetAccess(PDO $pdo, array $jwt): bool {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms, true) ?: [];
    if (in_array('job_admin', $perms)) return true; // admin selalu boleh

    // Deteksi akses internet: cloudflared menyisipkan header CF-Connecting-IP
    // (cloudflared proxy ke port 3003, jadi SERVER_PORT selalu 3003 — tidak bisa dipakai)
    $clientIps = _getRequestPublicIps();
    $cfIp = $clientIps[0] ?? '';
    $isInternet = !empty($cfIp);
    if (!$isInternet) return true; // LAN langsung (tanpa Cloudflare) → selalu boleh

    // Internet via Cloudflare: cek apakah user di jaringan WiFi yang sama dengan server
    // Jika IP publik client = IP publik server → satu jaringan → izinkan
    if (_anyIpMatches($clientIps, _getServerPublicIps($pdo, false))) return true; // WiFi bengkel → izinkan

    // Jika cache IP publik server basi, refresh paksa sebelum memblokir.
    if (_anyIpMatches($clientIps, _getServerPublicIps($pdo, true))) return true;

    // Optional override untuk kasus ISP/Cloudflare memberi IPv6/prefix berbeda.
    // Isi Settings.wifi_public_ips dengan IP/CIDR dipisah koma/baris jika dibutuhkan.
    if (_anyIpMatches($clientIps, _getConfiguredWifiPublicIps($pdo))) return true;

    $userId = $jwt['id'] ?? 0;
    if (!$userId) return false;

    // Desainer pakai key internet_designer_{id}, user dashboard pakai internet_user_{id}
    $isDesigner = ($jwt['role'] ?? '') === 'desainer';
    $key = $isDesigner ? "internet_designer_{$userId}" : "internet_user_{$userId}";
    $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key` = ?");
    $stmt->execute([$key]);
    $val = $stmt->fetchColumn();
    return $val !== '0'; // default allow jika belum diset
}

/**
 * Penjaga akses WiFi/internet untuk semua endpoint dashboard.
 *
 * Pengingat penting:
 * - Aturan ini hanya berdampak untuk akun yang toggle internet_user_{id}=0.
 * - Admin tetap boleh internet.
 * - User yang internetnya OFF hanya boleh jalan dari LAN/WiFi bengkel.
 * - Endpoint baru yang memakai JWT harus memanggil fungsi ini setelah token valid.
 */
function enforceInternetAccess(PDO $pdo, array $jwt): void {
    if (checkInternetAccess($pdo, $jwt)) return;
    if (ob_get_level() && ob_get_length()) @ob_clean();
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => 'internet_blocked',
        'network_restricted' => true,
        'message' => 'Akses hanya via WiFi bengkel',
    ]);
    exit;
}

/**
 * Ambil IP publik server (cache 1 jam di Settings).
 * Dipakai oleh checkInternetAccess untuk mencocokkan CF-Connecting-IP.
 */
function _getServerPublicIp(PDO $pdo): ?string {
    $ips = _getServerPublicIps($pdo, false);
    return $ips[0] ?? null;
}

function _normalizePublicIp($ip): ?string {
    $ip = trim((string)$ip);
    if ($ip === '') return null;
    if (strpos($ip, ',') !== false) $ip = trim(explode(',', $ip)[0]);
    if (str_starts_with(strtolower($ip), '::ffff:')) $ip = substr($ip, 7);
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
}

function _uniqueIps(array $ips): array {
    $out = [];
    foreach ($ips as $ip) {
        $ip = _normalizePublicIp($ip);
        if (!$ip) continue;
        $bin = @inet_pton($ip);
        $key = $bin !== false ? bin2hex($bin) : $ip;
        $out[$key] = $ip;
    }
    return array_values($out);
}

function _getRequestPublicIps(): array {
    $headers = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        $_SERVER['HTTP_TRUE_CLIENT_IP'] ?? '',
        $_SERVER['HTTP_CF_CONNECTING_IPV6'] ?? '',
        $_SERVER['HTTP_CF_PSEUDO_IPV4'] ?? '',
        $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '',
    ];
    $ips = [];
    foreach ($headers as $raw) {
        foreach (explode(',', (string)$raw) as $part) {
            $ip = _normalizePublicIp($part);
            if ($ip) $ips[] = $ip;
        }
    }
    return _uniqueIps($ips);
}

function _sameIp($a, $b): bool {
    $a = _normalizePublicIp($a);
    $b = _normalizePublicIp($b);
    if (!$a || !$b) return false;
    return @inet_pton($a) === @inet_pton($b);
}

function _ipMatchesRule(string $ip, string $rule): bool {
    $ip = _normalizePublicIp($ip);
    $rule = trim($rule);
    if (!$ip || $rule === '') return false;
    if (strpos($rule, '/') === false) return _sameIp($ip, $rule);

    [$network, $prefix] = array_pad(explode('/', $rule, 2), 2, null);
    $network = _normalizePublicIp($network);
    $prefix = is_numeric($prefix) ? (int)$prefix : -1;
    $ipBin = $network ? @inet_pton($ip) : false;
    $netBin = $network ? @inet_pton($network) : false;
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) return false;

    $bits = strlen($ipBin) * 8;
    if ($prefix < 0 || $prefix > $bits) return false;
    $fullBytes = intdiv($prefix, 8);
    $remainingBits = $prefix % 8;
    if ($fullBytes && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) return false;
    if ($remainingBits === 0) return true;
    $mask = (0xff << (8 - $remainingBits)) & 0xff;
    return (ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask);
}

function _anyIpMatches(array $clientIps, array $rules): bool {
    foreach ($clientIps as $clientIp) {
        foreach ($rules as $rule) {
            if (_ipMatchesRule((string)$clientIp, (string)$rule)) return true;
        }
    }
    return false;
}

function _getConfiguredWifiPublicIps(PDO $pdo): array {
    try {
        $stmt = $pdo->prepare("SELECT value FROM Settings WHERE `key` = 'wifi_public_ips'");
        $stmt->execute();
        $raw = (string)($stmt->fetchColumn() ?: '');
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $raw) ?: [])));
    } catch (Exception $e) {
        return [];
    }
}

function _getServerPublicIps(PDO $pdo, bool $forceRefresh = false): array {
    $cachedIps = [];
    $newestTs = 0;
    $stmt = $pdo->prepare("SELECT `key`, value, updatedAt, UNIX_TIMESTAMP(updatedAt) AS updatedTs FROM Settings WHERE `key` IN ('server_public_ip', 'server_public_ips')");
    $stmt->execute();
    foreach ($stmt->fetchAll() as $row) {
        // MySQL stores updatedAt in server local time (WIB), while PHP may run in UTC.
        // Use MySQL's epoch conversion so cache age is computed in one timezone.
        $newestTs = max($newestTs, (int)($row['updatedTs'] ?? 0));
        if ($row['key'] === 'server_public_ips') {
            $decoded = json_decode((string)$row['value'], true);
            if (is_array($decoded)) $cachedIps = array_merge($cachedIps, $decoded);
        } else {
            $cachedIps[] = $row['value'];
        }
    }
    $cachedIps = _uniqueIps($cachedIps);
    // Cache valid 10 menit (ISP dinamis, IP bisa berubah kapan saja).
    // Saat force refresh karena mismatch, tetap beri cooldown 60 detik supaya
    // user luar WiFi tidak menunggu probe IP publik di setiap request.
    if ($forceRefresh && $cachedIps && $newestTs > time() - 60) return $cachedIps;
    if (!$forceRefresh && $cachedIps && $newestTs > time() - 600) return $cachedIps;

    $sources = [
        'https://api.ipify.org',
        'https://ipv4.icanhazip.com',
        'https://ifconfig.me/ip',
        'https://api64.ipify.org',
        'https://ipv6.icanhazip.com',
    ];
    $freshIps = [];
    foreach ($sources as $url) {
        $ctx = stream_context_create(['http' => ['timeout' => 3]]);
        $resp = @file_get_contents($url, false, $ctx);
        $ip = _normalizePublicIp($resp);
        if ($ip) $freshIps[] = $ip;
    }
    $freshIps = _uniqueIps($freshIps);
    if ($freshIps) {
        $primary = $freshIps[0];
        $json = json_encode($freshIps);
        $pdo->prepare(
            "INSERT INTO Settings (`key`, value, createdAt, updatedAt) VALUES ('server_public_ip', ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE value = ?, updatedAt = NOW()"
        )->execute([$primary, $primary]);
        $pdo->prepare(
            "INSERT INTO Settings (`key`, value, createdAt, updatedAt) VALUES ('server_public_ips', ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE value = ?, updatedAt = NOW()"
        )->execute([$json, $json]);
        return $freshIps;
    }

    return $cachedIps; // fallback ke cache lama
}

/**
 * Buat folder fiber untuk job order baru + set file_dxf di JobDetails.
 * Struktur: /home/barokah/fiber/SYSTEM JOB DASHBOARD/{finance}/{customer-address}/{Bulan Tahun}/
 * Jika nomor HP sama dengan job lama di sales yang sama → reuse folder pelanggan level atas.
 * Dipanggil dari japi/jobs.php POST (inline) dan create-fiber-folder.php (legacy).
 */
function createFiberFolder(PDO $pdo, int $jobId, string $financeName, string $customerName, string $customerAddress = '', string $customerPhone = ''): ?string {
    if (!$jobId || !$financeName) return null;
    $sysRoot = FIBER_BASE . '/SYSTEM JOB DASHBOARD';

    // Sanitasi nama folder
    $clean = function($s) { $s = preg_replace('/[\/\\\\\0\x01-\x1f]/', '', trim($s)); $s = preg_replace('/\s+/', ' ', $s); return mb_substr($s, 0, 100) ?: 'unknown'; };
    $months = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];

    $fnClean      = $clean($financeName);
    $custSlug     = $clean($customerName . ($customerAddress ? '-' . $customerAddress : ''));
    $monthYear    = $months[(int)date('n') - 1] . ' ' . date('Y');
    $phone        = preg_replace('/[^0-9]/', '', $customerPhone);
    $financeDir   = $sysRoot . '/' . $fnClean;
    $financePrefix = rtrim(str_replace('\\', '/', $financeDir), '/') . '/';

    // Cek sudah ada. Kalau job lama menunjuk ke folder sales lain, buat ulang sesuai sales aktif.
    $chk = $pdo->prepare("SELECT folder_path, customer_phone FROM FiberFolders WHERE job_id = ?");
    $chk->execute([$jobId]);
    if ($existingRow = $chk->fetch(PDO::FETCH_ASSOC)) {
        $existing = (string)($existingRow['folder_path'] ?? '');
        $existingPhone = preg_replace('/[^0-9]/', '', (string)($existingRow['customer_phone'] ?? ''));
        $existingNorm = rtrim(str_replace('\\', '/', $existing), '/') . '/';
        $phoneMatches = !$phone || !$existingPhone || $existingPhone === $phone;
        if (strpos($existingNorm, $financePrefix) === 0 && $phoneMatches) {
            if (!is_dir($existing)) {
                if (!@mkdir($existing, 0777, true)) return null;
                @chmod($existing, 0777);
            }
            $existing = rtrim($existing, '/');
            $pdo->prepare("UPDATE JobDetails SET file_dxf = ? WHERE id = ?")
                ->execute([$existing, $jobId]);
            return $existing;
        }
    }

    // Dedup by phone: reuse folder pelanggan yang sudah ada, tapi hanya di sales yang sama.
    $custLevelPath = null;
    if ($phone) {
        $ph = $pdo->prepare("SELECT folder_path FROM FiberFolders WHERE customer_phone = ? AND folder_path LIKE ? ORDER BY id DESC LIMIT 1");
        $ph->execute([$phone, $financeDir . '/%']);
        if ($ep = $ph->fetchColumn()) $custLevelPath = dirname($ep);
    }

    $folderPath = $custLevelPath
        ? $custLevelPath . '/' . $monthYear
        : $sysRoot . '/' . $fnClean . '/' . $custSlug . '/' . $monthYear;

    // Buat folder di filesystem
    if (!is_dir($folderPath)) {
        if (!@mkdir($folderPath, 0777, true)) return null;
        @chmod($folderPath, 0777);
    }

    // Simpan ke DB
    $pdo->prepare(
        "INSERT INTO FiberFolders (job_id, folder_path, finance_name, customer_phone) VALUES (?,?,?,?)
         ON DUPLICATE KEY UPDATE folder_path = VALUES(folder_path), finance_name = VALUES(finance_name), customer_phone = VALUES(customer_phone)"
    )->execute([$jobId, $folderPath, $fnClean, $phone ?: null]);

    // Set file_dxf di JobDetails → lokasi folder DXF
    $pdo->prepare("UPDATE JobDetails SET file_dxf = ? WHERE id = ?")
        ->execute([$folderPath, $jobId]);

    return $folderPath;
}

function jobStatusRequiresDxf(string $status): bool {
    return in_array($status, ['ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'], true);
}

function jobHasActiveDxf(PDO $pdo, int $jobId): bool {
    if ($jobId <= 0) return false;

    $paths = [];
    try {
        $stmt = $pdo->prepare(
            "SELECT ff.folder_path, jd.file_dxf
             FROM JobDetails jd
             LEFT JOIN FiberFolders ff ON ff.job_id = jd.id
             WHERE jd.id = ?"
        );
        $stmt->execute([$jobId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach (['folder_path', 'file_dxf'] as $key) {
                $p = trim((string)($row[$key] ?? ''));
                if ($p !== '') $paths[$p] = true;
            }
        }
    } catch (Throwable $e) {
        return false;
    }

    if (!$paths) return false;

    $archived = [];
    try {
        $rows = $pdo->query("SELECT dxf_path FROM FiberDxfAlerts WHERE archived = 1")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $p) {
            $archived[rtrim(str_replace('\\', '/', (string)$p), '/')] = true;
        }
    } catch (Throwable $e) {}

    $isActiveFile = function(string $file) use ($archived): bool {
        if (!is_file($file) || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'dxf') return false;
        $norm = rtrim(str_replace('\\', '/', $file), '/');
        $real = realpath($file);
        $realNorm = $real ? rtrim(str_replace('\\', '/', $real), '/') : $norm;
        return empty($archived[$norm]) && empty($archived[$realNorm]);
    };

    foreach (array_keys($paths) as $path) {
        if ($isActiveFile($path)) return true;
        if (!is_dir($path)) continue;
        foreach (glob(rtrim($path, '/') . '/*.dxf') ?: [] as $file) {
            if ($isActiveFile($file)) return true;
        }
    }

    return false;
}

function clientDxfNum($value): float {
    $s = trim((string)$value);
    if ($s === '') return 0.0;
    $s = str_replace(',', '.', $s);
    $s = preg_replace('/[^\d.\-]+/', '', $s);
    return (float)$s;
}

function clientDxfMixedMarker($value): bool {
    $s = strtolower(trim((string)$value));
    return in_array($s, ['campuran', 'mixed', '1', 'true', 'ya', 'yes'], true);
}

function clientDxfPayload(array $job): array {
    $raw = $job['ukuran_items'] ?? $job['size'] ?? '';
    if (is_array($raw)) return $raw;
    $payload = json_decode((string)$raw, true);
    return is_array($payload) ? $payload : [];
}

function clientDxfItems(array $payload): array {
    $items = is_array($payload['items'] ?? null) ? $payload['items'] : (array_is_list($payload) ? $payload : []);
    return array_values(array_filter($items, fn($item) => is_array($item)));
}

function isClientDxfJob(array $job): bool {
    $payload = clientDxfPayload($job);
    if (($payload['source'] ?? '') === 'web_shop_client_dxf') return true;
    if (trim((string)($payload['client_dxf_mode'] ?? '')) !== '') return true;
    foreach (clientDxfItems($payload) as $item) {
        if (($item['source'] ?? '') === 'web_shop_client_dxf') return true;
        if (trim((string)($item['client_dxf_mode'] ?? '')) !== '') return true;
    }
    return false;
}

function clientDxfDetailState(array $job): array {
    $payload = clientDxfPayload($job);
    $items = clientDxfItems($payload);
    $isClientDxf = isClientDxfJob($job);
    $missing = [];

    if (!$isClientDxf) {
        return ['is_client_dxf' => false, 'complete' => true, 'missing' => [], 'missing_labels' => []];
    }

    if (clientDxfNum($job['total_price'] ?? 0) <= 0) $missing[] = 'harga';
    if (trim((string)($job['material_type'] ?? '')) === '') $missing[] = 'jenis bahan/material';

    $qtyOk = (int)($job['qty_total'] ?? $job['qty'] ?? 0) >= 1;
    $sizeOk = clientDxfNum($payload['line_length_cm'] ?? 0) > 0
        || (clientDxfNum($payload['panjang'] ?? 0) > 0 && clientDxfNum($payload['lebar'] ?? 0) > 0)
        || clientDxfNum($payload['width_cm'] ?? 0) > 0
        || clientDxfNum($payload['height_cm'] ?? 0) > 0;
    $thickOk = clientDxfMixedMarker($job['material_type'] ?? '')
        || clientDxfMixedMarker($payload['is_mixed_material'] ?? '')
        || clientDxfMixedMarker($payload['tebal_label'] ?? '')
        || clientDxfNum($payload['tebal'] ?? $payload['thickness_mm'] ?? 0) > 0;

    foreach ($items as $item) {
        if ((int)($item['qty'] ?? 0) >= 1) $qtyOk = true;
        $line = clientDxfNum($item['line_length_cm'] ?? $item['length_cm'] ?? 0);
        $p = clientDxfNum($item['panjang'] ?? $item['panjang_cm'] ?? 0);
        $l = clientDxfNum($item['lebar'] ?? $item['lebar_cm'] ?? $item['tinggi'] ?? 0);
        if ($line > 0 || ($p > 0 && $l > 0)) $sizeOk = true;
        if (clientDxfMixedMarker($item['material_type'] ?? '') || clientDxfMixedMarker($item['is_mixed_material'] ?? '') || clientDxfMixedMarker($item['tebal_label'] ?? '')) $thickOk = true;
        if (clientDxfNum($item['tebal'] ?? $item['tebal_mm'] ?? $item['thickness_mm'] ?? 0) > 0) $thickOk = true;
    }

    if (!$sizeOk) $missing[] = 'ukuran/panjang garis';
    if (!$thickOk) $missing[] = 'tebal';
    if (!$qtyOk) $missing[] = 'qty';

    $missing = array_values(array_unique($missing));
    return [
        'is_client_dxf' => true,
        'complete' => !$missing,
        'missing' => $missing,
        'missing_labels' => $missing,
    ];
}

function clientDxfIncompleteMessage(array $state): string {
    $missing = $state['missing_labels'] ?? $state['missing'] ?? [];
    if (!$missing) return 'Lengkapi data produk client';
    return 'Lengkapi data produk client: ' . implode(', ', $missing);
}

/**
 * Pindahkan file DXF ke folder fiber job yang benar (tempat SVG berada) + rename dengan JO.
 *
 * Alur:
 *   1. Cari target folder dari FiberFolders (tempat SVG sudah di-copy oleh kirim-produksi.php)
 *   2. Jika belum ada FiberFolders → buat via createFiberFolder()
 *   3. Rename file: tambahkan prefix order_number jika belum ada
 *   4. Move file ke target folder
 *   5. Update file_dxf di JobDetails + FiberDxfAlerts
 *
 * Dipanggil dari get-fiber-dxf.php (auto-match) dan connect-fiber-dxf.php (manual hubungkan).
 *
 * @return array{newPath:string,moved:bool,renamed:bool}|null  null jika gagal
 */
function moveDxfToJobFolder(PDO $pdo, string $currentPath, int $jobId, string $orderNumber): ?array {
    if (!file_exists($currentPath)) return null;

    // 1. Cari target folder dari FiberFolders (di sini SVG sudah berada)
    $stmt = $pdo->prepare("SELECT folder_path FROM FiberFolders WHERE job_id = ?");
    $stmt->execute([$jobId]);
    $targetDir = $stmt->fetchColumn();

    // 2. Jika belum ada record FiberFolders → buat folder baru
    if (!$targetDir) {
        $job = $pdo->prepare("SELECT customer_name, customer_address, customer_phone, sales_name FROM JobDetails WHERE id = ?");
        $job->execute([$jobId]);
        $jd = $job->fetch();
        if ($jd) {
            $targetDir = createFiberFolder($pdo, $jobId, $jd['sales_name'] ?: 'produksi',
                $jd['customer_name'] ?? '', $jd['customer_address'] ?? '', $jd['customer_phone'] ?? '');
        }
    }

    if (!$targetDir || !is_dir($targetDir)) return null;
    $targetDir = rtrim($targetDir, '/');
    $currentDir = rtrim(dirname($currentPath), '/');

    // 3. Build filename — tambah prefix JO jika belum ada di nama file
    $ext      = strtolower(pathinfo($currentPath, PATHINFO_EXTENSION));
    $basename = pathinfo($currentPath, PATHINFO_FILENAME);
    $joClean  = preg_replace('/[^A-Za-z0-9\-]/', '', $orderNumber);
    $renamed  = false;

    if (stripos($basename, $joClean) === false) {
        $newFilename = $joClean . ' ' . $basename . '.' . $ext;
        $renamed = true;
    } else {
        $newFilename = $basename . '.' . $ext;
    }

    $newPath = $targetDir . '/' . $newFilename;

    // 4. Handle duplicate filename
    if (file_exists($newPath) && realpath($newPath) !== realpath($currentPath)) {
        $i = 1;
        do {
            $newFilename = $joClean . ' ' . $basename . ' ' . $i . '.' . $ext;
            $newPath = $targetDir . '/' . $newFilename;
            $i++;
        } while (file_exists($newPath));
        $renamed = true;
    }

    // 5. Sudah di lokasi yang benar dan nama sama → skip
    $moved = ($currentDir !== $targetDir) || ($currentPath !== $newPath);
    if (!$moved) {
        try {
            $pdo->prepare("UPDATE JobDetails SET file_dxf = ?, updatedAt = NOW() WHERE id = ? AND (file_dxf IS NULL OR file_dxf = '')")
                ->execute([$targetDir, $jobId]);
        } catch (PDOException $e) { /* lanjut */ }
        return ['newPath' => $currentPath, 'moved' => false, 'renamed' => false];
    }

    // 6. Move file (rename atau copy+delete)
    if (!@rename($currentPath, $newPath)) {
        if (!@copy($currentPath, $newPath)) return null;
        @unlink($currentPath);
    }

    // 7. Update file_dxf di JobDetails → folder path (bukan file path)
    try {
        $pdo->prepare("UPDATE JobDetails SET file_dxf = ?, updatedAt = NOW() WHERE id = ?")
            ->execute([$targetDir, $jobId]);
    } catch (PDOException $e) { /* lanjut */ }

    // 8. Update FiberDxfAlerts path lama → path baru
    try {
        $pdo->prepare("UPDATE FiberDxfAlerts SET dxf_path = ? WHERE dxf_path = ?")
            ->execute([$newPath, $currentPath]);
    } catch (PDOException $e) { /* lanjut */ }

    return ['newPath' => $newPath, 'moved' => true, 'renamed' => $renamed];
}

/**
 * Kirim WA generik via preferred session, fallback ke main, sales1, lalu sesi lain.
 * Jika semua session offline → simpan ke WaPendingMessages (buffer).
 *
 * Caption: fallback generik ini hanya aman untuk notifikasi bersama yang tidak
 * mewakili identitas sales. Alur berbasis pemilik wajib memakai strict session
 * dan handoff docs/WHATSAPP-FALLBACK.md, bukan langsung mengganti pengirim.
 * @param string $botUrl   WA Bot base URL
 * @param string $apiKey   API key
 * @param string $endpoint '/send-message' atau '/send-media'
 * @param array  $payload  Body request (tanpa api_key dan session)
 * @param string $context  Deskripsi singkat untuk UI (opsional)
 * @param ?string $preferredSession Session WA yang dicoba lebih dulu (opsional)
 * @return array ['ok'=>bool, 'session'=>string, 'response'=>mixed, 'buffered'=>bool]
 */
function waBotErrorText(?string $body): string {
    $text = (string)($body ?? '');
    $json = json_decode($text, true);
    if (is_array($json)) {
        $msg = $json['error'] ?? $json['message'] ?? '';
        if ($msg !== '') return (string)$msg;
    }
    return trim(preg_replace('/\s+/', ' ', strip_tags($text)));
}

function waCurlFailureText($ch, $body, int $httpCode): string {
    $err = curl_error($ch);
    $errno = curl_errno($ch);
    if ($err !== '') return "cURL {$errno}: {$err}";
    $msg = waBotErrorText(is_string($body) ? $body : null);
    if ($msg !== '') return $msg;
    return $httpCode === 0 ? 'Tidak ada respons dari WA bot' : 'Respons WA bot kosong';
}

function isWaPermanentTargetError(string $message): bool {
    return (bool)preg_match('/Nomor WhatsApp tidak (ditemukan|valid)|Gunakan nomor WhatsApp langsung|bukan LID|Number and (message|mediaUrl) are required/i', $message);
}

/**
 * Caption: kandidat eksplisit membatasi fallback grup internal agar tidak
 * bergeser dari sesi pemilik ke sales lain yang tidak bertanggung jawab.
 */
function waExplicitSessionCandidates($candidates): array {
    if (!is_array($candidates)) return [];
    $sessions = array_map(static fn($session): string => trim((string)$session), $candidates);
    return array_values(array_unique(array_filter($sessions, static fn(string $session): bool => $session !== '')));
}

/** Caption: aktifkan setelah gateway versi undo terpasang dan tabel sudah dimigrasikan. */
function jobWaStageUndo(PDO $pdo): ?\App\WhatsApp\JobStageUndo {
    $enabled = filter_var($GLOBALS['jobCfg']('JOB_WA_STAGE_UNDO', false), FILTER_VALIDATE_BOOLEAN);
    return $enabled ? new \App\WhatsApp\JobStageUndo($pdo) : null;
}

/** Caption: endpoint baru mencegah gateway versi lama mengirim tanpa mencatat ID pesan. */
function jobWaStageEndpoint(string $endpoint, array $payload): string {
    if (empty($payload['_job_wa_token'])) return $endpoint;
    return '/job-wa' . $endpoint;
}

/** Caption: aksi WA yang bisa memicu undo mengikuti kepemilikan Nota di Dashboard. */
function jobWaStageCanManage(array $jwt, string $owner): bool {
    $perms = $jwt['permissions'] ?? [];
    if (is_string($perms)) $perms = json_decode($perms,true) ?: [];
    if (!is_array($perms)) return false;
    $actor = trim((string)($jwt['name'] ?? $jwt['username'] ?? ''));
    return in_array('job_admin',$perms,true)
        || (in_array('job_finance',$perms,true) && $actor !== '' && strcasecmp($actor,trim($owner)) === 0);
}

function sendWaToGrup(string $botUrl, string $apiKey, string $endpoint, array $payload, string $context = '', ?string $preferredSession = null): array {
    $stageToken = $payload['_job_wa_token'] ?? '';
    if ($stageToken && !jobWaStageUndo(getDB(false))?->canQueue($stageToken)) {
        return ['ok'=>false,'buffered'=>false,'session'=>'','error'=>'Paket WA dibatalkan atau perlu diperiksa'];
    }
    $payloadPreferred = $payload['_preferred_session'] ?? null;
    if (!$preferredSession && $payloadPreferred) $preferredSession = (string)$payloadPreferred;
    $strictSession = !empty($payload['_strict_session']);
    $sessionCandidates = waExplicitSessionCandidates($payload['_session_candidates'] ?? null);
    $sessions = ($strictSession && $preferredSession)
        ? [$preferredSession]
        : ($sessionCandidates ?: getWaSessionOrder($preferredSession));
    // Caption: tracking masuk antrean ketika balasan cutting belum dikirim.
    if (!empty($payload['_after_wa_pending_id'])) $sessions = [];
    $errors = [];
    $qcRoute = null;
    $deliveryPayload = $payload;
    $qcOrder = waQcProductionOrder($endpoint, $context, $payload);
    if ($qcOrder !== null) {
        // Caption: hanya satu sesi boleh mencoba rute QC, termasuk ketika gateway gagal setelah rute dipilih.
        try {
            $config = is_file(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
            [$qcRoute, $deliveryPayload] = waQcProductionDelivery(
                getDB(), $botUrl, $apiKey, (string)$preferredSession, $payload, $qcOrder, $config
            );
            $sessions = [$qcRoute['session']];
        } catch (RuntimeException $error) {
            $sessions = [];
            $errors[] = $error->getMessage();
        }
    }
    foreach ($sessions as $sid) {
        // Cek session ready (timeout 5 detik agar tidak hang)
        $stCh = curl_init("{$botUrl}/sessions/" . urlencode($sid) . "/status?api_key=" . urlencode($apiKey));
        curl_setopt_array($stCh, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
        $stResp = curl_exec($stCh);
        $stHttpCode = (int)curl_getinfo($stCh, CURLINFO_HTTP_CODE);
        $stErr = waCurlFailureText($stCh, $stResp, $stHttpCode);
        curl_close($stCh);
        $stData = $stResp ? json_decode($stResp, true) : null;
        if (!$stData || !($stData['isReady'] ?? false)) {
            $errors[] = ($stHttpCode >= 200 && $stHttpCode < 300)
                ? "Session $sid not ready"
                : "Session $sid status HTTP $stHttpCode: " . substr($stErr, 0, 200);
            continue;
        }

        // Caption: info waktu Siap Jemput dihitung ulang sesaat sebelum WA benar-benar dikirim.
        $sendPayload = isset($deliveryPayload['_ready_pickup_job_id'])
            ? readyPickupPrepareWaPayload(getDB(), $deliveryPayload)
            : $deliveryPayload;
        unset($sendPayload['_preferred_session']);
        unset($sendPayload['_strict_session']);
        unset($sendPayload['_session_candidates']);
        unset($sendPayload['_customer_message_kind']);
        $sendPayload['api_key'] = $apiKey;
        // WA bot versi baru membaca fromSession, sedangkan sebagian helper lama
        // masih memakai session. Kirim keduanya agar semua endpoint konsisten.
        $sendPayload['session'] = $sid;
        $sendPayload['fromSession'] = $sid;
        $ch = curl_init($botUrl . jobWaStageEndpoint($endpoint, $sendPayload));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($sendPayload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 90,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $msg = waCurlFailureText($ch, $resp, (int)$httpCode);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            $decoded = json_decode((string)$resp, true);
            if (!empty($sendPayload['_job_wa_token']) && empty($decoded['messageId'])) {
                return ['ok'=>false,'buffered'=>false,'session'=>$sid,'error'=>'Hasil kirim WA perlu diperiksa sebelum mencoba ulang'];
            }
            $queued = is_array($decoded) && (($decoded['status'] ?? '') === 'queued' || !empty($decoded['queueId']));
            $instruction = waQcSendProductionInstruction(
                $botUrl, $apiKey, $qcRoute, $qcOrder, is_array($decoded) ? $decoded : null, $preferredSession, $stageToken
            );
            return ['ok' => !$queued, 'session' => $sid, 'response' => $decoded, 'buffered' => $queued,
                'manual_forward' => (bool)($qcRoute['manual_forward'] ?? false),
                'handoff_target' => !empty($qcRoute['manual_forward']) ? $qcRoute['target_number'] : null,
                'handoff_instruction' => $instruction];
        }
        if (!empty($qcRoute['manual_forward']) && $httpCode >= 400 && $httpCode < 500 && isWaPermanentTargetError($msg)) {
            // Caption: admin dapat memperbaiki nomor titipan dari WA Sales lalu mencoba foto yang sama lagi.
            $errors[] = 'Nomor tujuan titipan ditolak WhatsApp. Periksa nomor di Pengaturan WA Sales.';
            break;
        }
        if ((!empty($sendPayload['_job_wa_token']) && in_array((int)$httpCode,[403,404,409,422],true))
            || ($httpCode >= 400 && $httpCode < 500 && isWaPermanentTargetError($msg))) {
            return ['ok' => false, 'session' => $sid, 'response' => json_decode((string)$resp, true), 'buffered' => false, 'error' => $msg];
        }
        $errors[] = "Session $sid HTTP $httpCode: " . substr($msg ?: (string)$resp, 0, 200);
    }

    // Semua session gagal → simpan ke buffer WaPendingMessages
    try {
        $pdo = getDB();
        $bufferPayload = $payload;
        if ($preferredSession) $bufferPayload['_preferred_session'] = $preferredSession;
        $encodedPayload = json_encode($bufferPayload);
        $bufferContext = $context !== '' ? substr($context, 0, 250) : null;
        $lastErr = substr(implode(' | ', array_slice($errors, -8)) ?: 'No WA session available', 0, 250);
        // Caption: lock dan perbandingan payload mencegah klik ulang membuat
        // antrean identik, tetapi media berbeda pada job yang sama tetap tersimpan.
        $dedupeLock = 'wa_pending_' . substr(hash('sha256', $stageToken ?: $endpoint . "\0" . ($bufferContext ?? '') . "\0" . $encodedPayload), 0, 40);
        $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 3)');
        $lockStmt->execute([$dedupeLock]);
        $lockAcquired = (int)$lockStmt->fetchColumn() === 1;
        if (!$lockAcquired) {
            throw new RuntimeException('Antrean WA sedang diproses; silakan coba lagi.');
        }
        try {
            $existingStmt = $pdo->prepare(
                "SELECT id, payload FROM WaPendingMessages
                 WHERE endpoint=? AND context <=> ? AND status='pending'
                 ORDER BY id DESC"
            );
            $existingStmt->execute([$endpoint, $bufferContext]);
            $existingId = $stageToken ? (jobWaStageUndo($pdo)?->pendingId($stageToken) ?? 0) : 0;
            foreach ($existingStmt->fetchAll(PDO::FETCH_ASSOC) as $pendingRow) {
                $pendingPayload = json_decode((string)($pendingRow['payload'] ?? ''), true);
                if (is_array($pendingPayload) && $pendingPayload == $bufferPayload) {
                    $existingId = (int)$pendingRow['id'];
                    break;
                }
            }
            if ($existingId > 0) {
                if (!empty($payload['_job_wa_token'])) jobWaStageUndo($pdo)?->attachPending($payload['_job_wa_token'],$existingId);
                return [
                    'ok' => false,
                    'session' => '',
                    'response' => null,
                    'buffered' => true,
                    'pending_id' => $existingId,
                    'deduplicated' => true,
                    'error' => $lastErr,
                ];
            }

            $stmt = $pdo->prepare(
                "INSERT INTO WaPendingMessages (endpoint, payload, context, last_error) VALUES (?, ?, ?, ?)"
            );
            $stmt->execute([$endpoint, $encodedPayload, $bufferContext, $lastErr]);
            $pendingId = (int)$pdo->lastInsertId();
            if (!empty($payload['_job_wa_token'])) jobWaStageUndo($pdo)?->attachPending($payload['_job_wa_token'],$pendingId);
            return [
                'ok' => false,
                'session' => '',
                'response' => null,
                'buffered' => true,
                'pending_id' => $pendingId,
                'deduplicated' => false,
                'error' => $lastErr,
            ];
        } finally {
            if ($lockAcquired) {
                $releaseStmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $releaseStmt->execute([$dedupeLock]);
            }
        }
    } catch (Exception $e) {
        return ['ok' => false, 'session' => '', 'response' => null, 'buffered' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Retry satu pesan pending dari WaPendingMessages.
 */
function retryPendingWa(PDO $pdo, int $id): array {
    $stmt = $pdo->prepare("SELECT * FROM WaPendingMessages WHERE id = ? AND status = 'pending' LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) return ['ok' => false, 'error' => 'Not found or already sent'];
    $payload = json_decode($row['payload'], true) ?: [];
    $context = (string)($row['context'] ?? '');
    $qcInstruction = $row['endpoint'] === '/send-message' && str_starts_with($context, 'Instruksi titipan QC ');
    if (!$qcInstruction && waQcProductionOrder($row['endpoint'], $context, $payload) === null) {
        return retryPendingWaRow($pdo, $id, $row, $payload);
    }

    // Caption: retry tunggal dan massal tidak boleh mengirim bagian QC yang sama bersamaan.
    $lock = 'wa_pending_qc_' . $id;
    $acquire = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $acquire->execute([$lock]);
    if ((int)$acquire->fetchColumn() !== 1) return ['ok' => false, 'error' => 'Foto QC sedang diproses.'];
    try {
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) return ['ok' => false, 'error' => 'Foto QC sudah diproses.'];
        return retryPendingWaRow($pdo, $id, $row, json_decode($row['payload'], true) ?: []);
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}

/** Caption: pengiriman awal dan retry memakai aturan QC yang sama dengan sumber antrean tetap utuh. */
function retryPendingWaRow(PDO $pdo, int $id, array $row, array $payload): array {
    $waConfig = [];
    if (file_exists(SETTINGS_FILE)) $waConfig = json_decode(file_get_contents(SETTINGS_FILE), true) ?: [];
    $botUrl = rtrim($waConfig['wa_bot_url'] ?? 'http://127.0.0.1:3001', '/');
    $apiKey = $waConfig['wa_api_key'] ?? $GLOBALS['jobCfg']('WA_API_KEY', '');

    $stageToken = $payload['_job_wa_token'] ?? '';
    if ($stageToken && jobWaStageUndo($pdo) && !jobWaStageUndo($pdo)->canQueue($stageToken)) {
        $reason = 'Paket WA dibatalkan atau perlu diperiksa';
        $pdo->prepare("UPDATE WaPendingMessages SET status='failed',last_error=? WHERE id=? AND status='pending'")->execute([$reason,$id]);
        return ['ok'=>false,'skipped'=>true,'error'=>$reason];
    }
    // Caption: retry tunggal maupun massal harus menunggu balasan cutting lebih dahulu.
    $afterPendingId = (int)($payload['_after_wa_pending_id'] ?? 0);
    if ($afterPendingId > 0) {
        $previous = $pdo->prepare('SELECT status FROM WaPendingMessages WHERE id=?');
        $previous->execute([$afterPendingId]);
        $previousStatus = $previous->fetchColumn();
        if ($previousStatus === 'pending') {
            return ['ok' => false, 'error' => 'Menunggu balasan cutting dikirim.'];
        }
        if ($previousStatus !== 'sent') {
            $reason = 'Dibatalkan: balasan cutting tidak terkirim.';
            $pdo->prepare("UPDATE WaPendingMessages SET status='failed',last_error=? WHERE id=? AND status='pending'")
                ->execute([$reason, $id]);
            return ['ok' => false, 'skipped' => true, 'error' => $reason];
        }
        unset($payload['_after_wa_pending_id']);
    }
    // Caption: retry lama dibatalkan sebelum menyentuh WA bot bila pelanggan sudah dikecualikan.
    if (customerMessagePendingBlocked($row, $payload)) {
        $reason = 'Dibatalkan: Helmi tidak menerima Nota atau pesan ulasan';
        $pdo->prepare("UPDATE WaPendingMessages SET status='failed', attempts=attempts+1, last_error=? WHERE id=?")
            ->execute([$reason, $id]);
        return ['ok' => true, 'skipped' => true, 'reason' => 'customer_excluded'];
    }
    $preferredSession = $payload['_preferred_session'] ?? null;
    $strictSession = !empty($payload['_strict_session']);
    $sessionCandidates = waExplicitSessionCandidates($payload['_session_candidates'] ?? null);
    unset($payload['_preferred_session']);
    unset($payload['_strict_session']);
    unset($payload['_session_candidates']);
    unset($payload['_customer_message_kind']);
    $sessions = ($strictSession && $preferredSession)
        ? [$preferredSession]
        : ($sessionCandidates ?: getWaSessionOrder($preferredSession));
    $errors = [];
    $qcRoute = null;
    $qcOrder = waQcProductionOrder($row['endpoint'], (string)($row['context'] ?? ''), $payload);
    if ($qcOrder !== null) {
        // Caption: antrean lama memilih ulang penerima sehingga WA Utama tetap bisa menitipkan foto setelah sales offline.
        try {
            [$qcRoute, $payload] = waQcProductionDelivery(
                $pdo, $botUrl, $apiKey, (string)$preferredSession, $payload, $qcOrder, $waConfig
            );
            $sessions = [$qcRoute['session']];
        } catch (RuntimeException $error) {
            $sessions = [];
            $errors[] = $error->getMessage();
        }
    }
    foreach ($sessions as $sid) {
        $stCh = curl_init("{$botUrl}/sessions/" . urlencode($sid) . "/status?api_key=" . urlencode($apiKey));
        curl_setopt_array($stCh, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
        $stResp = curl_exec($stCh);
        $stHttpCode = (int)curl_getinfo($stCh, CURLINFO_HTTP_CODE);
        $stErr = waCurlFailureText($stCh, $stResp, $stHttpCode);
        curl_close($stCh);
        $stData = $stResp ? json_decode($stResp, true) : null;
        if (!$stData || !($stData['isReady'] ?? false)) {
            $errors[] = ($stHttpCode >= 200 && $stHttpCode < 300)
                ? "Session $sid not ready"
                : "Session $sid status HTTP $stHttpCode: " . substr($stErr, 0, 200);
            continue;
        }

        // Caption: antrean lama tidak boleh mengirim jam jemput yang sudah kedaluwarsa.
        $sendPayload = readyPickupPrepareWaPayload($pdo, $payload);
        $sendPayload['api_key'] = $apiKey;
        $sendPayload['session'] = $sid;
        $sendPayload['fromSession'] = $sid;
        $ch = curl_init($botUrl . jobWaStageEndpoint($row['endpoint'], $sendPayload));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($sendPayload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 90,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $msg = waCurlFailureText($ch, $resp, (int)$httpCode);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            $reply = json_decode((string)$resp, true);
            if (!empty($sendPayload['_job_wa_token']) && empty($reply['messageId'])) {
                $msg = 'Hasil kirim WA perlu diperiksa';
                $pdo->prepare("UPDATE WaPendingMessages SET status='failed',last_error=? WHERE id=? AND status='pending'")->execute([$msg,$id]);
                return ['ok'=>false,'error'=>$msg,'permanent'=>true];
            }
            $pdo->prepare("UPDATE WaPendingMessages SET status='sent', sent_at=NOW(), attempts=attempts+1, last_error=NULL WHERE id=?")->execute([$id]);
            $instruction = waQcSendProductionInstruction(
                $botUrl, $apiKey, $qcRoute, $qcOrder, is_array($reply) ? $reply : null, $preferredSession, $stageToken
            );
            return ['ok' => true, 'session' => $sid, 'manual_forward' => (bool)($qcRoute['manual_forward'] ?? false),
                'buffered' => $qcRoute !== null && (($reply['status'] ?? '') === 'queued' || !empty($reply['queueId'])),
                'handoff_instruction' => $instruction];
        }
        if (!empty($sendPayload['_job_wa_token']) && (int)$httpCode === 409) {
            $reply = json_decode((string)$resp,true);
            $cancelled = ($reply['state'] ?? '') === 'blocked' || ($reply['state'] ?? '') === 'cancelled';
            $pdo->prepare("UPDATE WaPendingMessages SET status='failed',last_error=? WHERE id=? AND status='pending'")->execute([$msg,$id]);
            return ['ok'=>$cancelled,'skipped'=>$cancelled,'error'=>$msg,'permanent'=>true];
        }
        if ($httpCode >= 400 && $httpCode < 500 && isWaPermanentTargetError($msg)) {
            if (!empty($qcRoute['manual_forward'])) {
                $errors[] = 'Nomor tujuan titipan ditolak WhatsApp. Periksa nomor di Pengaturan WA Sales.';
                break;
            }
            $pdo->prepare("UPDATE WaPendingMessages SET status='failed', attempts=attempts+1, last_error=? WHERE id=?")->execute([substr($msg, 0, 250), $id]);
            return ['ok' => false, 'error' => $msg, 'permanent' => true];
        }
        $errors[] = "Session $sid HTTP $httpCode: " . substr($msg ?: (string)$resp, 0, 200);
    }
    $lastErr = substr(implode(' | ', array_slice($errors, -8)) ?: 'All sessions still offline', 0, 250);
    $pdo->prepare("UPDATE WaPendingMessages SET attempts=attempts+1, last_error=? WHERE id=?")->execute([$lastErr, $id]);
    return ['ok' => false, 'error' => $lastErr];
}

/**
 * Notify SSE server setelah mutasi data.
 * Non-blocking: timeout 100ms, gagal = silent (fallback polling tetap jalan).
 */
function notifySSE(string $event, array $data = []): void {
    $payload = json_encode(['event' => $event, 'data' => $data]);
    $ctx = stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => "Content-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\n",
        'content' => $payload,
        'timeout' => 0.1,
    ]]);
    @file_get_contents('http://127.0.0.1:3005/notify', false, $ctx);
}

/**
 * Sync job data ke mitra DB jika sales_name punya mapping di mitra_tables.
 * Dipanggil setelah job create/update/delete di Dashboard_BCM.
 * Non-fatal: gagal = silent.
 */
/**
 * Update/insert Clients omset berdasarkan phone dari job.
 * Dipanggil setelah nota dibuat/diupdate/dihapus.
 */
function syncClientOmset(PDO $pdo, int $jobId): void {
    try {
        $j = $pdo->prepare("SELECT customer_phone, customer_name, customer_address FROM JobDetails WHERE id = ?");
        $j->execute([$jobId]);
        $job = $j->fetch(PDO::FETCH_ASSOC);
        if (!$job || empty($job['customer_phone'])) return;
        $phone = $job['customer_phone'];

        // Cek apakah sudah ada di Clients
        $exists = $pdo->prepare("SELECT id FROM Clients WHERE phone = ? LIMIT 1");
        $exists->execute([$phone]);
        $clientId = $exists->fetchColumn();

        // Hitung ulang omset + nota count
        $calc = $pdo->prepare("SELECT COUNT(*) as cnt, COALESCE(SUM(GREATEST(0, total_price - COALESCE(diskon,0))),0) as omset, MAX(createdAt) as last_at FROM JobDetails WHERE customer_phone = ? AND status != 'DELETE'");
        $calc->execute([$phone]);
        $stats = $calc->fetch(PDO::FETCH_ASSOC);

        if ($clientId) {
            $pdo->prepare("UPDATE Clients SET total_omset=?, total_nota=?, last_order_at=?, updatedAt=NOW() WHERE id=?")
                ->execute([$stats['omset'], $stats['cnt'], $stats['last_at'], $clientId]);
        } else {
            $pdo->prepare("INSERT INTO Clients (name, phone, address, is_reseller, total_omset, total_nota, last_order_at, createdAt, updatedAt) VALUES (?,?,?,0,?,?,?,NOW(),NOW())")
                ->execute([$job['customer_name'], $phone, $job['customer_address'], $stats['omset'], $stats['cnt'], $stats['last_at']]);
        }
    } catch (Exception $e) { /* silent */ }
}

function getShopDB(bool $ensure = true): ?PDO {
    static $pdo = null;
    static $schemaReady = false;

    try {
        if ($ensure) {
            $root = new PDO(
                "mysql:host=" . DB_HOST . ";charset=utf8mb4",
                DB_USER,
                DB_PASS,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
            $root->exec("CREATE DATABASE IF NOT EXISTS `" . SHOP_DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }

        if ($pdo === null) {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . SHOP_DB_NAME . ";charset=utf8mb4",
                DB_USER,
                DB_PASS,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
        }

        if ($ensure && !$schemaReady) {
            ensureShopSchema($pdo);
            $schemaReady = true;
        }

        return $pdo;
    } catch (Throwable $e) {
        return null;
    }
}

function ensureShopSchema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS accounts (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        client_id       INT NULL,
        dashboard_user_id INT NULL,
        name            VARCHAR(180) NOT NULL,
        username        VARCHAR(80) NOT NULL,
        password_hash   VARCHAR(255) NOT NULL,
        phone           VARCHAR(60) NULL,
        email           VARCHAR(180) NULL,
        address         TEXT NULL,
        allow_tempo     TINYINT(1) NOT NULL DEFAULT 0,
        wa_notify_targets TEXT NULL,
        status          ENUM('active','inactive','delete') NOT NULL DEFAULT 'active',
        last_login_at   DATETIME NULL,
        created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_shop_account_username (username),
        KEY idx_shop_account_phone (phone),
        KEY idx_shop_account_client (client_id),
        KEY idx_shop_account_dashboard_user (dashboard_user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    try {
        $col = $pdo->query("SHOW COLUMNS FROM accounts LIKE 'dashboard_user_id'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) {
            $pdo->exec("ALTER TABLE accounts ADD COLUMN dashboard_user_id INT NULL AFTER client_id, ADD KEY idx_shop_account_dashboard_user (dashboard_user_id)");
        }
        $col = $pdo->query("SHOW COLUMNS FROM accounts LIKE 'allow_tempo'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) {
            $pdo->exec("ALTER TABLE accounts ADD COLUMN allow_tempo TINYINT(1) NOT NULL DEFAULT 0 AFTER address");
        }
        $col = $pdo->query("SHOW COLUMNS FROM accounts LIKE 'wa_notify_targets'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) {
            $pdo->exec("ALTER TABLE accounts ADD COLUMN wa_notify_targets TEXT NULL AFTER allow_tempo");
        }
    } catch (Throwable $e) {}

    $pdo->exec("CREATE TABLE IF NOT EXISTS categories (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        name        VARCHAR(120) NOT NULL,
        slug        VARCHAR(140) NOT NULL,
        sort_order  INT NOT NULL DEFAULT 0,
        is_active   TINYINT(1) NOT NULL DEFAULT 1,
        created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_shop_category_slug (slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    try {
        $categoryCount = (int)$pdo->query("SELECT COUNT(*) FROM categories")->fetchColumn();
        if ($categoryCount === 0) {
            $defaults = [
                ['Gril', 'gril', 10],
                ['Bracket', 'bracket', 20],
                ['Flybar', 'flybar', 30],
                ['Cantolan', 'cantolan', 40],
                ['Titanium', 'titanium', 50],
                ['Paket Tertentu', 'paket-tertentu', 60],
            ];
            $stmt = $pdo->prepare("INSERT INTO categories (name, slug, sort_order, is_active) VALUES (?,?,?,1)");
            foreach ($defaults as $cat) $stmt->execute($cat);
        }
    } catch (Throwable $e) {}

    $pdo->exec("CREATE TABLE IF NOT EXISTS products (
        id              INT AUTO_INCREMENT PRIMARY KEY,
        category_id     INT NULL,
        name            VARCHAR(180) NOT NULL,
        slug            VARCHAR(220) NOT NULL,
        sku             VARCHAR(80) NULL,
        price           DECIMAL(15,2) NOT NULL DEFAULT 0,
        sale_price      DECIMAL(15,2) NULL,
        description     MEDIUMTEXT NULL,
        custom_enabled  TINYINT(1) NOT NULL DEFAULT 1,
        default_panjang_cm DECIMAL(10,2) NULL,
        default_lebar_cm   DECIMAL(10,2) NULL,
        default_sizes_json JSON NULL,
        is_active       TINYINT(1) NOT NULL DEFAULT 1,
        sort_order      INT NOT NULL DEFAULT 0,
        primary_image   VARCHAR(500) NULL,
        master_svg_url  VARCHAR(500) NULL,
        master_svg_name VARCHAR(220) NULL,
        master_svgs_json JSON NULL,
        created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_shop_product_slug (slug),
        KEY idx_shop_product_category (category_id),
        KEY idx_shop_product_active (is_active, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    try {
        $col = $pdo->query("SHOW COLUMNS FROM products LIKE 'master_svg_url'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE products ADD COLUMN master_svg_url VARCHAR(500) NULL AFTER primary_image");
        $col = $pdo->query("SHOW COLUMNS FROM products LIKE 'master_svg_name'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE products ADD COLUMN master_svg_name VARCHAR(220) NULL AFTER master_svg_url");
        $col = $pdo->query("SHOW COLUMNS FROM products LIKE 'master_svgs_json'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE products ADD COLUMN master_svgs_json JSON NULL AFTER master_svg_name");
        $col = $pdo->query("SHOW COLUMNS FROM products LIKE 'default_panjang_cm'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE products ADD COLUMN default_panjang_cm DECIMAL(10,2) NULL AFTER custom_enabled");
        $col = $pdo->query("SHOW COLUMNS FROM products LIKE 'default_lebar_cm'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE products ADD COLUMN default_lebar_cm DECIMAL(10,2) NULL AFTER default_panjang_cm");
        $col = $pdo->query("SHOW COLUMNS FROM products LIKE 'default_sizes_json'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE products ADD COLUMN default_sizes_json JSON NULL AFTER default_lebar_cm");
    } catch (Throwable $e) {}

    $pdo->exec("CREATE TABLE IF NOT EXISTS product_options (
        id           INT AUTO_INCREMENT PRIMARY KEY,
        product_id   INT NOT NULL,
        name         VARCHAR(120) NOT NULL,
        option_type  ENUM('variant','addon','text','number') NOT NULL DEFAULT 'variant',
        values_json  JSON NULL,
        price_delta  DECIMAL(15,2) NOT NULL DEFAULT 0,
        is_required  TINYINT(1) NOT NULL DEFAULT 0,
        is_active    TINYINT(1) NOT NULL DEFAULT 1,
        sort_order   INT NOT NULL DEFAULT 0,
        created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_shop_option_product (product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS product_images (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        product_id  INT NOT NULL,
        image_url   VARCHAR(500) NOT NULL,
        sort_order  INT NOT NULL DEFAULT 0,
        created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_shop_image_product (product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS product_specs (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        product_id  INT NOT NULL,
        spec_key    VARCHAR(120) NOT NULL,
        spec_value  TEXT NULL,
        sort_order  INT NOT NULL DEFAULT 0,
        KEY idx_shop_spec_product (product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS product_faqs (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        product_id  INT NOT NULL,
        question    VARCHAR(255) NOT NULL,
        answer      TEXT NULL,
        sort_order  INT NOT NULL DEFAULT 0,
        KEY idx_shop_faq_product (product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS carts (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        account_id  INT NOT NULL,
        status      ENUM('open','checked_out','abandoned') NOT NULL DEFAULT 'open',
        created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_shop_cart_account (account_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS cart_items (
        id               INT AUTO_INCREMENT PRIMARY KEY,
        cart_id          INT NOT NULL,
        product_id       INT NOT NULL,
        qty              INT NOT NULL DEFAULT 1,
        option_snapshot  JSON NULL,
        custom_note      TEXT NULL,
        file_urls        JSON NULL,
        unit_price       DECIMAL(15,2) NOT NULL DEFAULT 0,
        total_price      DECIMAL(15,2) NOT NULL DEFAULT 0,
        created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_shop_cart_item_cart (cart_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $submissionStatusEnum = "ENUM('submitted','waiting_payment','payment_pending','payment_paid','imported_sq','imported_job','siap_jemput','mitra_synced','payment_failed','payment_expired','cancelled')";

    $pdo->exec("CREATE TABLE IF NOT EXISTS submissions (
        id                   INT AUTO_INCREMENT PRIMARY KEY,
        account_id           INT NOT NULL,
        external_request_id  INT NULL,
        imported_sq_id       INT NULL,
        imported_job_id      INT NULL,
        checkout_code        VARCHAR(40) NOT NULL,
        customer_snapshot    JSON NULL,
        items_json           JSON NULL,
        attachments_json     JSON NULL,
        payment_method       VARCHAR(30) NULL,
        dp_amount            DECIMAL(15,2) NOT NULL DEFAULT 0,
        payment_proof_url    VARCHAR(500) NULL,
        subtotal             DECIMAL(15,2) NOT NULL DEFAULT 0,
        status               {$submissionStatusEnum} NOT NULL DEFAULT 'submitted',
        cancel_fee           DECIMAL(15,2) NOT NULL DEFAULT 0,
        cancelled_at         DATETIME NULL,
        cancel_reason        TEXT NULL,
        created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_shop_checkout_code (checkout_code),
        KEY idx_shop_submission_account (account_id, created_at),
        KEY idx_shop_submission_external (external_request_id),
        KEY idx_shop_submission_sq (imported_sq_id),
        KEY idx_shop_submission_job (imported_job_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    try {
        $col = $pdo->query("SHOW COLUMNS FROM submissions LIKE 'payment_method'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE submissions ADD COLUMN payment_method VARCHAR(30) NULL AFTER attachments_json");
        $col = $pdo->query("SHOW COLUMNS FROM submissions LIKE 'dp_amount'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE submissions ADD COLUMN dp_amount DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER payment_method");
        $col = $pdo->query("SHOW COLUMNS FROM submissions LIKE 'payment_proof_url'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE submissions ADD COLUMN payment_proof_url VARCHAR(500) NULL AFTER dp_amount");
        $col = $pdo->query("SHOW COLUMNS FROM submissions LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        $type = strtolower((string)($col['Type'] ?? ''));
        if ($col && (!str_contains($type, "'waiting_payment'") || !str_contains($type, "'payment_expired'"))) {
            $pdo->exec("ALTER TABLE submissions MODIFY status {$submissionStatusEnum} NOT NULL DEFAULT 'submitted'");
        }
        $col = $pdo->query("SHOW COLUMNS FROM submissions LIKE 'cancel_fee'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE submissions ADD COLUMN cancel_fee DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER status");
        $col = $pdo->query("SHOW COLUMNS FROM submissions LIKE 'cancelled_at'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE submissions ADD COLUMN cancelled_at DATETIME NULL AFTER cancel_fee");
        $col = $pdo->query("SHOW COLUMNS FROM submissions LIKE 'cancel_reason'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE submissions ADD COLUMN cancel_reason TEXT NULL AFTER cancelled_at");
    } catch (Throwable $e) {}

    $pdo->exec("CREATE TABLE IF NOT EXISTS payment_intents (
        id                      INT AUTO_INCREMENT PRIMARY KEY,
        submission_id           INT NOT NULL,
        account_id              INT NOT NULL,
        checkout_code           VARCHAR(40) NOT NULL,
        provider                VARCHAR(40) NOT NULL DEFAULT 'midtrans',
        provider_order_id       VARCHAR(120) NOT NULL,
        provider_transaction_id VARCHAR(120) NULL,
        method                  VARCHAR(30) NOT NULL DEFAULT 'qris',
        amount                  DECIMAL(15,2) NOT NULL DEFAULT 0,
        status                  ENUM('pending','paid','expired','failed','cancelled') NOT NULL DEFAULT 'pending',
        qr_url                  VARCHAR(700) NULL,
        deeplink_url            VARCHAR(700) NULL,
        raw_request             JSON NULL,
        raw_response            JSON NULL,
        raw_notification        JSON NULL,
        expires_at              DATETIME NULL,
        paid_at                 DATETIME NULL,
        created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_shop_payment_provider_order (provider, provider_order_id),
        KEY idx_shop_payment_submission (submission_id),
        KEY idx_shop_payment_account (account_id, created_at),
        KEY idx_shop_payment_status (status, updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS mitra_sync_logs (
        id                   INT AUTO_INCREMENT PRIMARY KEY,
        job_id               INT NOT NULL,
        submission_id        INT NULL,
        external_request_id  INT NULL,
        status               ENUM('pending','success','failed','skipped') NOT NULL DEFAULT 'pending',
        attempt_count        INT NOT NULL DEFAULT 0,
        http_code            INT NULL,
        error_message        TEXT NULL,
        response_body        MEDIUMTEXT NULL,
        synced_at            DATETIME NULL,
        last_attempt_at      DATETIME NULL,
        created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_shop_mitra_job (job_id),
        KEY idx_shop_mitra_status (status, updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS wa_notifications (
        id             INT AUTO_INCREMENT PRIMARY KEY,
        job_id         INT NOT NULL,
        submission_id  INT NULL,
        event_key      VARCHAR(180) NOT NULL,
        target         VARCHAR(180) NOT NULL,
        message_hash   CHAR(64) NOT NULL,
        status         ENUM('pending','sent','buffered','failed') NOT NULL DEFAULT 'pending',
        wa_session     VARCHAR(80) NULL,
        error_message  TEXT NULL,
        created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_shop_wa_job_event (job_id, event_key),
        KEY idx_shop_wa_status (status, updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function shopSlugify(string $value, string $fallback = 'item'): string {
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $value), '-'));
    return $slug ?: $fallback;
}

function shopNormalizePhone(string $phone): string {
    $phone = preg_replace('/\D+/', '', $phone);
    if (str_starts_with($phone, '0')) $phone = '62' . substr($phone, 1);
    return $phone;
}

function shopLinkSqFromExternalRequest(int $externalRequestId, int $sqId): void {
    if (!$externalRequestId || !$sqId) return;
    $shop = getShopDB();
    if (!$shop) return;
    try {
        $shop->prepare("UPDATE submissions SET imported_sq_id=?, status='imported_sq', updated_at=NOW() WHERE external_request_id=?")
            ->execute([$sqId, $externalRequestId]);
    } catch (Throwable $e) {}
}

function shopLinkJobFromSq(PDO $dashboardPdo, int $sqId, int $jobId): void {
    if (!$sqId || !$jobId) return;
    $shop = getShopDB();
    if (!$shop) return;

    try {
        $shop->prepare("UPDATE submissions SET imported_job_id=?, status='imported_job', updated_at=NOW() WHERE imported_sq_id=?")
            ->execute([$jobId, $sqId]);

        $stmt = $dashboardPdo->prepare("SELECT ukuran_items FROM SalesQuotations WHERE id=? LIMIT 1");
        $stmt->execute([$sqId]);
        $raw = (string)($stmt->fetchColumn() ?: '');
        $parsed = json_decode($raw, true);
        $externalId = is_array($parsed) ? (int)($parsed['external_request_id'] ?? 0) : 0;
        if ($externalId) {
            $shop->prepare("UPDATE submissions SET imported_sq_id=COALESCE(imported_sq_id, ?), imported_job_id=?, status='imported_job', updated_at=NOW() WHERE external_request_id=?")
                ->execute([$sqId, $jobId, $externalId]);
        }
    } catch (Throwable $e) {}
}

function shopFindOriginForJob(PDO $dashboardPdo, int $jobId): ?array {
    if (!$jobId) return null;
    $shop = getShopDB();
    if (!$shop) return null;

    try {
        $stmt = $shop->prepare("SELECT * FROM submissions WHERE imported_job_id=? LIMIT 1");
        $stmt->execute([$jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;

        $sq = $dashboardPdo->prepare("SELECT id, ukuran_items FROM SalesQuotations WHERE converted_jo_id=? AND status != 'DELETE' ORDER BY id DESC LIMIT 1");
        $sq->execute([$jobId]);
        $sqRow = $sq->fetch(PDO::FETCH_ASSOC);
        if (!$sqRow) return null;

        $sqId = (int)$sqRow['id'];
        $raw = json_decode((string)($sqRow['ukuran_items'] ?? ''), true);
        $externalId = is_array($raw) ? (int)($raw['external_request_id'] ?? 0) : 0;

        if ($externalId) {
            $shop->prepare("UPDATE submissions SET imported_sq_id=COALESCE(imported_sq_id, ?), imported_job_id=?, status='imported_job', updated_at=NOW() WHERE external_request_id=?")
                ->execute([$sqId, $jobId, $externalId]);
        } else {
            $shop->prepare("UPDATE submissions SET imported_job_id=?, status='imported_job', updated_at=NOW() WHERE imported_sq_id=?")
                ->execute([$jobId, $sqId]);
        }

        $stmt = $shop->prepare("SELECT * FROM submissions WHERE imported_job_id=? LIMIT 1");
        $stmt->execute([$jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function shopParseWaNotifyTargets($raw): array {
    if (is_array($raw)) {
        $parts = $raw;
    } else {
        $parts = preg_split('/[\r\n,;]+/', (string)$raw) ?: [];
    }
    $out = [];
    foreach ($parts as $part) {
        $target = trim((string)$part);
        if ($target === '') continue;
        $target = trim($target, "\"'` ");
        if ($target === '') continue;
        if (strpos($target, '@') !== false) {
            $normalized = preg_replace('/\s+/', '', $target);
        } else {
            $digits = preg_replace('/[^0-9]/', '', $target);
            if ($digits === '') continue;
            if (str_starts_with($digits, '0')) {
                $digits = '62' . substr($digits, 1);
            } elseif (str_starts_with($digits, '8')) {
                $digits = '62' . $digits;
            }
            $normalized = $digits;
        }
        if ($normalized && !in_array($normalized, $out, true)) $out[] = $normalized;
    }
    return $out;
}

function shopWaNotifyTargetsForJob(PDO $dashboardPdo, int $jobId): array {
    $origin = shopFindOriginForJob($dashboardPdo, $jobId);
    if (!$origin || empty($origin['account_id'])) return [];
    $shop = getShopDB();
    if (!$shop) return [];
    try {
        $stmt = $shop->prepare("SELECT wa_notify_targets FROM accounts WHERE id=? LIMIT 1");
        $stmt->execute([(int)$origin['account_id']]);
        return shopParseWaNotifyTargets($stmt->fetchColumn() ?: '');
    } catch (Throwable $e) {
        return [];
    }
}

function shopSendWaToNotifyTargets(PDO $dashboardPdo, int $jobId, string $botUrl, string $apiKey, string $endpoint, array $payload, string $context = '', ?string $preferredSession = null, ?int $waStageId = null): array {
    $targets = shopWaNotifyTargetsForJob($dashboardPdo, $jobId);
    $sent = 0;
    $buffered = 0;
    $failed = 0;
    $errors = [];
    foreach ($targets as $target) {
        $sendPayload = $payload;
        $sendPayload['number'] = $target;
        if ($preferredSession) $sendPayload['_strict_session'] = true;
        if ($waStageId) $sendPayload = jobWaStageUndo($dashboardPdo)?->track($waStageId,'shop_penerima_tambahan',$sendPayload,false) ?? $sendPayload;
        $r = sendWaToGrup($botUrl, $apiKey, $endpoint, $sendPayload, trim($context . ' ' . $target), $preferredSession);
        if (!empty($r['ok'])) $sent++;
        elseif (!empty($r['buffered'])) $buffered++;
        else {
            $failed++;
            if (!empty($r['error'])) $errors[] = $target . ': ' . $r['error'];
        }
    }
    return [
        'targets' => $targets,
        'sent' => $sent,
        'buffered' => $buffered,
        'failed' => $failed,
        'errors' => $errors,
    ];
}

function shopWaNotificationConfig(PDO $dashboardPdo): array {
    $cfgFn = $GLOBALS['jobCfg'] ?? null;
    $defaults = [
        'grup_shop' => '',
        'grup_produksi' => '',
        'wa_api_key' => getenv('WA_API_KEY') ?: (is_callable($cfgFn) ? $cfgFn('WA_API_KEY', '') : ''),
        'wa_bot_url' => 'http://127.0.0.1:3001',
        'base_url' => 'https://job.barokahcncmadura.my.id',
    ];
    $saved = [];
    if (defined('SETTINGS_FILE') && is_file(SETTINGS_FILE)) {
        $decoded = json_decode((string)file_get_contents(SETTINGS_FILE), true);
        if (is_array($decoded)) $saved = $decoded;
    }
    $cfg = array_merge($defaults, $saved);
    try {
        $base = trim((string)($dashboardPdo->query("SELECT value FROM Settings WHERE `key`='shop_public_base_url' LIMIT 1")->fetchColumn() ?: ''));
        if ($base !== '') $cfg['base_url'] = $base;
    } catch (Throwable $e) {}
    return $cfg;
}

function shopWaNotificationTarget(array $cfg): string {
    $raw = trim((string)($cfg['grup_shop'] ?? ''));
    if ($raw === '') $raw = trim((string)($cfg['shop_group'] ?? ''));
    if ($raw === '') return '';
    $targets = shopParseWaNotifyTargets($raw);
    return $targets[0] ?? $raw;
}

function shopWaShouldNotifyEvent(string $event, array $job, array $meta = []): bool {
    if ($event === 'created') return true;
    if ($event === 'status') {
        $toStatus = strtoupper(trim((string)($meta['to_status'] ?? $meta['status'] ?? $job['status'] ?? '')));
        return in_array($toStatus, ['REVIEW_DESAIN', 'SIAP_JEMPUT', 'DALAM_PENGANTARAN', 'SELESAI'], true);
    }
    return false;
}

function shopWaStatusLabel(string $status): string {
    $labels = [
        'DP_MASUK' => 'DP Masuk',
        'PROSES_DESAIN' => 'Proses Desain',
        'REVIEW_DESAIN' => 'Ditinjau Pelanggan',
        'SVG_TO_DXF' => 'Convert SVG ke DXF',
        'ANTRI_CUTTING' => 'Antri Cutting',
        'PROSES_CUTTING' => 'Proses Cutting',
        'FINISHING' => 'Finishing',
        'QC' => 'Quality Control',
        'SIAP_JEMPUT' => 'Siap Dijemput',
        'DALAM_PENGANTARAN' => 'Dalam Pengantaran',
        'SELESAI' => 'Selesai',
        'DELETE' => 'Dibatalkan',
    ];
    return $labels[$status] ?? ($status ?: '-');
}

function shopWaRp($amount): string {
    return 'Rp ' . number_format((float)$amount, 0, ',', '.');
}

function shopWaDate($value): string {
    $value = trim((string)$value);
    if ($value === '') return '-';
    $ts = strtotime($value);
    if (!$ts) return $value;
    $months = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
    return date('d', $ts) . ' ' . $months[(int)date('n', $ts) - 1] . ' ' . date('Y', $ts);
}

function shopWaShortText($value, int $max = 180): string {
    $text = trim(preg_replace('/\s+/', ' ', (string)$value));
    if ($text === '') return '';
    return strlen($text) > $max ? substr($text, 0, max(0, $max - 3)) . '...' : $text;
}

function shopWaNum($value): string {
    if ($value === '' || $value === null) return '';
    $num = (float)$value;
    if ($num <= 0) return '';
    return rtrim(rtrim(number_format($num, 2, ',', '.'), '0'), ',');
}

function shopWaPaymentLines(array $job): array {
    $total = (float)($job['total_price'] ?? 0);
    $diskon = (float)($job['diskon'] ?? 0);
    $dp = (float)($job['dp_amount'] ?? 0);
    $tagihan = max(0, $total - $diskon);
    $sisa = max(0, $tagihan - $dp);
    $lines = ["Total: " . shopWaRp($total)];
    if ($diskon > 0) $lines[] = "Diskon: -" . shopWaRp($diskon);
    $lines[] = "DP/Terbayar: " . shopWaRp($dp);
    $lines[] = !empty($job['is_paid']) ? "Status bayar: LUNAS" : "Sisa: " . shopWaRp($sisa);
    return $lines;
}

function shopWaItemLines(array $job, int $limit = 8): array {
    $payload = json_decode((string)($job['ukuran_items'] ?? ''), true);
    $items = [];
    if (is_array($payload)) {
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : $payload;
    }
    $items = array_values(array_filter($items, fn($item) => is_array($item)));
    $lines = [];
    foreach (array_slice($items, 0, $limit) as $i => $item) {
        $name = trim((string)($item['shop_product_name'] ?? $item['product_name'] ?? $item['name'] ?? 'Item ' . ($i + 1)));
        if ($name === '' && !empty($item['catatan'])) {
            $name = trim(strtok((string)$item['catatan'], '-')) ?: 'Item ' . ($i + 1);
        }
        $qty = max(1, (int)($item['qty'] ?? 1));
        $dims = [];
        $p = shopWaNum($item['panjang'] ?? '');
        $l = shopWaNum($item['lebar'] ?? '');
        $t = shopWaNum($item['tebal'] ?? '');
        if ($p !== '' || $l !== '') $dims[] = ($p ?: '-') . ' x ' . ($l ?: '-') . ' cm';
        if ($t !== '') $dims[] = $t . ' mm';
        $opts = [];
        foreach (($item['selected_options'] ?? []) as $opt) {
            if (!is_array($opt)) continue;
            $n = trim((string)($opt['name'] ?? ''));
            $v = trim((string)($opt['value'] ?? ''));
            if ($n !== '' || $v !== '') $opts[] = trim($n . ': ' . $v, ': ');
        }
        $line = ($i + 1) . '. ' . shopWaShortText($name, 70) . ' x' . $qty;
        if ($dims) $line .= ' - ' . implode(', ', $dims);
        if ($opts) $line .= ' - ' . shopWaShortText(implode(', ', $opts), 95);
        $itemTotal = (float)($item['total'] ?? 0);
        if ($itemTotal > 0) $line .= ' - ' . shopWaRp($itemTotal);
        $note = trim((string)($item['catatan'] ?? $item['note'] ?? ''));
        if ($note !== '' && stripos($note, $name) === false) $line .= "\n   Catatan: " . shopWaShortText($note, 120);
        $lines[] = $line;
    }
    if (count($items) > $limit) $lines[] = '... +' . (count($items) - $limit) . ' item lain';
    return $lines ?: ['- Item pesanan belum terbaca'];
}

function shopWaProductDetailLines(array $job, int $limit = 8): array {
    $payload = json_decode((string)($job['ukuran_items'] ?? ''), true);
    $items = [];
    if (is_array($payload)) {
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : $payload;
    }
    $items = array_values(array_filter($items, fn($item) => is_array($item)));

    $groups = [];
    foreach ($items as $i => $item) {
        $name = trim((string)($item['shop_product_name'] ?? $item['product_name'] ?? $item['name'] ?? 'Item ' . ($i + 1)));
        if ($name === '' && !empty($item['catatan'])) {
            $name = trim(strtok((string)$item['catatan'], '-')) ?: 'Item ' . ($i + 1);
        }
        $qty = max(1, (int)($item['qty'] ?? 1));
        $productId = (int)($item['shop_product_id'] ?? $item['product_id'] ?? 0);
        $key = $productId > 0 ? 'id:' . $productId : 'name:' . strtolower($name);
        if (!isset($groups[$key])) $groups[$key] = ['name' => $name, 'qtys' => [], 'rows' => 0];
        $groups[$key]['qtys'][] = $qty;
        $groups[$key]['rows']++;
    }

    $lines = [];
    foreach (array_slice(array_values($groups), 0, $limit) as $group) {
        $unit = (int)$group['rows'] > 1 ? 'set' : 'pcs';
        $qty = $unit === 'set' ? max($group['qtys']) : array_sum($group['qtys']);
        if ($lines) $lines[] = '';
        $lines[] = 'Nama Produk = *' . shopWaShortText($group['name'], 90) . '*';
        $lines[] = 'Banyaknya = ' . $qty . ' ' . $unit;
    }
    if (count($groups) > $limit) $lines[] = '... +' . (count($groups) - $limit) . ' produk lain';
    return $lines ?: ['Nama Produk = Item pesanan belum terbaca', 'Banyaknya = -'];
}

function shopWaAbsoluteMediaUrl(PDO $dashboardPdo, string $url): string {
    $url = trim($url);
    if ($url === '') return '';
    if (preg_match('/^https?:\/\//i', $url)) return $url;
    $base = rtrim((string)(shopWaNotificationConfig($dashboardPdo)['base_url'] ?? ''), '/');
    return $base !== '' ? $base . '/' . ltrim($url, '/') : $url;
}

function shopWaMediaLocalPath(string $url): ?string {
    $url = trim($url);
    if ($url === '') return null;
    if (is_file($url)) {
        $real = realpath($url);
        $root = realpath(JOB_ROOT);
        return ($real && $root && str_starts_with($real, $root)) ? $real : null;
    }
    $path = parse_url($url, PHP_URL_PATH);
    if (!$path) $path = $url;
    $path = '/' . ltrim(rawurldecode((string)$path), '/');
    $local = JOB_ROOT . $path;
    if (!is_file($local)) return null;
    $real = realpath($local);
    $root = realpath(JOB_ROOT);
    return ($real && $root && str_starts_with($real, $root)) ? $real : null;
}

function shopWaImageInfo(string $url): ?array {
    $local = shopWaMediaLocalPath($url);
    if (!$local) return null;
    $info = @getimagesize($local);
    if (!$info || empty($info[0]) || empty($info[1])) return null;
    return ['url' => $url, 'local' => $local, 'w' => (int)$info[0], 'h' => (int)$info[1]];
}

function shopWaReferenceImageUrls(PDO $dashboardPdo, array $job): array {
    $payload = json_decode((string)($job['ukuran_items'] ?? ''), true);
    $items = [];
    if (is_array($payload)) {
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : $payload;
    }
    $items = array_values(array_filter($items, fn($item) => is_array($item)));

    $urls = [];
    $push = static function ($url) use (&$urls, $dashboardPdo): void {
        $url = shopWaAbsoluteMediaUrl($dashboardPdo, (string)$url);
        if ($url !== '') $urls[] = $url;
    };

    foreach ($items as $item) {
        foreach (['primary_image', 'image', 'preview_url', 'reference_image_url'] as $key) {
            $push($item[$key] ?? '');
        }
        foreach (($item['attachments'] ?? []) as $ref) $push($ref);
    }

    $shop = getShopDB();
    if ($shop) {
        foreach ($items as $item) {
            $productId = (int)($item['shop_product_id'] ?? $item['product_id'] ?? 0);
            if ($productId <= 0) continue;
            try {
                $stmt = $shop->prepare("SELECT primary_image FROM products WHERE id=? LIMIT 1");
                $stmt->execute([$productId]);
                $url = trim((string)($stmt->fetchColumn() ?: ''));
                if ($url === '') {
                    $stmt = $shop->prepare("SELECT image_url FROM product_images WHERE product_id=? ORDER BY sort_order ASC, id ASC LIMIT 1");
                    $stmt->execute([$productId]);
                    $url = trim((string)($stmt->fetchColumn() ?: ''));
                }
                $push($url);
            } catch (Throwable $e) {}
        }
    }

    $refs = json_decode((string)($job['desain_referensi'] ?? ''), true);
    if (is_array($refs)) {
        $refs = \App\Order\QuotationMalReference::filterReferenceGallery($refs, $job['ukuran_items'] ?? null);
        foreach ($refs as $ref) $push($ref);
    }

    return array_values(array_unique($urls));
}

function shopWaCollageUrl(PDO $dashboardPdo, array $job, array $urls): string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return '';
    $images = [];
    foreach ($urls as $url) {
        $info = shopWaImageInfo($url);
        if ($info) $images[] = $info;
        if (count($images) >= 9) break;
    }
    $count = count($images);
    if ($count < 2) return '';

    $avgRatio = array_sum(array_map(fn($img) => $img['w'] / max(1, $img['h']), $images)) / $count;
    if ($avgRatio >= 1.35) {
        $tileW = 560; $tileH = 360;
    } elseif ($avgRatio <= 0.80) {
        $tileW = 380; $tileH = 540;
    } else {
        $tileW = 460; $tileH = 460;
    }
    $cols = $count <= 2 ? $count : ($count <= 4 ? 2 : 3);
    if ($avgRatio >= 1.35 && $count <= 3) $cols = 1;
    $rows = (int)ceil($count / $cols);
    $gap = 14;
    $pad = 14;
    $border = 5;
    $canvasW = $cols * $tileW + ($cols + 1) * $gap;
    $canvasH = $rows * $tileH + ($rows + 1) * $gap;
    $canvas = imagecreatetruecolor($canvasW, $canvasH);
    $bg = imagecolorallocate($canvas, 245, 247, 250);
    $white = imagecolorallocate($canvas, 255, 255, 255);
    $line = imagecolorallocate($canvas, 31, 41, 55);
    imagefill($canvas, 0, 0, $bg);

    foreach ($images as $i => $img) {
        $raw = @file_get_contents($img['local']);
        $src = $raw !== false ? @imagecreatefromstring($raw) : false;
        if (!$src) continue;
        $col = $i % $cols;
        $row = intdiv($i, $cols);
        $x = $gap + $col * ($tileW + $gap);
        $y = $gap + $row * ($tileH + $gap);
        imagefilledrectangle($canvas, $x, $y, $x + $tileW, $y + $tileH, $white);
        imagesetthickness($canvas, $border);
        imagerectangle($canvas, $x + 2, $y + 2, $x + $tileW - 2, $y + $tileH - 2, $line);

        $innerW = $tileW - ($pad * 2) - $border;
        $innerH = $tileH - ($pad * 2) - $border;
        $scale = min($innerW / max(1, $img['w']), $innerH / max(1, $img['h']));
        $dstW = max(1, (int)round($img['w'] * $scale));
        $dstH = max(1, (int)round($img['h'] * $scale));
        $dstX = $x + (int)(($tileW - $dstW) / 2);
        $dstY = $y + (int)(($tileH - $dstH) / 2);
        imagecopyresampled($canvas, $src, $dstX, $dstY, 0, 0, $dstW, $dstH, $img['w'], $img['h']);
        imagedestroy($src);
    }

    $dir = JOB_ROOT . '/designs/shop-reference';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @chmod($dir, 0775);
    if (!is_dir($dir) || !is_writable($dir)) {
        imagedestroy($canvas);
        return '';
    }
    $hash = substr(hash('sha1', (string)($job['id'] ?? '') . '|' . implode('|', $urls)), 0, 16);
    $file = $dir . '/shop-wa-collage-' . $hash . '.jpg';
    imagejpeg($canvas, $file, 88);
    imagedestroy($canvas);
    @chmod($file, 0664);
    return shopWaAbsoluteMediaUrl($dashboardPdo, '/designs/shop-reference/' . basename($file));
}

function shopWaMainImageUrl(PDO $dashboardPdo, array $job): string {
    $urls = shopWaReferenceImageUrls($dashboardPdo, $job);
    if (count($urls) > 1) {
        $collage = shopWaCollageUrl($dashboardPdo, $job, $urls);
        if ($collage !== '') return $collage;
    }
    return $urls[0] ?? '';
}

function shopWaReadyPickupPhotoUrl(PDO $dashboardPdo, array $job): string {
    $photo = trim((string)($job['foto_qc'] ?? ''));
    if ($photo === '') return '';
    $url = shopWaAbsoluteMediaUrl($dashboardPdo, $photo);
    return shopWaImageInfo($url) ? $url : '';
}

function shopWaCompletedPhotoUrl(PDO $dashboardPdo, array $job): string {
    $photo = trim((string)($job['foto_kendaraan'] ?? ''));
    if ($photo === '') return '';
    $url = shopWaAbsoluteMediaUrl($dashboardPdo, $photo);
    return shopWaImageInfo($url) ? $url : '';
}

function shopWaReferenceLines(PDO $dashboardPdo, array $job, int $limit = 3): array {
    $payload = json_decode((string)($job['ukuran_items'] ?? ''), true);
    $refs = [];
    $rawRefs = json_decode((string)($job['desain_referensi'] ?? ''), true);
    if (is_array($rawRefs)) {
        $rawRefs = \App\Order\QuotationMalReference::filterReferenceGallery($rawRefs, $job['ukuran_items'] ?? null);
    }
    if (is_array($rawRefs)) $refs = array_merge($refs, $rawRefs);
    $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        foreach (($item['attachments'] ?? []) as $ref) $refs[] = $ref;
    }
    $refs = array_values(array_unique(array_filter(array_map(fn($ref) => trim((string)$ref), $refs))));
    if (!$refs) return [];
    $base = rtrim((string)(shopWaNotificationConfig($dashboardPdo)['base_url'] ?? ''), '/');
    $lines = ['Referensi: ' . count($refs) . ' file'];
    foreach (array_slice($refs, 0, $limit) as $ref) {
        $lines[] = (preg_match('/^https?:\/\//i', $ref) || $base === '') ? $ref : $base . '/' . ltrim($ref, '/');
    }
    if (count($refs) > $limit) $lines[] = '... +' . (count($refs) - $limit) . ' file lain';
    return $lines;
}

function shopWaLatestHistoryId(PDO $pdo, int $jobId, string $toStatus = ''): int {
    try {
        if ($toStatus !== '') {
            $stmt = $pdo->prepare("SELECT id FROM JobOrderHistories WHERE job_order_id=? AND to_status=? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$jobId, $toStatus]);
        } else {
            $stmt = $pdo->prepare("SELECT id FROM JobOrderHistories WHERE job_order_id=? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$jobId]);
        }
        return (int)($stmt->fetchColumn() ?: 0);
    } catch (Throwable $e) {
        return 0;
    }
}

function shopWaNotificationEventKey(PDO $pdo, array $job, string $event, array $meta): string {
    if (!empty($meta['event_key'])) return substr(preg_replace('/[^A-Za-z0-9:._-]+/', '-', (string)$meta['event_key']), 0, 180);
    $jobId = (int)($job['id'] ?? 0);
    if ($event === 'created') return 'created';
    if ($event === 'cancelled') return 'cancelled:' . substr(hash('sha1', (string)($meta['reason'] ?? '') . '|' . ($job['updatedAt'] ?? '')), 0, 16);
    if ($event === 'status') {
        $to = (string)($meta['to_status'] ?? $meta['status'] ?? $job['status'] ?? '');
        $hid = (int)($meta['history_id'] ?? 0) ?: shopWaLatestHistoryId($pdo, $jobId, $to);
        return $hid > 0 ? 'status:' . $hid : 'status:' . $to . ':' . (string)($job['updatedAt'] ?? '');
    }
    if ($event === 'payment') {
        $paymentId = (int)($meta['payment_id'] ?? 0);
        if ($paymentId > 0) return 'payment:' . $paymentId;
        return 'payment:' . (string)($job['dp_amount'] ?? 0) . ':' . (int)($job['is_paid'] ?? 0) . ':' . (string)($job['updatedAt'] ?? '');
    }
    return $event . ':' . substr(hash('sha1', json_encode($meta, JSON_UNESCAPED_UNICODE) . '|' . ($job['updatedAt'] ?? '')), 0, 20);
}

function shopBuildWaNotificationMessage(PDO $dashboardPdo, array $job, array $origin, string $event, array $meta = []): string {
    $cfg = shopWaNotificationConfig($dashboardPdo);
    $base = rtrim((string)($cfg['base_url'] ?? ''), '/');
    $checkout = (string)($origin['checkout_code'] ?? '');
    $orderNumber = (string)($job['order_number'] ?? ('JO #' . ($job['id'] ?? '')));
    $tracking = ($base !== '' && !empty($job['public_key'])) ? $base . '/tracking.php?key=' . rawurlencode((string)$job['public_key']) : '';
    $dashboardLink = ($base !== '' && !empty($job['id'])) ? $base . '/?detail=' . (int)$job['id'] : '';
    $customer = trim((string)($job['customer_name'] ?? '-'));
    $phone = trim((string)($job['customer_phone'] ?? '-'));
    $address = shopWaShortText($job['customer_address'] ?? '-', 220) ?: '-';
    $deadline = shopWaDate($job['deadline'] ?? '');
    $status = shopWaStatusLabel((string)($job['status'] ?? ''));
    $material = trim((string)($job['material_type'] ?? '')) ?: '-';
    $bahan = trim((string)($job['bahan_dari'] ?? ''));
    if ($bahan !== '') $material .= ' / ' . $bahan;

    $title = "🛒 *PESANAN SHOP BARU*";
    $isCreated = $event === 'created';
    $toStatusRaw = strtoupper(trim((string)($meta['to_status'] ?? $meta['status'] ?? $job['status'] ?? '')));
    $isCompactStatus = $event === 'status';
    $isReadyPickupStatus = $event === 'status' && $toStatusRaw === 'SIAP_JEMPUT';
    $isDeliveryTransitStatus = $event === 'status' && $toStatusRaw === 'DALAM_PENGANTARAN';
    $isCompletedStatus = $event === 'status' && $toStatusRaw === 'SELESAI';
    $isPickupOrCompletedStatus = $isReadyPickupStatus || $isDeliveryTransitStatus || $isCompletedStatus;
    $isCompactShopMessage = $isCreated || $isCompactStatus;
    $eventLines = [];
    if ($event === 'status') {
        $from = shopWaStatusLabel((string)($meta['from_status'] ?? ''));
        $to = shopWaStatusLabel($toStatusRaw);
        if ($isReadyPickupStatus) {
            $title = ($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY'
                ? "📦 *PESANAN SHOP SIAP DIANTAR*"
                : "📦 *PESANAN SHOP SIAP DIJEMPUT*";
        } elseif ($isDeliveryTransitStatus) {
            $title = "🚚 *PESANAN SHOP DALAM PENGANTARAN*";
        } elseif ($isCompletedStatus) {
            $title = "✅ *PESANAN SHOP SUDAH DIJEMPUT*";
        } else {
            $title = "🔄 *UPDATE STATUS PESANAN SHOP*";
            $eventLines[] = 'Status: ' . ($from !== '-' ? $from . ' -> ' : '') . $to;
            if (!empty($meta['actor'])) $eventLines[] = 'Oleh: ' . shopWaShortText($meta['actor'], 80);
            if (!empty($meta['note'])) $eventLines[] = 'Catatan: ' . shopWaShortText($meta['note'], 180);
        }
    } elseif ($event === 'payment') {
        $title = "💳 *UPDATE PEMBAYARAN SHOP*";
        if (isset($meta['amount'])) $eventLines[] = 'Pembayaran: ' . shopWaRp($meta['amount']);
        if (!empty($meta['method'])) $eventLines[] = 'Metode: ' . (string)$meta['method'];
        if (!empty($meta['actor'])) $eventLines[] = 'Dicatat oleh: ' . shopWaShortText($meta['actor'], 80);
        if (!empty($meta['note'])) $eventLines[] = 'Catatan: ' . shopWaShortText($meta['note'], 180);
    } elseif ($event === 'cancelled') {
        $title = "❌ *PESANAN SHOP DIBATALKAN*";
        if (!empty($meta['reason'])) $eventLines[] = 'Alasan: ' . shopWaShortText($meta['reason'], 220);
        if (!empty($meta['cancel_fee'])) $eventLines[] = 'Biaya batal: ' . shopWaRp($meta['cancel_fee']);
    } elseif ($event === 'updated') {
        $title = "✏️ *UPDATE DATA PESANAN SHOP*";
        if (!empty($meta['note'])) $eventLines[] = shopWaShortText($meta['note'], 220);
    }

    if ($isPickupOrCompletedStatus) {
        $lines = [
            $title,
            'No. Order: *' . $orderNumber . '*',
        ];
    } elseif ($isCompactShopMessage) {
        $lines = [
            $title,
            'No. Order: *' . $orderNumber . '*',
        ];
    } else {
        $lines = [
            $title,
            '━━━━━━━━━━━━━━━━━━━━',
            'No. Order: *' . $orderNumber . '*',
        ];
        if ($checkout !== '') $lines[] = 'Checkout: ' . $checkout;
        $lines = array_merge($lines, [
            'Pelanggan: *' . $customer . '*',
            'WA: ' . $phone,
            'Alamat: ' . $address,
            'Material: ' . $material,
            'Deadline: ' . $deadline,
            'Status saat ini: *' . $status . '*',
        ]);
    }
    if ($eventLines) {
        $lines[] = '';
        $lines = array_merge($lines, $eventLines);
    }
    if (!$isCompactShopMessage) {
        $lines[] = '';
        $lines[] = '*Pembayaran*';
        foreach (shopWaPaymentLines($job) as $line) $lines[] = '- ' . $line;
    }
    $lines[] = '';
    $lines[] = $isCompactShopMessage ? '*Detail Produk :*' : '*Detail Produk*';
    $lines = array_merge($lines, $isCompactShopMessage ? shopWaProductDetailLines($job) : shopWaItemLines($job));
    $refLines = $isCompactShopMessage ? [] : shopWaReferenceLines($dashboardPdo, $job);
    if ($refLines) {
        $lines[] = '';
        $lines = array_merge($lines, $refLines);
    }
    if ($tracking !== '' || (!$isCompactShopMessage && $dashboardLink !== '')) {
        $lines[] = '';
        if ($tracking !== '') $lines[] = $isPickupOrCompletedStatus ? $tracking : 'Tracking: ' . $tracking;
        if (!$isCompactShopMessage && $dashboardLink !== '') $lines[] = 'Dashboard: ' . $dashboardLink;
    }
    return implode("\n", $lines);
}

function shopNotifyWaGroupForJob(PDO $dashboardPdo, int $jobId, string $event, array $meta = []): array {
    if ($jobId <= 0) return ['ok' => false, 'skipped' => true, 'reason' => 'invalid_job'];
    $shop = getShopDB();
    if (!$shop) return ['ok' => false, 'skipped' => true, 'reason' => 'shop_db_unavailable'];

    $origin = shopFindOriginForJob($dashboardPdo, $jobId);
    if (!$origin) return ['ok' => false, 'skipped' => true, 'reason' => 'not_shop_order'];

    try {
        $stmt = $dashboardPdo->prepare("SELECT * FROM JobDetails WHERE id=? LIMIT 1");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) return ['ok' => false, 'skipped' => true, 'reason' => 'job_not_found'];
    } catch (Throwable $e) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'job_query_failed', 'error' => $e->getMessage()];
    }

    if (!shopWaShouldNotifyEvent($event, $job, $meta)) {
        return ['ok' => true, 'skipped' => true, 'reason' => 'event_not_enabled_for_shop_group'];
    }

    $cfg = shopWaNotificationConfig($dashboardPdo);
    $target = shopWaNotificationTarget($cfg);
    $apiKey = trim((string)($cfg['wa_api_key'] ?? ''));
    $botUrl = rtrim((string)($cfg['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
    if ($target === '' || $apiKey === '' || $botUrl === '') {
        return ['ok' => false, 'skipped' => true, 'reason' => 'wa_config_incomplete'];
    }

    $message = shopBuildWaNotificationMessage($dashboardPdo, $job, $origin, $event, $meta);
    $eventKey = shopWaNotificationEventKey($dashboardPdo, $job, $event, $meta);
    $hash = hash('sha256', $message);
    $submissionId = !empty($origin['id']) ? (int)$origin['id'] : null;

    try {
        $ins = $shop->prepare("INSERT IGNORE INTO wa_notifications
            (job_id, submission_id, event_key, target, message_hash, status)
            VALUES (?,?,?,?,?,'pending')");
        $ins->execute([$jobId, $submissionId, $eventKey, $target, $hash]);
        if ($ins->rowCount() < 1) return ['ok' => true, 'skipped' => true, 'reason' => 'duplicate_event'];
        $notificationId = (int)$shop->lastInsertId();
    } catch (Throwable $e) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'log_insert_failed', 'error' => $e->getMessage()];
    }

    $preferredSession = findWaSessionForSales($dashboardPdo, $job['sales_name'] ?? 'Web Shop');
    $toStatusRaw = strtoupper(trim((string)($meta['to_status'] ?? $meta['status'] ?? $job['status'] ?? '')));
    $mediaUrl = '';
    if ($event === 'created') {
        $mediaUrl = shopWaMainImageUrl($dashboardPdo, $job);
    } elseif ($event === 'status' && $toStatusRaw === 'SIAP_JEMPUT') {
        $mediaUrl = shopWaReadyPickupPhotoUrl($dashboardPdo, $job);
    } elseif ($event === 'status' && $toStatusRaw === 'SELESAI') {
        $mediaUrl = shopWaCompletedPhotoUrl($dashboardPdo, $job);
    }
    if ($mediaUrl !== '') {
        $shopWaEndpoint = '/send-media';
        $shopWaPayload = [
            'number' => $target,
            'mediaUrl' => $mediaUrl,
            'caption' => $message,
        ];
    } else {
        $shopWaEndpoint = '/send-message';
        $shopWaPayload = [
            'number' => $target,
            'message' => $message,
        ];
    }
    $shopStage = (int)($meta['wa_stage_id'] ?? 0);
    if ($shopStage) $shopWaPayload = jobWaStageUndo($dashboardPdo)?->track($shopStage,'shop_notifikasi',$shopWaPayload,false) ?? $shopWaPayload;
    $result = sendWaToGrup($botUrl, $apiKey, $shopWaEndpoint, $shopWaPayload, 'Shop WA ' . $event . ' ' . ($job['order_number'] ?? ('#' . $jobId)), $preferredSession);

    $status = !empty($result['ok']) ? 'sent' : (!empty($result['buffered']) ? 'buffered' : 'failed');
    try {
        $shop->prepare("UPDATE wa_notifications SET status=?, wa_session=?, error_message=? WHERE id=?")
            ->execute([
                $status,
                $result['session'] ?? null,
                substr((string)($result['error'] ?? ''), 0, 1000) ?: null,
                $notificationId,
            ]);
    } catch (Throwable $e) {}

    return array_merge($result, [
        'notification_id' => $notificationId,
        'event_key' => $eventKey,
        'target' => $target,
        'status' => $status,
    ]);
}

function syncToMitraViaApiResult(int $jobId): array {
    $cfg = mitraJobSyncApiConfig();
    $url = trim((string)($cfg['url'] ?? ''));
    $apiKey = trim((string)($cfg['api_key'] ?? ''));
    if ($url === '' || $apiKey === '') {
        return ['ok' => false, 'http_code' => 0, 'response' => '', 'error' => 'Mitra API belum dikonfigurasi'];
    }

    $payload = json_encode(['job_id' => $jobId]);
    if ($payload === false) {
        return ['ok' => false, 'http_code' => 0, 'response' => '', 'error' => 'Gagal encode payload'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'X-Mitra-Job-Sync-Key: ' . $apiKey,
        ],
        CURLOPT_TIMEOUT => 3,
        CURLOPT_CONNECTTIMEOUT => 1,
    ]);
    $response = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = curl_errno($ch);
    $error = $errno ? curl_error($ch) : '';
    curl_close($ch);

    return [
        'ok' => $errno === 0 && $code >= 200 && $code < 300,
        'http_code' => $code,
        'response' => is_string($response) ? $response : '',
        'error' => $error ?: ($code >= 200 && $code < 300 ? '' : 'HTTP ' . $code),
    ];
}

function syncShopOrderToMitra(PDO $dashboardPdo, array $job, array $origin, bool $throwOnFailure = false): bool {
    $jobId = (int)($job['id'] ?? 0);
    if (!$jobId) return true;
    $shop = getShopDB();
    if (!$shop) {
        if ($throwOnFailure) throw new RuntimeException('Database Shop tidak dapat dihubungi');
        return false;
    }

    try {
        $log = $shop->prepare("SELECT status FROM mitra_sync_logs WHERE job_id=? LIMIT 1");
        $log->execute([$jobId]);
        if ($log->fetchColumn() === 'success') {
            if (!empty($origin['id'])) {
                $shop->prepare("UPDATE submissions SET status='mitra_synced', updated_at=NOW() WHERE id=?")
                    ->execute([(int)$origin['id']]);
            }
            return true;
        }

        if (!in_array((string)($job['status'] ?? ''), ['SIAP_JEMPUT', 'DALAM_PENGANTARAN', 'SELESAI'], true)) {
            if (!empty($origin['id'])) {
                $shop->prepare("UPDATE submissions SET status='imported_job', updated_at=NOW() WHERE id=? AND status IN ('submitted','imported_sq','imported_job')")
                    ->execute([(int)$origin['id']]);
            }
            return true;
        }

        if ((string)($job['status'] ?? '') === 'SIAP_JEMPUT' && !empty($origin['id'])) {
            $shop->prepare("UPDATE submissions SET status='siap_jemput', updated_at=NOW() WHERE id=? AND status != 'mitra_synced'")
                ->execute([(int)$origin['id']]);
        }

        $result = syncToMitraViaApiResult($jobId);
        $status = $result['ok'] ? 'success' : 'failed';
        $shop->prepare(
            "INSERT INTO mitra_sync_logs
             (job_id, submission_id, external_request_id, status, attempt_count, http_code, error_message, response_body, synced_at, last_attempt_at)
             VALUES (?,?,?,?,1,?,?,?,?,NOW())
             ON DUPLICATE KEY UPDATE
               submission_id=VALUES(submission_id),
               external_request_id=VALUES(external_request_id),
               status=VALUES(status),
               attempt_count=attempt_count+1,
               http_code=VALUES(http_code),
               error_message=VALUES(error_message),
               response_body=VALUES(response_body),
               synced_at=VALUES(synced_at),
               last_attempt_at=NOW(),
               updated_at=NOW()"
        )->execute([
            $jobId,
            !empty($origin['id']) ? (int)$origin['id'] : null,
            !empty($origin['external_request_id']) ? (int)$origin['external_request_id'] : null,
            $status,
            (int)($result['http_code'] ?? 0) ?: null,
            (string)($result['error'] ?? ''),
            substr((string)($result['response'] ?? ''), 0, 65000),
            $result['ok'] ? date('Y-m-d H:i:s') : null,
        ]);

        if ($result['ok'] && !empty($origin['id'])) {
            $shop->prepare("UPDATE submissions SET status='mitra_synced', updated_at=NOW() WHERE id=?")
                ->execute([(int)$origin['id']]);
        }
        if (!$result['ok']) {
            $message = trim((string)($result['error'] ?? '')) ?: 'Mitra API menolak sinkronisasi Shop';
            if ($throwOnFailure) throw new RuntimeException($message);
            return false;
        }
        return true;
    } catch (Throwable $e) {
        if ($throwOnFailure) throw $e;
        return false;
    }
}

function mitraJobItems(array $job, PDO $pricePdo, array $existingItems = [], bool $final = false, bool $reseller = true): array {
    $rawItems = json_decode($job['ukuran_items'] ?? '{}', true);
    $sourceItems = $rawItems['items'] ?? (is_array($rawItems) ? $rawItems : []);
    $items = [];
    $hargaTotal = 0.0;
    $totalTagihanItems = 0.0;

    foreach ($sourceItems as $idx => $src) {
        $p = (float)($src['panjang'] ?? 0);
        $l = (float)($src['lebar'] ?? 0);
        $qty = max(1, (int)($src['qty'] ?? 1));
        $area = $p * $l;
        $jualM2 = (float)($src['harga_m2'] ?? 0);
        $tagihan = array_key_exists('total', $src)
            ? (float)$src['total']
            : (($area > 0 && $jualM2 > 0) ? round($area * $jualM2 / 10000) * $qty : 0);

        $internalM2 = 0.0;
        if ($final) {
            $internalM2 = mitraPriceListM2(
                $pricePdo,
                (string)($job['material_type'] ?? ''),
                $src['tebal'] ?? 0,
                (string)($job['bahan_dari'] ?? ''),
                $reseller
            );
            if ($internalM2 <= 0) {
                $internalM2 = mitraExistingInternalM2($existingItems[$idx] ?? null);
            }
        }

        $hargaCm2 = $internalM2 > 0 ? $internalM2 / 10000 : 0;
        $hargaPcs = ($area > 0 && $hargaCm2 > 0) ? round($area * $hargaCm2) : 0;
        $total = $hargaPcs * $qty;
        $hargaTotal += $total;
        $totalTagihanItems += $tagihan;

        $items[] = [
            'panjang' => $p,
            'lebar' => $l,
            'tebal' => $src['tebal'] ?? '',
            'qty' => $qty,
            'opsi' => $src['opsi'] ?? null,
            'harga_m2' => $jualM2,
            'harga_cm2' => $hargaCm2,
            'harga_pcs' => $hargaPcs,
            'total' => $total,
            'tagihan' => $tagihan,
        ];
    }

    $jobTotal = (float)($job['total_price'] ?? 0);
    return [
        'items' => $items,
        'harga_total' => $hargaTotal,
        'total_tagihan' => $jobTotal > 0 ? $jobTotal : $totalTagihanItems,
    ];
}

function mitraExistingInternalM2($item): float {
    if (!is_array($item)) return 0.0;

    $hargaCm2 = (float)($item['harga_cm2'] ?? 0);
    if ($hargaCm2 > 0) return $hargaCm2 * 10000;

    $p = (float)($item['panjang'] ?? 0);
    $l = (float)($item['lebar'] ?? 0);
    $area = $p * $l;
    if ($area <= 0) return 0.0;

    $hargaPcs = (float)($item['harga_pcs'] ?? 0);
    if ($hargaPcs > 0) return ($hargaPcs / $area) * 10000;

    $qty = max(1, (int)($item['qty'] ?? 1));
    $total = (float)($item['total'] ?? 0);
    return $total > 0 ? (($total / $qty) / $area) * 10000 : 0.0;
}

function mitraPriceListM2(PDO $pdo, string $material, $tebal, string $bahanDari, bool $reseller): float {
    $material = trim($material);
    $tebal = (float)$tebal;
    if ($material === '' || $tebal <= 0) return 0.0;

    try {
        $stmt = $pdo->prepare("
            SELECT harga_jasa, harga_jasa_reseller, harga_bahan, harga_bahan_reseller
            FROM PriceList
            WHERE LOWER(material) = LOWER(?)
            ORDER BY ABS(tebal - ?), tebal
            LIMIT 1
        ");
        $stmt->execute([$material, $tebal]);
        $price = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$price) return 0.0;

        $fromCustomer = strtolower(trim($bahanDari)) === 'pelanggan';
        if ($fromCustomer) {
            $primary = $reseller ? (float)$price['harga_jasa_reseller'] : (float)$price['harga_jasa'];
            $fallback = $reseller ? (float)$price['harga_jasa'] : (float)$price['harga_jasa_reseller'];
        } else {
            $primary = $reseller ? (float)$price['harga_bahan_reseller'] : (float)$price['harga_bahan'];
            $fallback = $reseller ? (float)$price['harga_bahan'] : (float)$price['harga_bahan_reseller'];
        }
        return $primary > 0 ? $primary : max(0.0, $fallback);
    } catch (Exception $e) {
        return 0.0;
    }
}

function mitraSyncTableHasColumn(PDO $pdo, string $table, string $column): bool {
    static $cache = [];
    $table = preg_replace('/[^A-Za-z0-9_]/', '', $table);
    if ($table === '' || $column === '') return false;
    $key = strtolower($table . '.' . $column);
    if (array_key_exists($key, $cache)) return $cache[$key];

    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($column));
        $cache[$key] = (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $cache[$key] = false;
    }

    return $cache[$key];
}

function mitraJobSyncApiConfig(): array {
    $cfgPath = '/home/barokah/mitra/config/job-sync-api.php';
    $cfg = file_exists($cfgPath) ? (require $cfgPath) : [];
    return [
        'url' => getenv('MITRA_JOB_SYNC_URL') ?: 'http://127.0.0.1:3006/api/job-sync.php',
        'api_key' => getenv('MITRA_JOB_SYNC_API_KEY') ?: ($cfg['api_key'] ?? ''),
    ];
}

function syncToMitraViaApi(int $jobId): bool {
    $result = syncToMitraViaApiResult($jobId);
    return (bool)($result['ok'] ?? false);
}

function syncToMitra(PDO $pdo, int $jobId, bool $throwOnFailure = false): void {
    try {
        $j = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ?");
        $j->execute([$jobId]);
        $job = $j->fetch(PDO::FETCH_ASSOC);
        if (!$job) return;

        $shopOrigin = shopFindOriginForJob($pdo, $jobId);
        if ($shopOrigin) {
            if ((string)($job['status'] ?? '') === 'DELETE') {
                $shop = getShopDB();
                if (!$shop && $throwOnFailure) {
                    throw new RuntimeException('Database Shop tidak dapat dihubungi untuk pembatalan Mitra');
                }
                if ($shop && !empty($shopOrigin['id'])) {
                    $shop->prepare("UPDATE submissions SET status='cancelled', updated_at=NOW() WHERE id=?")
                        ->execute([(int)$shopOrigin['id']]);
                    $result = syncToMitraViaApiResult($jobId);
                    $status = $result['ok'] ? 'success' : 'failed';
                    $shop->prepare(
                        "INSERT INTO mitra_sync_logs
                         (job_id, submission_id, external_request_id, status, attempt_count, http_code, error_message, response_body, synced_at, last_attempt_at)
                         VALUES (?,?,?,?,1,?,?,?,?,NOW())
                         ON DUPLICATE KEY UPDATE
                           submission_id=VALUES(submission_id),
                           external_request_id=VALUES(external_request_id),
                           status=VALUES(status),
                           attempt_count=attempt_count+1,
                           http_code=VALUES(http_code),
                           error_message=VALUES(error_message),
                           response_body=VALUES(response_body),
                           synced_at=VALUES(synced_at),
                           last_attempt_at=NOW(),
                           updated_at=NOW()"
                    )->execute([
                        $jobId,
                        (int)$shopOrigin['id'],
                        !empty($shopOrigin['external_request_id']) ? (int)$shopOrigin['external_request_id'] : null,
                        $status,
                        (int)($result['http_code'] ?? 0) ?: null,
                        (string)($result['error'] ?? ''),
                        substr((string)($result['response'] ?? ''), 0, 65000),
                        $result['ok'] ? date('Y-m-d H:i:s') : null,
                    ]);
                    if (!$result['ok'] && $throwOnFailure) {
                        throw new RuntimeException(trim((string)($result['error'] ?? '')) ?: 'Mitra API menolak pembatalan Shop');
                    }
                }
                return;
            }
            syncShopOrderToMitra($pdo, $job, $shopOrigin, $throwOnFailure);
            return;
        }

        if (syncToMitraViaApi($jobId)) return;

        $mitraPdo = new PDO("mysql:host=localhost;dbname=mitra;charset=utf8mb4", DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

        // Cek apakah sales_name punya mapping di mitra_tables
        $mt = $mitraPdo->prepare("
            SELECT mt.table_name, mt.user_id, mt.job_sales_name
            FROM mitra_tables mt
            WHERE LOWER(mt.job_sales_name) = LOWER(?) OR mt.job_sales_name = '*'
            ORDER BY CASE WHEN LOWER(mt.job_sales_name) = LOWER(?) THEN 0 ELSE 1 END
            LIMIT 1
        ");
        $mt->execute([$job['sales_name'] ?? '', $job['sales_name'] ?? '']);
        $mapping = $mt->fetch();
        if (!$mapping) return;

        $tbl = $mapping['table_name'];
        $uid = (int)$mapping['user_id'];
        $hasOrderNumber = mitraSyncTableHasColumn($mitraPdo, $tbl, 'order_number');

        $isFinalForMitra = in_array($job['status'], ['SIAP_JEMPUT', 'DALAM_PENGANTARAN', 'SELESAI'], true);
        $isReseller = ($mapping['job_sales_name'] ?? '') !== '*';
        $builtForInsert = mitraJobItems($job, $pdo, [], $isFinalForMitra, $isReseller);
        $items = $builtForInsert['items'];
        $hargaTotal = (float)$builtForInsert['harga_total'];
        $totalTagihan = (float)$builtForInsert['total_tagihan'];

        // Map status
        $statusMap = [
            'SELESAI' => 'selesai', 'SIAP_JEMPUT' => 'selesai', 'DALAM_PENGANTARAN' => 'proses',
            'DELETE' => 'dibatalkan',
        ];
        $mitraStatus = $statusMap[$job['status']] ?? 'proses';
        if ($job['status'] === 'DP_MASUK') $mitraStatus = 'pending';

        if ($job['status'] === 'DELETE') {
            // Soft delete
            if ($hasOrderNumber) {
                $mitraPdo->prepare("UPDATE `$tbl` SET status='dibatalkan', job_status=?, last_synced=NOW() WHERE order_number=?")
                    ->execute([$job['status'], $job['order_number']]);
            } else {
                $mitraPdo->prepare("UPDATE `$tbl` SET status='dibatalkan' WHERE user_id=? AND catatan=?")
                    ->execute([$uid, $job['order_number']]);
            }
            return;
        }

        // Copy QC photo ke folder mitra → url_drawing (foto siap jemput)
        $qcUrl = '';
        $qcSrc = $job['foto_qc'] ?? '';
        if ($qcSrc) {
            $qcParsed = json_decode($qcSrc, true);
            if (is_array($qcParsed)) $qcSrc = $qcParsed[0] ?? '';
            $qcSrc = str_replace('\\/', '/', $qcSrc);
            $qcFull = JOB_ROOT . $qcSrc;
            if ($qcSrc && file_exists($qcFull)) {
                $destDir = '/home/barokah/mitra/' . $uid . '/drawing';
                if (!is_dir($destDir)) mkdir($destDir, 0755, true);
                $destFile = 'qc-' . $job['order_number'] . '.jpg';
                @copy($qcFull, $destDir . '/' . $destFile);
                $qcUrl = '/' . $uid . '/drawing/' . $destFile;
            }
        }

        // Copy foto_approved (desain disetujui konsumen) → url_bukti
        // HANYA kalau status sudah >= SVG_TO_DXF (artinya konsumen sudah setujui)
        $approvedStatuses = ['SVG_TO_DXF','ANTRI_CUTTING','PROSES_CUTTING','FINISHING','QC','SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI'];
        $approvedPath = '';
        $approvedSub = null;
        if (in_array($job['status'], $approvedStatuses)) {
            $approvedPath = $job['foto_approved'] ?? '';
            // Fallback: ambil dari revisi terakhir DesignSubmissions, termasuk skema clean-only.
            try {
                require_once JOB_ROOT . '/design-image-lib.php';
                designImageEnsureColumns($pdo);
                $subStmt = $pdo->prepare(
                    "SELECT id, jpg_path, jpg_clean_path, jpg_render_meta
                     FROM DesignSubmissions
                     WHERE job_order_id = ?
                       AND (COALESCE(jpg_clean_path, '') != '' OR COALESCE(jpg_path, '') != '')
                     ORDER BY revision_num DESC, id DESC
                     LIMIT 1"
                );
                $subStmt->execute([$job['id']]);
                $approvedSub = $subStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($approvedSub) {
                    $subPath = designImageSourcePath($approvedSub);
                    if ($subPath) {
                        $approvedPath = $subPath;
                        $pdo->prepare("UPDATE JobDetails SET foto_approved = ? WHERE id = ?")->execute([$approvedPath, $job['id']]);
                    }
                }
            } catch (Exception $e) {}
        }
        $buktiUrl = '';
        if (!empty($approvedPath)) {
            $destDir = '/home/barokah/mitra/' . $uid . '/bukti_order';
            if (!is_dir($destDir)) mkdir($destDir, 0755, true);
            $destFile = 'approved-' . $job['order_number'] . '.jpg';
            $destPath = $destDir . '/' . $destFile;
            $copiedApproved = false;
            if ($approvedSub && function_exists('designImageHasClean') && designImageHasClean($approvedSub)) {
                $copiedApproved = designImageRenderToFile($approvedSub, $destPath, 1200, 88);
            } else {
                $apSrc = str_replace('\\/', '/', $approvedPath);
                $apFull = JOB_ROOT . $apSrc;
                if (file_exists($apFull)) $copiedApproved = @copy($apFull, $destPath);
            }
            if ($copiedApproved) {
                @chmod($destPath, 0644);
                $buktiUrl = '/' . $uid . '/bukti_order/' . $destFile;
            }
        }

        // Fallback: kalau tidak ada QC, pakai foto approved sebagai url_drawing
        if (!$qcUrl && $buktiUrl) {
            $qcUrl = $buktiUrl;
        }

        if (!$hasOrderNumber) {
            if (!mitraSyncTableHasColumn($mitraPdo, $tbl, 'catatan')) return;

            $legacyExists = $mitraPdo->prepare("SELECT COUNT(*) FROM `$tbl` WHERE user_id = ? AND catatan = ?");
            $legacyExists->execute([$uid, $job['order_number']]);
            $hasLegacyRows = (int)$legacyExists->fetchColumn() > 0;

            if (!$isFinalForMitra) {
                if ($hasLegacyRows) {
                    $mitraPdo->prepare("UPDATE `$tbl` SET status=? WHERE user_id=? AND catatan=?")
                        ->execute([$mitraStatus, $uid, $job['order_number']]);
                }
                return;
            }

            $locked = 0;
            try {
                $lockedStmt = $mitraPdo->prepare("
                    SELECT COUNT(*)
                    FROM rekap_items ri
                    JOIN rekap_batches rb ON rb.id = ri.rekap_id
                    WHERE ri.user_id = ?
                      AND ri.source_table = ?
                      AND rb.status <> 'dibatalkan'
                      AND ri.source_id IN (
                          SELECT id FROM `$tbl` WHERE user_id = ? AND catatan = ?
                      )
                ");
                $lockedStmt->execute([$uid, $tbl, $uid, $job['order_number']]);
                $locked = (int)$lockedStmt->fetchColumn();
            } catch (Exception $e) {
                $locked = 0;
            }

            if ($locked > 0) {
                $sets = ["status = ?"];
                $params = [$mitraStatus];
                if ($qcUrl && mitraSyncTableHasColumn($mitraPdo, $tbl, 'url1')) {
                    $sets[] = "url1 = ?";
                    $params[] = $qcUrl;
                }
                if ($buktiUrl && mitraSyncTableHasColumn($mitraPdo, $tbl, 'url2')) {
                    $sets[] = "url2 = ?";
                    $params[] = $buktiUrl;
                }
                $params[] = $uid;
                $params[] = $job['order_number'];
                $mitraPdo->prepare("UPDATE `$tbl` SET " . implode(', ', $sets) . " WHERE user_id=? AND catatan=?")
                    ->execute($params);
                return;
            }

            $mitraPdo->prepare("DELETE FROM `$tbl` WHERE user_id = ? AND catatan = ?")
                ->execute([$uid, $job['order_number']]);

            if (!$items) return;

            $cols = ['user_id', 'nama_items', 'tanggal', 'ukuran', 'qty', 'tebal', 'harga_cm2', 'harga_pcs', 'harga_total'];
            $hasTagihanMarnoto = mitraSyncTableHasColumn($mitraPdo, $tbl, 'harga_tagihan_marnoto');
            $hasUrl1 = mitraSyncTableHasColumn($mitraPdo, $tbl, 'url1');
            $hasUrl2 = mitraSyncTableHasColumn($mitraPdo, $tbl, 'url2');
            if ($hasTagihanMarnoto) $cols[] = 'harga_tagihan_marnoto';
            $cols[] = 'catatan';
            if ($hasUrl1) $cols[] = 'url1';
            if ($hasUrl2) $cols[] = 'url2';
            $cols[] = 'status';

            $quotedCols = '`' . implode('`, `', $cols) . '`';
            $ph = implode(',', array_fill(0, count($cols), '?'));
            $insert = $mitraPdo->prepare("INSERT INTO `$tbl` ($quotedCols) VALUES ($ph)");
            $namaItems = trim((string)($job['customer_name'] ?? ''));
            $material = trim((string)($job['material_type'] ?? ''));
            if ($material !== '') $namaItems .= ($namaItems !== '' ? ' - ' : '') . $material;
            if ($namaItems === '') $namaItems = $job['order_number'];

            foreach ($items as $item) {
                $p = (float)($item['panjang'] ?? 0);
                $l = (float)($item['lebar'] ?? 0);
                $vals = [
                    $uid,
                    $namaItems,
                    $job['date_in'] ?: date('Y-m-d'),
                    json_encode(['p' => $p, 'l' => $l]),
                    max(1, (int)($item['qty'] ?? 1)),
                    $item['tebal'] ?? '',
                    (float)($item['harga_cm2'] ?? 0),
                    (float)($item['harga_pcs'] ?? 0),
                    (float)($item['total'] ?? 0),
                ];
                if ($hasTagihanMarnoto) $vals[] = (float)($item['tagihan'] ?? 0);
                $vals[] = $job['order_number'];
                if ($hasUrl1) $vals[] = $qcUrl;
                if ($hasUrl2) $vals[] = $buktiUrl;
                $vals[] = $mitraStatus;
                $insert->execute($vals);
            }
            return;
        }

        // Upsert
        $existing = $mitraPdo->prepare("SELECT id, items_json FROM `$tbl` WHERE order_number = ?");
        $existing->execute([$job['order_number']]);

        if ($existingRow = $existing->fetch()) {
            if ($isFinalForMitra) {
                $existingItems = json_decode($existingRow['items_json'] ?? '[]', true) ?: [];
                $builtFinal = mitraJobItems($job, $pdo, $existingItems, true, $isReseller);
                $items = $builtFinal['items'];
                $hargaTotal = (float)$builtFinal['harga_total'];
                $totalTagihan = (float)$builtFinal['total_tagihan'];
            }

            $updateSql = "UPDATE `$tbl` SET job_id=?, customer_name=?, customer_phone=?, customer_address=?,
                material_type=?, bahan_dari=?, tanggal=?, deadline=?, qty_total=?,
                total_tagihan=?, diskon=?, dp_amount=?, is_paid=?, notes=?,
                status=?, job_status=?";
            $params = [
                $job['id'], $job['customer_name'], $job['customer_phone'], $job['customer_address'],
                $job['material_type'], $job['bahan_dari'], $job['date_in'], $job['deadline'],
                (int)($job['qty_total'] ?? 0),
                $totalTagihan, (float)($job['diskon'] ?? 0),
                (float)($job['dp_amount'] ?? 0), (int)($job['is_paid'] ?? 0),
                $job['notes'], $mitraStatus, $job['status']
            ];
            if ($isFinalForMitra) {
                $updateSql .= ", items_json=?, harga_total=?";
                $params[] = json_encode($items);
                $params[] = $hargaTotal;
            }
            if ($qcUrl) { $updateSql .= ", url_drawing=?"; $params[] = $qcUrl; }
            if ($buktiUrl) { $updateSql .= ", url_bukti=?"; $params[] = $buktiUrl; }
            $updateSql .= ", last_synced=NOW() WHERE order_number=?";
            $params[] = $job['order_number'];
            $mitraPdo->prepare($updateSql)->execute($params);
        } else {
            $mitraPdo->prepare("INSERT INTO `$tbl` (user_id, job_id, order_number, customer_name, customer_phone,
                customer_address, material_type, bahan_dari, tanggal, deadline, items_json, qty_total,
                harga_total, total_tagihan, diskon, dp_amount, is_paid, notes, status, url_drawing, url_bukti, job_status, last_synced)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
                ->execute([
                    $uid, $job['id'], $job['order_number'], $job['customer_name'], $job['customer_phone'],
                    $job['customer_address'], $job['material_type'], $job['bahan_dari'],
                    $job['date_in'], $job['deadline'], json_encode($items), (int)($job['qty_total'] ?? 0),
                    $hargaTotal, $totalTagihan, (float)($job['diskon'] ?? 0),
                    (float)($job['dp_amount'] ?? 0), (int)($job['is_paid'] ?? 0),
                    $job['notes'], $mitraStatus, $qcUrl, $buktiUrl, $job['status']
                ]);
        }
    } catch (Throwable $e) {
        if ($throwOnFailure) throw $e;
        /* silent — mitra sync failure should not break dashboard */
    }
}

/** CNC Jobs masih di JobQueue (read-only) */
function getJobQueueDB(): PDO {
    static $pdo2 = null;
    if ($pdo2 === null) {
        $pdo2 = new PDO(
            "mysql:host=localhost;dbname=JobQueue;charset=utf8mb4",
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
    return $pdo2;
}
