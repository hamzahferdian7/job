<?php

declare(strict_types=1);

namespace App\WhatsApp;

use PDO;
use RuntimeException;
use Throwable;

/** Caption: satu siklus status mengikat semua tujuan WA dan tetap dikenali setelah Nota maju atau direvisi. */
final class JobStageUndo
{
    public const STAGES = [
        'PROSES_DESAIN' => 'DP_MASUK',
        'REVIEW_DESAIN' => 'PROSES_DESAIN',
        'SVG_TO_DXF' => 'REVIEW_DESAIN',
        'SIAP_JEMPUT' => 'QC',
    ];

    public function __construct(private PDO $pdo) {}

    /** Caption: verifikasi akses tabel Undo WA sebelum gateway mulai memproses antrean. */
    public function health(): array
    {
        $this->query('SELECT s.id FROM JobWaStages s
            LEFT JOIN JobWaStageMessages m ON m.stage_id=s.id
            LEFT JOIN JobWaStageReceipts r ON r.session_id=m.session_id AND r.wa_id=m.wa_id LIMIT 0');
        return ['ok'=>true];
    }

    /** Caption: migrasi dijalankan terpisah karena DDL MySQL dapat melakukan commit implisit. */
    public function install(bool $temporary = false): void
    {
        $table = $temporary ? 'TEMPORARY TABLE' : 'TABLE';
        $this->pdo->exec("CREATE {$table} IF NOT EXISTS JobWaStages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            job_id INT NOT NULL, stage VARCHAR(24) NOT NULL, anchor_id BIGINT UNSIGNED NOT NULL,
            entered_id BIGINT UNSIGNED NULL, undo_id BIGINT UNSIGNED NULL, submission_id INT NULL,
            cancelled TINYINT(1) NOT NULL DEFAULT 0, replace_revision TINYINT(1) NOT NULL DEFAULT 0,
            KEY idx_job_stage_cycle (job_id, stage, anchor_id), KEY idx_job_stage_entry (job_id, stage, entered_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->pdo->exec("CREATE {$table} IF NOT EXISTS JobWaStageMessages (
            token CHAR(32) CHARACTER SET ascii PRIMARY KEY, stage_id BIGINT UNSIGNED NOT NULL,
            part VARCHAR(48) NOT NULL, peer VARCHAR(100) CHARACTER SET ascii NOT NULL, essential TINYINT(1) NOT NULL,
            state VARCHAR(20) NOT NULL DEFAULT 'pending', session_id VARCHAR(64) CHARACTER SET ascii NULL,
            wa_id VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NULL, ack TINYINT NULL,
            changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, retry_at DATETIME NULL, attempts INT NOT NULL DEFAULT 0,
            pending_id BIGINT UNSIGNED NULL,
            last_error VARCHAR(140) NULL,
            UNIQUE KEY uq_job_stage_part (stage_id, part, peer), UNIQUE KEY uq_job_stage_message (session_id, wa_id),
            KEY idx_job_stage_work (state, retry_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->pdo->exec("CREATE {$table} IF NOT EXISTS JobWaStageReceipts (
            session_id VARCHAR(64) CHARACTER SET ascii NOT NULL,
            wa_id VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (session_id, wa_id), KEY idx_job_stage_receipt_time (seen_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private function atomic(callable $callback): mixed
    {
        if ($this->pdo->inTransaction()) return $callback();
        $this->pdo->beginTransaction();
        try {
            $value = $callback();
            $this->pdo->commit();
            return $value;
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    private function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function lockJob(int $jobId): string
    {
        return (string)$this->query('SELECT status FROM JobDetails WHERE id=? FOR UPDATE', [$jobId])->fetchColumn();
    }

    /** Caption: catatan pembayaran atau edit biasa yang tidak memindahkan status bukan siklus baru. */
    private function boundary(int $jobId): int
    {
        return (int)$this->query("SELECT id FROM JobOrderHistories WHERE job_order_id=? AND (from_status IS NULL OR from_status<>to_status OR note LIKE 'Revisi WA baru:%') ORDER BY id DESC LIMIT 1 FOR UPDATE", [$jobId])->fetchColumn();
    }

    private function history(int $jobId, string $from, string $to, string $actor, string $note): int
    {
        $this->query('INSERT INTO JobOrderHistories (job_order_id,from_status,to_status,changed_by,note,createdAt) VALUES (?,?,?,?,?,NOW())', [$jobId,$from,$to,$actor,mb_substr($note,0,255)]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Caption: pengiriman tambahan hanya boleh menempel pada siklus aktif yang memiliki jejak. */
    public function open(int $jobId, string $stage, ?int $submissionId = null, bool $additional = false, bool $newRevision = false): int
    {
        return $this->atomic(function () use ($jobId, $stage, $submissionId, $additional, $newRevision): int {
            $current = $this->lockJob($jobId);
            $boundary = $this->boundary($jobId);
            $replacing = $newRevision && $stage === 'REVIEW_DESAIN' && $current === $stage;
            if (($additional || $replacing) && $current === $stage) {
                $active = $this->query('SELECT id,submission_id FROM JobWaStages WHERE job_id=? AND stage=? AND entered_id=? AND cancelled=0 FOR UPDATE', [$jobId,$stage,$boundary])->fetch(PDO::FETCH_ASSOC);
                if ($active && (!$replacing || (int)$active['submission_id'] === $submissionId)) return (int)$active['id'];
            }
            if (!isset(self::STAGES[$stage]) || (!$replacing && self::STAGES[$stage] !== $current)) {
                throw new RuntimeException('Tahap Nota berubah sebelum pengiriman WA.');
            }
            $stored = $this->query('SELECT id,submission_id FROM JobWaStages WHERE job_id=? AND stage=? AND anchor_id=? AND cancelled=0 ORDER BY id DESC LIMIT 1 FOR UPDATE', [$jobId,$stage,$boundary])->fetch(PDO::FETCH_ASSOC);
            if ($stored) {
                if ((int)$stored['submission_id'] !== (int)$submissionId) throw new RuntimeException('Siklus WA memakai revisi berbeda.');
                return (int)$stored['id'];
            }
            $this->query('INSERT INTO JobWaStages (job_id,stage,anchor_id,submission_id,replace_revision) VALUES (?,?,?,?,?)', [$jobId,$stage,$boundary,$submissionId,(int)$replacing]);
            return (int)$this->pdo->lastInsertId();
        });
    }

    private function stage(int $stageId, bool $current = false): array
    {
        $stage = $this->query('SELECT * FROM JobWaStages WHERE id=?' . ($current ? ' FOR UPDATE' : ''), [$stageId])->fetch(PDO::FETCH_ASSOC);
        if (!$stage) throw new RuntimeException('Siklus WA tidak ditemukan.');
        return $stage;
    }

    public static function peer(string $address): string
    {
        $address = strtolower(trim($address));
        if (preg_match('/^[\d-]+@g\.us$/D',$address)) return $address;
        $address = preg_replace('/@(?:c\.us|s\.whatsapp\.net)$/D','',$address);
        if (preg_match('/^\d+@lid$/D',$address)) return $address;
        return preg_replace('/\D/','',$address);
    }

    /** Caption: satu bagian menuju satu chat memiliki token tetap agar retry tidak mengirim ganda. */
    public function track(int $stageId, string $part, array $payload, bool $essential = true): array
    {
        $peer = self::peer((string)($payload['number'] ?? ''));
        if ($peer === '') throw new RuntimeException('Tujuan WA untuk paket Nota kosong.');
        $payload['_job_wa_token'] = $this->atomic(function () use ($stageId,$part,$peer,$essential): string {
            $stage = $this->stage($stageId);
            $this->lockJob((int)$stage['job_id']);
            $stage = $this->stage($stageId,true);
            if ($part === 'qc_grup') {
                // Caption: satu foto grup per tahap mempertahankan token setelah tujuan beralih ke nomor titipan.
                $existing = $this->query(
                    "SELECT token FROM JobWaStageMessages WHERE stage_id=? AND part='qc_grup' ORDER BY changed_at, token LIMIT 1 FOR UPDATE",
                    [$stageId]
                )->fetchColumn();
                if ($existing !== false) return (string)$existing;
            }
            $state = $stage['cancelled'] ? 'cancelled' : 'pending';
            $this->query('INSERT IGNORE INTO JobWaStageMessages (token,stage_id,part,peer,essential,state) VALUES (?,?,?,?,?,?)',
                [bin2hex(random_bytes(16)),$stageId,$part,$peer,(int)$essential,$state]);
            if ($stage['undo_id']) $this->summarize($stage);
            return (string)$this->query('SELECT token FROM JobWaStageMessages WHERE stage_id=? AND part=? AND peer=? FOR UPDATE',[$stageId,$part,$peer])->fetchColumn();
        });
        return $payload;
    }

    private function message(string $token, bool $current = false): array|false
    {
        return $this->query('SELECT * FROM JobWaStageMessages WHERE token=?' . ($current ? ' FOR UPDATE' : ''), [$token])->fetch(PDO::FETCH_ASSOC);
    }

    public function canQueue(string $token): bool
    {
        return (bool)$this->query("SELECT 1 FROM JobWaStageMessages m JOIN JobWaStages s ON s.id=m.stage_id WHERE m.token=? AND s.cancelled=0 AND m.state IN ('pending','sent')",[$token])->fetchColumn();
    }

    /** Caption: chat instruksi ikut ditarik bersama foto QC saat status Nota dikembalikan. */
    public function trackQcProductionInstruction(string $photoToken, array $payload): ?array
    {
        $photo = $this->message($photoToken);
        if (!$photo || $photo['part'] !== 'qc_grup' || $photo['state'] !== 'sent'
            || $photo['peer'] !== self::peer((string)($payload['number'] ?? ''))) return null;
        return $this->track((int)$photo['stage_id'], 'qc_grup_instruksi', $payload, false);
    }

    /** Caption: foto QC boleh pindah tujuan titipan selama gateway belum mengklaim kiriman. */
    public function selectQcRecipient(string $token, string $address): bool
    {
        $peer = self::peer($address);
        return $this->atomic(function () use ($token, $peer): bool {
            $message = $this->message($token);
            if (!$message || $message['part'] !== 'qc_grup' || $peer === '') return false;
            $stage = $this->stage((int)$message['stage_id']);
            $this->lockJob((int)$stage['job_id']);
            $stage = $this->stage((int)$stage['id'], true);
            $message = $this->message($token, true);
            if ($stage['cancelled']) return false;
            if ($message['peer'] === $peer) return in_array($message['state'], ['pending', 'sent'], true);
            if ($message['state'] !== 'pending') return false;
            $this->query('UPDATE JobWaStageMessages SET peer=?,changed_at=NOW() WHERE token=?', [$peer, $token]);
            return true;
        });
    }

    public function pendingId(string $token): int
    {
        return (int)$this->query("SELECT q.id FROM WaPendingMessages q JOIN JobWaStageMessages m ON m.pending_id=q.id WHERE m.token=? AND q.status='pending'",[$token])->fetchColumn();
    }

    /** Caption: batalkan juga kartu antrean Dashboard, termasuk insert antrean yang baru selesai setelah undo. */
    public function attachPending(string $token, int $pendingId): void
    {
        $this->atomic(function () use ($token,$pendingId): void {
            $message = $this->message($token);
            if (!$message) return;
            $stage = $this->stage((int)$message['stage_id']);
            $this->lockJob((int)$stage['job_id']);
            $stage = $this->stage((int)$stage['id'],true);
            $this->query('UPDATE JobWaStageMessages SET pending_id=? WHERE token=?',[$pendingId,$token]);
            if ($stage['cancelled']) {
                $this->query("UPDATE WaPendingMessages SET status='failed',last_error='Dibatalkan oleh undo status Nota' WHERE id=? AND status='pending'",[$pendingId]);
            }
        });
    }

    /** Caption: klaim dilakukan tepat sebelum kirim, sesudah seluruh media selesai disiapkan. */
    public function claim(string $token, string $session, string $address): array
    {
        return $this->atomic(function () use ($token,$session,$address): array {
            $message = $this->message($token);
            if (!$message || $message['peer'] !== self::peer($address)) return ['state'=>'blocked'];
            $stage = $this->stage((int)$message['stage_id']);
            $current = $this->lockJob((int)$stage['job_id']);
            $stage = $this->stage((int)$stage['id'],true);
            $message = $this->message($token,true);
            if ($message['peer'] !== self::peer($address)) return ['state'=>'blocked'];
            $expected = $stage['entered_id'] || $stage['replace_revision'] ? $stage['stage'] : self::STAGES[$stage['stage']];
            $history = (int)($stage['entered_id'] ?? $stage['anchor_id']);
            $sameStage = $current === $expected && $this->boundary((int)$stage['job_id']) === $history;
            // Caption: Nota yang sudah dijemput tetap boleh menerima salinan otomatis dari siklus QC terakhir.
            $pickupForward = $stage['stage'] === 'SIAP_JEMPUT' && $stage['entered_id']
                && in_array($current,['DALAM_PENGANTARAN','SELESAI'],true)
                && !$this->query("SELECT 1 FROM JobOrderHistories WHERE job_order_id=? AND id>? AND to_status='QC' LIMIT 1",[$stage['job_id'],$history])->fetchColumn();
            if ($stage['cancelled'] || (!$sameStage && !$pickupForward)) return ['state'=>'blocked'];
            if ($message['state'] === 'sent') return ['state'=>'sent','session'=>$message['session_id'],'messageId'=>$message['wa_id'],'ack'=>$message['ack']];
            if ($message['state'] !== 'pending') return ['state'=>$message['state']];
            $this->query("UPDATE JobWaStageMessages SET state='inflight',session_id=?,changed_at=NOW() WHERE token=?", [$session,$token]);
            return ['state'=>'claimed'];
        });
    }

    public function uncertain(string $token, string $session): void
    {
        $this->atomic(function () use ($token,$session): void {
            $message = $this->message($token);
            if (!$message) return;
            $stage = $this->stage((int)$message['stage_id']);
            $this->lockJob((int)$stage['job_id']);
            $stage = $this->stage((int)$stage['id'],true);
            $this->query("UPDATE JobWaStageMessages SET state='uncertain',last_error='Hasil kirim WA belum bisa dipastikan' WHERE token=? AND session_id=? AND state='inflight'",[$token,$session]);
            if ($stage['undo_id']) $this->summarize($stage);
        });
    }

    /** Caption: jika undo mendahului balasan WA, ID yang baru tiba langsung masuk antrean tarik. */
    public function sent(string $token, string $session, string $id, ?int $ack): array
    {
        if (!str_starts_with($id,'true_') || strlen($id)>190) throw new RuntimeException('ID pesan keluar WA tidak valid.');
        return $this->atomic(function () use ($token,$session,$id,$ack): array {
            $message = $this->message($token);
            if (!$message) return [];
            $stage = $this->stage((int)$message['stage_id']);
            $current = $this->lockJob((int)$stage['job_id']);
            $stage = $this->stage((int)$stage['id'],true);
            $message = $this->message($token,true);
            if ($message['session_id'] !== $session || !in_array($message['state'],['inflight','uncertain'],true)) return [];
            $originalStatus = $stage['replace_revision'] ? $stage['stage'] : self::STAGES[$stage['stage']];
            if (!$stage['cancelled'] && !$stage['entered_id'] && ($current !== $originalStatus
                || $this->boundary((int)$stage['job_id']) !== (int)$stage['anchor_id'])) {
                $this->cancel($stage,null);
                $stage['cancelled'] = 1;
            }
            $revisionReplaced = $stage['stage'] === 'REVIEW_DESAIN' && $stage['entered_id']
                && $this->query("SELECT 1 FROM JobWaStages WHERE job_id=? AND stage='REVIEW_DESAIN' AND entered_id>? LIMIT 1",[$stage['job_id'],$stage['entered_id']])->fetchColumn();
            $state = $stage['cancelled'] || $revisionReplaced ? 'retract' : 'sent';
            $this->query('UPDATE JobWaStageMessages SET wa_id=?,ack=?,state=?,retry_at=NOW(),last_error=NULL WHERE token=?',[$id,$ack,$state,$token]);
            if ($this->query('SELECT 1 FROM JobWaStageReceipts WHERE session_id=? AND wa_id=? FOR UPDATE',[$session,$id])->fetchColumn()) {
                return $this->applyReceipt($stage,$this->message($token,true));
            }
            if ($stage['undo_id']) $this->summarize($stage);
            return [];
        });
    }

    /** Caption: status maju dan pengikat ID riwayat disahkan dalam transaksi yang sama. */
    public function enter(int $stageId, string $actor, string $note, ?callable $update = null): bool
    {
        return $this->atomic(function () use ($stageId,$actor,$note,$update): bool {
            $stage = $this->stage($stageId);
            $jobId = (int)$stage['job_id'];
            $status = $this->lockJob($jobId);
            $stage = $this->stage($stageId,true);
            $from = $stage['replace_revision'] ? $stage['stage'] : self::STAGES[$stage['stage']];
            if ($stage['cancelled'] || $stage['entered_id']) return false;
            if ($status !== $from || $this->boundary($jobId) !== (int)$stage['anchor_id']) {
                $this->cancel($stage,null);
                return false;
            }
            if ($update) $update();
            $this->query('UPDATE JobDetails SET status=?,updatedAt=NOW() WHERE id=?',[$stage['stage'],$jobId]);
            $id = $this->history($jobId,$from,$stage['stage'],$actor,$stage['replace_revision'] ? 'Revisi WA baru: '.$note : $note);
            $this->query('UPDATE JobWaStages SET entered_id=? WHERE id=?',[$id,$stageId]);
            if ($stage['replace_revision']) {
                // Caption: persetujuan hanya boleh memakai preview terbaru, bahkan jika pengiriman lama masih mengantre.
                $this->query("UPDATE DesignSubmissions SET customer_delivery_state=NULL,customer_delivered_at=NULL,customer_delivery_session=NULL WHERE job_order_id=? AND id<>? AND customer_delivery_state IN ('SENT','MANUAL_PENDING')",[$jobId,$stage['submission_id']]);
                $this->query("UPDATE JobWaStageMessages m JOIN JobWaStages s ON s.id=m.stage_id SET m.state='cancelled' WHERE s.job_id=? AND s.stage='REVIEW_DESAIN' AND s.entered_id=? AND m.state='pending'",[$jobId,$stage['anchor_id']]);
                $this->query("UPDATE WaPendingMessages q JOIN JobWaStageMessages m ON m.pending_id=q.id JOIN JobWaStages s ON s.id=m.stage_id SET q.status='failed',q.last_error='Preview sudah diganti revisi baru' WHERE s.job_id=? AND s.stage='REVIEW_DESAIN' AND s.entered_id=? AND q.status='pending'",[$jobId,$stage['anchor_id']]);
            }
            return true;
        });
    }

    /** Caption: mutasi mundur selalu cocok dengan tahap saat tombol ditekan, termasuk Nota lama tanpa ID WA. */
    public function demote(int $jobId, string $from, string $to, string $actor): array
    {
        return $this->atomic(function () use ($jobId,$from,$to,$actor): array {
            if ((self::STAGES[$from] ?? null) !== $to || $this->lockJob($jobId) !== $from) return [];
            $oldBoundary = $this->boundary($jobId);
            $stage = $this->query('SELECT * FROM JobWaStages WHERE job_id=? AND stage=? AND entered_id=? AND cancelled=0 FOR UPDATE',[$jobId,$from,$oldBoundary])->fetch(PDO::FETCH_ASSOC);
            $opening = $this->query('SELECT * FROM JobWaStages WHERE job_id=? AND anchor_id=? AND entered_id IS NULL AND cancelled=0 FOR UPDATE',[$jobId,$oldBoundary])->fetchAll(PDO::FETCH_ASSOC);
            $this->undoDependencies($jobId,$from,$stage ? (int)$stage['submission_id'] : 0);
            $this->query('UPDATE JobDetails SET status=?,updatedAt=NOW() WHERE id=?',[$to,$jobId]);
            $undoId = $this->history($jobId,$from,$to,$actor,$stage ? 'Undo status; penarikan paket WA diproses' : 'Undo status; tidak ada jejak ID WA untuk ditarik otomatis');
            if ($stage) $this->cancel($stage,$undoId);
            foreach ($opening as $unentered) $this->cancel($unentered,$undoId);
            return ['job_id'=>$jobId,'status'=>$to,'from'=>$from];
        });
    }

    /** Caption: pengiriman tambahan boleh sukses tanpa maju status selama siklus masih tahap yang sama. */
    public function isActive(int $stageId): bool
    {
        return $this->atomic(function () use ($stageId): bool {
            $stage = $this->stage($stageId);
            $jobId = (int)$stage['job_id'];
            $status = $this->lockJob($jobId);
            $stage = $this->stage($stageId,true);
            return !$stage['cancelled'] && $stage['entered_id'] && $status === $stage['stage']
                && $this->boundary($jobId) === (int)$stage['entered_id'];
        });
    }

    private function undoDependencies(int $jobId, string $stage, int $submission): void
    {
        if ($stage === 'PROSES_DESAIN') {
            $this->query("UPDATE DraftSizeAccessLinks SET access_code=NULL,invalidated_at=NOW(),invalidated_reason='UNDO_DESAIN' WHERE job_id=? AND invalidated_at IS NULL",[$jobId]);
        }
        if ($stage === 'REVIEW_DESAIN') {
            $this->query("UPDATE DesignSubmissions SET customer_delivery_state=NULL,customer_delivered_at=NULL,customer_delivery_session=NULL WHERE job_order_id=? AND customer_delivery_state IN ('SENT','MANUAL_PENDING')",[$jobId]);
        } elseif ($stage === 'SVG_TO_DXF' && $submission > 0) {
            $this->query('UPDATE JobDetails SET approved_submission_id=NULL,foto_approved=NULL WHERE id=? AND approved_submission_id=?',[$jobId,$submission]);
        }
    }

    private function cancel(array $stage, ?int $undoId): void
    {
        $this->query('UPDATE JobWaStages SET cancelled=1,undo_id=? WHERE id=?',[$undoId,$stage['id']]);
        $this->query("UPDATE JobWaStageMessages SET state=CASE WHEN state='sent' THEN 'retract' ELSE 'cancelled' END,retry_at=NOW() WHERE stage_id=? AND state IN ('sent','pending')",[$stage['id']]);
        $this->query("UPDATE WaPendingMessages q INNER JOIN JobWaStageMessages m ON m.pending_id=q.id SET q.status='failed',q.last_error='Dibatalkan oleh undo status Nota' WHERE m.stage_id=? AND q.status='pending'",[$stage['id']]);
        $stage['undo_id'] = $undoId;
        if ($undoId) $this->summarize($stage);
    }

    /** Caption: simpan event pencabutan walau datang lebih dahulu daripada respons kirim gateway. */
    public function receipt(string $session, string $waId): array
    {
        if (!str_starts_with($waId,'true_') || strlen($waId)>190) return [];
        return $this->atomic(function () use ($session,$waId): array {
            // Caption: catat event sebelum membaca ID. Jika pengiriman belum commit, proses sent akan membaca event ini.
            $this->query('INSERT IGNORE INTO JobWaStageReceipts (session_id,wa_id) VALUES (?,?)',[$session,$waId]);
            $message = $this->query('SELECT * FROM JobWaStageMessages WHERE session_id=? AND wa_id=?',[$session,$waId])->fetch(PDO::FETCH_ASSOC);
            if (!$message) return [];
            $stage = $this->stage((int)$message['stage_id']);
            $this->lockJob((int)$stage['job_id']);
            return $this->applyReceipt($this->stage((int)$stage['id'],true),$this->message($message['token'],true));
        });
    }

    private function applyReceipt(array $stage, array $message): array
    {
        if ($message['state'] === 'revoked') return [];
        $this->query("UPDATE JobWaStageMessages SET state='revoked',last_error=NULL WHERE token=?",[$message['token']]);
        if ($stage['cancelled']) {
            if ($stage['undo_id']) $this->summarize($stage);
            return [];
        }
        if (!$message['essential']) return [];
        $jobId = (int)$stage['job_id'];
        $status = $this->lockJob($jobId);
        $boundary = $this->boundary($jobId);
        $beforeEnter = $stage['replace_revision'] ? $stage['stage'] : self::STAGES[$stage['stage']];
        if (!$stage['entered_id'] && $status === $beforeEnter && $boundary === (int)$stage['anchor_id']) {
            if (!$stage['replace_revision']) $this->undoDependencies($jobId,$stage['stage'],(int)$stage['submission_id']);
            $this->cancel($stage,null);
            return [];
        }
        if ($status !== $stage['stage'] || $boundary !== (int)$stage['entered_id']) {
            $this->history($jobId,$status,$status,'WhatsApp','Pesan tahap lama ditarik; cek Nota karena tahap atau revisi sudah berubah');
            return [];
        }
        return $this->demote($jobId,$status,self::STAGES[$status],'WhatsApp: '.$message['session_id']);
    }

    private function summarize(array $stage): void
    {
        $rows = $this->query('SELECT m.state,COUNT(*) AS total FROM JobWaStageMessages m JOIN JobWaStages s ON s.id=m.stage_id WHERE s.undo_id=? GROUP BY m.state',[$stage['undo_id']])->fetchAll(PDO::FETCH_KEY_PAIR);
        $summary = sprintf('Undo WA: %d ditarik, %d antrean batal, %d menunggu, %d perlu diperiksa', $rows['revoked']??0,$rows['cancelled']??0,($rows['retract']??0)+($rows['inflight']??0),($rows['uncertain']??0)+($rows['failed']??0));
        $this->query('UPDATE JobOrderHistories SET note=? WHERE id=?',[$summary,$stage['undo_id']]);
    }

    /** Caption: daftar operasional hanya berisi label bagian dan hasil, tanpa ID pesan, token, atau nomor tujuan. */
    public function publicRows(?int $jobId, ?string $owner = null): array
    {
        $sql = 'SELECT j.order_number,s.stage,m.part,m.state,m.ack,m.last_error,m.session_id FROM JobWaStageMessages m
            JOIN JobWaStages s ON s.id=m.stage_id JOIN JobDetails j ON j.id=s.job_id';
        $params = [];
        if ($jobId !== null) {
            $sql .= ' WHERE j.id=?';
            $params[] = $jobId;
        } else {
            $sql .= " WHERE j.status<>'DELETE' AND (m.state IN ('retract','uncertain','failed') OR s.undo_id IS NOT NULL)";
            if ($owner !== null) {
                $sql .= ' AND LOWER(TRIM(j.sales_name))=LOWER(TRIM(?))';
                $params[] = $owner;
            }
        }
        return $this->query($sql . ' ORDER BY s.id DESC,m.part LIMIT 40',$params)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function ack(string $session, string $id, int $ack): void
    {
        if ($ack === -1) {
            $this->query('UPDATE JobWaStageMessages SET ack=-1 WHERE session_id=? AND wa_id=? AND (ack IS NULL OR ack=0)',[$session,$id]);
        } else {
            $this->query('UPDATE JobWaStageMessages SET ack=? WHERE session_id=? AND wa_id=? AND (ack IS NULL OR ack<?)',[$ack,$session,$id,$ack]);
        }
    }

    /** Caption: lease mencegah dua worker mengeksekusi revoke yang sama saat restart atau failover. */
    public function pull(): array
    {
        return $this->atomic(function (): array {
            $this->query("UPDATE JobWaStageMessages SET state='uncertain',last_error='Gateway berhenti sebelum mengonfirmasi hasil kirim' WHERE state='inflight' AND changed_at < NOW() - INTERVAL 5 MINUTE");
            $rows = $this->query("SELECT token,session_id,wa_id FROM JobWaStageMessages WHERE state='retract' AND retry_at<=NOW() ORDER BY retry_at LIMIT 12 FOR UPDATE")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) $this->query('UPDATE JobWaStageMessages SET retry_at=NOW()+INTERVAL 2 MINUTE WHERE token=?',[$row['token']]);
            return $rows;
        });
    }

    public function retractResult(string $token, string $result, string $reason): void
    {
        $this->atomic(function () use ($token,$result,$reason): void {
            $message = $this->message($token);
            if (!$message) return;
            $stage = $this->stage((int)$message['stage_id']);
            $this->lockJob((int)$stage['job_id']);
            $stage = $this->stage((int)$stage['id'],true);
            $state = match ($result) {'revoked'=>'revoked','failed'=>'failed',default=>'retract'};
            $this->query("UPDATE JobWaStageMessages SET state=?,last_error=?,attempts=attempts+1,retry_at=NOW()+INTERVAL 20 SECOND WHERE token=? AND state='retract'",[$state,mb_substr($reason,0,140) ?: null,$token]);
            if ($stage['undo_id']) $this->summarize($stage);
        });
    }
}
