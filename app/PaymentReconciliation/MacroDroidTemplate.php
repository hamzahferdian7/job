<?php

namespace App\PaymentReconciliation;

use JsonException;

/**
 * Caption perangkat: templat MacroDroid diisi sesaat sebelum diunduh agar token
 * rekening tidak pernah disimpan pada source maupun file statis web.
 */
final class MacroDroidTemplate
{
    private const TOKEN_PLACEHOLDER = '__BRIMO_WEBHOOK_TOKEN__';
    private const WEBHOOK_URL = 'https://job.barokahcncmadura.my.id/japi/webhooks/brimo.php';
    private array $template;

    public function __construct(private readonly string $templatePath)
    {
        if (!is_readable($this->templatePath)) {
            throw new PaymentReconciliationException('Templat MacroDroid tidak dapat dibaca server.', 503);
        }
        $raw = file_get_contents($this->templatePath);
        if ($raw === false || trim($raw) === '') {
            throw new PaymentReconciliationException('Templat MacroDroid kosong.', 503);
        }
        if (preg_match('/brimo_[a-f0-9]{64}/i', $raw) === 1) {
            throw new PaymentReconciliationException('Templat MacroDroid masih memuat token perangkat.', 503);
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PaymentReconciliationException('Format templat MacroDroid rusak.', 503);
        }
        if (!is_array($decoded)) {
            throw new PaymentReconciliationException('Format templat MacroDroid tidak dikenali.', 503);
        }
        $this->assertContract($decoded, $raw);
        $this->template = $decoded;
    }

    /** Caption unduhan: token hanya hidup di respons admin dan langsung melekat pada rekening yang dipilih. */
    public function render(string $token, array $listener): array
    {
        if (preg_match('/^brimo_[a-f0-9]{64}$/i', $token) !== 1) {
            throw new PaymentReconciliationException('Token perangkat untuk MacroDroid tidak valid.', 500);
        }

        $data = $this->template;
        $macro = &$data['macroList'][0];
        $salesName = trim((string)($listener['sales_name'] ?? '')) ?: 'Rekening';
        $ownerName = trim((string)($listener['owner_name'] ?? '')) ?: $salesName;
        $deviceLabel = trim((string)($listener['device_label'] ?? '')) ?: ('HP BRImo ' . $salesName);
        $accountHint = trim((string)($listener['bank_account_last4'] ?? ''));
        $macro['m_name'] = 'BRImo Dashboard - ' . mb_substr($salesName, 0, 60);
        $macro['m_description'] = sprintf(
            'Perangkat %s untuk rekening %s%s.',
            $deviceLabel,
            $ownerName,
            $accountHint !== '' ? ' •••• ' . $accountHint : ''
        );
        $nowMilliseconds = (int)round(microtime(true) * 1000);
        $macro['lastEditedTimestamp'] = $nowMilliseconds;
        $data['timestamp'] = $nowMilliseconds;

        $headerCount = 0;
        foreach ($macro['m_actionList'] as &$action) {
            if (($action['m_classType'] ?? '') === 'HttpRequestAction') {
                foreach ($action['requestConfig']['headerParams'] as &$header) {
                    if (strcasecmp((string)($header['paramName'] ?? ''), 'X-Webhook-Token') === 0) {
                        $header['paramValue'] = $token;
                        $headerCount++;
                    }
                }
                unset($header);
            }
            if (($action['m_classType'] ?? '') === 'NotificationAction') {
                $notificationId = 8100 + ((int)($listener['id'] ?? 0) % 800);
                $action['m_notificationSubject'] = 'Hasil Webhook BRImo - ' . mb_substr($salesName, 0, 40);
                $action['notificationIdString'] = (string)$notificationId;
                $action['notificatonId'] = $notificationId;
            }
        }
        unset($action);
        if ($headerCount !== 1) {
            throw new PaymentReconciliationException('Header token pada templat MacroDroid tidak tunggal.', 503);
        }

        try {
            $content = json_encode(
                $data,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
            ) . "\n";
        } catch (JsonException) {
            throw new PaymentReconciliationException('Setelan MacroDroid gagal dibentuk.', 500);
        }

        $slug = trim((string)preg_replace('/[^A-Za-z0-9]+/', '_', $salesName), '_') ?: 'Rekening';
        return [
            'filename' => 'MacroDroid_BRImo_' . $slug . ($accountHint !== '' ? '_' . $accountHint : '') . '.mdr',
            'content' => $content,
            'listener' => $listener,
        ];
    }

    /** Caption kontrak: file impor wajib tetap mentah, langsung aktif, dan tidak boleh memuat mode uji. */
    private function assertContract(array $data, string $raw): void
    {
        if ((int)($data['exportFormat'] ?? 0) !== 2 || count($data['macroList'] ?? []) !== 1) {
            throw new PaymentReconciliationException('Templat MacroDroid bukan hasil ekspor yang didukung.', 503);
        }
        if (substr_count($raw, self::TOKEN_PLACEHOLDER) !== 1 || str_contains($raw, 'dry_run')) {
            throw new PaymentReconciliationException('Kontrak token atau mode uji pada templat MacroDroid tidak aman.', 503);
        }
        $macro = $data['macroList'][0];
        if (($macro['m_enabled'] ?? false) !== true) {
            throw new PaymentReconciliationException('Macro BRImo pada templat harus aktif.', 503);
        }

        $hasWebhook = false;
        $queryNames = [];
        foreach (($macro['m_actionList'] ?? []) as $action) {
            if (($action['m_classType'] ?? '') !== 'HttpRequestAction') continue;
            $request = $action['requestConfig'] ?? [];
            $hasWebhook = ($request['urlToOpen'] ?? '') === self::WEBHOOK_URL
                && (int)($request['requestType'] ?? -1) === 1;
            foreach (($request['queryParams'] ?? []) as $query) {
                $queryNames[] = (string)($query['paramName'] ?? '');
            }
        }
        sort($queryNames);
        if (!$hasWebhook || $queryNames !== ['event_id', 'raw_text', 'source', 'timestamp']) {
            throw new PaymentReconciliationException('Endpoint atau payload pada templat MacroDroid berubah.', 503);
        }

        $hasBrimoTrigger = false;
        foreach (($macro['m_triggerList'] ?? []) as $trigger) {
            if (($trigger['m_classType'] ?? '') === 'NotificationTrigger'
                && in_array('id.co.bri.brimo', (array)($trigger['m_packageNameList'] ?? []), true)) {
                $hasBrimoTrigger = true;
            }
        }
        if (!$hasBrimoTrigger) {
            throw new PaymentReconciliationException('Pemicu aplikasi BRImo tidak ditemukan pada templat.', 503);
        }
    }
}
