<?php

require_once __DIR__ . '/DesignerDeliveryFallback.php';

/** Caption: antrean Foto QC lama juga harus mengikuti identitas pemilik Nota saat dikirim ulang. */
function waQcProductionOrder(string $endpoint, string $context, array $payload): ?string
{
    if ($endpoint !== '/send-media') return null;
    if (isset($payload['_qc_production_order'])) return (string)$payload['_qc_production_order'];
    return preg_match('/^Foto QC (JO-[0-9]{8}-[0-9]+)$/D', $context, $matches) ? $matches[1] : null;
}

/** Caption: nomor pribadi memakai format telepon internasional, bukan ID grup atau ID perangkat. */
function waSalesContactPhone(string $input): string
{
    if (!preg_match('/^\+?[0-9][0-9 ().-]*$/D', trim($input))) return '';
    $normalized = draftDesignerNormalizePhone($input);
    return preg_match('/^[1-9][0-9]{7,14}$/D', $normalized) ? $normalized : '';
}

/** Caption: pertahankan setiap karakter caption asli dan pisahkan instruksi di bawahnya. */
function waQcHandoffCaption(string $original, string $instruction): string
{
    return $original === '' ? $instruction : $original . "\n\n" . $instruction;
}

/** Caption: foto titipan bisa langsung diteruskan dengan caption yang sama seperti kiriman langsung. */
function waQcProductionPacket(array $payload, array $route): array
{
    if (!$route['manual_forward']) return $payload;
    $payload['number'] = $route['target_number'];
    return $payload;
}

/** Caption: chat instruksi baru boleh dikirim setelah gateway mengembalikan ID foto titipan. */
function waQcProductionInstruction(?array $route, string $order, ?array $reply): ?array
{
    if (empty($route['manual_forward']) || empty($reply['messageId']) || ($reply['success'] ?? true) === false
        || ($reply['status'] ?? '') === 'queued' || !empty($reply['queueId'])) return null;
    return [
        'number' => $route['target_number'],
        'message' => draftDesignerShortInstruction("Teruskan ke grup produksi • {$order}"),
        '_session_candidates' => [$route['session']],
    ];
}

/** Caption: kegagalan chat teks dapat masuk antrean sendiri tanpa mengirim ulang foto titipan. */
function waQcSendProductionInstruction(
    string $botUrl, string $apiKey, ?array $route, ?string $order, ?array $reply, ?string $owner, string $photoToken
): ?string {
    if ($order === null) return null;
    $instruction = waQcProductionInstruction($route, $order, $reply);
    if ($instruction === null) return null;
    try {
        if ($photoToken !== '') {
            $instruction = jobWaStageUndo(getDB(false))?->trackQcProductionInstruction($photoToken, $instruction);
            if ($instruction === null) return 'failed';
        }
        $result = sendWaToGrup($botUrl, $apiKey, '/send-message', $instruction, 'Instruksi titipan QC ' . $order, $owner);
        if (!empty($result['buffered'])) return 'queued';
        return !empty($result['ok']) ? 'sent' : 'failed';
    } catch (Throwable $error) {
        error_log('[qc-handoff-instruction] ' . get_class($error));
        return 'failed';
    }
}

/** Caption: tujuan grup dan sesi pemilik tetap tersimpan untuk menentukan ulang rute pada setiap percobaan. */
function waQcProductionDelivery(
    PDO $pdo, string $botUrl, string $apiKey, string $owner, array $payload, string $order, array $config
): array {
    if ($order === '') throw new RuntimeException('Nomor Nota untuk foto QC belum tersedia.');
    $target = (string)($payload['number'] ?? '');
    if (!preg_match('/^[0-9-]+@g\.us$/D', $target)) {
        throw new RuntimeException('Tujuan grup produksi untuk foto QC belum valid.');
    }
    $route = draftDesignerResolveDelivery($pdo, $botUrl, $apiKey, $owner, $target, $config);
    if ($route['manual_forward'] && waSalesContactPhone($route['target_number']) === '') {
        throw new RuntimeException('Nomor tujuan titipan foto QC belum valid.');
    }
    $packet = waQcProductionPacket($payload, $route);
    unset($packet['_qc_production_order']);
    $token = (string)($packet['_job_wa_token'] ?? '');
    if ($token !== '' && !jobWaStageUndo($pdo)?->selectQcRecipient($token, $packet['number'])) {
        throw new RuntimeException('Tujuan foto QC sedang diproses atau perlu diperiksa.');
    }
    return [$route, $packet];
}
