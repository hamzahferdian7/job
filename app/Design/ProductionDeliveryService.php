<?php

namespace App\Design;

use Closure;
use PDO;

/** Caption bootstrap: unit test service tetap memakai root aplikasi tanpa memuat koneksi database global. */
if (!defined('JOB_ROOT')) define('JOB_ROOT', dirname(__DIR__, 2));
require_once dirname(__DIR__, 2) . '/design-image-lib.php';
require_once dirname(__DIR__) . '/WhatsApp/QcProductionDelivery.php';
require_once dirname(__DIR__) . '/WhatsApp/ProductionInstructionFormatter.php';
require_once __DIR__ . '/DesignWorkflowException.php';
require_once __DIR__ . '/DesignWorkflowRepository.php';

/** Caption produksi: pengiriman manual dan persetujuan WA menjalankan paket gambar, detail, SVG, dan status yang sama. */
final class ProductionDeliveryService
{
    private Closure $sender;
    private readonly DesignWorkflowRepository $workflow;

    public function __construct(
        private readonly PDO $pdo,
        private readonly array $config,
        ?callable $sender = null
    ) {
        $this->sender = $sender
            ? Closure::fromCallable($sender)
            : static fn(string $botUrl, string $apiKey, string $endpoint, array $payload, string $context, ?string $session): array =>
                \sendWaToGrup($botUrl, $apiKey, $endpoint, $payload, $context, $session);
        $this->workflow = new DesignWorkflowRepository($pdo);
    }

