<?php

namespace App\PaymentReconciliation;

use App\Design\CustomerDesignApproval;
use App\Design\DesignDraftDeliveryService;
use App\Design\DesignWorkflowRepository;
use App\Design\ProductionDeliveryService;
use App\Order\QuotationMalReference;
use PDO;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__) . '/Order/QuotationMalReference.php';
require_once dirname(__DIR__) . '/Design/CustomerDesignApproval.php';
require_once dirname(__DIR__) . '/Design/DesignWorkflowRepository.php';
require_once dirname(__DIR__) . '/Design/DesignDraftDeliveryService.php';
require_once dirname(__DIR__) . '/Design/ProductionDeliveryService.php';
require_once __DIR__ . '/MitraDepositRepository.php';
require_once __DIR__ . '/BrimoVoice.php';
require_once __DIR__ . '/DanaBusiness.php';

/**
 * Caption bisnis: mutasi bank dan bukti WA dipertemukan atomik tanpa membuat
 * ledger pembayaran kedua di luar tabel Payments.
 */
final class PaymentReconciliationService
{
    private const SCHEMA_VERSION = '10';
    private const SCHEMA_SETTING_KEY = 'payment_reconciliation_schema_version';
    private const DANA_WAIT = 'Bukti QRIS diperiksa OCR dan Free LLM. Menunggu notifikasi DANA Hamzah.';
    private const DANA_REVIEW = 'Periksa bukti QRIS, nominal, waktu dan tujuan pembayaran DANA.';
    private const ALLOCATION_REVIEW_NOTE = 'Nominal melebihi sisa tagihan. Periksa apakah transfer mencakup nota lain.';
    private const MITRA_PROOF_CONFLICT_NOTE = 'Rekening pengirim terverifikasi sebagai Mitra, sementara bukti pelanggan juga cocok. Periksa tujuan transfer.';
    private bool $schemaReady = false;
    private readonly BrimoListenerRepository $listeners;
    private readonly DesignWorkflowRepository $designWorkflow;
    private readonly MitraDepositRepository $mitraDeposits;
    private const ACTIVE_JOB_STATUSES = [
        'DP_MASUK',
        'PROSES_DESAIN',
        'REVIEW_DESAIN',
        'SVG_TO_DXF',
        'ANTRI_CUTTING',
        'PROSES_CUTTING',
        'FINISHING',
        'QC',
        'SIAP_JEMPUT',
        'DALAM_PENGANTARAN',
    ];

    public function __construct(private readonly PDO $pdo)
    {
        $this->listeners = new BrimoListenerRepository($pdo);
        $this->designWorkflow = new DesignWorkflowRepository($pdo);
        $this->mitraDeposits = new MitraDepositRepository($pdo);
    }

    /** Caption token: konfigurasi kosong ditolak agar webhook tidak pernah terbuka tanpa sengaja. */
    public static function assertWebhookToken(string $expected, string $provided): void
    {
        $expected = trim($expected);
        $provided = trim($provided);
        if (strlen($expected) < 32) {
            throw new PaymentReconciliationException('Token webhook belum dikonfigurasi di server.', 503);
        }
        if ($provided === '' || !hash_equals($expected, $provided)) {
            throw new PaymentReconciliationException('Token webhook tidak valid.', 401);
        }
    }

    /** Caption perangkat: autentikasi BRImo mengembalikan identitas sales/rekening, bukan sekadar true/false. */
    public function resolveBrimoListener(string $token): array
    {
        $this->ensureSchema();
        return $this->listeners->resolveToken($token);
    }

    /** Caption biodata: admin melihat seluruh rekening, sedangkan sales hanya melihat perangkat miliknya. */
    public function brimoListeners(?string $salesScope = null): array
    {
        $this->ensureSchema();
        return $this->listeners->list($salesScope);
    }

    /** Caption pemasangan: token HP baru dirotasi oleh superadmin dan hanya diperlihatkan satu kali. */
    public function rotateBrimoListenerToken(int $listenerId, string $deviceLabel = ''): array
    {
        $this->ensureSchema();
        return $this->listeners->rotateToken($listenerId, $deviceLabel);
    }

    /** Kedua tombol Hamzah harus memakai paket yang sama agar impor tidak menghapus makro lain di HP ini. */
    public function isHamzahListener(int $id): bool
    {
        $query = $this->pdo->prepare("SELECT sales_identity_key FROM BrimoListeners WHERE id=?");
        $query->execute([$id]);
        return $query->fetchColumn() === DanaBusiness::OWNER;
    }

    /** Paket bank tersimpan terenkripsi. Kunci server berada di luar direktori web dan database. */
    private static function macroKey(): string
    {
        $path = '/opt/bcm-qris/hamzah-macro.key';
        $key = is_readable($path) ? file_get_contents($path) : false;
        if (!$key || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new PaymentReconciliationException('Kunci paket MacroDroid tidak tersedia.', 503);
        }
        return $key;
    }

