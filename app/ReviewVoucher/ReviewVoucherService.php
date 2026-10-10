<?php
declare(strict_types=1);

/**
 * Layanan voucher ulasan Google Maps.
 *
 * Caption bisnis: satu garapan selesai hanya menerbitkan satu voucher dan satu
 * akun Google hanya boleh dipakai sekali. Voucher bernilai tetap Rp50.000 dan
 * baru dapat dipakai pada garapan berikutnya milik nomor pelanggan yang sama.
 */

final class ReviewVoucherException extends RuntimeException
{
    /** Caption: kode HTTP disimpan terpisah agar API dapat memberi error yang tepat. */
    public function httpStatus(): int
    {
        $code = (int)$this->getCode();
        return $code >= 400 && $code <= 599 ? $code : 422;
    }
}

final class ReviewVoucherService
{
    public const AMOUNT = 50000;
    /** Caption: tautan langsung membuka formulir ulasan agar pelanggan tidak perlu mengatur aplikasi Maps. */
    public const MAPS_URL = 'https://g.page/r/CQqZbh8y67A1EBM/review';
    public const TEST_PHONE = '6282338512285';
    public const LIVE_SETTING_KEY = 'review_voucher_live_enabled';

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Caption database: tabel voucher berada di Dashboard_BCM sehingga ikut
     * kontrak backup database utama tanpa membuat lokasi data baru.
     */
    public function ensureSchema(): void
    {
        // Caption performa: CREATE TABLE IF NOT EXISTS tetap memaksa sinkronisasi
        // metadata InnoDB. Probe ringan mencegah biaya itu terulang di setiap API.
        $tableExists = (bool)$this->pdo
            ->query("SHOW TABLES LIKE 'ReviewVouchers'")
            ->fetchColumn();
        if (!$tableExists) {
            $this->pdo->exec(
                "CREATE TABLE ReviewVouchers (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                voucher_code VARCHAR(32) NOT NULL,
                google_account VARCHAR(255) NOT NULL,
                google_account_key CHAR(64) NOT NULL,
                review_name VARCHAR(255) NULL,
                review_maps_url VARCHAR(1000) NOT NULL,
                source_job_id INT NOT NULL,
                customer_name VARCHAR(255) NOT NULL,
                customer_phone VARCHAR(40) NOT NULL,
                amount DECIMAL(15,2) NOT NULL DEFAULT 50000,
                funded_by ENUM('COMPANY') NOT NULL DEFAULT 'COMPANY',
                status ENUM('ACTIVE','USED','CANCELLED') NOT NULL DEFAULT 'ACTIVE',
                proof_path VARCHAR(500) NULL,
                proof_sha256 CHAR(64) NULL,
                note VARCHAR(500) NULL,
                verified_by VARCHAR(255) NOT NULL,
                issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                redeemed_job_id INT NULL,
                redeemed_by VARCHAR(255) NULL,
                redeemed_at DATETIME NULL,
                cancelled_by VARCHAR(255) NULL,
                cancelled_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_review_voucher_code (voucher_code),
                UNIQUE KEY uq_review_google_account (google_account_key),
                UNIQUE KEY uq_review_source_job (source_job_id),
                UNIQUE KEY uq_review_proof_sha256 (proof_sha256),
                KEY idx_review_customer_status (customer_phone, status),
                KEY idx_review_redeemed_job (redeemed_job_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }

        // Caption migrasi: instalasi yang sempat membuat tabel lama ditambah penanda subsidi perusahaan tanpa mengubah data voucher.
        $column = $this->pdo->query("SHOW COLUMNS FROM ReviewVouchers LIKE 'funded_by'")->fetch(PDO::FETCH_ASSOC);
        if (!$column) {
            $this->pdo->exec("ALTER TABLE ReviewVouchers ADD COLUMN funded_by ENUM('COMPANY') NOT NULL DEFAULT 'COMPANY' AFTER amount");
        }
        $proofColumn = $this->pdo->query("SHOW COLUMNS FROM ReviewVouchers LIKE 'proof_sha256'")->fetch(PDO::FETCH_ASSOC);
        if (!$proofColumn) {
            $this->pdo->exec("ALTER TABLE ReviewVouchers ADD COLUMN proof_sha256 CHAR(64) NULL AFTER proof_path, ADD UNIQUE KEY uq_review_proof_sha256 (proof_sha256)");
        }
    }

    /** Caption: nama akun pada screenshot dinormalisasi agar kapital/spasi tidak membuat voucher ganda. */
    public static function normalizeGoogleAccount(string $value): string
    {
        $account = mb_strtolower((string)preg_replace('/\s+/u', ' ', trim($value)));
        if (mb_strlen($account) < 2) {
            throw new ReviewVoucherException('Nama akun Google pada screenshot wajib diisi.', 422);
        }
        return mb_substr($account, 0, 255);
    }

    /** Caption: nomor pelanggan diseragamkan ke format WhatsApp Indonesia untuk pencocokan voucher. */
    public static function normalizePhone(?string $value): string
    {
        $phone = preg_replace('/[^0-9]/', '', (string)$value) ?: '';
        if (str_starts_with($phone, '0')) $phone = '62' . substr($phone, 1);
        elseif (str_starts_with($phone, '8')) $phone = '62' . $phone;
        return $phone;
    }

    /** Caption: nilai voucher ditulis konsisten pada WA maupun dashboard. */
    public static function amountLabel($amount = self::AMOUNT): string
    {
        return 'Rp' . number_format((float)$amount, 0, ',', '.');
    }

    /** Caption komisi: subsidi perusahaan dinetralkan, sedangkan diskon biasa tetap mengurangi dasar komisi. */
    public static function commissionBase(float $total, float $discount, float $companySubsidy): float
    {
        return max(0.0, min($total, $total - $discount + max(0.0, $companySubsidy)));
    }

    /** Caption keamanan: pengiriman otomatis tetap mati sampai setting produksi diaktifkan secara eksplisit. */
    public static function liveSendingEnabled(PDO $pdo): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT value FROM Settings WHERE `key`=? LIMIT 1');
            $stmt->execute([self::LIVE_SETTING_KEY]);
            return strtolower(trim((string)($stmt->fetchColumn() ?: ''))) === 'enabled';
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Caption frekuensi promo: nomor pelanggan yang sudah mempunyai voucher
     * Aktif atau Terpakai tidak diminta mengulas lagi pada garapan berikutnya.
     */
    public function customerAlreadyHasVoucher(?string $phone): bool
    {
        $phone = self::normalizePhone($phone);
        if ($phone === '') return false;
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM ReviewVouchers
             WHERE customer_phone=? AND status IN ('ACTIVE','USED') LIMIT 1"
        );
        $stmt->execute([$phone]);
        return (bool)$stmt->fetchColumn();
    }

    /** Caption pesan: ajakan ulasan dan informasi voucher wajib menjadi dua chat WhatsApp terpisah. */
    public static function completionMessages(
        array $job,
        ?string $reviewTemplate = null,
        ?string $voucherTemplate = null
    ): array {
        $reviewTemplate = trim((string)$reviewTemplate);
        if ($reviewTemplate === '') {
            $reviewTemplate = "🙏✨ *Terima kasih atas orderannya* ✨🙏

🎉 Kami senang garapan *{nomor_order}* telah selesai.

⭐⭐⭐⭐⭐ mohon bantu berikan ulasan serta bintang 5 di Google Maps ini :
📍 {link_ulasan}";
        }
        $voucherTemplate = trim((string)$voucherTemplate);
        if ($voucherTemplate === '') {
            $voucherTemplate = "🎁✨ Dapatkan *voucher diskon {nilai_voucher}* untuk garapan berikutnya! 🎉

📸 dg cara kirim *screenshot ulasan* ke WhatsApp ini ya. 🙏";
        }

        $vars = [
            '{nama_pelanggan}' => trim((string)($job['customer_name'] ?? 'Pelanggan')) ?: 'Pelanggan',
            '{nomor_order}' => trim((string)($job['order_number'] ?? '-')) ?: '-',
            '{link_ulasan}' => self::MAPS_URL,
            '{nilai_voucher}' => self::amountLabel(),
        ];
        return [strtr($reviewTemplate, $vars), strtr($voucherTemplate, $vars)];
    }

    /** Caption kompatibilitas: pemanggil lama hanya menerima chat ajakan ulasan pertama. */
    public static function completionMessage(array $job, ?string $template = null): string
    {
        return self::completionMessages($job, $template)[0];
    }

    /** Caption pesan: kode yang telah diverifikasi dikirim agar pelanggan mudah menyimpannya. */
    public static function issuedMessage(array $voucher): string
    {
        $code = trim((string)($voucher['voucher_code'] ?? '-')) ?: '-';
        $amount = self::amountLabel($voucher['amount'] ?? self::AMOUNT);
        return "🎟️ *VOUCHER ULASAN AKTIF*

Terima kasih, ulasan Google Maps sudah kami verifikasi.

Kode voucher: *{$code}*
Nilai: *{$amount}*

Voucher dapat digunakan sebagai diskon pada garapan berikutnya dengan nomor WhatsApp yang sama. Simpan kode ini sebagai bukti ya. 🙏";
    }

    /**
     * Caption penerbitan: transaksi dan lock mencegah klik ganda menerbitkan
     * dua voucher untuk order atau akun Google yang sama.
     */
    public function issue(
        int $sourceJobId,
        string $googleAccount,
        string $reviewName,
        ?string $proofPath,
        ?string $proofSha256,
        ?string $note,
        string $actor
    ): array {
        $account = self::normalizeGoogleAccount($googleAccount);
        $accountKey = hash('sha256', $account);
        $reviewName = mb_substr(trim($reviewName), 0, 255);
        $proofSha256 = preg_match('/^[a-f0-9]{64}$/', (string)$proofSha256) ? strtolower((string)$proofSha256) : null;
        $note = mb_substr(trim((string)$note), 0, 500) ?: null;
        $actor = mb_substr(trim($actor), 0, 255) ?: 'system';

        $this->pdo->beginTransaction();
        try {
            $jobStmt = $this->pdo->prepare('SELECT * FROM JobDetails WHERE id=? FOR UPDATE');
            $jobStmt->execute([$sourceJobId]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) throw new ReviewVoucherException('Garapan sumber tidak ditemukan.', 404);
            if (($job['status'] ?? '') !== 'SELESAI') {
                throw new ReviewVoucherException('Voucher hanya dapat diterbitkan dari garapan berstatus Selesai.', 422);
            }

            $phone = self::normalizePhone($job['customer_phone'] ?? '');
            if ($phone === '') throw new ReviewVoucherException('Nomor WhatsApp pelanggan kosong.', 422);

            $duplicateStmt = $this->pdo->prepare(
                'SELECT source_job_id, google_account, proof_sha256 FROM ReviewVouchers
                 WHERE source_job_id=? OR google_account_key=? OR proof_sha256=? LIMIT 1 FOR UPDATE'
            );
            $duplicateStmt->execute([$sourceJobId, $accountKey, $proofSha256]);
            $duplicate = $duplicateStmt->fetch(PDO::FETCH_ASSOC);
            if ($duplicate) {
                if ((int)$duplicate['source_job_id'] === $sourceJobId) {
                    throw new ReviewVoucherException('Garapan ini sudah memiliki voucher ulasan.', 409);
                }
                if ($proofSha256 !== null && hash_equals((string)($duplicate['proof_sha256'] ?? ''), $proofSha256)) {
                    throw new ReviewVoucherException('Screenshot ulasan ini sudah pernah dipakai untuk voucher.', 409);
                }
                throw new ReviewVoucherException('Akun Google ini sudah pernah memperoleh voucher.', 409);
            }

            $code = $this->newCode();
            $insert = $this->pdo->prepare(
                "INSERT INTO ReviewVouchers
                 (voucher_code, google_account, google_account_key, review_name, review_maps_url,
                  source_job_id, customer_name, customer_phone, amount, funded_by, status, proof_path, proof_sha256, note, verified_by, issued_at)
                 VALUES (?,?,?,?,?,?,?,?,?,'COMPANY','ACTIVE',?,?,?,?,NOW())"
            );
            $insert->execute([
                $code,
                $account,
                $accountKey,
                $reviewName ?: null,
                self::MAPS_URL,
                $sourceJobId,
                trim((string)($job['customer_name'] ?? 'Pelanggan')) ?: 'Pelanggan',
                $phone,
                self::AMOUNT,
                $proofPath,
                $proofSha256,
                $note,
                $actor,
            ]);
            $id = (int)$this->pdo->lastInsertId();
            $issued = $this->findById($id);
            if (!$issued) throw new RuntimeException('Voucher tersimpan tetapi gagal dibaca kembali.');
            $this->pdo->commit();
            return $issued;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof ReviewVoucherException) throw $e;
            if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
                throw new ReviewVoucherException('Garapan, akun Google, atau screenshot ini sudah pernah tercatat.', 409);
            }
            throw $e;
        }
    }

    /**
     * Caption penukaran: voucher hanya memotong tagihan garapan baru milik
     * nomor yang sama dan tidak boleh membuat tagihan lebih kecil dari DP masuk.
     */
    public function redeem(int $voucherId, int $targetJobId, string $actor): array
    {
        $actor = mb_substr(trim($actor), 0, 255) ?: 'system';
        $this->pdo->beginTransaction();
        try {
            $voucherStmt = $this->pdo->prepare(
                'SELECT rv.*, source.createdAt AS source_created_at
                 FROM ReviewVouchers rv
                 INNER JOIN JobDetails source ON source.id=rv.source_job_id
                 WHERE rv.id=? FOR UPDATE'
            );
            $voucherStmt->execute([$voucherId]);
            $voucher = $voucherStmt->fetch(PDO::FETCH_ASSOC);
            if (!$voucher) throw new ReviewVoucherException('Voucher tidak ditemukan.', 404);
            if (($voucher['status'] ?? '') !== 'ACTIVE') {
                throw new ReviewVoucherException('Voucher sudah tidak aktif atau sudah pernah dipakai.', 409);
            }

            $jobStmt = $this->pdo->prepare('SELECT * FROM JobDetails WHERE id=? FOR UPDATE');
            $jobStmt->execute([$targetJobId]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) throw new ReviewVoucherException('Garapan tujuan tidak ditemukan.', 404);
            if (in_array((string)($job['status'] ?? ''), ['SELESAI', 'DELETE'], true)) {
                throw new ReviewVoucherException('Voucher harus dipakai sebelum garapan selesai.', 422);
            }
            if ((int)$voucher['source_job_id'] === $targetJobId) {
                throw new ReviewVoucherException('Voucher tidak dapat dipakai pada garapan sumber ulasan.', 422);
            }
            if (self::normalizePhone($job['customer_phone'] ?? '') !== (string)$voucher['customer_phone']) {
                throw new ReviewVoucherException('Nomor pelanggan garapan tidak sama dengan pemilik voucher.', 403);
            }
            if (strtotime((string)($job['createdAt'] ?? '')) <= strtotime((string)($voucher['source_created_at'] ?? ''))) {
                throw new ReviewVoucherException('Voucher hanya berlaku untuk garapan yang dibuat setelah garapan sumber.', 422);
            }

            $amount = (float)$voucher['amount'];
            $total = (float)($job['total_price'] ?? 0);
            $discount = (float)($job['diskon'] ?? 0);
            $paid = (float)($job['dp_amount'] ?? 0);
            $remainingBeforePayment = max(0.0, $total - $discount);
            if ($remainingBeforePayment < $amount) {
                throw new ReviewVoucherException('Sisa nilai garapan minimal ' . self::amountLabel($amount) . ' untuk memakai voucher.', 422);
            }
            if (!empty($job['is_paid']) || $paid > ($remainingBeforePayment - $amount)) {
                throw new ReviewVoucherException('Voucher harus dipakai sebelum pelunasan dan tidak boleh membuat DP melebihi tagihan.', 422);
            }

            $this->pdo->prepare('UPDATE JobDetails SET diskon=COALESCE(diskon,0)+?, updatedAt=NOW() WHERE id=?')
                ->execute([$amount, $targetJobId]);
            $updated = $this->pdo->prepare(
                "UPDATE ReviewVouchers SET status='USED', redeemed_job_id=?, redeemed_by=?, redeemed_at=NOW()
                 WHERE id=? AND status='ACTIVE'"
            );
            $updated->execute([$targetJobId, $actor, $voucherId]);
            if ($updated->rowCount() !== 1) throw new ReviewVoucherException('Voucher baru saja dipakai pengguna lain.', 409);

            $history = $this->pdo->prepare(
                'INSERT INTO JobOrderHistories
                 (job_order_id, from_status, to_status, changed_by, note, createdAt)
                 VALUES (?,?,?,?,?,NOW())'
            );
            $history->execute([
                $targetJobId,
                $job['status'],
                $job['status'],
                $actor,
                'Voucher ulasan ' . $voucher['voucher_code'] . ' dipakai: -' . self::amountLabel($amount),
            ]);

            // Caption pembayaran: status lunas dihitung ulang setelah diskon agar DP yang tepat sebesar tagihan baru tidak tertinggal.
            if (function_exists('recalcJobPayment')) recalcJobPayment($this->pdo, $targetJobId);

            $redeemedVoucher = $this->findById($voucherId);
            if (!$redeemedVoucher) throw new RuntimeException('Voucher terpakai tetapi gagal dibaca kembali.');
            $this->pdo->commit();
            return [
                'voucher' => $redeemedVoucher,
                'job_id' => $targetJobId,
                'new_discount' => $discount + $amount,
                'amount' => $amount,
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof ReviewVoucherException) throw $e;
            throw $e;
        }
    }

    /** Caption: potongan voucher dilepas tepat sebesar subsidi tanpa membuat diskon biasa menjadi negatif. */
    public static function discountAfterRelease(float $discount, float $releasedAmount): float
    {
        return max(0.0, $discount - max(0.0, $releasedAmount));
    }

    /**
     * Caption penghapusan: voucher yang dipakai pada job terhapus dikembalikan
     * menjadi Aktif dan potongannya dicabut dalam transaksi database yang sama.
     */
    public function releaseFromDeletedJob(int $jobId, string $actor): array
    {
        $actor = mb_substr(trim($actor), 0, 255) ?: 'system';
        $startedTransaction = !$this->pdo->inTransaction();
        if ($startedTransaction) $this->pdo->beginTransaction();

        try {
            // Caption konkurensi: urutan lock voucher lalu job disamakan dengan redeem agar hapus dan pakai tidak deadlock.
            $voucherStmt = $this->pdo->prepare(
                "SELECT id, voucher_code, amount FROM ReviewVouchers
                 WHERE redeemed_job_id=? AND status='USED' FOR UPDATE"
            );
            $voucherStmt->execute([$jobId]);
            $vouchers = $voucherStmt->fetchAll(PDO::FETCH_ASSOC);

            $jobStmt = $this->pdo->prepare('SELECT id, status, diskon FROM JobDetails WHERE id=? FOR UPDATE');
            $jobStmt->execute([$jobId]);
            $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) throw new ReviewVoucherException('Garapan tujuan voucher tidak ditemukan.', 404);
            if (!$vouchers) {
                if ($startedTransaction) $this->pdo->commit();
                return ['released' => false, 'amount' => 0.0, 'new_discount' => (float)($job['diskon'] ?? 0), 'vouchers' => []];
            }

            $releasedAmount = array_sum(array_map(static fn(array $voucher): float => (float)$voucher['amount'], $vouchers));
            $newDiscount = self::discountAfterRelease((float)($job['diskon'] ?? 0), $releasedAmount);
            $voucherIds = array_map(static fn(array $voucher): int => (int)$voucher['id'], $vouchers);
            $placeholders = implode(',', array_fill(0, count($voucherIds), '?'));

            $this->pdo->prepare('UPDATE JobDetails SET diskon=?, updatedAt=NOW() WHERE id=?')
                ->execute([$newDiscount, $jobId]);
            $this->pdo->prepare(
                "UPDATE ReviewVouchers
                 SET status='ACTIVE', redeemed_job_id=NULL, redeemed_by=NULL, redeemed_at=NULL
                 WHERE id IN ({$placeholders}) AND status='USED'"
            )->execute($voucherIds);

            $codes = implode(', ', array_map(static fn(array $voucher): string => (string)$voucher['voucher_code'], $vouchers));
            $history = $this->pdo->prepare(
                'INSERT INTO JobOrderHistories
                 (job_order_id, from_status, to_status, changed_by, note, createdAt)
                 VALUES (?,?,?,?,?,NOW())'
            );
            $history->execute([
                $jobId,
                $job['status'],
                $job['status'],
                $actor,
                'Voucher ulasan ' . $codes . ' kembali Aktif karena job dihapus; diskon dikurangi ' . self::amountLabel($releasedAmount),
            ]);

            // Caption pembayaran: pencabutan diskon dapat membuat sisa tagihan naik bila job dipulihkan dari Trash.
            if (function_exists('recalcJobPayment')) recalcJobPayment($this->pdo, $jobId);
            if ($startedTransaction) $this->pdo->commit();

            return [
                'released' => true,
                'amount' => $releasedAmount,
                'new_discount' => $newDiscount,
                'vouchers' => $voucherIds,
            ];
        } catch (Throwable $e) {
            if ($startedTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Caption dashboard: voucher aktif diringkas untuk banyak job dalam satu query
     * agar tombol utama dapat tampil tanpa membuka detail atau membuat request per kartu.
     */
    public function attachAvailableVoucherSummaries(array $jobs): array
    {
        $phones = [];
        foreach ($jobs as $job) {
            $phone = self::normalizePhone($job['customer_phone'] ?? '');
            if ($phone !== '') $phones[$phone] = true;
        }
        if (!$phones) return $jobs;

        $phoneList = array_keys($phones);
        $placeholders = implode(',', array_fill(0, count($phoneList), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT rv.id, rv.voucher_code, rv.amount, rv.customer_phone, rv.source_job_id,
                    rv.issued_at, source.order_number AS source_order_number,
                    source.createdAt AS source_created_at
             FROM ReviewVouchers rv
             INNER JOIN JobDetails source ON source.id=rv.source_job_id
             WHERE rv.status='ACTIVE' AND rv.customer_phone IN ({$placeholders})
             ORDER BY rv.issued_at ASC, rv.id ASC"
        );
        $stmt->execute($phoneList);
        $byPhone = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $voucher) {
            $byPhone[(string)$voucher['customer_phone']][] = $voucher;
        }

        // Caption: job yang sudah memakai voucher tidak boleh menawarkan voucher aktif kedua pada daftar utama.
        $jobIds = array_values(array_filter(array_map(static fn(array $job): int => (int)($job['id'] ?? 0), $jobs)));
        $usedJobIds = [];
        if ($jobIds) {
            $jobPlaceholders = implode(',', array_fill(0, count($jobIds), '?'));
            $usedStmt = $this->pdo->prepare(
                "SELECT DISTINCT redeemed_job_id FROM ReviewVouchers
                 WHERE status='USED' AND redeemed_job_id IN ({$jobPlaceholders})"
            );
            $usedStmt->execute($jobIds);
            foreach ($usedStmt->fetchAll(PDO::FETCH_COLUMN) as $usedJobId) $usedJobIds[(int)$usedJobId] = true;
        }

        foreach ($jobs as &$job) {
            $job['available_review_voucher'] = null;
            if (in_array((string)($job['status'] ?? ''), ['SELESAI', 'DELETE'], true)) continue;
            if (!empty($usedJobIds[(int)($job['id'] ?? 0)])) continue;
            $phone = self::normalizePhone($job['customer_phone'] ?? '');
            $jobCreatedAt = strtotime((string)($job['createdAt'] ?? '')) ?: 0;
            foreach ($byPhone[$phone] ?? [] as $voucher) {
                $sourceCreatedAt = strtotime((string)($voucher['source_created_at'] ?? '')) ?: 0;
                if ((int)$voucher['source_job_id'] === (int)($job['id'] ?? 0) || $sourceCreatedAt >= $jobCreatedAt) continue;
                $job['available_review_voucher'] = [
                    'id' => (int)$voucher['id'],
                    'voucher_code' => (string)$voucher['voucher_code'],
                    'amount' => (float)$voucher['amount'],
                    'source_job_id' => (int)$voucher['source_job_id'],
                    'source_order_number' => (string)$voucher['source_order_number'],
                ];
                break;
            }
        }
        unset($job);
        return $jobs;
    }

    /** Caption keuangan: hanya diskon voucher ulasan yang dikembalikan ke dasar komisi karena ditanggung perusahaan. */
    public function companySubsidyForJob(int $jobId): float
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(amount),0) FROM ReviewVouchers
             WHERE redeemed_job_id=? AND status='USED' AND funded_by='COMPANY'"
        );
        $stmt->execute([$jobId]);
        return (float)$stmt->fetchColumn();
    }

    /** Caption: konteks per garapan memasok form penerbitan dan pilihan voucher aktif. */
    public function contextForJob(int $jobId): array
    {
        $jobStmt = $this->pdo->prepare(
            'SELECT id, order_number, customer_name, customer_phone, sales_name, status, createdAt,
                    total_price, diskon, dp_amount, is_paid
             FROM JobDetails WHERE id=? LIMIT 1'
        );
        $jobStmt->execute([$jobId]);
        $job = $jobStmt->fetch(PDO::FETCH_ASSOC);
        if (!$job) throw new ReviewVoucherException('Garapan tidak ditemukan.', 404);

        $sourceStmt = $this->pdo->prepare('SELECT * FROM ReviewVouchers WHERE source_job_id=? LIMIT 1');
        $sourceStmt->execute([$jobId]);
        $sourceVoucher = $sourceStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // Caption status tombol: voucher yang sudah dipakai pada garapan ini tetap ditampilkan sebagai informasi abu-abu.
        $usedStmt = $this->pdo->prepare(
            "SELECT rv.*, source.order_number AS source_order_number
             FROM ReviewVouchers rv
             INNER JOIN JobDetails source ON source.id=rv.source_job_id
             WHERE rv.redeemed_job_id=? AND rv.status='USED'
             ORDER BY rv.redeemed_at DESC, rv.id DESC LIMIT 1"
        );
        $usedStmt->execute([$jobId]);
        $usedVoucher = $usedStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $phone = self::normalizePhone($job['customer_phone'] ?? '');
        $available = [];
        if ($phone !== '') {
            $availableStmt = $this->pdo->prepare(
                "SELECT rv.*, source.order_number AS source_order_number
                 FROM ReviewVouchers rv
                 INNER JOIN JobDetails source ON source.id=rv.source_job_id
                 WHERE rv.customer_phone=? AND rv.status='ACTIVE' AND rv.source_job_id<>?
                   AND source.createdAt < ?
                 ORDER BY rv.issued_at ASC"
            );
            $availableStmt->execute([$phone, $jobId, $job['createdAt']]);
            $available = $availableStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return [
            'job' => $job,
            'source_voucher' => $sourceVoucher,
            'used_voucher_on_job' => $usedVoucher,
            'available_vouchers' => $available,
            'voucher_amount' => self::AMOUNT,
            'maps_url' => self::MAPS_URL,
            'live_sending_enabled' => self::liveSendingEnabled($this->pdo),
            'test_phone' => self::TEST_PHONE,
            'completion_promo_eligible' => !$this->customerAlreadyHasVoucher($job['customer_phone'] ?? ''),
        ];
    }

    /** Caption: daftar pusat membantu admin/sales menelusuri voucher aktif dan riwayat pemakaian. */
    public function listAll(?string $salesName = null, int $limit = 300): array
    {
        $limit = max(1, min(500, $limit));
        $sql = "SELECT rv.*, source.order_number AS source_order_number,
                       target.order_number AS redeemed_order_number, source.sales_name
                FROM ReviewVouchers rv
                INNER JOIN JobDetails source ON source.id=rv.source_job_id
                LEFT JOIN JobDetails target ON target.id=rv.redeemed_job_id";
        $params = [];
        if ($salesName !== null) {
            $sql .= ' WHERE LOWER(source.sales_name)=LOWER(?)';
            $params[] = trim($salesName);
        }
        $sql .= " ORDER BY FIELD(rv.status,'ACTIVE','USED','CANCELLED'), rv.issued_at DESC LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Caption: lookup tunggal dipakai sesudah transaksi agar respons membawa status terbaru. */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ReviewVouchers WHERE id=? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Caption: kode acak singkat dicek ke database sebelum diberikan kepada pelanggan. */
    private function newCode(): string
    {
        do {
            $code = 'BCM50-' . strtoupper(bin2hex(random_bytes(4)));
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ReviewVouchers WHERE voucher_code=?');
            $stmt->execute([$code]);
        } while ((int)$stmt->fetchColumn() > 0);
        return $code;
    }
}

/** Caption kompatibilitas: endpoint lama dapat memastikan skema tanpa mengenal detail kelas. */
function ensureReviewVoucherSchema(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) return;
    (new ReviewVoucherService($pdo))->ensureSchema();
    $ensured = true;
}
