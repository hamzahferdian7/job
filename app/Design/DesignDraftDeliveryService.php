<?php

namespace App\Design;

use App\Order\QuotationMalReference;
use App\WhatsApp\DraftReferenceMedia;
use Closure;
use PDO;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__) . '/Order/QuotationMalReference.php';
require_once dirname(__DIR__) . '/WhatsApp/DraftDesignFormatter.php';
require_once dirname(__DIR__) . '/WhatsApp/DraftSizeAccess.php';
require_once dirname(__DIR__) . '/WhatsApp/GroupDeliveryFallback.php';
require_once dirname(__DIR__) . '/WhatsApp/DraftReferenceMedia.php';
require_once __DIR__ . '/DesignWorkflowException.php';

/** Caption pengiriman draft: tombol manual dan rekonsiliasi memakai aturan grup desain yang sama. */
final class DesignDraftDeliveryService
{
    private Closure $sender;

    public function __construct(
        private readonly PDO $pdo,
        private readonly array $config,
        ?callable $sender = null
    ) {
        $this->sender = $sender
            ? Closure::fromCallable($sender)
            : static fn(string $botUrl, string $apiKey, string $endpoint, array $payload, string $context, ?string $session): array =>
                \sendWaToGrup($botUrl, $apiKey, $endpoint, $payload, $context, $session);
    }