    /** Caption transaksi operasional: status baru maju setelah semua bagian wajib diterima gateway atau buffer WA. */
    public function deliver(int $submissionId, string $actor, ?string $approvalExternalId = null): array
    {
        if ($submissionId <= 0) throw new DesignWorkflowException('submissionId tidak valid.', 422);
        $group = trim((string)($this->config['grup_produksi'] ?? ''));
        if ($group === '') throw new DesignWorkflowException('ID Grup WA Produksi belum diisi di Pengaturan WhatsApp.', 422);
        $botUrl = rtrim((string)($this->config['wa_bot_url'] ?? 'http://127.0.0.1:3001'), '/');
        $configReader = $GLOBALS['jobCfg'] ?? null;
        $fallbackApiKey = is_callable($configReader) ? (string)$configReader('WA_API_KEY', '') : '';
        $apiKey = (string)($this->config['wa_api_key'] ?? $fallbackApiKey);
        $sendSvg = array_key_exists('send_svg_to_production', $this->config)
            ? filter_var($this->config['send_svg_to_production'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $lookup = $this->pdo->prepare('SELECT job_order_id FROM DesignSubmissions WHERE id=? LIMIT 1');
        $lookup->execute([$submissionId]);
        $jobId = (int)($lookup->fetchColumn() ?: 0);
        if ($jobId <= 0) throw new DesignWorkflowException('Submission tidak ditemukan.', 404);

        $lockName = 'send_production_job_' . $jobId;
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) {
            throw new DesignWorkflowException('Pengiriman produksi sedang diproses. Coba lagi sebentar.', 409);
        }

        try {
            \designImageEnsureColumns($this->pdo);
            $this->workflow->ensureSchema();
            $stmt = $this->pdo->prepare(<<<'SQL'
SELECT ds.*, jo.order_number, jo.customer_name, jo.customer_address,
       jo.material_type, jo.bahan_dari, jo.ukuran_items AS prod_ukuran_items,
       jo.deadline, jo.notes AS order_notes, jo.sales_name, jo.customer_phone,
       jo.catatan_produksi, jo.ukuran_items, jo.id AS job_id, jo.status,
       jo.foto_approved, jo.public_key
FROM DesignSubmissions ds
INNER JOIN JobDetails jo ON jo.id=ds.job_order_id
WHERE ds.id=?
LIMIT 1
SQL);
            $stmt->execute([$submissionId]);
            $submission = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$submission) throw new DesignWorkflowException('Submission tidak ditemukan.', 404);
            if (($submission['status'] ?? '') !== 'REVIEW_DESAIN') {
                if (
                    ($submission['status'] ?? '') === 'SVG_TO_DXF'
                    && !empty($submission['approved_at'])
                ) {
                    return ['already_changed' => true, 'message' => 'Desain ini sudah dikirim ke produksi.'];
                }
                throw new DesignWorkflowException('Nota bukan berstatus Ditinjau Pelanggan.', 409);
            }
            if (trim((string)($submission['svg_path'] ?? '')) === '') {
                throw new DesignWorkflowException('File SVG desain belum tersedia.', 422);
            }
            $this->assertSvgNotSuperseded($submission);

            $salesName = trim((string)($submission['sales_name'] ?? ''));
            $preferredSession = \findWaSessionForSales($this->pdo, $salesName);
            if (!$preferredSession) {
                throw new DesignWorkflowException('Sesi WA sales/admin pemilik Nota belum terhubung.', 503);
            }

            $storage = $this->prepareSvgStorage($submission, $salesName);
            $text = $this->buildInstruction($submission, $storage['display_path']);
            $jpgUrl = \designImageUrl($submission, 'http://127.0.0.1:3003');
            $undo = \jobWaStageUndo($this->pdo);
            $stageId = $undo?->open($jobId,'SVG_TO_DXF',$submissionId);
            if ($jpgUrl) {
                $instruction = [
                    'number' => $group,
                    'mediaUrl' => $jpgUrl,
                    'caption' => $text,
                    '_strict_session' => true,
                ];
                if ($undo) $instruction = $undo->track($stageId,'produksi_instruksi',$instruction);
                $mainResult = ($this->sender)(
                    $botUrl,
                    $apiKey,
                    '/send-media',
                    $instruction,
                    'Instruksi produksi bergambar ' . (string)$submission['order_number'],
                    $preferredSession
                );
            } else {
                $instruction = [
                    'number' => $group,
                    'message' => $text,
                    '_strict_session' => true,
                ];
                if ($undo) $instruction = $undo->track($stageId,'produksi_instruksi',$instruction);
                $mainResult = ($this->sender)(
                    $botUrl,
                    $apiKey,
                    '/send-message',
                    $instruction,
                    'Instruksi produksi tanpa gambar ' . (string)$submission['order_number'],
                    $preferredSession
                );
            }
            if (!$this->accepted($mainResult)) {
                throw new DesignWorkflowException(
                    'Gagal mengirim detail ke grup produksi: ' . ($mainResult['error'] ?? 'sesi pemilik tidak siap'),
                    502
                );
            }

            $svgAccepted = false;
            if ($sendSvg) {
                $session = trim((string)($mainResult['session'] ?? '')) ?: $preferredSession;
                $svg = [
                    'number' => $group,
                    'mediaUrl' => 'http://127.0.0.1:3003' . (string)$submission['svg_path'],
                    'caption' => (string)$submission['order_number'],
                    'filename' => $storage['filename'],
                    'sendAsDocument' => true,
                    '_strict_session' => true,
                ];
                if ($undo) $svg = $undo->track($stageId,'produksi_svg',$svg);
                $svgResult = ($this->sender)(
                    $botUrl,
                    $apiKey,
                    '/send-media',
                    $svg,
                    'SVG produksi ' . (string)$submission['order_number'],
                    $session
                );
                if (!$this->accepted($svgResult)) {
                    throw new DesignWorkflowException(
                        'Detail produksi diterima, tetapi file SVG gagal dikirim atau dibuffer.',
                        502
                    );
                }
                $svgAccepted = true;
            }

            $approvedPath = \designImageSourcePath($submission);
            $historyNote = $approvalExternalId
                ? 'Pelanggan menyetujui via WhatsApp; desain dikirim ke grup produksi'
                : 'Dikirim ke grup produksi';
            if ($undo) {
                $advanced = $undo->enter($stageId,trim($actor) ?: 'system',$historyNote,
                    function () use ($jobId,$submissionId,$approvedPath,$approvalExternalId): void {
                        // Caption: kolom sudah dimigrasikan sebelum transaksi agar approval ikut atomik.
                        $this->pdo->prepare('UPDATE JobDetails SET approved_submission_id=?,foto_approved=COALESCE(?,foto_approved) WHERE id=?')
                            ->execute([$submissionId,\designImageNormalizePublicPath($approvedPath),$jobId]);
                        $this->workflow->markApproved($submissionId,$approvalExternalId);
                    });
            } else {
                $update = $this->pdo->prepare(
                    "UPDATE JobDetails SET status='SVG_TO_DXF', updatedAt=NOW() WHERE id=? AND status='REVIEW_DESAIN'"
                );
                $update->execute([$jobId]);
                $advanced = $update->rowCount() === 1;
                if ($advanced) {
                    \designImageMarkApprovedSubmission($this->pdo, $jobId, $submissionId, $approvedPath);
                    $this->workflow->markApproved($submissionId, $approvalExternalId);
                    $history = $this->pdo->prepare(<<<'SQL'
INSERT INTO JobOrderHistories
    (job_order_id, from_status, to_status, changed_by, note, createdAt)
VALUES (?, 'REVIEW_DESAIN', 'SVG_TO_DXF', ?, ?, NOW())
SQL);
                    $history->execute([$jobId, trim($actor) ?: 'system', $historyNote]);
                }
            }
            if (!$advanced) throw new DesignWorkflowException('Status Nota berubah saat pengiriman produksi berlangsung.', 409);
            \notifySSE('job_changed', ['action' => 'status', 'id' => $jobId, 'status' => 'SVG_TO_DXF']);
            \enqueueJobIntegrationSync($this->pdo, $jobId, true, false);
            \shopNotifyWaGroupForJob($this->pdo, $jobId, 'status', [
                'from_status' => 'REVIEW_DESAIN',
                'to_status' => 'SVG_TO_DXF',
                'actor' => trim($actor) ?: 'system',
                'note' => $historyNote,
                'wa_stage_id' => $stageId,
            ]);

            // Hanya persetujuan dari pelanggan yang memicu balasan setelah status Nota tersimpan.
            $approvalReply = $approvalExternalId
                ? $this->sendApprovalReply($botUrl, $apiKey, $preferredSession, $submission, $undo, $stageId)
                : null;

            return [
                'message' => 'Desain dikirim ke grup produksi. Status menjadi Convert SVG ke DXF.',
                'job_id' => $jobId,
                'submission_id' => $submissionId,
                'jpg_sent' => (bool)$jpgUrl,
                'svg_sent' => $svgAccepted,
                'svg_skipped' => !$sendSvg,
                'svg_stored' => $storage['stored'],
                'svg_recorded' => $storage['recorded'],
                'wa_session' => (string)($mainResult['session'] ?? ''),
                'preferred_wa_session' => $preferredSession,
                'buffered' => (bool)($mainResult['buffered'] ?? false),
                'approval_reply' => $approvalReply,
            ];
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }

    /** Kegagalan balasan dicatat terpisah karena Nota dan paket produksi sudah berhasil diproses. */
    private function sendApprovalReply(
        string $botUrl,
        string $apiKey,
        string $owner,
        array $submission,
        ?\App\WhatsApp\JobStageUndo $undo,
        ?int $stageId
    ): string {
        try {
            $customer = \waSalesContactPhone((string)$submission['customer_phone']);
            if ($customer === '') throw new DesignWorkflowException('Nomor pelanggan belum valid.');

            try {
                $route = \draftDesignerResolveDelivery($this->pdo, $botUrl, $apiKey, $owner, $customer, $this->config);
            } catch (\RuntimeException) {
                // Jika titipan tidak tersedia, antrekan balasan untuk sesi pemilik saja.
                $route = ['session' => $owner, 'target_number' => $customer, 'manual_forward' => false];
            }
            $recipient = \waSalesContactPhone($route['target_number']);
            $order = (string)$submission['order_number'];
            $handoff = '';
            if ($route['manual_forward']) {
                if ($recipient === '' || $recipient === $customer) {
                    throw new DesignWorkflowException('Nomor tujuan titipan balasan belum valid.');
                }
                $instruction = $route['mode'] === 'main_handoff'
                    ? "Titipkan ke {$submission['sales_name']} • {$order}"
                    : "Teruskan ke pelanggan • {$order}";
                $handoff = \draftDesignerShortInstruction($instruction) . "\nPelanggan: {$customer}\n\n";
            }

            $message = $handoff . 'Baik, kami masukkan ke Antrian cutting';
            $payload = [
                'number' => $recipient,
                'message' => $message,
                '_strict_session' => true,
            ];
            if ($undo && $stageId !== null) {
                // Undo membatalkan balasan yang masih mengantre. Penarikan balasan saja tidak menurunkan status.
                $payload = $undo->track($stageId, 'balasan_persetujuan', $payload, false);
            }
            $result = ($this->sender)(
                $botUrl, $apiKey, '/send-message', $payload, "Balasan persetujuan desain {$order}", $route['session']
            );
            if (!$this->accepted($result)) throw new DesignWorkflowException('Gateway dan antrean WA menolak balasan.');

            $this->sendApprovalTracking($botUrl, $apiKey, $route['session'], $recipient, $handoff, $submission, $result, $undo, $stageId);
            return !empty($result['buffered']) ? 'queued' : 'sent';
        } catch (\Throwable $error) {
            error_log('[design-approval-reply] ' . $error->getMessage());
            return 'failed';
        }
    }

    /** Pesan tracking mengikuti rute balasan cutting dan menunggu jika balasan masih mengantre. */
    private function sendApprovalTracking(
        string $botUrl,
        string $apiKey,
        string $session,
        string $recipient,
        string $handoff,
        array $submission,
        array $replyResult,
        ?\App\WhatsApp\JobStageUndo $undo,
        ?int $stageId
    ): void {
        try {
            $key = trim((string)($submission['public_key'] ?? ''));
            if ($key === '') throw new DesignWorkflowException('Tautan tracking Nota belum tersedia.');
            $base = rtrim(trim((string)($this->config['base_url'] ?? '')), '/') ?: 'https://job.barokahcncmadura.my.id';
            $url = $base . '/tracking.php?key=' . rawurlencode($key);
            $payload = [
                'number' => $recipient,
                'message' => $handoff . 'Pantau Progres Pesanan anda di link ini ' . $url,
                '_strict_session' => true,
            ];
            if (!empty($replyResult['buffered'])) {
                $pendingId = (int)($replyResult['pending_id'] ?? 0);
                if ($pendingId <= 0) throw new DesignWorkflowException('Antrean balasan cutting belum terverifikasi.');
                $payload['_after_wa_pending_id'] = $pendingId;
            }
            if ($undo && $stageId !== null) {
                $payload = $undo->track($stageId, 'tracking_persetujuan', $payload, false);
            }
            $order = (string)$submission['order_number'];
            $result = ($this->sender)(
                $botUrl, $apiKey, '/send-message', $payload, "Tracking persetujuan desain {$order}", $session
            );
            if (!$this->accepted($result)) throw new DesignWorkflowException('Gateway dan antrean WA menolak pesan tracking.');
        } catch (\Throwable $error) {
            error_log('[design-approval-tracking] ' . $error->getMessage());
        }
    }

    private function assertSvgNotSuperseded(array $submission): void
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
SELECT id, revision_num
FROM DesignSubmissions
WHERE job_order_id=? AND svg_path=?
  AND (notes IS NULL OR notes NOT LIKE 'REVISI:%')
ORDER BY submitted_at DESC, id DESC
LIMIT 1
SQL);
        $stmt->execute([(int)$submission['job_id'], (string)$submission['svg_path']]);
        $latest = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($latest && (int)$latest['id'] !== (int)$submission['id']) {
            $label = (int)$submission['revision_num'] === 1
                ? 'Desain awal'
                : 'Revisi ke-' . max(1, (int)$submission['revision_num'] - 1);
            throw new DesignWorkflowException(
                $label . ' memakai SVG yang juga dipakai desain lebih baru. Pilih desain terbaru.',
                409
            );
        }
    }

    /** @return array{filename:string,display_path:string,stored:bool,recorded:bool} */
    private function prepareSvgStorage(array $submission, string $salesName): array
    {
        $filename = ((string)$submission['order_number'] ?: 'desain') . '.svg';
        $local = dirname(__DIR__, 2) . (string)$submission['svg_path'];
        if (!is_file($local)) throw new DesignWorkflowException('File SVG desain tidak ditemukan di server.', 422);

        $destination = '';
        $stored = false;
        try {
            $folderStmt = $this->pdo->prepare('SELECT folder_path FROM FiberFolders WHERE job_id=? LIMIT 1');
            $folderStmt->execute([(int)$submission['job_id']]);
            $folder = (string)($folderStmt->fetchColumn() ?: '');
            if ($folder === '' || !is_dir($folder)) {
                $folder = (string)\createFiberFolder(
                    $this->pdo,
                    (int)$submission['job_id'],
                    $salesName ?: 'produksi',
                    (string)($submission['customer_name'] ?? ''),
                    (string)($submission['customer_address'] ?? ''),
                    (string)($submission['customer_phone'] ?? '')
                );
            }
            if ($folder !== '' && is_dir($folder)) {
                $destination = rtrim($folder, '/') . '/' . $filename;
                if (@copy($local, $destination)) {
                    @chmod($destination, 0664);
                    $stored = true;
                }
            }
        } catch (\Throwable $error) {
            error_log('[production-svg-storage] ' . $error->getMessage());
        }

        $recorded = false;
        try {
            $svgStmt = $this->pdo->prepare('SELECT file_svg FROM JobDetails WHERE id=? LIMIT 1');
            $svgStmt->execute([(int)$submission['job_id']]);
            $existing = $svgStmt->fetchColumn();
            $items = json_decode((string)($existing ?: '[]'), true);
            if (!is_array($items)) {
                $items = $existing ? [['path' => (string)$existing, 'rev' => 0, 'at' => date('Y-m-d H:i:s')]] : [];
            }
            $paths = array_map(static fn($item): string => is_array($item)
                ? (string)($item['path'] ?? '')
                : (string)$item, $items);
            if (!in_array((string)$submission['svg_path'], $paths, true)) {
                $items[] = [
                    'path' => (string)$submission['svg_path'],
                    'rev' => (int)($submission['revision_num'] ?? 0),
                    'submission_id' => (int)$submission['id'],
                    'at' => date('Y-m-d H:i:s'),
                ];
                $this->pdo->prepare('UPDATE JobDetails SET file_svg=?, updatedAt=NOW() WHERE id=?')
                    ->execute([json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)$submission['job_id']]);
            }
            $recorded = true;
        } catch (\Throwable $error) {
            error_log('[production-svg-record] ' . $error->getMessage());
        }

        return [
            'filename' => $filename,
            'display_path' => $this->fiberDisplayPath($destination ?: $local),
            'stored' => $stored,
            'recorded' => $recorded,
        ];
    }

    private function buildInstruction(array $submission, string $svgDisplayPath): string
    {
        $sizeData = json_decode((string)($submission['ukuran_items'] ?? '{}'), true) ?: [];
        $items = is_array($sizeData['items'] ?? null) ? $sizeData['items'] : [];
        $firstItem = $items[0] ?? [];
        $thickness = isset($firstItem['tebal']) && (float)$firstItem['tebal'] > 0
            ? $this->formatNumber($firstItem['tebal']) . 'mm'
            : '';
        $material = trim((string)($submission['material_type'] ?? '-') . ($thickness ? ' ' . $thickness : ''));

        $warnings = [];
        foreach ($items as $index => $item) {
            $number = $index + 1;
            if ((float)($item['panjang'] ?? 0) > 240) {
                $warnings[] = 'Item ' . $number . ': Panjang ' . $this->formatNumber($item['panjang']) . 'cm melebihi 240cm';
            }
            if ((float)($item['lebar'] ?? 0) > 240) {
                $warnings[] = 'Item ' . $number . ': Lebar ' . $this->formatNumber($item['lebar']) . 'cm melebihi 240cm';
            }
        }
        $warningText = $warnings
            ? "\n" . implode("\n", $warnings) . "\n_Perlu pemotongan atau penyambungan material!_"
            : '';

        $headers = ['No', 'P', 'T', 'Tbl', 'Qty'];
        $rows = [];
        foreach ($items as $index => $item) {
            $rows[] = [
                (string)($index + 1),
                $this->formatNumber($item['panjang'] ?? 0),
                $this->formatNumber($item['lebar'] ?? 0),
                $this->formatNumber($item['tebal'] ?? 0),
                (string)($item['qty'] ?? 1) . 'x',
            ];
        }
        $widths = [];
        foreach ($headers as $column => $header) {
            $widths[$column] = strlen($header);
            foreach ($rows as $row) $widths[$column] = max($widths[$column], strlen($row[$column]));
        }
        $makeRow = static function (array $cells) use ($headers, $widths): string {
            $line = '|';
            foreach ($headers as $column => $_header) $line .= str_pad($cells[$column], $widths[$column]) . '|';
            return $line;
        };
        $table = ['```', $makeRow($headers), str_repeat('-', array_sum($widths) + count($headers) + 1)];
        foreach ($rows as $row) $table[] = $makeRow($row);
        $table[] = '```';

        $bahanMap = ['perusahaan' => 'Dari Perusahaan', 'pelanggan' => 'Dari Pelanggan', 'campuran' => 'Campuran'];
        $location = \productionInstructionLocationLine($svgDisplayPath);
        $template = \productionInstructionSanitizeTemplate(\getRawMsgTemplate('instruksi_produksi'));
        $text = \productionInstructionRender($template, [
            'nomor_order' => (string)$submission['order_number'],
            'nama_pelanggan' => (string)$submission['customer_name'],
            'alamat' => trim((string)($submission['customer_address'] ?? '')) ?: '-',
            'material' => $material,
            'status_bahan' => $bahanMap[$submission['bahan_dari'] ?? ''] ?? 'Dari Perusahaan',
            'deadline' => $this->formatDate($submission['deadline'] ?? null),
            'detail_ukuran' => implode("\n", $table),
            'peringatan' => $warningText,
            'catatan' => \productionInstructionBuildNotes($submission),
            'nama_sales' => trim((string)($submission['sales_name'] ?? '')) ?: '-',
            'svg_info' => $location,
        ]);
        $text = preg_replace('/\R?_Sales:\s*[^_\r\n]*_\s*/iu', "\n", $text) ?? $text;
        $text = preg_replace('/\R?Sales:\s*[^\r\n]*\s*/iu', "\n", $text) ?? $text;
        $text = trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
        return \productionInstructionEnsureLocation($text, $location);
    }

    private function fiberDisplayPath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '') return '-';
        $fiberPrefix = rtrim(str_replace('\\', '/', FIBER_BASE), '/');
        if ($path === $fiberPrefix || str_starts_with($path, $fiberPrefix . '/')) {
            return 'FiberData:' . substr($path, strlen($fiberPrefix));
        }
        $position = strpos($path, '/fiber/');
        return $position === false ? $path : 'FiberData:/' . substr($path, $position + 7);
    }

    private function formatDate(?string $date): string
    {
        if (!$date) return '-';
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agt', 'Sep', 'Okt', 'Nov', 'Des'];
        $time = strtotime($date);
        if ($time === false) return '-';
        return date('d', $time) . ' ' . $months[(int)date('n', $time) - 1] . ' ' . date('Y', $time);
    }

    private function formatNumber($number): string
    {
        return rtrim(rtrim(number_format((float)$number, 2, '.', ''), '0'), '.');
    }

    private function accepted(array $result): bool
    {
        return !empty($result['ok']) || !empty($result['buffered']);
    }
}