    /** Hanya rotasi eksplisit yang mengganti akses bank dan suara. Unduhan biasa tidak mengubah perangkat. */
    public function hamzahMacro(bool $renew = false): array
    {
        $dana = DanaBusiness::downloadMacro();
        $key = self::macroKey();
        $this->listeners->assumeSchemaReady();
        $this->pdo->beginTransaction();
        try {
            $rows = $this->pdo->query("SELECT id,enabled,token_hash FROM BrimoListeners
                WHERE sales_identity_key='hamzahferdian' FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== 1 || !$rows[0]['enabled']) {
                throw new PaymentReconciliationException('Periksa perangkat BRImo Hamzah dan pastikan aktif.', 409);
            }
            $id = (int)$rows[0]['id'];
            $setting = 'hamzah_macro_bank_' . $id;
            if ($renew) {
                $template = new MacroDroidTemplate(dirname(__DIR__, 2) . '/templates/macrodroid-brimo-listener.mdr');
                $rotated = $this->listeners->rotateToken($id);
                $bank = $template->render($rotated['token'], $rotated['listener']);
                $voice = BrimoVoice::provision($this->pdo, $id, $rotated['token']);
                $content = BrimoVoice::addMacro($bank, $voice)['content'];
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $encrypted = base64_encode($nonce . sodium_crypto_secretbox($content, $nonce, $key));
                $this->pdo->prepare("INSERT INTO Settings (`key`,value,createdAt,updatedAt) VALUES (?,?,NOW(),NOW())
                    ON DUPLICATE KEY UPDATE value=VALUES(value),updatedAt=NOW()")->execute([$setting,$encrypted]);
            } else {
                $get = $this->pdo->prepare("SELECT value FROM Settings WHERE `key`=?");
                $get->execute([$setting]);
                $raw = base64_decode((string)$get->fetchColumn(), true);
                $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
                $content = $raw && strlen($raw) > $n ? sodium_crypto_secretbox_open(substr($raw,$n), substr($raw,0,$n), $key) : false;
                $get->execute(['brimo_voice_'.$id]);
                $voice = json_decode((string)$get->fetchColumn(), true);
                $macros = json_decode((string)$content,true)['macroList'] ?? [];
                $hash = static fn(array $macro, int $index): string => hash('sha256',
                    $macro['m_actionList'][$index]['requestConfig']['headerParams'][0]['paramValue'] ?? '');
                if (!$content || !hash_equals($rows[0]['token_hash'] ?? '', $hash($macros[0],0))
                    || !hash_equals($voice['bank'] ?? '', $rows[0]['token_hash'])
                    || !hash_equals($voice['voice'] ?? '', $hash($macros[1],1))) {
                    throw new PaymentReconciliationException('Paket tidak cocok. Terbitkan ulang dari kartu BRImo Hamzah.', 409);
                }
            }
            $result = DanaBusiness::combineMacros($content, $dana['content']);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Caption instalasi: templat diverifikasi sebelum token lama diganti agar unduhan gagal secara aman. */
    public function createBrimoListenerMacro(int $listenerId, string $deviceLabel = ''): array
    {
        $template = new MacroDroidTemplate(dirname(__DIR__, 2) . '/templates/macrodroid-brimo-listener.mdr');
        $this->ensureSchema();
        // Pertahankan suara hanya untuk perangkat yang sudah diaktifkan pemilik.
        $this->pdo->beginTransaction();
        try {
            $rotated = $this->listeners->rotateToken($listenerId, $deviceLabel);
            $download = $template->render((string)$rotated['token'], (array)$rotated['listener']);
            $voice = $this->pdo->prepare('SELECT 1 FROM Settings WHERE `key`=? LIMIT 1');
            $voice->execute(['brimo_voice_' . $listenerId]);
            if ($voice->fetchColumn()) {
                $download = BrimoVoice::addMacro($download, BrimoVoice::provision($this->pdo, $listenerId, $rotated['token']));
            }
            $this->pdo->commit();
            return $download;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    /** Caption kontrol: menonaktifkan perangkat tidak menghapus mutasi atau ledger yang sudah tercatat. */
    public function setBrimoListenerEnabled(int $listenerId, bool $enabled): array
    {
        $this->ensureSchema();
        return $this->listeners->setEnabled($listenerId, $enabled);
    }

    /** Caption skema: inbox dan relasi ledger dibuat kompatibel dengan instalasi Dashboard yang sudah berjalan. */
    public function ensureSchema(): void
    {
        if ($this->schemaReady) return;
        /** Caption transaksi: skema outbox disiapkan sebelum lock pembayaran agar DDL tidak memutus transaksi MySQL. */
        \jobIntegrationOutbox($this->pdo)->ensureSchema();
        $versionStatement = $this->pdo->prepare('SELECT value FROM Settings WHERE `key`=? LIMIT 1');
        $versionStatement->execute([self::SCHEMA_SETTING_KEY]);
        if ((string)($versionStatement->fetchColumn() ?: '') === self::SCHEMA_VERSION) {
            $this->listeners->assumeSchemaReady();
            $this->schemaReady = true;
            return;
        }
        $schemaLock = $this->pdo->query("SELECT GET_LOCK('dashboard-bcm-payment-schema', 20)");
        if ((int)$schemaLock->fetchColumn() !== 1) {
            throw new PaymentReconciliationException('Migrasi rekonsiliasi sedang dipakai proses lain.', 503);
        }
        try {
            $versionStatement->execute([self::SCHEMA_SETTING_KEY]);
            $currentVersion = (string)($versionStatement->fetchColumn() ?: '');
            if ($currentVersion === self::SCHEMA_VERSION) {
                $this->listeners->assumeSchemaReady();
                $this->schemaReady = true;
                return;
            }
            $this->mitraDeposits->ensureSchema();
            // Caption: versi 9 tinggal menambah tautan deposit, tanpa menjalankan ulang backfill pembayaran lama.
            if ($currentVersion === '9') {
                $this->writeSchemaVersion();
                $this->listeners->assumeSchemaReady();
                return;
            }
            $this->listeners->ensureSchema();
            $this->designWorkflow->ensureSchema();
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS BankTransactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    source VARCHAR(32) NOT NULL,
    listener_id BIGINT UNSIGNED NULL,
    listener_key VARCHAR(80) NULL,
    listener_sales_key VARCHAR(120) NULL,
    bank_name VARCHAR(60) NULL,
    bank_account_last4 CHAR(4) NULL,
    external_id VARCHAR(190) NULL,
    fingerprint CHAR(64) NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    transaction_type ENUM('CR','DB') NOT NULL DEFAULT 'CR',
    transaction_at DATETIME NOT NULL,
    raw_text TEXT NOT NULL,
    parse_method VARCHAR(24) NOT NULL DEFAULT 'PAYLOAD',
    parse_confidence DECIMAL(5,4) NOT NULL DEFAULT 1.0000,
    parse_note VARCHAR(500) NULL,
    status ENUM('UNMATCHED','MATCHED','AMBIGUOUS','IGNORED','DELETED') NOT NULL DEFAULT 'UNMATCHED',
    matched_job_id INT NULL,
    matched_payment_id INT NULL,
    match_note VARCHAR(500) NULL,
    matched_at DATETIME NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bank_transaction_fingerprint (fingerprint),
    UNIQUE KEY uq_bank_transaction_external (listener_id, source, external_id),
    KEY idx_bank_transaction_match (status, amount, transaction_at),
    KEY idx_bank_transaction_listener_match (listener_sales_key, status, amount, transaction_at),
    KEY idx_bank_transaction_job (matched_job_id, matched_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS PaymentProofInbox (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider VARCHAR(40) NOT NULL,
    external_id VARCHAR(190) NULL,
    fingerprint CHAR(64) NOT NULL,
    sender_phone VARCHAR(32) NOT NULL,
    message_type ENUM('IMAGE','TEXT') NOT NULL,
    message_text TEXT NULL,
    message_at DATETIME NOT NULL,
    match_at DATETIME NOT NULL,
    match_time_source ENUM('MESSAGE','OCR') NOT NULL DEFAULT 'MESSAGE',
    attachment_url VARCHAR(500) NULL,
    attachment_sha256 CHAR(64) NULL,
    ocr_amount DECIMAL(15,2) NULL,
    ocr_raw_text VARCHAR(500) NULL,
    transfer_reference VARCHAR(120) NULL,
    delivery_count INT UNSIGNED NOT NULL DEFAULT 1,
    last_message_at DATETIME NULL,
    duplicate_of_proof_id BIGINT UNSIGNED NULL,
    target_type ENUM('JOB','QUOTE') NULL,
    target_id INT NULL,
    target_sales_key VARCHAR(120) NULL,
    target_sales_name VARCHAR(120) NULL,
    source_quote_id INT NULL,
    candidate_snapshot_json JSON NULL,
    status ENUM('WAITING_BANK','MATCHED','AMBIGUOUS','OCR_FAILED','ERROR','IGNORED','DELETED') NOT NULL DEFAULT 'WAITING_BANK',
    matched_transaction_id BIGINT UNSIGNED NULL,
    matched_payment_id INT NULL,
    match_note VARCHAR(500) NULL,
    last_error VARCHAR(1000) NULL,
    matched_at DATETIME NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payment_proof_fingerprint (fingerprint),
    UNIQUE KEY uq_payment_proof_external (provider, external_id),
    KEY idx_payment_proof_match (status, ocr_amount, match_at),
    KEY idx_payment_proof_phone (sender_phone, received_at),
    KEY idx_payment_proof_reference (sender_phone, transfer_reference, ocr_amount),
    KEY idx_payment_proof_sales_match (target_sales_key, status, ocr_amount, match_at),
    KEY idx_payment_proof_target (target_type, target_id),
    KEY idx_payment_proof_duplicate (duplicate_of_proof_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS PaymentProofDeliveries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    proof_id BIGINT UNSIGNED NOT NULL,
    provider VARCHAR(40) NOT NULL,
    external_id VARCHAR(190) NULL,
    fingerprint CHAR(64) NOT NULL,
    message_at DATETIME NOT NULL,
    received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payment_proof_delivery_external (provider, external_id),
    UNIQUE KEY uq_payment_proof_delivery_fingerprint (fingerprint),
    KEY idx_payment_proof_delivery_proof (proof_id, message_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->ensureReconciliationColumns();
        $this->backfillProofDeliveryMetadata();

        $paymentColumns = array_column(
            $this->pdo->query('SHOW COLUMNS FROM Payments')->fetchAll(PDO::FETCH_ASSOC),
            null,
            'Field'
        );
        if (!isset($paymentColumns['transaction_id'])) {
            $this->pdo->exec('ALTER TABLE Payments ADD COLUMN transaction_id BIGINT UNSIGNED NULL AFTER job_id');
        }
        if (!isset($paymentColumns['proof_inbox_id'])) {
            $this->pdo->exec('ALTER TABLE Payments ADD COLUMN proof_inbox_id BIGINT UNSIGNED NULL AFTER transaction_id');
        }
        $paymentIndexes = array_values(array_unique(array_column(
            $this->pdo->query('SHOW INDEX FROM Payments')->fetchAll(PDO::FETCH_ASSOC),
            'Key_name'
        )));
        if (!in_array('uq_payments_transaction', $paymentIndexes, true)) {
            $this->pdo->exec('CREATE UNIQUE INDEX uq_payments_transaction ON Payments (transaction_id)');
        }
        if (!in_array('uq_payments_proof_inbox', $paymentIndexes, true)) {
            $this->pdo->exec('CREATE UNIQUE INDEX uq_payments_proof_inbox ON Payments (proof_inbox_id)');
        }
            $this->writeSchemaVersion();
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('dashboard-bcm-payment-schema')");
        }
    }

    private function writeSchemaVersion(): void
    {
        $schemaVersion = $this->pdo->prepare(<<<'SQL'
INSERT INTO Settings (`key`, value, createdAt, updatedAt)
VALUES (?, ?, NOW(), NOW())
ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()
SQL);
        $schemaVersion->execute([self::SCHEMA_SETTING_KEY, self::SCHEMA_VERSION]);
        $this->schemaReady = true;
    }

    /** Caption BRImo: teks mentah selalu diarsipkan; hanya hasil kredit yang pasti masuk mesin pencocokan. */
    public function receiveBrimo(array $input, array $listener): array
    {
        $this->ensureSchema();
        $fingerprint = hash('sha256', implode('|', [
            (int)($listener['id'] ?? 0),
            $input['source'],
            $input['external_id'] ?? '',
            $input['timestamp'],
            $input['raw_text'],
        ]));
        $existing = $this->findBankDuplicate($input, $fingerprint, (int)$listener['id']);
        if ($existing) {
            $existing['duplicate'] = true;
            return $existing;
        }
        // Caption arah transaksi: parser menerima empat digit rekening listener agar transfer keluar tidak dibaca sebagai pemasukan.
        $parserInput = $input;
        $parserInput['listener_bank_account_last4'] = (string)($listener['bank_account_last4'] ?? '');
        $parsed = (new BrimoNotificationParser())->parse($parserInput);

        $this->acquireLock();
        try {
            $this->pdo->beginTransaction();
            $existing = $this->findBankDuplicate($input, $fingerprint, (int)$listener['id'], true);
            if ($existing) {
                $this->pdo->commit();
                $existing['duplicate'] = true;
                return $existing;
            }
            $stmt = $this->pdo->prepare(<<<'SQL'
INSERT INTO BankTransactions
    (source, listener_id, listener_key, listener_sales_key, bank_name, bank_account_last4,
     external_id, fingerprint, amount, transaction_type, transaction_at, raw_text,
     parse_method, parse_confidence, parse_note, status)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
SQL);
            $isCredit = ($parsed['is_credit'] ?? false) === true;
            $softDeleted = ($parsed['soft_delete'] ?? false) === true;
            $transactionAt = $isCredit
                ? BrimoNotificationParser::creditClock($input['raw_text'], $input['timestamp'])
                : $input['timestamp'];
            $stmt->execute([
                $input['source'],
                (int)$listener['id'],
                $listener['listener_key'],
                $listener['sales_identity_key'],
                $listener['bank_name'] ?: null,
                $listener['bank_account_last4'] ?: null,
                $input['external_id'],
                $fingerprint,
                $parsed['amount'],
                $parsed['transaction_type'],
                $transactionAt,
                $input['raw_text'],
                $parsed['parse_method'],
                $parsed['parse_confidence'],
                $parsed['parse_note'],
                $softDeleted ? 'DELETED' : ($isCredit ? 'UNMATCHED' : 'IGNORED'),
            ]);
            $id = (int)$this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }

        $match = ($parsed['is_credit'] ?? false) === true && ($parsed['soft_delete'] ?? false) !== true
            ? $this->reconcileBank($id)
            : ['matched' => false];
        $row = $this->bankById($id);
        $row['duplicate'] = false;
        $row['new_match'] = $match['matched'] ?? false;
        if (!empty($match['payment_position'])) $row['payment_position'] = $match['payment_position'];
        return $row;
    }

    /** Caption whitelist: nomor tanpa penawaran/job aktif berhenti sebelum file disimpan atau OCR dipanggil. */
    public function receiveWhatsapp(array $input, ?array $uploadedFile = null, bool $approvalOnly = false): array
    {
        if (!empty($input['is_group'])) return ['accepted' => false, 'status' => 'IGNORED', 'reason' => 'Pesan grup diabaikan.'];
        $this->ensureSchema();
        if (($input['direction'] ?? '') !== 'in') {
            return ['accepted' => false, 'status' => 'IGNORED', 'reason' => 'Pesan keluar tidak diproses.'];
        }
        $phone = (string)($input['sender_phone'] ?? '');
        if ($phone === '') throw new PaymentReconciliationException('Nomor pengirim WhatsApp tidak valid.');

        /** Caption persetujuan desain: balasan singkat diproses sebelum mesin nominal agar job lunas tetap dapat naik tahap. */
        if (($input['message_type'] ?? '') === 'TEXT') {
            $approval = CustomerDesignApproval::parse((string)($input['message_text'] ?? ''));
            if ($approval['matched']) {
                $approvalResult = $this->receiveDesignApproval($input, $approval);
                /** Caption kompatibilitas: tanpa desain aktif, teks tetap boleh diperiksa sebagai bukti pembayaran. */
                if (($approvalResult['status'] ?? '') !== 'IGNORED') return $approvalResult;
            }
        }

        // Gateway persetujuan tidak boleh mencatat bukti pembayaran dari pesan yang gagal dikenali.
        if ($approvalOnly) return ['accepted' => false, 'workflow' => 'design_approval', 'status' => 'IGNORED'];

        $targets = $this->activeTargets($phone);
        if (!$targets) {
            return ['accepted' => false, 'status' => 'IGNORED', 'reason' => 'Pengirim tidak memiliki job aktif.'];
        }
        if (!in_array($input['message_type'] ?? '', ['IMAGE', 'TEXT'], true)) {
            return ['accepted' => false, 'status' => 'IGNORED', 'reason' => 'Tipe pesan tidak diproses.'];
        }

        /** Caption keputusan WA: jawaban angka diproses sebagai pilihan bukti terakhir, bukan bukti pembayaran baru. */
        if (($input['message_type'] ?? '') === 'TEXT') {
            $choiceNumber = PaymentAmbiguity::choiceNumber((string)($input['message_text'] ?? ''));
            if ($choiceNumber !== null) return $this->resolveAmbiguousChoice($phone, $choiceNumber, $targets);

            /** Caption pengingat: selama pilihan belum selesai, semua jawaban nonangka ditolak tanpa membuat bukti baru. */
            $pending = $this->latestTargetAmbiguity($phone);
            if ($pending) {
                $pending['accepted'] = true;
                $pending['control_message'] = true;
                return $this->withAmbiguityReply($pending, true);
            }
            if (WebhookInput::amountFromText((string)($input['message_text'] ?? '')) <= 0) {
                return ['accepted' => false, 'status' => 'IGNORED', 'reason' => 'Pesan teks bukan bukti atau pilihan pembayaran.'];
            }
        }

        $preFingerprint = hash('sha256', implode('|', [
            $input['provider'],
            $input['external_id'] ?? '',
            $phone,
            $input['timestamp'],
            $input['message_text'],
            hash('sha256', (string)($input['media_base64'] ?: $input['media_url'])),
        ]));
        $duplicate = $this->findProofDuplicate($input, $preFingerprint);
        if ($duplicate) {
            $duplicate['accepted'] = true;
            $duplicate['duplicate'] = true;
            return $this->withAmbiguityReply($duplicate);
        }

        $storage = new PaymentProofStorage(JOB_ROOT);
        $storedMedia = $storage->store($input, $uploadedFile);
        $mediaHash = trim((string)($storedMedia['sha256'] ?? ''));
        if ($mediaHash !== '' && $this->findProofBusinessDuplicate($phone, $mediaHash, null, 0.0)) {
            $repeated = $this->recordRepeatedProof($input, $preFingerprint, $storedMedia, null, 0.0);
            if ($repeated) return $this->withAmbiguityReply($repeated);
        }
        $ocr = (new PaymentProofOcr())->read($input, $storedMedia);
        if (($ocr['is_payment_proof'] ?? null) === false) {
            $storage->discard($storedMedia);
            return [
                'accepted' => false,
                'duplicate' => false,
                'status' => 'IGNORED',
                'reason' => 'Pesan bukan bukti pembayaran.',
                'ocr_engine' => $ocr['engine'] ?? null,
            ];
        }
        $amount = (float)($ocr['amount'] ?? 0);
        $transferReference = trim((string)($ocr['reference_number'] ?? ''));
        $ocrTransactionAt = trim((string)($ocr['transaction_at'] ?? ''));
        $matchAt = $ocrTransactionAt !== '' ? $ocrTransactionAt : (string)$input['timestamp'];
        $matchTimeSource = $ocrTransactionAt !== '' ? 'OCR' : 'MESSAGE';
        $visibleTargets = $amount > 0 ? PaymentAmbiguity::visibleCandidates($targets, $amount) : $targets;
        $choice = $amount > 0 ? $this->chooseTarget($targets, $amount, (string)$input['message_text']) : null;
        $targetSalesKey = trim((string)($choice['target_sales_key'] ?? ''));
        $status = $amount <= 0
            ? 'OCR_FAILED'
            : ($choice && $targetSalesKey !== '' ? 'WAITING_BANK' : 'AMBIGUOUS');
        $matchNote = $amount <= 0
            ? null
            : (!$choice
                ? 'Nomor memiliki beberapa kandidat job yang sama kuat.'
                : ($targetSalesKey === ''
                    ? 'Pemilik sales/rekening Nota belum ditentukan.'
                    : 'Menunggu mutasi dari pemilik yang sama.'));
        // Penanda berasal dari pemeriksaan server, tidak pernah dibaca dari caption atau respons mentah model.
        if (!empty($ocr['qris'])) {
            $ocr['raw_text'] = 'QRIS · ' . $ocr['raw_text'];
            $eligible = !empty($ocr['dana_verified']) && $status === 'WAITING_BANK'
                && $targetSalesKey === DanaBusiness::OWNER && count($targets) === 1 && $mediaHash !== '';
            $matchNote = $eligible ? self::DANA_WAIT : self::DANA_REVIEW;
            if (!$eligible) {
                $choice = null;
                $status = 'AMBIGUOUS';
            }
        }
        $snapshot = json_encode($visibleTargets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->acquireLock();
        try {
            $this->pdo->beginTransaction();
            $duplicate = $this->findProofDuplicate($input, $preFingerprint, true);
            if ($duplicate) {
                $this->pdo->commit();
                $storage->discard($storedMedia);
                $duplicate['accepted'] = true;
                $duplicate['duplicate'] = true;
                return $this->withAmbiguityReply($duplicate);
            }
            $duplicate = $this->findProofBusinessDuplicate(
                $phone,
                $mediaHash,
                $transferReference ?: null,
                $amount,
                true,
                $ocrTransactionAt ?: null
            );
            if ($duplicate) {
                $this->registerProofDelivery($duplicate, $input, $preFingerprint);
                $this->pdo->commit();
                $storage->discard($storedMedia);
                $duplicate = $this->proofById((int)$duplicate['id']);
                $duplicate['accepted'] = true;
                $duplicate['duplicate'] = true;
                $duplicate['repeat_delivery'] = true;
                return $this->withAmbiguityReply($duplicate);
            }
            $stmt = $this->pdo->prepare(<<<'SQL'
INSERT INTO PaymentProofInbox
    (provider, external_id, fingerprint, sender_phone, message_type, message_text, message_at, match_at, match_time_source,
     attachment_url, attachment_sha256, ocr_amount, ocr_raw_text, transfer_reference, delivery_count, last_message_at,
     target_type, target_id,
     target_sales_key, target_sales_name, source_quote_id, candidate_snapshot_json, status, match_note, last_error)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
SQL);
            $stmt->execute([
                $input['provider'],
                $input['external_id'],
                $preFingerprint,
                $phone,
                $input['message_type'],
                $input['message_text'] ?: null,
                $input['timestamp'],
                $matchAt,
                $matchTimeSource,
                $storedMedia['url'] ?? null,
                $storedMedia['sha256'] ?? null,
                $amount > 0 ? $amount : null,
                $ocr['raw_text'] ?: null,
                $transferReference ?: null,
                $input['timestamp'],
                $choice['target_type'] ?? null,
                $choice['id'] ?? null,
                $targetSalesKey ?: null,
                $choice['target_sales_name'] ?? null,
                ($choice['target_type'] ?? '') === 'QUOTE' ? ($choice['id'] ?? null) : null,
                $snapshot === false ? null : $snapshot,
                $status,
                $matchNote,
                $ocr['error'] ?? null,
            ]);
            $id = (int)$this->pdo->lastInsertId();
            $this->registerProofDelivery(['id' => $id], $input, $preFingerprint);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }

        $match = $status === 'WAITING_BANK' ? $this->reconcileProof($id) : ['matched' => false];
        $row = $this->proofById($id);
        $row['accepted'] = true;
        $row['duplicate'] = false;
        $row['new_match'] = $match['matched'] ?? false;
        if (!empty($match['payment_position'])) $row['payment_position'] = $match['payment_position'];
        // Hanya balas foto QRIS baru. Status menunggu tidak boleh dianggap pembayaran berhasil.
        if (!empty($ocr['qris']) && $row['message_type'] === 'IMAGE') {
            if ($row['new_match'] && $row['status'] === 'MATCHED' && isset($match['payment_position']['remaining_amount'])) {
                $left = $match['payment_position']['remaining_amount'];
                $row['qris_reply'] = 'Pembayaran '.paymentFmtRp($amount).' sudah tercatat. '
                    . ($left > 0 ? 'Sisa tagihan '.paymentFmtRp($left).'.' : 'Tagihan lunas.');
            } elseif (in_array($row['status'], ['AMBIGUOUS','WAITING_BANK'], true)) {
                $row['qris_reply'] = 'Bukti pembayaran sudah kami terima dan sedang diperiksa. Mohon jangan bayar ulang.';
            }
        }
        return $this->withAmbiguityReply($row);
    }

    /** Caption preflight: gateway dapat memeriksa whitelist sebelum mengirim salinan gambar dan memicu OCR. */
    public function whatsappEligibility(array $input): array
    {
        if (!empty($input['is_group'])) return ['eligible' => false, 'reason' => 'Pesan grup diabaikan.', 'target_count' => 0];
        $this->ensureSchema();
        if (($input['direction'] ?? '') !== 'in') {
            return ['eligible' => false, 'reason' => 'Pesan keluar tidak diproses.', 'target_count' => 0];
        }

        $phone = (string)($input['sender_phone'] ?? '');
        if ($phone === '') throw new PaymentReconciliationException('Nomor pengirim WhatsApp tidak valid.');

        $targetCount = count($this->activeTargets($phone));
        if (($input['message_type'] ?? '') === 'TEXT') {
            $targetCount += count($this->designWorkflow->reviewTargets($phone));
        }
        return [
            'eligible' => $targetCount > 0,
            'reason' => $targetCount > 0 ? null : 'Pengirim tidak memiliki job aktif atau desain yang sedang ditinjau.',
            'target_count' => $targetCount,
        ];
    }

    /** Caption persetujuan pelanggan: pesan idempoten memilih Nota dan revisi yang benar-benar sudah dikirim langsung. */
    private function receiveDesignApproval(array $input, array $approval): array
    {
        $phone = (string)$input['sender_phone'];
        $externalId = trim((string)($input['external_id'] ?? ''));
        $eventIdentity = $externalId !== ''
            ? (string)$input['provider'] . '|' . $externalId
            : implode('|', [$phone, (string)$input['timestamp'], (string)$input['message_text']]);
        $eventKey = 'customer_design_approval:' . hash('sha256', $eventIdentity);
        $existing = $this->designWorkflow->attempt($eventKey);
        if (($existing['status'] ?? '') === 'ACCEPTED') {
            return [
                'accepted' => true,
                'duplicate' => true,
                'workflow' => 'design_approval',
                'status' => 'APPROVED',
                'job_id' => (int)$existing['job_order_id'],
                'submission_id' => (int)$existing['submission_id'],
            ];
        }

        $targets = $this->designWorkflow->reviewTargets($phone);
        if (!$targets) {
            return [
                'accepted' => false,
                'workflow' => 'design_approval',
                'status' => 'IGNORED',
                'reason' => 'Tidak ada desain berstatus Ditinjau Pelanggan.',
            ];
        }

        $reference = $approval['reference'] ?? null;
        /** Caption pilihan Nota: kata kedua hanya menjadi nomor order saat satu nomor memiliki beberapa desain aktif. */
        if (count($targets) > 1 && $reference !== null) {
            $targets = array_values(array_filter(
                $targets,
                static fn(array $target): bool => CustomerDesignApproval::referenceMatches(
                    (string)$reference,
                    (string)$target['order_number']
                )
            ));
        }
        if (count($targets) !== 1) {
            $available = array_map(
                static fn(array $target): string => (string)$target['order_number'],
                $this->designWorkflow->reviewTargets($phone)
            );
            return [
                'accepted' => true,
                'workflow' => 'design_approval',
                'control_message' => true,
                'status' => 'APPROVAL_AMBIGUOUS',
                'reason' => $reference !== null
                    ? 'Nomor order pada persetujuan tidak cocok.'
                    : 'Nomor memiliki lebih dari satu desain yang sedang ditinjau.',
                'reply_text' => 'Ketik SETUJU diikuti nomor order: ' . implode(' atau ', $available),
            ];
        }

        $job = $targets[0];
        $submission = $this->designWorkflow->latestDeliveredSubmission((int)$job['id']);
        if (!$submission) {
            return [
                'accepted' => true,
                'workflow' => 'design_approval',
                'control_message' => true,
                'status' => 'APPROVAL_WAITING_DESIGN',
                'reason' => 'Belum ada desain yang tercatat terkirim langsung ke pelanggan.',
                'reply_text' => 'Persetujuan belum dapat diproses. Sales perlu mengirim desain dari Dashboard terlebih dahulu.',
            ];
        }

        // Pesan terlambat tidak boleh menyetujui revisi yang baru dikirim setelah pesan itu dibuat.
        if ((string)$input['timestamp'] < (string)$submission['customer_delivered_at']) {
            return ['accepted' => false, 'workflow' => 'design_approval', 'status' => 'APPROVAL_STALE'];
        }

        $this->designWorkflow->queueAttempt(
            'CUSTOMER_DESIGN_APPROVAL',
            $eventKey,
            (int)$job['id'],
            (int)$submission['id'],
            $externalId ?: null,
            ['message' => (string)$input['message_text'], 'phone' => $phone]
        );
        $queued = $this->designWorkflow->attempt($eventKey);
        if (
            (int)($queued['job_order_id'] ?? 0) !== (int)$job['id']
            || (int)($queued['submission_id'] ?? 0) !== (int)$submission['id']
        ) {
            return ['accepted' => false, 'workflow' => 'design_approval', 'status' => 'APPROVAL_STALE'];
        }
        if (($queued['status'] ?? '') === 'ACCEPTED') {
            return [
                'accepted' => true,
                'duplicate' => true,
                'workflow' => 'design_approval',
                'status' => 'APPROVED',
                'job_id' => (int)$job['id'],
                'submission_id' => (int)$submission['id'],
            ];
        }
        if (!$this->designWorkflow->claimAttempt($eventKey)) {
            return [
                'accepted' => true,
                'duplicate' => true,
                'workflow' => 'design_approval',
                'status' => 'APPROVAL_PROCESSING',
                'job_id' => (int)$job['id'],
            ];
        }

        try {
            $config = is_file(SETTINGS_FILE)
                ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: [])
                : [];
            $delivery = (new ProductionDeliveryService($this->pdo, $config))->deliver(
                (int)$submission['id'],
                'Persetujuan WA Pelanggan',
                $externalId ?: $eventKey
            );
            $this->designWorkflow->finishAttempt($eventKey, true);
        } catch (Throwable $error) {
            $this->designWorkflow->finishAttempt($eventKey, false, $error->getMessage());
            throw new PaymentReconciliationException(
                'Persetujuan diterima, tetapi pengiriman ke produksi gagal: ' . $error->getMessage(),
                502
            );
        }

        return [
            'accepted' => true,
            'duplicate' => false,
            'workflow' => 'design_approval',
            'status' => 'APPROVED',
            'job_id' => (int)$job['id'],
            'submission_id' => (int)$submission['id'],
            'approval_reply' => $delivery['approval_reply'] ?? null,
            'production_delivery' => $delivery,
        ];
    }

    /** Notifikasi bisa tiba setelah foto. Baca ulang pasangan di reconcileProof di bawah lock ledger. */
    public function reconcileDanaNotice(int $bankId): array
    {
        $bank = $this->bankById($bankId);
        if (($bank['source'] ?? '') !== 'dana' || $bank['parse_method'] !== 'NOTIF'
            || $bank['status'] !== 'AMBIGUOUS' || $bank['listener_sales_key'] !== DanaBusiness::OWNER) {
            return ['matched'=>false];
        }
        $window = (int)PAYMENT_MATCH_WINDOW_MINUTES;
        $stmt = $this->pdo->prepare("SELECT id FROM PaymentProofInbox
            WHERE target_sales_key=? AND status='WAITING_BANK' AND ocr_amount=? AND match_note=?
              AND match_at BETWEEN DATE_SUB(?,INTERVAL {$window} MINUTE) AND DATE_ADD(?,INTERVAL {$window} MINUTE)");
        $stmt->execute([DanaBusiness::OWNER,$bank['amount'],self::DANA_WAIT,$bank['transaction_at'],$bank['transaction_at']]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $result = $this->reconcileProof((int)$id);
            if (!empty($result['matched'])) return $result;
        }
        return ['matched'=>false];
    }

    /** Mutasi DANA tetap di Perlu diperiksa sampai bukti dan notifikasi unik dalam kedua arah. */
    private function danaPair(array $proof): array
    {
        $window = (int)PAYMENT_MATCH_WINDOW_MINUTES;
        $at = $proof['match_at'];
        $amount = $proof['ocr_amount'];
        // DP lama hanya boleh dikeluarkan jika foto, mutasi dan pembayaran saling terhubung pada Nota ini.
        $skipBank = $skipProof = '';
        if ($proof['target_type'] === 'JOB' && preg_match('/^[0-9]{12}$/D', $proof['transfer_reference'] ?? '')) {
            $prior = $this->pdo->prepare("SELECT b.id AS bank_id, i.id AS proof_id
                FROM Payments p
                JOIN BankTransactions b ON b.id=p.transaction_id AND b.matched_payment_id=p.id AND b.matched_job_id=p.job_id
                JOIN PaymentProofInbox i ON i.id=p.proof_inbox_id AND i.matched_payment_id=p.id AND i.matched_transaction_id=b.id
                WHERE p.job_id=? AND p.method='qris' AND p.amount=? AND b.amount=p.amount AND i.ocr_amount=p.amount
                  AND b.source='dana' AND b.status='MATCHED' AND b.listener_sales_key=?
                  AND i.status='MATCHED' AND i.target_type='JOB' AND i.target_id=p.job_id AND i.sender_phone=?
                  AND i.attachment_sha256<>? AND i.transfer_reference REGEXP '^[0-9]{12}$' AND i.transfer_reference<>?
                  AND b.transaction_at<? AND i.match_at<? AND i.matched_at<? FOR UPDATE");
            $prior->execute([$proof['target_id'],$amount,DanaBusiness::OWNER,$proof['sender_phone'],
                $proof['attachment_sha256'],$proof['transfer_reference'],$at,$at,$proof['message_at']]);
            $posted = $prior->fetchAll(PDO::FETCH_ASSOC);
            if ($posted) {
                // Hanya ID numerik dari database. Pemeriksaan hash dan referensi tetap mencakup semua foto.
                $skipBank = ' AND id NOT IN ('.implode(',',array_map('intval',array_column($posted,'bank_id'))).')';
                $skipProof = ' AND id NOT IN ('.implode(',',array_map('intval',array_column($posted,'proof_id'))).')';
            }
        }
        $stmt = $this->pdo->prepare("SELECT * FROM BankTransactions
            WHERE source='dana' AND listener_sales_key=? AND amount=? AND transaction_type='CR' {$skipBank}
              AND transaction_at BETWEEN DATE_SUB(?, INTERVAL {$window} MINUTE) AND DATE_ADD(?, INTERVAL {$window} MINUTE)
            LIMIT 2 FOR UPDATE");
        $stmt->execute([DanaBusiness::OWNER,$amount,$at,$at]);
        $banks = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$banks) return [];
        $bank = $banks[0];
        $clock = $bank['transaction_at'];
        // Mutex rekonsiliasi sudah melindungi pencarian lintas foto, hindari mengunci seluruh histori.
        // Hitung juga bukti yang belum punya target, agar satu bukti kabur tidak dikalahkan secara diam-diam.
        $others = $this->pdo->prepare("SELECT id FROM PaymentProofInbox WHERE id<>? AND (
            attachment_sha256=? OR (transfer_reference IS NOT NULL AND transfer_reference<>'' AND transfer_reference=?)
            OR (ocr_amount=? {$skipProof} AND (target_sales_key=? OR target_sales_key IS NULL)
                AND message_type='IMAGE' AND status IN ('WAITING_BANK','AMBIGUOUS','MATCHED')
                AND match_at BETWEEN DATE_SUB(?,INTERVAL {$window} MINUTE) AND DATE_ADD(?,INTERVAL {$window} MINUTE)))
            LIMIT 1");
        $others->execute([$proof['id'],$proof['attachment_sha256'],$proof['transfer_reference'],$amount,DanaBusiness::OWNER,$clock,$clock]);
        $targets = $this->activeTargets((string)$proof['sender_phone']);
        $single = count($targets) === 1 && $targets[0]['target_type'] === $proof['target_type']
            && $targets[0]['id'] === (int)$proof['target_id'] && $targets[0]['target_sales_key'] === DanaBusiness::OWNER;
        $quoteOk = $proof['target_type'] !== 'QUOTE' || (PAYMENT_RECONCILIATION_AUTO_CONVERT_QUOTES
            && $amount >= ceil($proof['current_remaining_amount']/2));
        if (count($banks) !== 1 || $others->fetchColumn() || !$single || !$quoteOk
            || $bank['status'] !== 'AMBIGUOUS' || $bank['parse_method'] !== 'NOTIF' || $bank['matched_payment_id']
            || $bank['matched_job_id'] || !str_starts_with($bank['external_id'] ?? '', 'notif-')
            || $proof['target_sales_key'] !== DanaBusiness::OWNER || $proof['message_type'] !== 'IMAGE'
            || !$proof['attachment_url'] || !$proof['attachment_sha256'] || $proof['match_time_source'] !== 'OCR'
            || $proof['duplicate_of_proof_id'] || $proof['matched_payment_id'] || $proof['matched_transaction_id']
            || $proof['last_error'] || !self::mentionsQris($proof)
            || (float)$amount !== (float)$bank['amount'] || (float)$amount > $proof['current_remaining_amount']
            || abs(strtotime($proof['message_at'])-strtotime($clock)) > $window*60) {
            $this->pdo->prepare("UPDATE PaymentProofInbox SET status='AMBIGUOUS',target_id=NULL,target_type=NULL,
                match_note=?,updated_at=NOW() WHERE id=? AND status='WAITING_BANK'")->execute([self::DANA_REVIEW,$proof['id']]);
            return [];
        }
        // Transisi ini hanya terlihat di dalam transaksi yang sama dengan penulisan pembayaran.
        $take = $this->pdo->prepare("UPDATE BankTransactions SET status='UNMATCHED' WHERE id=? AND status='AMBIGUOUS' AND source='dana'");
        $take->execute([$bank['id']]);
        if ($take->rowCount() !== 1) throw new PaymentReconciliationException('Notifikasi sedang diproses.',409);
        $bank['status'] = 'UNMATCHED';
        return [$bank];
    }

    /** Caption pencocokan: satu lock database mencegah dua webhook membuat pembayaran dari pasangan yang sama. */
    public function reconcileProof(int $proofId): array
    {
        $this->ensureSchema();
        $this->acquireLock();
        $notifyJobId = 0;
        try {
            $this->pdo->beginTransaction();
            $proofStmt = $this->pdo->prepare('SELECT * FROM PaymentProofInbox WHERE id=? LIMIT 1 FOR UPDATE');
            $proofStmt->execute([$proofId]);
            $proof = $proofStmt->fetch(PDO::FETCH_ASSOC);
            if (!$proof || $proof['status'] !== 'WAITING_BANK') {
                $this->pdo->commit();
                return ['matched' => false];
            }
            if (!$this->targetStillEligible($proof)) {
                $this->markProofAmbiguous($proofId, 'Target job tidak lagi aktif atau sudah lunas.');
                $this->pdo->commit();
                return ['matched' => false];
            }

            $isDana = $proof['match_note'] === self::DANA_WAIT;
            $banks = $isDana ? $this->danaPair($proof) : $this->candidateBanks($proof, true);
            if (!$banks) {
                $this->pdo->commit();
                return ['matched' => false];
            }
            if (count($banks) > 1) {
                $this->markProofAmbiguous($proofId, 'Lebih dari satu mutasi BRImo memiliki nominal dan waktu yang sama.');
                $ids = array_map(static fn(array $row): int => (int)$row['id'], $banks);
                $this->markBanksAmbiguous($ids, 'Lebih dari satu mutasi cocok dengan bukti WA yang sama.');
                $this->pdo->commit();
                return ['matched' => false, 'ambiguous' => true];
            }

            // Caption: sekalipun bukti WA masuk lebih dulu, rekening sumber Mitra harus diperiksa sebelum mengisi ledger pelanggan.
            if (!$isDana && $this->mitraDeposits->verifiedSender($banks[0]) !== null) {
                $this->holdProofsForMitraReview([$proofId]);
                $this->markBanksAmbiguous([(int)$banks[0]['id']], self::MITRA_PROOF_CONFLICT_NOTE);
                $this->pdo->commit();
                return ['matched' => false, 'ambiguous' => true];
            }

            $result = $this->finalizeMatch($banks[0], $proof);
            if (!empty($result['review_required'])) {
                $this->pdo->commit();
                return ['matched' => false, 'ambiguous' => true];
            }
            $notifyJobId = (int)$result['job_id'];
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }
        $designDispatch = $this->dispatchQueuedDesign((string)($result['auto_design_event_key'] ?? ''));
        $this->notifyMatchedJob($notifyJobId);
        return [
            'matched' => true,
            'job_id' => $notifyJobId,
            'payment_id' => (int)($result['payment_id'] ?? 0),
            'payment_position' => $result['payment_position'] ?? null,
            'design_dispatch' => $designDispatch,
        ];
    }

    /** Caption urutan terbalik: mutasi yang tiba belakangan memindai bukti tunggu dengan aturan yang sama. */
    public function reconcileBank(int $bankId): array
    {
        $this->ensureSchema();
        $this->acquireLock();
        $notifyJobId = 0;
        try {
            $this->pdo->beginTransaction();
            $bankStmt = $this->pdo->prepare('SELECT * FROM BankTransactions WHERE id=? LIMIT 1 FOR UPDATE');
            $bankStmt->execute([$bankId]);
            $bank = $bankStmt->fetch(PDO::FETCH_ASSOC);
            if (!$bank || $bank['source'] === 'dana' || $bank['status'] !== 'UNMATCHED') {
                $this->pdo->commit();
                return ['matched' => false];
            }

            // Caption: satu mutasi BRImo masuk satu ledger, dengan pemeriksaan rekening Mitra di dalam lock yang sama.
            $sender = $this->mitraDeposits->verifiedSender($bank);
            if ($sender !== null) {
                $result = $this->reconcileVerifiedMitra($bank, $sender);
                $this->pdo->commit();
                return $result;
            }

            $proofs = $this->candidateProofs($bank, true);
            $proofs = array_values(array_filter($proofs, fn(array $proof): bool => $this->targetStillEligible($proof)));
            if (!$proofs) {
                $this->pdo->commit();
                return ['matched' => false];
            }
            if (count($proofs) > 1) {
                $proofIds = array_map(static fn(array $row): int => (int)$row['id'], $proofs);
                $this->markProofsAmbiguous($proofIds, 'Lebih dari satu bukti WA cocok dengan mutasi BRImo yang sama.');
                $this->markBanksAmbiguous([$bankId], 'Lebih dari satu bukti WA memiliki nominal dan waktu yang sama.');
                $this->pdo->commit();
                return ['matched' => false, 'ambiguous' => true];
            }

            $result = $this->finalizeMatch($bank, $proofs[0]);
            if (!empty($result['review_required'])) {
                $this->pdo->commit();
                return ['matched' => false, 'ambiguous' => true];
            }
            $notifyJobId = (int)$result['job_id'];
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }
        $designDispatch = $this->dispatchQueuedDesign((string)($result['auto_design_event_key'] ?? ''));
        $this->notifyMatchedJob($notifyJobId);
        return [
            'matched' => true,
            'job_id' => $notifyJobId,
            'payment_id' => (int)($result['payment_id'] ?? 0),
            'payment_position' => $result['payment_position'] ?? null,
            'design_dispatch' => $designDispatch,
        ];
    }

    /** Caption dashboard: operator menerima mutasi, mapping Nota, antrean bukti, dan ledger dalam satu snapshot. */
    public function dashboard(string $status = 'ALL', int $limit = 100, ?string $salesScope = null): array
    {
        $this->ensureSchema();
        $limit = max(1, min(200, $limit));
        $allowed = ['ALL', 'UNMATCHED', 'MATCHED', 'AMBIGUOUS', 'IGNORED', 'DELETED'];
        $status = strtoupper(trim($status));
        if (!in_array($status, $allowed, true)) $status = 'ALL';
        $scopeValue = $salesScope !== null && $salesScope !== '' ? $this->pdo->quote($salesScope) : null;
        $bankConditions = [];
        // Caption filter Trash: daftar dan ringkasan utama tidak menghitung arsip yang sudah disisihkan.
        if ($status === 'ALL') {
            $bankConditions[] = "bt.status<>'DELETED'";
        } else {
            $bankConditions[] = 'bt.status=' . $this->pdo->quote($status);
        }
        if ($scopeValue !== null) $bankConditions[] = 'bt.listener_sales_key=' . $scopeValue;
        $where = $bankConditions ? 'WHERE ' . implode(' AND ', $bankConditions) : '';
        $summaryConditions = ["status<>'DELETED'"];
        if ($scopeValue !== null) $summaryConditions[] = 'listener_sales_key=' . $scopeValue;
        $summaryWhere = 'WHERE ' . implode(' AND ', $summaryConditions);
        $proofConditions = ["pi.status NOT IN ('IGNORED','DELETED')"];
        $proofSummaryConditions = ["status NOT IN ('IGNORED','DELETED')"];
        if ($scopeValue !== null) {
            $proofConditions[] = 'pi.target_sales_key=' . $scopeValue;
            $proofSummaryConditions[] = 'target_sales_key=' . $scopeValue;
        }
        $proofWhere = 'WHERE ' . implode(' AND ', $proofConditions);
        $proofSummaryWhere = 'WHERE ' . implode(' AND ', $proofSummaryConditions);
        $ledgerWhere = $scopeValue !== null ? 'WHERE bt.listener_sales_key=' . $scopeValue : '';

        $summary = $this->pdo->query(<<<SQL
SELECT
    SUM(status='UNMATCHED') AS unmatched,
    SUM(status='MATCHED') AS matched,
    SUM(status='AMBIGUOUS') AS ambiguous,
    COUNT(*) AS total
FROM BankTransactions
{$summaryWhere}
SQL)->fetch(PDO::FETCH_ASSOC) ?: [];
        $proofSummary = $this->pdo->query(<<<SQL
SELECT
    SUM(status='WAITING_BANK') AS waiting_bank,
    SUM(status='OCR_FAILED') AS ocr_failed,
    SUM(status='AMBIGUOUS') AS ambiguous,
    COUNT(*) AS total
FROM PaymentProofInbox
{$proofSummaryWhere}
SQL)->fetch(PDO::FETCH_ASSOC) ?: [];

        $transactions = $this->pdo->query(<<<SQL
SELECT bt.*, j.order_number, j.customer_name, j.status AS job_status,
       md.mitra_name, md.mitra_payment_id,
       CASE WHEN bt.source='dana' THEN 'Hamzah Ferdian' ELSE bl.sales_name END AS listener_sales_name,
       p.id AS payment_id, p.proof_url, p.created_at AS payment_created_at,
       CASE WHEN p.id IS NULL THEN NULL ELSE (
           SELECT COUNT(*) FROM Payments px
           WHERE px.job_id=p.job_id AND (px.created_at < p.created_at OR (px.created_at=p.created_at AND px.id<=p.id))
       ) END AS payment_sequence
FROM BankTransactions bt
LEFT JOIN BrimoListeners bl ON bl.id=bt.listener_id
LEFT JOIN BrimoMitraDeposits md ON md.bank_transaction_id=bt.id
LEFT JOIN JobDetails j ON j.id=bt.matched_job_id
LEFT JOIN Payments p ON p.id=bt.matched_payment_id
{$where}
ORDER BY bt.transaction_at DESC, bt.id DESC
LIMIT {$limit}
SQL)->fetchAll(PDO::FETCH_ASSOC);

        // Caption audit lama: nominal baris Diabaikan yang pernah di-nol-kan diturunkan dari teks tanpa mengaktifkan pencocokan.
        foreach ($transactions as &$transaction) {
            $storedAmount = (float)($transaction['amount'] ?? 0);
            $transaction['display_amount'] = $storedAmount;
            if ($storedAmount <= 0 && strtoupper((string)($transaction['status'] ?? '')) === 'IGNORED') {
                $transaction['display_amount'] = WebhookInput::amountFromText((string)($transaction['raw_text'] ?? ''));
            }
        }
        unset($transaction);

        $proofs = $this->pdo->query(<<<SQL
SELECT pi.*, j.order_number, j.customer_name,
       sq.quote_number, sq.customer_name AS quote_customer_name,
       CASE WHEN j.id IS NULL THEN NULL ELSE GREATEST(j.total_price - j.diskon, 0) END AS current_net_total,
       CASE WHEN j.id IS NULL THEN NULL ELSE (
           SELECT COALESCE(SUM(px.amount),0) FROM Payments px WHERE px.job_id=j.id
       ) END AS current_paid_total,
       CASE WHEN matched_payment.id IS NULL THEN NULL ELSE (
           SELECT COALESCE(SUM(px.amount),0) FROM Payments px
           WHERE px.job_id=matched_payment.job_id
             AND (px.created_at < matched_payment.created_at
                  OR (px.created_at=matched_payment.created_at AND px.id<=matched_payment.id))
       ) END AS paid_at_match
FROM PaymentProofInbox pi
LEFT JOIN JobDetails j ON pi.target_type='JOB' AND j.id=pi.target_id
LEFT JOIN SalesQuotations sq ON sq.id=pi.source_quote_id
LEFT JOIN Payments matched_payment ON matched_payment.id=pi.matched_payment_id
{$proofWhere}
ORDER BY pi.message_at DESC, pi.id DESC
LIMIT {$limit}
SQL)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($proofs as &$proof) {
            $decodedCandidates = json_decode((string)($proof['candidate_snapshot_json'] ?? ''), true);
            $proof['candidate_snapshot'] = is_array($decodedCandidates) ? $decodedCandidates : [];
            $this->attachProofPaymentPosition($proof);
            unset(
                $proof['candidate_snapshot_json'],
                $proof['current_net_total'],
                $proof['current_paid_total'],
                $proof['paid_at_match']
            );
        }
        unset($proof);
        $this->attachManualBankCandidates($transactions, $proofs);

        $ledger = $this->pdo->query(<<<SQL
SELECT ledger_base.*,
       CASE
           WHEN ledger_base.paid_after_payment > ledger_base.net_total THEN 'LEBIH_BAYAR'
           WHEN ledger_base.paid_after_payment >= ledger_base.net_total THEN 'LUNAS'
           ELSE 'DP'
       END AS settlement_status,
       GREATEST(ledger_base.net_total - ledger_base.paid_after_payment, 0) AS remaining_amount,
       GREATEST(ledger_base.paid_after_payment - ledger_base.net_total, 0) AS overpayment_amount
FROM (
    SELECT p.id, p.job_id, p.amount, p.method, p.proof_url, p.recorded_by, p.notes, p.created_at,
           p.transaction_id, p.proof_inbox_id, j.order_number, j.customer_name, j.status AS job_status,
           bt.transaction_at, bt.raw_text, CASE WHEN bt.source='dana' THEN 'Hamzah Ferdian' ELSE bl.sales_name END AS listener_sales_name,
           GREATEST((j.total_price - j.diskon), 0) AS net_total,
           (SELECT COALESCE(SUM(px.amount),0) FROM Payments px
            WHERE px.job_id=p.job_id AND (px.created_at < p.created_at OR (px.created_at=p.created_at AND px.id<=p.id))) AS paid_after_payment,
           (SELECT COUNT(*) FROM Payments px
            WHERE px.job_id=p.job_id AND (px.created_at < p.created_at OR (px.created_at=p.created_at AND px.id<=p.id))) AS payment_sequence
    FROM Payments p
    INNER JOIN BankTransactions bt ON bt.id=p.transaction_id
    LEFT JOIN BrimoListeners bl ON bl.id=bt.listener_id
    INNER JOIN JobDetails j ON j.id=p.job_id
    {$ledgerWhere}
) ledger_base
ORDER BY ledger_base.created_at DESC, ledger_base.id DESC
LIMIT {$limit}
SQL)->fetchAll(PDO::FETCH_ASSOC);

        return [
            'summary' => array_map('intval', $summary),
            'proof_summary' => array_map('intval', $proofSummary),
            'transactions' => $transactions,
            'proofs' => $proofs,
            'ledger' => $ledger,
            'listeners' => $this->listeners->list($salesScope),
            'dana_device' => $salesScope === null ? DanaBusiness::health($this->pdo) : null,
            'mitra_partners' => $salesScope === null ? $this->mitraDeposits->activePartners() : [],
            'match_window_minutes' => PAYMENT_MATCH_WINDOW_MINUTES,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
    }

    /** Caption retry admin: hanya baris menunggu yang dicoba ulang, sedangkan ambigu tetap butuh pemeriksaan manusia. */
    public function reconcilePending(int $limit = 100): array
    {
        $this->ensureSchema();
        $limit = max(1, min(500, $limit));
        $bankIds = array_map('intval', $this->pdo->query(
            "SELECT id FROM BankTransactions WHERE status='UNMATCHED' ORDER BY transaction_at ASC LIMIT {$limit}"
        )->fetchAll(PDO::FETCH_COLUMN));
        $proofIds = array_map('intval', $this->pdo->query(
            "SELECT id FROM PaymentProofInbox WHERE status='WAITING_BANK' ORDER BY message_at ASC LIMIT {$limit}"
        )->fetchAll(PDO::FETCH_COLUMN));
        $matched = 0;
        foreach ($proofIds as $id) if (($this->reconcileProof($id)['matched'] ?? false) === true) $matched++;
        foreach ($bankIds as $id) if (($this->reconcileBank($id)['matched'] ?? false) === true) $matched++;
        /** Caption retry desain: tombol rekonsiliasi juga mencoba ulang intent DP yang gagal tanpa mengubah ledger. */
        $designEventKeys = $this->designWorkflow->retryableAttemptKeys('QUOTE_DESIGN_DISPATCH', $limit);
        $designAccepted = 0;
        foreach ($designEventKeys as $eventKey) {
            if (($this->dispatchQueuedDesign($eventKey)['accepted'] ?? false) === true) $designAccepted++;
        }
        return [
            'checked' => count($proofIds) + count($bankIds),
            'matched' => $matched,
            'design_dispatch_checked' => count($designEventKeys),
            'design_dispatch_accepted' => $designAccepted,
        ];
    }

    /** Caption pilihan admin: dashboard memakai snapshot yang sama dengan daftar angka pelanggan. */
    public function assignProofTarget(int $proofId, string $targetType, int $targetId): array
    {
        $this->ensureSchema();
        if ($proofId <= 0 || $targetId <= 0 || !in_array($targetType, ['JOB', 'QUOTE'], true)) {
            throw new PaymentReconciliationException('Pilihan job tidak valid.', 422);
        }
        $proof = $this->proofById($proofId);
        if (!$proof || ($proof['status'] ?? '') !== 'AMBIGUOUS' || !empty($proof['target_id'])) {
            throw new PaymentReconciliationException('Bukti tidak lagi menunggu pilihan job.', 409);
        }
        $candidates = json_decode((string)($proof['candidate_snapshot_json'] ?? ''), true);
        if (!is_array($candidates)) $candidates = [];
        $choiceNumber = null;
        foreach ($candidates as $index => $candidate) {
            if (($candidate['target_type'] ?? '') !== $targetType) continue;
            if ((int)($candidate['id'] ?? 0) !== $targetId) continue;
            $choiceNumber = $index + 1;
            break;
        }
        if ($choiceNumber === null) throw new PaymentReconciliationException('Job tidak termasuk kandidat bukti ini.', 422);

        $phone = (string)$proof['sender_phone'];
        return $this->resolveAmbiguousChoice($phone, $choiceNumber, $this->activeTargets($phone), $proofId);
    }

    /** Caption pilihan bank: admin mengesahkan job dari mutasi kredit lalu server mengikat bukti yang tepat secara atomik. */
    public function assignBankTarget(int $bankId, int $proofId, string $targetType, int $targetId, bool $confirmOverpayment = false, string $danaRrn = ''): array
    {
        $this->ensureSchema();
        if ($bankId <= 0 || $proofId <= 0 || $targetId <= 0 || !in_array($targetType, ['JOB', 'QUOTE'], true)) {
            throw new PaymentReconciliationException('Pilihan mutasi dan job tidak valid.', 422);
        }

        $this->acquireLock();
        $notifyJobId = 0;
        try {
            $this->pdo->beginTransaction();
            $bankStmt = $this->pdo->prepare('SELECT * FROM BankTransactions WHERE id=? LIMIT 1 FOR UPDATE');
            $bankStmt->execute([$bankId]);
            $bank = $bankStmt->fetch(PDO::FETCH_ASSOC);
            if (!$bank || !in_array((string)$bank['status'], ['UNMATCHED', 'AMBIGUOUS'], true)) {
                throw new PaymentReconciliationException('Mutasi tidak lagi menunggu pilihan job.', 409);
            }

            $proofStmt = $this->pdo->prepare('SELECT * FROM PaymentProofInbox WHERE id=? LIMIT 1 FOR UPDATE');
            $proofStmt->execute([$proofId]);
            $proof = $proofStmt->fetch(PDO::FETCH_ASSOC);
            // Pasangan DANA yang tersisa di antrean perlu pengesahan admin. Kunci target yang sudah dipilih pelanggan.
            $dana = $bank['source'] === 'dana';
            if (!$dana && $proof && self::mentionsQris($proof)) {
                throw new PaymentReconciliationException('Periksa bukti QRIS melalui mutasi merchant.');
            }
            $waiting = $dana && $proof && $proof['status'] === 'WAITING_BANK'
                && (int)$proof['target_id'] === $targetId && $proof['target_type'] === $targetType;
            if (!$waiting && (!$proof || ($proof['status'] ?? '') !== 'AMBIGUOUS' || !empty($proof['target_id']))) {
                throw new PaymentReconciliationException('Bukti tidak lagi menunggu pilihan job.', 409);
            }

            $candidates = json_decode((string)($proof['candidate_snapshot_json'] ?? ''), true);
            if (!is_array($candidates)) $candidates = [];
            $selectedSnapshot = null;
            foreach ($candidates as $candidate) {
                if (($candidate['target_type'] ?? '') !== $targetType) continue;
                if ((int)($candidate['id'] ?? 0) !== $targetId) continue;
                $selectedSnapshot = $candidate;
                break;
            }
            if (!$selectedSnapshot) throw new PaymentReconciliationException('Job tidak termasuk kandidat bukti ini.', 422);

            $selected = $this->findActiveTarget($this->activeTargets((string)$proof['sender_phone']), $selectedSnapshot);
            if (!$selected) throw new PaymentReconciliationException('Job pilihan sudah tidak aktif atau sudah lunas.', 409);
            $salesKey = trim((string)($selected['target_sales_key'] ?? ''));
            if ($salesKey === '' || !hash_equals((string)($bank['listener_sales_key'] ?? ''), $salesKey)) {
                throw new PaymentReconciliationException('Pemilik mutasi berbeda dari sales pada job.', 422);
            }
            if (abs((float)$bank['amount'] - (float)$proof['ocr_amount']) >= 0.5) {
                throw new PaymentReconciliationException('Nominal mutasi dan bukti tidak sama.', 422);
            }

            [$matchAt, $matchTimeSource] = $this->proofMatchClock($proof);
            $bankTime = strtotime((string)$bank['transaction_at']);
            $proofTime = strtotime($matchAt);
            if ($bankTime === false || $proofTime === false || abs($bankTime - $proofTime) > PAYMENT_MATCH_WINDOW_MINUTES * 60) {
                throw new PaymentReconciliationException('Waktu mutasi dan bukti berada di luar toleransi.', 422);
            }

            $sourceQuoteId = $targetType === 'QUOTE'
                ? $targetId
                : ($proof['source_quote_id'] !== null ? (int)$proof['source_quote_id'] : null);
            if ($dana) {
                if ($proof['duplicate_of_proof_id'] || $proof['matched_payment_id'] || $proof['matched_transaction_id']
                    || !empty($bank['matched_payment_id']) || !empty($bank['matched_job_id'])) {
                    throw new PaymentReconciliationException('Bukti atau mutasi sudah pernah dipakai.',409);
                }
                DanaBusiness::verify($this->pdo, $bank, $danaRrn);
                if ($confirmOverpayment || (float)$bank['amount'] !== (float)$proof['ocr_amount']) {
                    throw new PaymentReconciliationException('Periksa kembali nominal DANA dan sisa tagihan.');
                }
            }
            if (!$waiting) {
                $updateProof = $this->pdo->prepare(<<<'SQL'
UPDATE PaymentProofInbox
SET target_type=?, target_id=?, target_sales_key=?, target_sales_name=?, source_quote_id=?,
    match_at=?, match_time_source=?, status='WAITING_BANK',
    match_note='Pilihan admin dari mutasi diterima.', last_error=NULL, updated_at=NOW()
WHERE id=? AND status='AMBIGUOUS' AND target_id IS NULL
SQL);
                $updateProof->execute([
                    $targetType,
                    $targetId,
                    $salesKey,
                    $selected['target_sales_name'] ?: null,
                    $sourceQuoteId,
                    $matchAt,
                    $matchTimeSource,
                    $proofId,
                ]);
                if ($updateProof->rowCount() !== 1) {
                    throw new PaymentReconciliationException('Bukti sedang diproses oleh permintaan lain.', 409);
                }
            }
            $this->pdo->prepare(
                "UPDATE BankTransactions SET status='UNMATCHED', match_note='Job dipilih admin dari mutasi.', updated_at=NOW() "
                . "WHERE id=? AND status IN ('UNMATCHED','AMBIGUOUS')"
            )->execute([$bankId]);

            $proof['target_type'] = $targetType;
            $proof['target_id'] = $targetId;
            $proof['target_sales_key'] = $salesKey;
            $proof['target_sales_name'] = $selected['target_sales_name'] ?: null;
            $proof['source_quote_id'] = $sourceQuoteId;
            $proof['match_at'] = $matchAt;
            $proof['match_time_source'] = $matchTimeSource;
            $proof['status'] = 'WAITING_BANK';
            $bank['status'] = 'UNMATCHED';

            $result = $this->finalizeMatch($bank, $proof, $confirmOverpayment, true);
            $notifyJobId = (int)$result['job_id'];
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }

        $designDispatch = $this->dispatchQueuedDesign((string)($result['auto_design_event_key'] ?? ''));
        $this->notifyMatchedJob($notifyJobId);
        $row = $this->bankById($bankId);
        $row['payment_position'] = $result['payment_position'] ?? null;
        $row['design_dispatch'] = $designDispatch;
        return $row;
    }

    /** Caption deposit Mitra: lock yang sama dengan pembayaran Nota menjamin satu tujuan untuk tiap mutasi. */
    public function assignMitraDeposit(int $bankId, int $partnerId, string $actor): array
    {
        if ($bankId <= 0 || $partnerId <= 0 || trim($actor) === '') {
            throw new PaymentReconciliationException('Pilihan mutasi atau akun Mitra tidak valid.', 422);
        }
        $this->ensureSchema();
        $this->acquireLock();
        try {
            $this->pdo->beginTransaction();
            $stmt = $this->pdo->prepare('SELECT * FROM BankTransactions WHERE id=? FOR UPDATE');
            $stmt->execute([$bankId]);
            $bank = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$bank || $bank['source'] !== 'brimo' || $bank['transaction_type'] !== 'CR' || !$bank['listener_id']
                || (float)$bank['amount'] <= 0 || !in_array($bank['status'], ['UNMATCHED', 'AMBIGUOUS'], true)
                || $bank['matched_payment_id'] || $bank['matched_job_id']) {
                throw new PaymentReconciliationException('Mutasi BRImo tidak tersedia untuk deposit Mitra.', 409);
            }
            if ($this->mitraConflictingProofIds($bank)) {
                throw new PaymentReconciliationException('Ada bukti pelanggan yang cocok. Periksa antrean bukti sebelum mencatat deposit.', 409);
            }

            $deposit = $this->recordMitraDeposit($bank, $partnerId, $actor, 'Deposit Mitra disahkan admin dari mutasi BRImo.');
            $this->pdo->commit();
            return ['id' => $bankId, 'status' => 'MATCHED'] + $deposit;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }
    }

    /** Caption: bukti pelanggan, nama yang berbeda, atau riwayat deposit serupa membutuhkan keputusan admin. */
    private function reconcileVerifiedMitra(array $bank, array $sender): array
    {
        $bankId = (int)$bank['id'];
        $proofIds = $this->mitraConflictingProofIds($bank);
        if ($proofIds) {
            $this->holdProofsForMitraReview($proofIds);
            $this->markBanksAmbiguous([$bankId], self::MITRA_PROOF_CONFLICT_NOTE);
            return ['matched' => false, 'ambiguous' => true];
        }
        if ($sender['holder_conflict']) {
            $this->markBanksAmbiguous([$bankId], 'Nama pengirim BRImo berbeda dari nama pada rekening Mitra terverifikasi.');
            return ['matched' => false, 'ambiguous' => true];
        }

        $note = 'Deposit Mitra otomatis dari rekening pengirim BRImo •••• ' . $sender['last4']
            . ' (verifikasi #' . (int)$sender['id'] . ').';
        try {
            $deposit = $this->recordMitraDeposit($bank, (int)$sender['user_id'], 'Otomatis BRImo', $note);
            return ['matched' => true] + $deposit;
        } catch (PaymentReconciliationException $error) {
            if ($error->httpStatus !== 409) throw $error;
            $this->markBanksAmbiguous([$bankId], $error->getMessage());
            return ['matched' => false, 'ambiguous' => true];
        }
    }

    /** Caption: admin dan pencocokan otomatis memeriksa seluruh antrean berpotensi cocok dari waktu dan nominal bank. */
    private function mitraConflictingProofIds(array $bank): array
    {
        $window = (int)PAYMENT_MATCH_WINDOW_MINUTES;
        $stmt = $this->pdo->prepare(<<<SQL
SELECT id FROM PaymentProofInbox
WHERE status IN ('WAITING_BANK','AMBIGUOUS') AND duplicate_of_proof_id IS NULL
  AND ocr_amount=? AND (target_sales_key=? OR target_sales_key IS NULL)
  AND match_at BETWEEN DATE_SUB(?, INTERVAL {$window} MINUTE) AND DATE_ADD(?, INTERVAL {$window} MINUTE)
FOR UPDATE
SQL);
        $stmt->execute([$bank['amount'], $bank['listener_sales_key'], $bank['transaction_at'], $bank['transaction_at']]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Caption: lepaskan pilihan otomatis agar admin bisa menilai ulang dari snapshot kandidat yang sudah disimpan. */
    private function holdProofsForMitraReview(array $ids): void
    {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(<<<SQL
UPDATE PaymentProofInbox
SET target_type=NULL, target_id=NULL, source_quote_id=NULL,
    status='AMBIGUOUS', match_note=?, updated_at=NOW()
WHERE id IN ({$placeholders}) AND status IN ('WAITING_BANK','AMBIGUOUS')
SQL);
        $stmt->execute([self::MITRA_PROOF_CONFLICT_NOTE, ...$ids]);
    }

    /** Caption: ledger Mitra dan status bank berubah bersama, baik dengan persetujuan admin maupun rekening terverifikasi. */
    private function recordMitraDeposit(array $bank, int $partnerId, string $actor, string $note): array
    {
        $deposit = $this->mitraDeposits->record($bank, $partnerId, $actor);
        $stmt = $this->pdo->prepare(<<<'SQL'
UPDATE BankTransactions SET status='MATCHED', matched_at=NOW(), match_note=?
WHERE id=? AND status IN ('UNMATCHED','AMBIGUOUS')
SQL);
        $stmt->execute([$note, $bank['id']]);
        if ($stmt->rowCount() !== 1) throw new RuntimeException('Status mutasi berubah saat mencatat deposit.');
        return $deposit;
    }

    /** Caption pemulihan Trash: setor tunai dikembalikan sebagai arsip diabaikan, bukan kandidat pembayaran pelanggan. */
    public function restoreBankTransaction(int $bankId): array
    {
        $this->ensureSchema();
        if ($bankId <= 0) throw new PaymentReconciliationException('ID mutasi tidak valid.', 422);
        $this->acquireLock();
        try {
            $this->pdo->beginTransaction();
            $stmt = $this->pdo->prepare('SELECT * FROM BankTransactions WHERE id=? LIMIT 1 FOR UPDATE');
            $stmt->execute([$bankId]);
            $bank = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$bank) throw new PaymentReconciliationException('Mutasi BRImo tidak ditemukan.', 404);
            if (($bank['status'] ?? '') !== 'DELETED') {
                throw new PaymentReconciliationException('Mutasi tidak berada di Trash.', 409);
            }
            if (!empty($bank['matched_payment_id'])) {
                throw new PaymentReconciliationException('Mutasi yang terhubung ke ledger tidak boleh dipulihkan dari Trash.', 409);
            }
            $update = $this->pdo->prepare(<<<'SQL'
UPDATE BankTransactions
SET status='IGNORED', match_note='Dipulihkan dari Trash; tetap dikecualikan dari pencocokan pelanggan.', updated_at=NOW()
WHERE id=? AND status='DELETED' AND matched_payment_id IS NULL
SQL);
            $update->execute([$bankId]);
            if ($update->rowCount() !== 1) {
                throw new PaymentReconciliationException('Mutasi sedang diubah oleh proses lain.', 409);
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }
        return $this->bankById($bankId);
    }

    /** Caption hapus aman: bukti keluar dari antrean tanpa menghapus foto atau jejak audit keuangan. */
    public function dismissProof(int $proofId): array
    {
        $this->ensureSchema();
        if ($proofId <= 0) throw new PaymentReconciliationException('ID bukti tidak valid.', 422);
        $this->acquireLock();
        try {
            $this->pdo->beginTransaction();
            $stmt = $this->pdo->prepare('SELECT * FROM PaymentProofInbox WHERE id=? LIMIT 1 FOR UPDATE');
            $stmt->execute([$proofId]);
            $proof = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$proof) throw new PaymentReconciliationException('Bukti WhatsApp tidak ditemukan.', 404);
            if (($proof['status'] ?? '') === 'MATCHED' || !empty($proof['matched_payment_id'])) {
                throw new PaymentReconciliationException('Bukti yang sudah masuk ledger tidak boleh dihapus dari antrean.', 409);
            }
            $update = $this->pdo->prepare(<<<'SQL'
UPDATE PaymentProofInbox
SET status='DELETED', match_note='Deleted dari tampilan oleh admin; jejak audit dan lampiran tetap disimpan.',
    last_error=NULL, updated_at=NOW()
WHERE id=? AND status<>'MATCHED'
SQL);
            $update->execute([$proofId]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }
        return ['id' => $proofId, 'status' => 'DELETED'];
    }

    /** Caption hapus permanen: hanya bukti tanpa ledger yang boleh dihapus dari database dan folder terkelola. */
    public function deleteProofPermanently(int $proofId): array
    {
        $this->ensureSchema();
        if ($proofId <= 0) throw new PaymentReconciliationException('ID bukti tidak valid.', 422);
        $this->acquireLock();
        $rows = [];
        try {
            $this->pdo->beginTransaction();
            $exactStmt = $this->pdo->prepare('SELECT * FROM PaymentProofInbox WHERE id=? LIMIT 1 FOR UPDATE');
            $exactStmt->execute([$proofId]);
            $exact = $exactStmt->fetch(PDO::FETCH_ASSOC);
            if (!$exact) throw new PaymentReconciliationException('Bukti WhatsApp tidak ditemukan.', 404);
            $childrenStmt = $this->pdo->prepare(
                'SELECT * FROM PaymentProofInbox WHERE duplicate_of_proof_id=? ORDER BY id FOR UPDATE'
            );
            $childrenStmt->execute([$proofId]);
            $rows = [$exact, ...$childrenStmt->fetchAll(PDO::FETCH_ASSOC)];
            foreach ($rows as $row) {
                if (($row['status'] ?? '') === 'MATCHED' || !empty($row['matched_payment_id'])) {
                    throw new PaymentReconciliationException('Bukti yang sudah masuk ledger tidak boleh dihapus permanen.', 409);
                }
            }
            $ids = array_map(static fn(array $row): int => (int)$row['id'], $rows);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $paymentCheck = $this->pdo->prepare(
                "SELECT COUNT(*) FROM Payments WHERE proof_inbox_id IN ({$placeholders})"
            );
            $paymentCheck->execute($ids);
            if ((int)$paymentCheck->fetchColumn() > 0) {
                throw new PaymentReconciliationException('Bukti masih terhubung ke ledger pembayaran.', 409);
            }
            $deleteDeliveries = $this->pdo->prepare(
                "DELETE FROM PaymentProofDeliveries WHERE proof_id IN ({$placeholders})"
            );
            $deleteDeliveries->execute($ids);
            $deleteProofs = $this->pdo->prepare(
                "DELETE FROM PaymentProofInbox WHERE id IN ({$placeholders})"
            );
            $deleteProofs->execute($ids);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }

        $storage = new PaymentProofStorage(JOB_ROOT);
        $deletedFiles = 0;
        foreach (array_unique(array_filter(array_column($rows, 'attachment_url'))) as $url) {
            $path = rtrim(JOB_ROOT, '/') . '/' . ltrim((string)$url, '/');
            $existed = is_file($path);
            $storage->discard(['path' => $path]);
            if ($existed && !is_file($path)) $deletedFiles++;
        }
        return ['id' => $proofId, 'status' => 'PERMANENTLY_DELETED', 'rows_deleted' => count($rows), 'files_deleted' => $deletedFiles];
    }

    /** Caption whitelist SQL: format 08, 628, dan 8 dibandingkan utuh setelah simbol dibuang. */
    private function activeTargets(string $phone): array
    {
        $local = '0' . substr($phone, 2);
        $withoutCountry = substr($phone, 2);
        $statusPlaceholders = implode(',', array_fill(0, count(self::ACTIVE_JOB_STATUSES), '?'));
        $sql = <<<SQL
SELECT j.id, j.order_number AS reference, j.customer_name, j.status, j.total_price, j.diskon, j.sales_name,
       COALESCE(p.paid,0) AS paid
FROM JobDetails j
LEFT JOIN (SELECT job_id, SUM(amount) AS paid FROM Payments GROUP BY job_id) p ON p.job_id=j.id
WHERE j.status IN ({$statusPlaceholders})
  AND COALESCE(j.is_paid,0)=0
  AND REGEXP_REPLACE(COALESCE(j.customer_phone,''), '[^0-9]', '') IN (?,?,?)
ORDER BY j.updatedAt DESC, j.id DESC
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([...self::ACTIVE_JOB_STATUSES, $phone, $local, $withoutCountry]);
        $targets = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $remaining = max(0.0, (float)$row['total_price'] - (float)$row['diskon'] - (float)$row['paid']);
            if ($remaining <= 0) continue;
            $salesName = trim((string)($row['sales_name'] ?? ''));
            $netTotal = max(0.0, (float)$row['total_price'] - (float)$row['diskon']);
            $targets[] = [
                'target_type' => 'JOB',
                'id' => (int)$row['id'],
                'reference' => (string)$row['reference'],
                'customer_name' => (string)$row['customer_name'],
                'status' => (string)$row['status'],
                'net_total' => $netTotal,
                'paid_amount' => (float)$row['paid'],
                'remaining_amount' => $remaining,
                'target_sales_key' => \salesIdentityKey($salesName),
                'target_sales_name' => $salesName,
            ];
        }

        $quoteStmt = $this->pdo->prepare(<<<'SQL'
SELECT id, quote_number, customer_name, status, total_price, diskon, sales_name, assist_for_sales
FROM SalesQuotations
WHERE status='PENAWARAN'
  AND REGEXP_REPLACE(COALESCE(customer_phone,''), '[^0-9]', '') IN (?,?,?)
ORDER BY updatedAt DESC, id DESC
SQL);
        $quoteStmt->execute([$phone, $local, $withoutCountry]);
        foreach ($quoteStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $remaining = max(0.0, (float)$row['total_price'] - (float)$row['diskon']);
            if ($remaining <= 0) continue;
            $salesName = trim((string)($row['assist_for_sales'] ?? ''))
                ?: trim((string)($row['sales_name'] ?? ''));
            $targets[] = [
                'target_type' => 'QUOTE',
                'id' => (int)$row['id'],
                'reference' => (string)$row['quote_number'],
                'customer_name' => (string)$row['customer_name'],
                'status' => 'PENAWARAN',
                'net_total' => $remaining,
                'paid_amount' => 0.0,
                'remaining_amount' => $remaining,
                'target_sales_key' => \salesIdentityKey($salesName),
                'target_sales_name' => $salesName,
            ];
        }
        return $targets;
    }

    /** Caption target: referensi Nota mengalahkan nominal; tanpa petunjuk mesin wajib memperoleh kandidat tunggal. */
    private function chooseTarget(array $targets, float $amount, string $message): ?array
    {
        $message = strtolower($message);
        $byReference = array_values(array_filter($targets, static function (array $target) use ($message): bool {
            $reference = strtolower(trim((string)($target['reference'] ?? '')));
            return $reference !== '' && str_contains($message, $reference);
        }));
        if (count($byReference) === 1) return $byReference[0];

        $byAmount = array_values(array_filter($targets, static fn(array $target): bool =>
            abs((float)($target['remaining_amount'] ?? 0) - $amount) < 0.5
        ));
        if (count($byAmount) === 1) return $byAmount[0];
        return count($targets) === 1 ? $targets[0] : null;
    }

    /** Caption pilihan ambigu: satu angka mengikat bukti terakhir ke kandidat yang masih aktif. */
    private function resolveAmbiguousChoice(
        string $phone,
        int $choiceNumber,
        array $activeTargets,
        ?int $expectedProofId = null
    ): array
    {
        $this->acquireLock();
        try {
            $this->pdo->beginTransaction();
            $proofConstraint = $expectedProofId !== null ? ' AND id=?' : '';
            $stmt = $this->pdo->prepare(<<<SQL
SELECT * FROM PaymentProofInbox
WHERE sender_phone=? AND status='AMBIGUOUS' AND target_id IS NULL
  AND candidate_snapshot_json IS NOT NULL
  AND COALESCE(match_note,'') NOT IN (?,?,?)
  AND received_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
  {$proofConstraint}
ORDER BY received_at DESC, id DESC
LIMIT 1
FOR UPDATE
SQL);
            $parameters = [$phone, self::ALLOCATION_REVIEW_NOTE, self::MITRA_PROOF_CONFLICT_NOTE, self::DANA_REVIEW];
            if ($expectedProofId !== null) $parameters[] = $expectedProofId;
            $stmt->execute($parameters);
            $proof = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$proof) {
                $this->pdo->commit();
                if ($expectedProofId !== null) {
                    throw new PaymentReconciliationException('Bukti tidak lagi menunggu pilihan job.', 409);
                }
                return [
                    'accepted' => false,
                    'status' => 'IGNORED',
                    'reason' => 'Tidak ada pilihan pembayaran yang sedang menunggu.',
                ];
            }

            $candidates = json_decode((string)$proof['candidate_snapshot_json'], true);
            if (!is_array($candidates)) $candidates = [];
            $selectedSnapshot = $candidates[$choiceNumber - 1] ?? null;
            if (!is_array($selectedSnapshot)) {
                $this->pdo->commit();
                $proof['accepted'] = true;
                $proof['control_message'] = true;
                $proof['reply_text'] = PaymentAmbiguity::prompt((float)$proof['ocr_amount'], $candidates, true);
                return $proof;
            }

            $selected = $this->findActiveTarget($activeTargets, $selectedSnapshot);
            if (!$selected) {
                $this->pdo->commit();
                $proof['accepted'] = true;
                $proof['control_message'] = true;
                $proof['reply_text'] = 'Job pilihan sudah tidak aktif. Kirim bukti transfer kembali agar daftar diperbarui.';
                return $proof;
            }

            [$matchAt, $matchTimeSource] = $this->proofMatchClock($proof);

            $sourceQuoteId = ($selected['target_type'] ?? '') === 'QUOTE'
                ? (int)$selected['id']
                : ($proof['source_quote_id'] !== null ? (int)$proof['source_quote_id'] : null);
            $update = $this->pdo->prepare(<<<'SQL'
UPDATE PaymentProofInbox
SET target_type=?, target_id=?, target_sales_key=?, target_sales_name=?, source_quote_id=?,
    match_at=?, match_time_source=?, status='WAITING_BANK',
    match_note='Pilihan pelanggan diterima. Menunggu mutasi BRImo dari rekening sales yang sama.',
    last_error=NULL, updated_at=NOW()
WHERE id=? AND status='AMBIGUOUS' AND target_id IS NULL
SQL);
            $update->execute([
                $selected['target_type'],
                (int)$selected['id'],
                $selected['target_sales_key'] ?: null,
                $selected['target_sales_name'] ?: null,
                $sourceQuoteId,
                $matchAt,
                $matchTimeSource,
                (int)$proof['id'],
            ]);
            if ($update->rowCount() !== 1) throw new RuntimeException('Pilihan pembayaran sedang diproses request lain.');
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }

        $match = $this->reconcileProof((int)$proof['id']);
        $row = $this->proofById((int)$proof['id']);
        $row['accepted'] = true;
        $row['duplicate'] = false;
        $row['control_message'] = true;
        $row['new_match'] = (bool)($match['matched'] ?? false);
        if (($match['matched'] ?? false) === true) {
            $target = $this->matchedTargetSummary((int)$proof['id']);
            $row['payment_position'] = $match['payment_position'] ?? null;
            $row['reply_text'] = PaymentAmbiguity::matchedReply(
                (float)$proof['ocr_amount'],
                $target ?: $selected,
                (array)($match['payment_position'] ?? [])
            );
            return $row;
        }

        if (($row['match_note'] ?? '') === self::ALLOCATION_REVIEW_NOTE) {
            $row['reply_text'] = 'Nominal transfer melebihi sisa tagihan. Admin akan memeriksa alokasinya.';
            return $row;
        }
        if (($row['match_note'] ?? '') === self::MITRA_PROOF_CONFLICT_NOTE) {
            $row['reply_text'] = 'Admin akan memeriksa tujuan transfer ini.';
            return $row;
        }
        $row['reply_text'] = ($row['status'] ?? '') === 'AMBIGUOUS'
            ? PaymentAmbiguity::waitingReply((float)$proof['ocr_amount'], $selected)
                . "\nMutasi BRImo ganda ditemukan dan perlu diperiksa admin."
            : PaymentAmbiguity::waitingReply((float)$proof['ocr_amount'], $selected);
        return $row;
    }

    /** Caption validasi pilihan: snapshot lama hanya boleh menunjuk target yang masih ada pada whitelist terbaru. */
    private function findActiveTarget(array $activeTargets, array $snapshot): ?array
    {
        foreach ($activeTargets as $target) {
            if (($target['target_type'] ?? '') !== ($snapshot['target_type'] ?? '')) continue;
            if ((int)($target['id'] ?? 0) !== (int)($snapshot['id'] ?? 0)) continue;
            return $target;
        }
        return null;
    }

    /** Caption balasan ambigu: retry provider mengulang daftar yang sama tanpa OCR atau row baru. */
    private function withAmbiguityReply(array $proof, bool $invalidChoice = false): array
    {
        if (($proof['status'] ?? '') !== 'AMBIGUOUS' || !empty($proof['target_id'])
            || in_array($proof['match_note'] ?? '', [self::ALLOCATION_REVIEW_NOTE, self::MITRA_PROOF_CONFLICT_NOTE, self::DANA_REVIEW], true)) return $proof;
        $candidates = json_decode((string)($proof['candidate_snapshot_json'] ?? ''), true);
        if (!is_array($candidates)) $candidates = [];
        $proof['reply_text'] = PaymentAmbiguity::prompt(
            (float)($proof['ocr_amount'] ?? 0),
            $candidates,
            $invalidChoice
        );
        return $proof;
    }

    /** Caption waktu bukti: waktu transaksi hasil OCR dipakai bila nominalnya tetap sama dengan bukti tersimpan. */
    private function proofMatchClock(array $proof): array
    {
        $matchAt = (string)($proof['match_at'] ?: $proof['message_at']);
        $matchTimeSource = (string)($proof['match_time_source'] ?: 'MESSAGE');
        $rawText = trim((string)($proof['ocr_raw_text'] ?? ''));
        if ($rawText === '') return [$matchAt, $matchTimeSource];

        $parsed = PaymentProofOcr::parseLocalText($rawText, (string)$proof['message_at']);
        $parsedAt = trim((string)($parsed['transaction_at'] ?? ''));
        $sameAmount = abs((float)($parsed['amount'] ?? 0) - (float)$proof['ocr_amount']) < 0.5;
        if (($parsed['is_payment_proof'] ?? false) === true && $sameAmount && $parsedAt !== '') {
            return [$parsedAt, 'OCR'];
        }
        return [$matchAt, $matchTimeSource];
    }

    /** Caption antrean pilihan: hanya bukti terbaru dalam 24 jam yang boleh memicu pengingat balasan angka. */
    private function latestTargetAmbiguity(string $phone): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
SELECT * FROM PaymentProofInbox
WHERE sender_phone=? AND status='AMBIGUOUS' AND target_id IS NULL
  AND candidate_snapshot_json IS NOT NULL
  AND COALESCE(match_note,'') NOT IN (?,?,?)
  AND received_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
ORDER BY received_at DESC, id DESC
LIMIT 1
SQL);
        $stmt->execute([$phone, self::ALLOCATION_REVIEW_NOTE, self::MITRA_PROOF_CONFLICT_NOTE, self::DANA_REVIEW]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Caption ringkasan hasil: nomor JO sesudah konversi SQ dipakai pada pesan konfirmasi pelanggan. */
    private function matchedTargetSummary(int $proofId): array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
SELECT j.order_number AS reference, j.customer_name
FROM PaymentProofInbox pi
INNER JOIN JobDetails j ON j.id=pi.target_id AND pi.target_type='JOB'
WHERE pi.id=?
LIMIT 1
SQL);
        $stmt->execute([$proofId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** Caption finalisasi: payment, mutasi, bukti, ringkasan job, dan outbox disahkan dalam transaksi yang sama. */
    private function finalizeMatch(array $bank, array $proof, bool $confirmOverpayment = false, bool $adminSelection = false): array
    {
        // Periksa kedua arah di bawah lock. Pilihan admin sudah diperiksa oleh assignBankTarget.
        $dana = ($bank['source'] ?? '') === 'dana';
        if ($dana && !$adminSelection && ($proof['match_note'] !== self::DANA_WAIT || $bank['status'] !== 'UNMATCHED')) {
            throw new PaymentReconciliationException('Bukti DANA perlu diperiksa.',409);
        }
        if (!$adminSelection && !$dana) {
            $banks = $this->candidateBanks($proof, true);
            $proofs = $this->candidateProofs($bank, true);
            if (count($banks) !== 1 || count($proofs) !== 1
                || (int)$banks[0]['id'] !== (int)$bank['id'] || (int)$proofs[0]['id'] !== (int)$proof['id']) {
                $note = 'Pasangan mutasi dan bukti tidak unik. Periksa alokasi secara manual.';
                $this->markBanksAmbiguous(array_unique([(int)$bank['id'], ...array_column($banks, 'id')]), $note);
                $this->markProofsAmbiguous(array_unique([(int)$proof['id'], ...array_column($proofs, 'id')]), $note);
                return ['review_required' => true];
            }
        }
        $bankSalesKey = trim((string)($bank['listener_sales_key'] ?? ''));
        $proofSalesKey = trim((string)($proof['target_sales_key'] ?? ''));
        if ($bankSalesKey === '' || $proofSalesKey === '' || !hash_equals($bankSalesKey, $proofSalesKey)) {
            throw new RuntimeException('Rekening BRImo tidak sama dengan pemilik sales pada Nota.');
        }
        if (!$this->targetStillEligible($proof)) {
            throw new PaymentReconciliationException('Target pembayaran berubah. Muat ulang daftar dan periksa kembali.', 409);
        }
        // Caption: pemilihan target tunggal tidak membuktikan bahwa seluruh transfer ditujukan untuk tagihannya.
        if (round((float)$bank['amount'], 2) > round((float)$proof['current_remaining_amount'], 2) && !$confirmOverpayment) {
            $note = self::ALLOCATION_REVIEW_NOTE;
            if ($adminSelection) throw new PaymentReconciliationException($note, 409);
            $this->pdo->prepare(
                "UPDATE PaymentProofInbox SET target_type=NULL, target_id=NULL, source_quote_id=NULL, "
                . "status='AMBIGUOUS', match_note=?, updated_at=NOW() WHERE id=? AND status='WAITING_BANK'"
            )->execute([$note, (int)$proof['id']]);
            $this->markBanksAmbiguous([(int)$bank['id']], $note);
            return ['review_required' => true];
        }
        $jobId = 0;
        $autoDesignEventKey = '';
        if (($proof['target_type'] ?? '') === 'QUOTE') {
            if (!PAYMENT_RECONCILIATION_AUTO_CONVERT_QUOTES) {
                throw new RuntimeException('Konversi otomatis Penawaran dinonaktifkan.');
            }
            $quoteId = (int)$proof['target_id'];
            $conversion = $this->convertQuoteToJob($quoteId);
            $jobId = (int)$conversion['job_id'];
            if (!empty($conversion['created']) && !empty($conversion['has_references'])) {
                $autoDesignEventKey = $this->designWorkflow->queueAttempt(
                    'QUOTE_DESIGN_DISPATCH',
                    'quote_design_dispatch:' . $quoteId . ':' . $jobId,
                    $jobId,
                    null,
                    null,
                    ['quote_id' => $quoteId]
                );
            }
            $this->pdo->prepare(
                "UPDATE PaymentProofInbox SET target_type='JOB', target_id=?, source_quote_id=COALESCE(source_quote_id,?), updated_at=NOW() WHERE id=?"
            )->execute([$jobId, $quoteId, (int)$proof['id']]);
        } else {
            $jobId = (int)($proof['target_id'] ?? 0);
        }
        if ($jobId <= 0) throw new RuntimeException('Target job rekonsiliasi tidak tersedia.');

        $jobStmt = $this->pdo->prepare('SELECT id, order_number, status, is_paid, desain_referensi, ukuran_items FROM JobDetails WHERE id=? LIMIT 1 FOR UPDATE');
        $jobStmt->execute([$jobId]);
        $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
        if (!$job || !in_array($job['status'], self::ACTIVE_JOB_STATUSES, true) || (int)$job['is_paid'] === 1) {
            throw new RuntimeException('Target job sudah tidak aktif atau sudah lunas.');
        }

        // Nota DP yang sudah ada juga memerlukan draft. Pakai kembali antrean lama saat pembayaran dicicil.
        if ($autoDesignEventKey === '' && $job['status'] === 'DP_MASUK') {
            $models = QuotationMalReference::filterReferenceGallery(
                json_decode((string)$job['desain_referensi'], true) ?: [], $job['ukuran_items']
            );
            if (is_array($models) && $models) {
                $prior = $this->pdo->prepare(
                    "SELECT event_key FROM DesignAutomationAttempts WHERE job_order_id=? AND workflow='QUOTE_DESIGN_DISPATCH' ORDER BY id LIMIT 1"
                );
                $prior->execute([$jobId]);
                $autoDesignEventKey = $prior->fetchColumn() ?: $this->designWorkflow->queueAttempt(
                    'QUOTE_DESIGN_DISPATCH', 'payment_design_dispatch:' . $jobId, $jobId
                );
            }
        }

        $proofUrl = trim((string)($proof['attachment_url'] ?? '')) ?: null;
        $matchDescription = $dana ? ($adminSelection ? 'DANA Bisnis disahkan admin #' : 'QRIS otomatis dari notifikasi DANA dan foto WA #') : ($adminSelection ? 'Disahkan admin dari mutasi BRImo #' : 'Cocok otomatis dengan mutasi BRImo #');
        $matchDescription .= (int)$bank['id'];
        $allocation = recordPaymentWithAllocation(
            $this->pdo,
            $jobId,
            (float)$bank['amount'],
            $dana ? 'qris' : 'transfer',
            $proofUrl,
            $dana ? 'Rekonsiliasi DANA Bisnis' : 'Rekonsiliasi BRImo',
            $matchDescription,
            false,
            false
        );
        $paymentId = (int)($allocation['source_payment_id'] ?? 0);
        if ($paymentId <= 0) throw new RuntimeException('Ledger pembayaran tidak menghasilkan ID transaksi.');

        $paymentPosition = $this->paymentPosition($jobId);
        $positionNote = $this->paymentPositionNote($paymentPosition);

        $this->pdo->prepare(
            "UPDATE Payments
             SET transaction_id=?, proof_inbox_id=?, proof_url=COALESCE(proof_url,?),
                 notes=CONCAT_WS(' - ', NULLIF(TRIM(COALESCE(notes,'')),''), ?)
             WHERE id=?"
        )->execute([(int)$bank['id'], (int)$proof['id'], $proofUrl, $positionNote, $paymentId]);
        $this->pdo->prepare(<<<'SQL'
UPDATE BankTransactions
SET status='MATCHED', matched_job_id=?, matched_payment_id=?, matched_at=NOW(),
    match_note=?, updated_at=NOW()
WHERE id=? AND status='UNMATCHED'
SQL)->execute([$jobId, $paymentId, 'Nominal dan waktu cocok dengan bukti WhatsApp. ' . $positionNote, (int)$bank['id']]);
        $this->pdo->prepare(<<<'SQL'
UPDATE PaymentProofInbox
SET status='MATCHED', target_type='JOB', target_id=?, matched_transaction_id=?, matched_payment_id=?,
    matched_at=NOW(), match_note=?, last_error=NULL, updated_at=NOW()
WHERE id=? AND status='WAITING_BANK'
SQL)->execute([$jobId, (int)$bank['id'], $paymentId, ($dana ? ($adminSelection ? 'DANA Bisnis diperiksa admin. ' : 'Foto WA cocok otomatis dengan notifikasi DANA. ') : 'Nominal dan waktu cocok dengan mutasi BRImo. ') . $positionNote, (int)$proof['id']]);

        enqueueJobIntegrationSync($this->pdo, $jobId, true, true);
        return [
            'job_id' => $jobId,
            'payment_id' => $paymentId,
            'payment_position' => $paymentPosition,
            'auto_design_event_key' => $autoDesignEventKey,
        ];
    }

    /** Caption posisi bayar: total ledger menentukan DP, lunas tepat, atau saldo lebih tanpa memindahkan uang ke Nota lain. */
    private function paymentPosition(int $jobId): array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
SELECT GREATEST((j.total_price - j.diskon), 0) AS net_total,
       COALESCE((SELECT SUM(p.amount) FROM Payments p WHERE p.job_id=j.id), 0) AS paid_total
FROM JobDetails j
WHERE j.id=?
LIMIT 1
SQL);
        $stmt->execute([$jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Ringkasan pembayaran Nota tidak ditemukan.');

        return $this->paymentPositionFromTotals((float)$row['net_total'], (float)$row['paid_total']);
    }

    /** Caption hitungan: posisi bayar selalu memakai total Nota dan ledger yang berlaku saat respons dibuat. */
    private function paymentPositionFromTotals(float $netTotal, float $paidTotal): array
    {
        $remaining = max(0.0, $netTotal - $paidTotal);
        $overpayment = max(0.0, $paidTotal - $netTotal);
        $status = $overpayment > 0
            ? 'LEBIH_BAYAR'
            : ($paidTotal >= $netTotal ? 'LUNAS' : 'DP');

        return [
            'status' => $status,
            'net_total' => $netTotal,
            'paid_total' => $paidTotal,
            'remaining_amount' => $remaining,
            'overpayment_amount' => $overpayment,
        ];
    }

    /** Caption bukti cocok: posisi terkini dipisahkan dari snapshot lama agar perubahan harga tidak menimpa audit. */
    private function attachProofPaymentPosition(array &$proof): void
    {
        $proof['current_payment_position'] = null;
        $proof['matched_payment_snapshot'] = null;
        $proof['net_total_change'] = null;
        if (($proof['status'] ?? '') !== 'MATCHED' || $proof['current_net_total'] === null) return;

        $current = $this->paymentPositionFromTotals(
            (float)$proof['current_net_total'],
            (float)($proof['current_paid_total'] ?? 0)
        );
        $snapshot = $this->paymentSnapshotFromMatchNote(
            (string)($proof['match_note'] ?? ''),
            (float)($proof['paid_at_match'] ?? 0)
        );
        $proof['current_payment_position'] = $current;
        $proof['matched_payment_snapshot'] = $snapshot;
        if ($snapshot !== null) {
            $proof['net_total_change'] = $current['net_total'] - $snapshot['net_total'];
        }
    }

    /** Caption kompatibilitas: catatan hasil cocok lama dibaca tanpa mengubah teks yang sudah menjadi jejak audit. */
    private function paymentSnapshotFromMatchNote(string $note, float $paidAtMatch): ?array
    {
        if (preg_match('/Status:\s*DP,\s*sisa\s+Rp\s*([0-9.]+)/iu', $note, $match) === 1) {
            $remaining = (float)preg_replace('/\D+/', '', $match[1]);
            return $this->paymentPositionFromTotals($paidAtMatch + $remaining, $paidAtMatch);
        }
        if (preg_match('/Status:\s*Lebih bayar\s+Rp\s*([0-9.]+)/iu', $note, $match) === 1) {
            $overpayment = (float)preg_replace('/\D+/', '', $match[1]);
            return $this->paymentPositionFromTotals(max(0.0, $paidAtMatch - $overpayment), $paidAtMatch);
        }
        if (preg_match('/Status:\s*Lunas\b/iu', $note) === 1) {
            return $this->paymentPositionFromTotals($paidAtMatch, $paidAtMatch);
        }
        return null;
    }

    /** Caption audit: catatan singkat menjelaskan dampak nominal terhadap tagihan saat pasangan disahkan. */
    private function paymentPositionNote(array $position): string
    {
        return match ($position['status'] ?? 'DP') {
            'LEBIH_BAYAR' => 'Status: Lebih bayar ' . \paymentFmtRp((float)$position['overpayment_amount']),
            'LUNAS' => 'Status: Lunas',
            default => 'Status: DP, sisa ' . \paymentFmtRp((float)$position['remaining_amount']),
        };
    }

    /** Caption Penawaran: pembayaran pertama membentuk Nota DP Masuk tanpa mengubah aplikasi invoice. */
    private function convertQuoteToJob(int $quoteId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM SalesQuotations WHERE id=? LIMIT 1 FOR UPDATE');
        $stmt->execute([$quoteId]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$quote) throw new RuntimeException('Penawaran tidak ditemukan.');
        $existingJobId = (int)($quote['converted_jo_id'] ?? 0);
        if ($existingJobId > 0) {
            return ['job_id' => $existingJobId, 'created' => false, 'has_references' => false];
        }
        if (($quote['status'] ?? '') !== 'PENAWARAN') throw new RuntimeException('Penawaran sudah tidak aktif.');

        $orderNumber = $this->nextOrderNumber();
        $publicKey = $this->publicKey();
        $salesName = trim((string)($quote['assist_for_sales'] ?? '')) ?: trim((string)($quote['sales_name'] ?? ''));
        $assistantName = trim((string)($quote['assistant_name'] ?? '')) ?: null;
        $jobName = trim((string)($quote['material_type'] ?? '')) ?: ('Pesanan ' . trim((string)$quote['customer_name']));
        $references = QuotationMalReference::filterReferenceGallery(
            $quote['referensi_motif'] ?? null,
            $quote['ukuran_items'] ?? null
        );
        $referenceList = is_string($references) ? json_decode($references, true) : $references;
        $hasReferences = (bool)array_filter(
            is_array($referenceList) ? $referenceList : [],
            static fn($item): bool => is_string($item) && trim($item) !== ''
        );
        // Samakan deadline Nota otomatis dengan aturan empat hari kalender pada Nota manual.
        $insert = $this->pdo->prepare(<<<'SQL'
INSERT INTO JobDetails
    (public_key, order_number, sales_name, assistant_name, customer_name, customer_phone, customer_address,
     delivery_method, delivery_address, delivery_lat, delivery_lng, delivery_maps_url, delivery_scheduled_date,
     job_name, material_type, bahan_dari, ukuran_items, stair_details, qty_total, priority, status, date_in, deadline,
     total_price, extra_charges, diskon, dp_amount, is_paid, notes, desain_referensi, createdAt, updatedAt)
VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'normal', 'DP_MASUK', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 4 DAY),
        ?, ?, ?, 0, 0, ?, ?, NOW(), NOW())
SQL);
        $insert->execute([
            $publicKey,
            $orderNumber,
            $salesName ?: null,
            $assistantName,
            $quote['customer_name'],
            $quote['customer_phone'] ?? null,
            $quote['customer_address'] ?? null,
            $quote['delivery_method'] ?? 'PICKUP',
            $quote['delivery_address'] ?? null,
            $quote['delivery_lat'] ?? null,
            $quote['delivery_lng'] ?? null,
            $quote['delivery_maps_url'] ?? null,
            $quote['delivery_scheduled_date'] ?? null,
            $jobName,
            $quote['material_type'] ?? null,
            $quote['bahan_dari'] ?? null,
            $quote['ukuran_items'] ?? null,
            $quote['stair_details'] ?? null,
            (int)($quote['qty_total'] ?? 1),
            (float)($quote['total_price'] ?? 0),
            $quote['extra_charges'] ?? null,
            (float)($quote['diskon'] ?? 0),
            $quote['notes'] ?? null,
            $references,
        ]);
        $jobId = (int)$this->pdo->lastInsertId();
        $updated = $this->pdo->prepare(
            "UPDATE SalesQuotations SET status='DEAL', converted_jo_id=?, updatedAt=NOW() WHERE id=? AND status='PENAWARAN'"
        );
        $updated->execute([$jobId, $quoteId]);
        if ($updated->rowCount() !== 1) throw new RuntimeException('Penawaran diproses request lain.');

        $this->pdo->prepare(<<<'SQL'
INSERT INTO JobOrderHistories (job_order_id, from_status, to_status, changed_by, note, createdAt)
VALUES (?, NULL, 'DP_MASUK', 'Rekonsiliasi pembayaran', 'Nota otomatis dari pembayaran Penawaran', NOW())
SQL)->execute([$jobId]);
        createFiberFolder(
            $this->pdo,
            $jobId,
            $salesName ?: 'system',
            (string)$quote['customer_name'],
            (string)($quote['customer_address'] ?? ''),
            (string)($quote['customer_phone'] ?? '')
        );
        if (function_exists('shopLinkJobFromSq')) shopLinkJobFromSq($this->pdo, $quoteId, $jobId);
        return ['job_id' => $jobId, 'created' => true, 'has_references' => $hasReferences];
    }

    /** Caption nomor Nota: pola harian lama dipertahankan agar dashboard dan folder Fiber tetap seragam. */
    private function nextOrderNumber(): string
    {
        $prefix = 'JO-' . date('Ymd') . '-';
        $stmt = $this->pdo->prepare('SELECT order_number FROM JobDetails WHERE order_number LIKE ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$prefix . '%']);
        $last = (string)($stmt->fetchColumn() ?: '');
        $sequence = $last !== '' ? (int)substr($last, -3) + 1 : 1;
        return $prefix . str_pad((string)$sequence, 3, '0', STR_PAD_LEFT);
    }

    /** Caption kunci publik: alfabet tanpa karakter rancu mengikuti generator Nota yang sudah ada. */
    private function publicKey(): string
    {
        $characters = 'abcdefghjkmnpqrstuvwxyz23456789';
        do {
            $key = '';
            for ($index = 0; $index < 7; $index++) $key .= $characters[random_int(0, strlen($characters) - 1)];
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM JobDetails WHERE public_key=?');
            $stmt->execute([$key]);
        } while ((int)$stmt->fetchColumn() > 0);
        return $key;
    }

    /** Caption kelayakan: status dan pelunasan dibaca ulang di dalam transaksi sebelum ledger diubah. */
    private function targetStillEligible(array &$proof): bool
    {
        if (($proof['target_type'] ?? '') === 'QUOTE') {
            $stmt = $this->pdo->prepare(
                'SELECT status, converted_jo_id, sales_name, assist_for_sales, total_price, diskon FROM SalesQuotations WHERE id=? LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([(int)$proof['target_id']]);
            $quote = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$quote) return false;
            $salesName = trim((string)($quote['assist_for_sales'] ?? ''))
                ?: trim((string)($quote['sales_name'] ?? ''));
            if (!hash_equals((string)($proof['target_sales_key'] ?? ''), \salesIdentityKey($salesName))) return false;
            if (($quote['status'] ?? '') === 'PENAWARAN') {
                $proof['current_remaining_amount'] = max(0.0, (float)$quote['total_price'] - (float)$quote['diskon']);
                return $proof['current_remaining_amount'] > 0;
            }
            $jobId = (int)($quote['converted_jo_id'] ?? 0);
            if ($jobId <= 0) return false;
            $proof['target_type'] = 'JOB';
            $proof['target_id'] = $jobId;
        }
        if (($proof['target_type'] ?? '') !== 'JOB') return false;
        $stmt = $this->pdo->prepare('SELECT status, is_paid, sales_name, total_price, diskon FROM JobDetails WHERE id=? LIMIT 1 FOR UPDATE');
        $stmt->execute([(int)$proof['target_id']]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!($job
            && in_array((string)$job['status'], self::ACTIVE_JOB_STATUSES, true)
            && (int)($job['is_paid'] ?? 0) === 0
            && hash_equals(
                (string)($proof['target_sales_key'] ?? ''),
                \salesIdentityKey((string)($job['sales_name'] ?? ''))
            ))) return false;
        $proof['current_remaining_amount'] = max(0.0, \paymentNetTotal($job) - \paymentPaidSum($this->pdo, (int)$proof['target_id']));
        return $proof['current_remaining_amount'] > 0;
    }

    /** Caption kandidat bank: tombol pilih hanya muncul pada mutasi sah yang memiliki bukti ambigu dengan nominal, waktu, dan rekening sama. */
    private function attachManualBankCandidates(array &$transactions, array $proofs): void
    {
        $windowSeconds = (int)PAYMENT_MATCH_WINDOW_MINUTES * 60;
        foreach ($transactions as &$transaction) {
            $transaction['manual_candidates'] = [];
            if (!in_array((string)($transaction['status'] ?? ''), ['UNMATCHED', 'AMBIGUOUS'], true)) continue;

            $bankTime = strtotime((string)($transaction['transaction_at'] ?? ''));
            if ($bankTime === false) continue;
            $candidatesByTarget = [];
            foreach ($proofs as $proof) {
                $dana = ($transaction['source'] ?? '') === 'dana';
                if (!$dana && self::mentionsQris($proof)) continue;
                $waiting = $dana && $proof['status'] === 'WAITING_BANK' && !empty($proof['target_id']);
                if (!$waiting && (($proof['status'] ?? '') !== 'AMBIGUOUS' || !empty($proof['target_id']))) continue;
                if (abs((float)($transaction['amount'] ?? 0) - (float)($proof['ocr_amount'] ?? 0)) >= 0.5) continue;
                $proofTime = strtotime((string)($proof['match_at'] ?: $proof['message_at']));
                if ($proofTime === false) continue;
                $distance = abs($bankTime - $proofTime);
                if ($distance > $windowSeconds) continue;

                foreach ((array)($proof['candidate_snapshot'] ?? []) as $candidate) {
                    if (!is_array($candidate)) continue;
                    $candidateSalesKey = trim((string)($candidate['target_sales_key'] ?? ''));
                    $bankSalesKey = trim((string)($transaction['listener_sales_key'] ?? ''));
                    if ($candidateSalesKey === '' || $bankSalesKey === '' || !hash_equals($bankSalesKey, $candidateSalesKey)) continue;
                    $type = strtoupper((string)($candidate['target_type'] ?? ''));
                    $targetId = (int)($candidate['id'] ?? 0);
                    if (!in_array($type, ['JOB', 'QUOTE'], true) || $targetId <= 0) continue;

                    if ($waiting && ($type !== $proof['target_type'] || $targetId !== (int)$proof['target_id'])) continue;
                    $candidate['proof_id'] = (int)$proof['id'];
                    $candidate['proof_sender_phone'] = (string)$proof['sender_phone'];
                    $candidate['proof_delivery_count'] = max(1, (int)($proof['delivery_count'] ?? 1));
                    $candidate['time_distance_seconds'] = $distance;
                    $key = $type . ':' . $targetId . ($dana ? ':' . $proof['id'] : '');
                    if (!isset($candidatesByTarget[$key]) || $distance < (int)$candidatesByTarget[$key]['time_distance_seconds']) {
                        $candidatesByTarget[$key] = $candidate;
                    }
                }
            }
            $transaction['manual_candidates'] = array_values($candidatesByTarget);
            usort($transaction['manual_candidates'], static fn(array $left, array $right): int =>
                ((int)$left['time_distance_seconds'] <=> (int)$right['time_distance_seconds'])
                ?: strcmp((string)($left['reference'] ?? ''), (string)($right['reference'] ?? ''))
            );
        }
        unset($transaction);
    }

    /** Bukti QRIS yang dikenali tidak boleh otomatis dianggap transfer ke rekening BRI. */
    private static function mentionsQris(array $proof): bool
    {
        return preg_match('/\bQRIS\b/i', (string)($proof['ocr_raw_text'] ?? '')) === 1;
    }

    /** Caption toleransi: SQL memakai batas menit konfigurasi dan nominal harus sama hingga dua desimal. */
    private function candidateBanks(array $proof, bool $forUpdate = false): array
    {
        if (self::mentionsQris($proof)) return [];
        $window = (int)PAYMENT_MATCH_WINDOW_MINUTES;
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(<<<SQL
SELECT * FROM BankTransactions
WHERE source<>'dana' AND status='UNMATCHED' AND amount=?
  AND listener_sales_key=?
  AND transaction_at BETWEEN DATE_SUB(?, INTERVAL {$window} MINUTE) AND DATE_ADD(?, INTERVAL {$window} MINUTE)
ORDER BY ABS(TIMESTAMPDIFF(SECOND, transaction_at, ?)) ASC, id ASC
{$lock}
SQL);
        $stmt->execute([
            $proof['ocr_amount'],
            $proof['target_sales_key'],
            $proof['match_at'] ?: $proof['message_at'],
            $proof['match_at'] ?: $proof['message_at'],
            $proof['match_at'] ?: $proof['message_at'],
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Caption toleransi: pencarian bukti dari mutasi memakai batas identik agar urutan kedatangan tidak berpengaruh. */
    private function candidateProofs(array $bank, bool $forUpdate = false): array
    {
        $window = (int)PAYMENT_MATCH_WINDOW_MINUTES;
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(<<<SQL
SELECT * FROM PaymentProofInbox
WHERE status='WAITING_BANK' AND ocr_amount=?
  AND target_sales_key=?
  AND match_at BETWEEN DATE_SUB(?, INTERVAL {$window} MINUTE) AND DATE_ADD(?, INTERVAL {$window} MINUTE)
ORDER BY ABS(TIMESTAMPDIFF(SECOND, match_at, ?)) ASC, id ASC
{$lock}
SQL);
        $stmt->execute([
            $bank['amount'],
            $bank['listener_sales_key'],
            $bank['transaction_at'],
            $bank['transaction_at'],
            $bank['transaction_at'],
        ]);
        return array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC),
            static fn(array $proof): bool => !self::mentionsQris($proof)));
    }

    /** Caption duplikat: event_id yang sama dengan isi berbeda ditolak agar retry tidak menimpa histori. */
    private function findBankDuplicate(array $input, string $fingerprint, int $listenerId, bool $forUpdate = false): ?array
    {
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $row = null;
        if (!empty($input['external_id'])) {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM BankTransactions WHERE listener_id=? AND source=? AND external_id=? LIMIT 1' . $lock
            );
            $stmt->execute([$listenerId, $input['source'], $input['external_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($row && !hash_equals((string)$row['fingerprint'], $fingerprint)) {
                throw new PaymentReconciliationException('event_id BRImo dipakai untuk payload berbeda.', 409);
            }
        }
        if (!$row) {
            $stmt = $this->pdo->prepare('SELECT * FROM BankTransactions WHERE fingerprint=? LIMIT 1' . $lock);
            $stmt->execute([$fingerprint]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        return $row;
    }

    /** Caption duplikat WA: provider retry tidak memicu OCR atau pembayaran kedua. */
    private function findProofDuplicate(array $input, string $fingerprint, bool $forUpdate = false): ?array
    {
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $row = null;
        if (!empty($input['external_id'])) {
            $stmt = $this->pdo->prepare(
                'SELECT pi.*, pd.fingerprint AS delivery_fingerprint '
                . 'FROM PaymentProofDeliveries pd INNER JOIN PaymentProofInbox pi ON pi.id=pd.proof_id '
                . 'WHERE pd.provider=? AND pd.external_id=? LIMIT 1' . $lock
            );
            $stmt->execute([$input['provider'], $input['external_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($row && !hash_equals((string)$row['delivery_fingerprint'], $fingerprint)) {
                throw new PaymentReconciliationException('message_id WhatsApp dipakai untuk payload berbeda.', 409);
            }
            if ($row) unset($row['delivery_fingerprint']);
        }
        if (!$row) {
            $stmt = $this->pdo->prepare(
                'SELECT pi.* FROM PaymentProofDeliveries pd INNER JOIN PaymentProofInbox pi ON pi.id=pd.proof_id '
                . 'WHERE pd.fingerprint=? LIMIT 1' . $lock
            );
            $stmt->execute([$fingerprint]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        /** Caption kompatibilitas: sebelum migrasi selesai, event lama masih dapat ditemukan dari kolom inbox utama. */
        if (!$row && !empty($input['external_id'])) {
            $stmt = $this->pdo->prepare('SELECT * FROM PaymentProofInbox WHERE provider=? AND external_id=? LIMIT 1' . $lock);
            $stmt->execute([$input['provider'], $input['external_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($row && !hash_equals((string)$row['fingerprint'], $fingerprint)) {
                throw new PaymentReconciliationException('message_id WhatsApp dipakai untuk payload berbeda.', 409);
            }
        }
        if (!$row) {
            $stmt = $this->pdo->prepare('SELECT * FROM PaymentProofInbox WHERE fingerprint=? LIMIT 1' . $lock);
            $stmt->execute([$fingerprint]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        return $row;
    }

    /** Caption duplikat bisnis: hash gambar atau nomor referensi yang sama digabung pada bukti kanonis pengirim tersebut. */
    private function findProofBusinessDuplicate(
        string $phone,
        string $mediaHash,
        ?string $referenceNumber,
        float $amount,
        bool $forUpdate = false,
        ?string $printedAt = null
    ): ?array {
        $reference = PaymentProofOcr::referenceNumber((string)$referenceNumber) ?? '';
        $hash = strtolower(trim($mediaHash));
        if ($hash === '' && $reference === '') return null;
        $conditions = [];
        $params = [$phone];
        if ($hash !== '') {
            $conditions[] = 'attachment_sha256=?';
            $params[] = $hash;
        }
        if ($reference !== '' && $amount > 0) {
            $conditions[] = '(transfer_reference=? AND ABS(COALESCE(ocr_amount,0)-?)<0.5)';
            $params[] = $reference;
            $params[] = $amount;
        }
        if (!$conditions) return null;
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            'SELECT * FROM PaymentProofInbox WHERE sender_phone=? AND duplicate_of_proof_id IS NULL AND ('
            . implode(' OR ', $conditions)
            . ") ORDER BY (status='MATCHED') DESC, (status<>'DELETED') DESC, id ASC LIMIT 1{$lock}"
        );
        $stmt->execute($params);
        $exact = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($exact) return $exact;
        if ($printedAt === null || $reference === '' || $amount <= 0) return null;

        // Caption: variasi OCR harus bertemu nominal, pengirim, dan jam tercetak yang sama, atau satu menit pada jam chat lama.
        $similar = $this->pdo->prepare(<<<SQL
SELECT * FROM PaymentProofInbox
WHERE sender_phone=? AND ocr_amount=? AND duplicate_of_proof_id IS NULL AND transfer_reference IS NOT NULL
  AND (
      (match_time_source='OCR' AND match_at=?)
      OR (match_time_source='MESSAGE' AND match_at BETWEEN ? AND DATE_ADD(?, INTERVAL 60 SECOND))
  )
ORDER BY (status='MATCHED') DESC, (status<>'DELETED') DESC, id ASC
{$lock}
SQL);
        $similar->execute([$phone, $amount, $printedAt, $printedAt, $printedAt]);
        $matches = array_values(array_filter(
            $similar->fetchAll(PDO::FETCH_ASSOC),
            static fn(array $row): bool => PaymentProofOcr::referenceMatchesWithOcrVariation((string)$row['transfer_reference'], $reference)
        ));
        return count($matches) === 1 ? $matches[0] : null;
    }

    /** Caption jejak kirim: setiap message_id dicatat satu kali lalu penghitung bukti kanonis dihitung ulang dari delivery. */
    private function registerProofDelivery(array $proof, array $input, string $fingerprint): void
    {
        $proofId = (int)($proof['id'] ?? 0);
        if ($proofId <= 0) throw new RuntimeException('ID bukti untuk delivery tidak tersedia.');
        $insert = $this->pdo->prepare(<<<'SQL'
INSERT IGNORE INTO PaymentProofDeliveries
    (proof_id, provider, external_id, fingerprint, message_at, received_at)
VALUES (?, ?, ?, ?, ?, NOW())
SQL);
        $insert->execute([
            $proofId,
            (string)$input['provider'],
            $input['external_id'] ?: null,
            $fingerprint,
            (string)$input['timestamp'],
        ]);
        $this->pdo->prepare(<<<'SQL'
UPDATE PaymentProofInbox pi
SET pi.delivery_count=(SELECT COUNT(*) FROM PaymentProofDeliveries pd WHERE pd.proof_id=pi.id),
    pi.last_message_at=GREATEST(COALESCE(pi.last_message_at, pi.message_at), ?),
    pi.updated_at=NOW()
WHERE pi.id=?
SQL)->execute([(string)$input['timestamp'], $proofId]);
    }

    /** Caption pengiriman ulang: pemeriksaan diulang dalam lock agar dua gambar serentak tetap menghasilkan satu bukti. */
    private function recordRepeatedProof(
        array $input,
        string $fingerprint,
        array $storedMedia,
        ?string $referenceNumber,
        float $amount
    ): ?array {
        $this->acquireLock();
        try {
            $this->pdo->beginTransaction();
            $proof = $this->findProofDuplicate($input, $fingerprint, true);
            if (!$proof) {
                $proof = $this->findProofBusinessDuplicate(
                    (string)$input['sender_phone'],
                    (string)($storedMedia['sha256'] ?? ''),
                    $referenceNumber,
                    $amount,
                    true
                );
                if ($proof) $this->registerProofDelivery($proof, $input, $fingerprint);
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        } finally {
            $this->releaseLock();
        }
        if (!$proof) return null;

        (new PaymentProofStorage(JOB_ROOT))->discard($storedMedia);
        $row = $this->proofById((int)$proof['id']);
        $row['accepted'] = true;
        $row['duplicate'] = true;
        $row['repeat_delivery'] = true;
        return $row;
    }

    private function bankById(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM BankTransactions WHERE id=? LIMIT 1');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function proofById(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM PaymentProofInbox WHERE id=? LIMIT 1');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function markProofAmbiguous(int $id, string $note): void
    {
        $stmt = $this->pdo->prepare("UPDATE PaymentProofInbox SET status='AMBIGUOUS', match_note=?, updated_at=NOW() WHERE id=? AND status='WAITING_BANK'");
        $stmt->execute([$note, $id]);
    }

    private function markProofsAmbiguous(array $ids, string $note): void
    {
        if (!$ids) return;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("UPDATE PaymentProofInbox SET status='AMBIGUOUS', match_note=?, updated_at=NOW() WHERE id IN ({$placeholders}) AND status='WAITING_BANK'");
        $stmt->execute([$note, ...$ids]);
    }

    private function markBanksAmbiguous(array $ids, string $note): void
    {
        if (!$ids) return;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("UPDATE BankTransactions SET status='AMBIGUOUS', match_note=?, updated_at=NOW() WHERE id IN ({$placeholders}) AND status='UNMATCHED'");
        $stmt->execute([$note, ...$ids]);
    }

    /** Caption migrasi delivery: bukti lama diberi nomor referensi, jejak kirim, dan digabung tanpa menyentuh ledger pembayaran. */
    private function backfillProofDeliveryMetadata(): void
    {
        $rows = $this->pdo->query(
            'SELECT * FROM PaymentProofInbox ORDER BY id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return;

        $updateMetadata = $this->pdo->prepare(<<<'SQL'
UPDATE PaymentProofInbox
SET transfer_reference=COALESCE(NULLIF(transfer_reference,''), ?),
    last_message_at=COALESCE(last_message_at, message_at),
    delivery_count=GREATEST(delivery_count, 1)
WHERE id=?
SQL);
        $insertDelivery = $this->pdo->prepare(<<<'SQL'
INSERT IGNORE INTO PaymentProofDeliveries
    (proof_id, provider, external_id, fingerprint, message_at, received_at)
VALUES (?, ?, ?, ?, ?, COALESCE(?, NOW()))
SQL);
        foreach ($rows as &$row) {
            $reference = PaymentProofOcr::referenceNumber((string)($row['transfer_reference'] ?: $row['ocr_raw_text']));
            $row['transfer_reference'] = $reference;
            $updateMetadata->execute([$reference, (int)$row['id']]);
            $insertDelivery->execute([
                (int)$row['id'],
                (string)$row['provider'],
                $row['external_id'] ?: null,
                (string)$row['fingerprint'],
                (string)$row['message_at'],
                $row['received_at'] ?: null,
            ]);
        }
        unset($row);

        /** Caption kelompok legacy: hash file dan nomor referensi membentuk komponen duplikat per nomor pengirim. */
        $parent = [];
        foreach ($rows as $row) $parent[(int)$row['id']] = (int)$row['id'];
        $find = function (int $id) use (&$parent, &$find): int {
            if ($parent[$id] !== $id) $parent[$id] = $find($parent[$id]);
            return $parent[$id];
        };
        $union = function (int $left, int $right) use (&$parent, &$find): void {
            $leftRoot = $find($left);
            $rightRoot = $find($right);
            if ($leftRoot !== $rightRoot) $parent[$rightRoot] = $leftRoot;
        };
        $firstByKey = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $sender = (string)$row['sender_phone'];
            $keys = [];
            $hash = strtolower(trim((string)($row['attachment_sha256'] ?? '')));
            if ($hash !== '') $keys[] = $sender . '|sha:' . $hash;
            $reference = (string)($row['transfer_reference'] ?? '');
            if ($reference !== '' && (float)($row['ocr_amount'] ?? 0) > 0) {
                $keys[] = $sender . '|ref:' . $reference . '|amount:' . number_format((float)$row['ocr_amount'], 2, '.', '');
            }
            foreach ($keys as $key) {
                if (isset($firstByKey[$key])) $union($id, $firstByKey[$key]);
                else $firstByKey[$key] = $id;
            }
        }
        $components = [];
        foreach ($rows as $row) $components[$find((int)$row['id'])][] = $row;

        $moveDeliveries = $this->pdo->prepare('UPDATE PaymentProofDeliveries SET proof_id=? WHERE proof_id=?');
        $markDuplicate = $this->pdo->prepare(<<<'SQL'
UPDATE PaymentProofInbox
SET status='DELETED', duplicate_of_proof_id=?,
    match_note='Deleted dari tampilan karena bukti transaksi yang sama telah dikirim ulang.',
    updated_at=NOW()
WHERE id=?
SQL);
        $paymentLink = $this->pdo->prepare('SELECT COUNT(*) FROM Payments WHERE proof_inbox_id=?');
        foreach ($components as $component) {
            if (count($component) < 2) continue;
            usort($component, static function (array $left, array $right): int {
                $leftLedger = ($left['status'] ?? '') === 'MATCHED' || !empty($left['matched_payment_id']) ? 1 : 0;
                $rightLedger = ($right['status'] ?? '') === 'MATCHED' || !empty($right['matched_payment_id']) ? 1 : 0;
                if ($leftLedger !== $rightLedger) return $rightLedger <=> $leftLedger;
                $leftVisible = !in_array((string)($left['status'] ?? ''), ['DELETED', 'IGNORED'], true) ? 1 : 0;
                $rightVisible = !in_array((string)($right['status'] ?? ''), ['DELETED', 'IGNORED'], true) ? 1 : 0;
                return ($rightVisible <=> $leftVisible) ?: ((int)$left['id'] <=> (int)$right['id']);
            });
            $canonicalId = (int)$component[0]['id'];
            $this->pdo->prepare('UPDATE PaymentProofInbox SET duplicate_of_proof_id=NULL WHERE id=?')->execute([$canonicalId]);
            foreach (array_slice($component, 1) as $duplicate) {
                $duplicateId = (int)$duplicate['id'];
                if (($duplicate['status'] ?? '') === 'MATCHED' || !empty($duplicate['matched_payment_id'])) continue;
                $paymentLink->execute([$duplicateId]);
                if ((int)$paymentLink->fetchColumn() > 0) continue;
                $moveDeliveries->execute([$canonicalId, $duplicateId]);
                $markDuplicate->execute([$canonicalId, $duplicateId]);
            }
        }

        /** Caption penghitung: angka Dikirim Nx selalu berasal dari delivery unik yang masih menunjuk bukti kanonis. */
        $this->pdo->exec(<<<'SQL'
UPDATE PaymentProofInbox pi
SET pi.delivery_count=GREATEST(1, (SELECT COUNT(*) FROM PaymentProofDeliveries pd WHERE pd.proof_id=pi.id)),
    pi.last_message_at=COALESCE(
        (SELECT MAX(pd.message_at) FROM PaymentProofDeliveries pd WHERE pd.proof_id=pi.id),
        pi.last_message_at,
        pi.message_at
    )
WHERE pi.duplicate_of_proof_id IS NULL
SQL);
    }

    /** Caption migrasi: instalasi lama ditambah kolom rekening secara idempoten tanpa menyentuh histori pembayaran. */
    private function ensureReconciliationColumns(): void
    {
        $bankColumns = array_column(
            $this->pdo->query('SHOW COLUMNS FROM BankTransactions')->fetchAll(PDO::FETCH_ASSOC),
            null,
            'Field'
        );
        $bankAdditions = [
            'listener_id' => 'ADD COLUMN listener_id BIGINT UNSIGNED NULL AFTER source',
            'listener_key' => 'ADD COLUMN listener_key VARCHAR(80) NULL AFTER listener_id',
            'listener_sales_key' => 'ADD COLUMN listener_sales_key VARCHAR(120) NULL AFTER listener_key',
            'bank_name' => 'ADD COLUMN bank_name VARCHAR(60) NULL AFTER listener_sales_key',
            'bank_account_last4' => 'ADD COLUMN bank_account_last4 CHAR(4) NULL AFTER bank_name',
            'parse_method' => "ADD COLUMN parse_method VARCHAR(24) NOT NULL DEFAULT 'PAYLOAD' AFTER raw_text",
            'parse_confidence' => 'ADD COLUMN parse_confidence DECIMAL(5,4) NOT NULL DEFAULT 1.0000 AFTER parse_method',
            'parse_note' => 'ADD COLUMN parse_note VARCHAR(500) NULL AFTER parse_confidence',
        ];
        foreach ($bankAdditions as $column => $definition) {
            if (!isset($bankColumns[$column])) $this->pdo->exec('ALTER TABLE BankTransactions ' . $definition);
        }
        if (!str_contains((string)($bankColumns['status']['Type'] ?? ''), "'DELETED'")) {
            $this->pdo->exec(
                "ALTER TABLE BankTransactions MODIFY status "
                . "ENUM('UNMATCHED','MATCHED','AMBIGUOUS','IGNORED','DELETED') "
                . "NOT NULL DEFAULT 'UNMATCHED'"
            );
        }

        // Caption migrasi setor tunai: arsip lama dipindahkan ke Trash hanya jika belum pernah membentuk pembayaran.
        $this->pdo->exec(<<<'SQL'
UPDATE BankTransactions
SET status='DELETED', parse_method='REGEX', parse_confidence=1.0000,
    parse_note='Setor tunai pemilik rekening; disimpan di Trash dan tidak masuk pencocokan pelanggan.',
    match_note='Dipindahkan otomatis ke Trash; data tetap disimpan untuk audit.', updated_at=NOW()
WHERE status IN ('UNMATCHED','AMBIGUOUS','IGNORED')
  AND matched_payment_id IS NULL
  AND matched_job_id IS NULL
  AND (
      LOWER(raw_text) LIKE '%setor tunai%'
      OR LOWER(raw_text) LIKE '%setoran tunai%'
      OR LOWER(raw_text) LIKE '%cash deposit%'
  )
SQL);

        // Caption migrasi pengeluaran: data lama dikoreksi hanya bila belum pernah membentuk pembayaran.
        $this->pdo->exec(<<<'SQL'
UPDATE BankTransactions
SET status='IGNORED', transaction_type='DB', parse_method='REGEX', parse_confidence=1.0000,
    parse_note=CASE
        WHEN LOWER(raw_text) LIKE '%top up dana%'
            THEN 'Top Up DANA adalah pengeluaran pemilik rekening; tidak masuk pencocokan pelanggan.'
        ELSE 'Transfer keluar dari rekening listener sendiri; tidak masuk pencocokan pelanggan.'
    END,
    match_note=NULL, updated_at=NOW()
WHERE status IN ('UNMATCHED','AMBIGUOUS','IGNORED')
  AND matched_payment_id IS NULL
  AND matched_job_id IS NULL
  AND (
      LOWER(raw_text) LIKE '%top up dana%'
      OR (
          COALESCE(bank_account_last4, '') REGEXP '^[0-9]{4}$'
          AND LOWER(raw_text) LIKE CONCAT('%transfer dari%', bank_account_last4, '%dengan nomor rekening tujuan%')
      )
  )
SQL);

        $proofColumns = array_column(
            $this->pdo->query('SHOW COLUMNS FROM PaymentProofInbox')->fetchAll(PDO::FETCH_ASSOC),
            null,
            'Field'
        );
        $proofAdditions = [
            'target_sales_key' => 'ADD COLUMN target_sales_key VARCHAR(120) NULL AFTER target_id',
            'target_sales_name' => 'ADD COLUMN target_sales_name VARCHAR(120) NULL AFTER target_sales_key',
            'match_at' => 'ADD COLUMN match_at DATETIME NULL AFTER message_at',
            'match_time_source' => "ADD COLUMN match_time_source ENUM('MESSAGE','OCR') NOT NULL DEFAULT 'MESSAGE' AFTER match_at",
            'transfer_reference' => 'ADD COLUMN transfer_reference VARCHAR(120) NULL AFTER ocr_raw_text',
            'delivery_count' => 'ADD COLUMN delivery_count INT UNSIGNED NOT NULL DEFAULT 1 AFTER transfer_reference',
            'last_message_at' => 'ADD COLUMN last_message_at DATETIME NULL AFTER delivery_count',
            'duplicate_of_proof_id' => 'ADD COLUMN duplicate_of_proof_id BIGINT UNSIGNED NULL AFTER last_message_at',
        ];
        foreach ($proofAdditions as $column => $definition) {
            if (!isset($proofColumns[$column])) $this->pdo->exec('ALTER TABLE PaymentProofInbox ' . $definition);
        }
        if (!str_contains((string)($proofColumns['status']['Type'] ?? ''), "'DELETED'")) {
            $this->pdo->exec(
                "ALTER TABLE PaymentProofInbox MODIFY status "
                . "ENUM('WAITING_BANK','MATCHED','AMBIGUOUS','OCR_FAILED','ERROR','IGNORED','DELETED') "
                . "NOT NULL DEFAULT 'WAITING_BANK'"
            );
        }
        // Caption migrasi waktu: bukti lama tetap memakai waktu pesan agar perilaku historis tidak berubah.
        $this->pdo->exec('UPDATE PaymentProofInbox SET match_at=message_at WHERE match_at IS NULL');

        $bankIndexes = $this->indexColumns('BankTransactions');
        $externalColumns = $bankIndexes['uq_bank_transaction_external'] ?? [];
        if ($externalColumns !== ['listener_id', 'source', 'external_id']) {
            if ($externalColumns) $this->pdo->exec('DROP INDEX uq_bank_transaction_external ON BankTransactions');
            $this->pdo->exec(
                'CREATE UNIQUE INDEX uq_bank_transaction_external ON BankTransactions (listener_id, source, external_id)'
            );
        }
        if (!isset($bankIndexes['idx_bank_transaction_listener_match'])) {
            $this->pdo->exec(
                'CREATE INDEX idx_bank_transaction_listener_match ON BankTransactions (listener_sales_key, status, amount, transaction_at)'
            );
        }
        $proofIndexes = $this->indexColumns('PaymentProofInbox');
        if (($proofIndexes['idx_payment_proof_match'] ?? []) !== ['status', 'ocr_amount', 'match_at']) {
            if (isset($proofIndexes['idx_payment_proof_match'])) {
                $this->pdo->exec('DROP INDEX idx_payment_proof_match ON PaymentProofInbox');
            }
            $this->pdo->exec(
                'CREATE INDEX idx_payment_proof_match ON PaymentProofInbox (status, ocr_amount, match_at)'
            );
        }
        if (($proofIndexes['idx_payment_proof_sales_match'] ?? []) !== ['target_sales_key', 'status', 'ocr_amount', 'match_at']) {
            if (isset($proofIndexes['idx_payment_proof_sales_match'])) {
                $this->pdo->exec('DROP INDEX idx_payment_proof_sales_match ON PaymentProofInbox');
            }
            $this->pdo->exec(
                'CREATE INDEX idx_payment_proof_sales_match ON PaymentProofInbox (target_sales_key, status, ocr_amount, match_at)'
            );
        }
        if (!isset($proofIndexes['idx_payment_proof_reference'])) {
            $this->pdo->exec(
                'CREATE INDEX idx_payment_proof_reference ON PaymentProofInbox (sender_phone, transfer_reference, ocr_amount)'
            );
        }
        if (!isset($proofIndexes['idx_payment_proof_duplicate'])) {
            $this->pdo->exec(
                'CREATE INDEX idx_payment_proof_duplicate ON PaymentProofInbox (duplicate_of_proof_id)'
            );
        }
    }

    /** Caption indeks: urutan kolom dibaca ulang agar migrasi unik per-perangkat tidak bergantung versi lama. */
    private function indexColumns(string $table): array
    {
        $rows = $this->pdo->query('SHOW INDEX FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC);
        $indexes = [];
        foreach ($rows as $row) {
            $name = (string)$row['Key_name'];
            $sequence = max(1, (int)$row['Seq_in_index']);
            $indexes[$name][$sequence] = (string)$row['Column_name'];
        }
        foreach ($indexes as &$columns) {
            ksort($columns);
            $columns = array_values($columns);
        }
        unset($columns);
        return $indexes;
    }

    /** Caption pasca-commit: kegagalan WA tidak membatalkan DP dan job tetap berada di DP Masuk untuk dicoba ulang. */
    private function dispatchQueuedDesign(string $eventKey): ?array
    {
        if ($eventKey === '') return null;
        $attempt = $this->designWorkflow->attempt($eventKey);
        if (!$attempt) return null;
        if (($attempt['status'] ?? '') === 'ACCEPTED') {
            return ['accepted' => true, 'duplicate' => true, 'job_id' => (int)$attempt['job_order_id']];
        }
        if (!$this->designWorkflow->claimAttempt($eventKey)) {
            return ['accepted' => false, 'processing' => true, 'job_id' => (int)$attempt['job_order_id']];
        }

        try {
            $config = is_file(SETTINGS_FILE)
                ? (json_decode((string)file_get_contents(SETTINGS_FILE), true) ?: [])
                : [];
            $result = (new DesignDraftDeliveryService($this->pdo, $config))->deliverGroup(
                (int)$attempt['job_order_id'],
                'Rekonsiliasi pembayaran',
                'payment_reconciliation'
            );
            if (!empty($result['already_processing'])) {
                $this->designWorkflow->finishAttempt($eventKey, false, 'Pengiriman draft sedang diproses request lain.');
                return ['accepted' => false, 'processing' => true, 'job_id' => (int)$attempt['job_order_id']];
            }
            $this->designWorkflow->finishAttempt($eventKey, true);
            return ['accepted' => true, 'job_id' => (int)$attempt['job_order_id']] + $result;
        } catch (Throwable $error) {
            $this->designWorkflow->finishAttempt($eventKey, false, $error->getMessage());
            error_log('[payment-design-dispatch] ' . $error->getMessage());
            notifySSE('design_workflow_failed', [
                'workflow' => 'QUOTE_DESIGN_DISPATCH',
                'job_id' => (int)$attempt['job_order_id'],
            ]);
            return [
                'accepted' => false,
                'job_id' => (int)$attempt['job_order_id'],
                'error' => $error->getMessage(),
            ];
        }
    }

    /** Caption sinkronisasi: UI dan integrasi menerima perubahan hanya setelah transaksi keuangan commit. */
    private function notifyMatchedJob(int $jobId): void
    {
        if ($jobId <= 0) return;
        notifySSE('job_changed', ['action' => 'payment_reconciled', 'id' => $jobId]);
        notifySSE('payment_reconciliation_changed', ['job_id' => $jobId]);
    }

    /** Caption mutex: lock koneksi MySQL melindungi pasangan lintas dua tabel dari webhook bersamaan. */
    private function acquireLock(): void
    {
        $stmt = $this->pdo->query("SELECT GET_LOCK('dashboard-bcm-payment-reconciliation', 8)");
        if ((int)$stmt->fetchColumn() !== 1) throw new PaymentReconciliationException('Mesin rekonsiliasi sedang sibuk. Coba lagi.', 409);
    }

    private function releaseLock(): void
    {
        try { $this->pdo->query("SELECT RELEASE_LOCK('dashboard-bcm-payment-reconciliation')"); } catch (Throwable $error) {}
    }
}