    /** Caption status: DP Masuk baru berubah setelah pesan dan seluruh referensi diterima gateway atau buffer. */
    public function deliverGroup(int $jobId, string $actor, string $trigger = 'manual'): array
    {
        if ($jobId <= 0) throw new DesignWorkflowException('ID Nota tidak valid.', 422);
        $group = trim((string)($this->config['grup_desain'] ?? ''));
        $botUrl = rtrim((string)($this->config['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
        $configReader = $GLOBALS['jobCfg'] ?? null;
        $fallbackApiKey = is_callable($configReader) ? (string)$configReader('WA_API_KEY', '') : '';
        $apiKey = (string)($this->config['wa_api_key'] ?? $fallbackApiKey);
        $baseUrl = rtrim((string)($this->config['base_url'] ?? 'https://job.barokahcncmadura.my.id'), '/');
        if ($group === '') {
            throw new DesignWorkflowException('ID Grup WA Desainer belum diisi di Pengaturan WhatsApp.', 422);
        }

        $lockName = 'send_draft_job_' . $jobId;
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) {
            return ['already_processing' => true, 'message' => 'Draft sedang dikirim, tunggu sebentar.'];
        }

        try {
            $stmt = $this->pdo->prepare("SELECT * FROM JobDetails WHERE id=? AND status!='DELETE' LIMIT 1");
            $stmt->execute([$jobId]);
            $job = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) throw new DesignWorkflowException('Nota tidak ditemukan.', 404);
            $undo = \jobWaStageUndo($this->pdo);
            if (($job['status'] ?? '') !== 'DP_MASUK' && !($undo && $job['status'] === 'PROSES_DESAIN')) {
                if (($job['status'] ?? '') === 'PROSES_DESAIN') {
                    return ['already_changed' => true, 'message' => 'Nota sudah berada di Proses Desain.'];
                }
                throw new DesignWorkflowException('Nota bukan berstatus DP Masuk.', 409);
            }

            $decoded = json_decode((string)($job['desain_referensi'] ?? '[]'), true);
            $references = is_array($decoded) ? $decoded : [];
            $references = QuotationMalReference::filterReferenceGallery($references, $job['ukuran_items'] ?? null);
            $references = array_values(array_filter(
                is_array($references) ? $references : [],
                static fn($item): bool => is_string($item) && trim($item) !== ''
            ));
            if (!$references) throw new DesignWorkflowException('Gambar referensi belum dicantumkan.', 422);

            /** Caption validasi media: kolase disiapkan sebelum pengiriman agar kegagalan gambar tidak menghasilkan chat rincian tanpa lampiran. */
            try {
                $referenceMedia = DraftReferenceMedia::prepare(
                    $references,
                    (string)$job['order_number'],
                    dirname(__DIR__, 2)
                );
            } catch (RuntimeException $error) {
                throw new DesignWorkflowException('Gagal menyiapkan media referensi: ' . $error->getMessage(), 500);
            }
            $salesName = trim((string)($job['sales_name'] ?? ''));
            $salesLabel = $salesName !== '' ? $salesName : '-';
            $preferredSession = \findWaSessionForSales($this->pdo, $salesName);
            $sessionCandidates = \draftGroupSessionCandidates($preferredSession);
            $sizeData = json_decode((string)($job['ukuran_items'] ?? '{}'), true) ?: [];
            $items = is_array($sizeData['items'] ?? null) ? $sizeData['items'] : [];

            try {
                $accessCode = \draftSizeAccessIssue($this->pdo, $jobId);
            } catch (Throwable $error) {
                throw new DesignWorkflowException('Gagal membuat link download ukuran yang aman.', 500);
            }
            $downloadUrl = \draftDesignSizeDownloadUrl($baseUrl, $accessCode);
            $template = \getRawMsgTemplate('draft_desainer');
            $message = \draftDesignRenderTemplate($template, [
                'nomor_order' => (string)$job['order_number'],
                'nama_pelanggan' => (string)$job['customer_name'],
                'alamat' => trim((string)($job['customer_address'] ?? '')) ?: '-',
                'detail_ukuran' => \draftDesignBuildSizeTable($items),
                'catatan' => \draftDesignBuildNotes($job, $items),
                'link_download_ukuran' => $downloadUrl,
                'nama_sales' => $salesLabel,
            ]);
            if (!str_contains($template, '{nama_sales}')) $message .= "\n_Sales: {$salesLabel}_";
            $message = \draftDesignEnsureDownloadLink($message, $downloadUrl);

            // Caption paket WA: rincian order menjadi caption media agar gambar
            // dan instruksi desain tiba sebagai satu chat yang dapat diteruskan.
            $stageId = $undo?->open($jobId, 'PROSES_DESAIN', additional: true);
            $mediaPayload = [
                'number' => $group,
                'mediaUrl' => $referenceMedia['media_url'],
                'caption' => $message,
                '_session_candidates' => $sessionCandidates,
            ];
            if ($undo) $mediaPayload = $undo->track($stageId, 'draft_grup', $mediaPayload);
            $mediaResult = ($this->sender)(
                $botUrl,
                $apiKey,
                '/send-media',
                $mediaPayload,
                'Draft desain ' . (string)$job['order_number'],
                $preferredSession
            );
            if (!$this->accepted($mediaResult)) {
                throw new DesignWorkflowException(
                    'Gagal mengirim kolase dan detail order ke grup desain: ' . ($mediaResult['error'] ?? 'gateway WA tidak siap'),
                    502
                );
            }

            $referenceTotal = (int)$referenceMedia['reference_total'];
            $sent = !empty($mediaResult['ok']) ? $referenceTotal : 0;
            $buffered = !empty($mediaResult['buffered']) ? $referenceTotal : 0;

            $note = $trigger === 'payment_reconciliation'
                ? 'DP terverifikasi; detail order dan referensi diterima grup desain atau buffer WA'
                : 'Detail order dan referensi dikirim ke grup desain';
            if ($undo) {
                $advanced = $undo->enter($stageId, trim($actor) ?: 'system', $note);
            } else {
                $update = $this->pdo->prepare(
                    "UPDATE JobDetails SET status='PROSES_DESAIN', updatedAt=NOW() WHERE id=? AND status='DP_MASUK'"
                );
                $update->execute([$jobId]);
                $advanced = $update->rowCount() === 1;
                if ($advanced) {
                    $history = $this->pdo->prepare(<<<'SQL'
INSERT INTO JobOrderHistories
    (job_order_id, from_status, to_status, changed_by, note, createdAt)
VALUES (?, 'DP_MASUK', 'PROSES_DESAIN', ?, ?, NOW())
SQL);
                    $history->execute([$jobId, trim($actor) ?: 'system', $note]);
                }
            }
            if (!$advanced) {
                if ($undo && !$undo->isActive($stageId)) throw new DesignWorkflowException('Paket draft sudah dibatalkan atau tahap Nota berubah.',409);
                return ['already_changed'=>true,'message'=>$undo
                    ? 'Paket WA diproses pada tahap Proses Desain.' : 'Status Nota sudah diproses request lain.'];
            }
            \notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'PROSES_DESAIN']);
            \enqueueJobIntegrationSync($this->pdo, $jobId, true, false);
            \shopNotifyWaGroupForJob($this->pdo, $jobId, 'status', [
                'from_status' => 'DP_MASUK',
                'to_status' => 'PROSES_DESAIN',
                'actor' => trim($actor) ?: 'system',
                'note' => $note,
                'wa_stage_id' => $stageId,
            ]);

            return [
                'message' => $buffered > 0
                    ? 'Kolase referensi dan detail order masuk buffer WA. Status menjadi Proses Desain.'
                    : 'Kolase referensi dan detail order terkirim. Status menjadi Proses Desain.',
                'wa_recipient' => 'Grup Desainer',
                'wa_session' => (string)($mediaResult['session'] ?? ''),
                'preferred_wa_session' => $preferredSession,
                'reference_total' => $referenceTotal,
                'reference_sent' => $sent,
                'reference_buffered' => $buffered,
                'pdf_sent' => false,
                'delivery_mode' => 'group',
                'manual_forward' => false,
            ];
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }

    private function accepted(array $result): bool
    {
        return !empty($result['ok']) || !empty($result['buffered']);
    }
}
