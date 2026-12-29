<?php

require_once __DIR__ . '/DraftDesignFormatter.php';

/**
 * Caption: nomor kontak handoff dinormalisasi ke format internasional Indonesia
 * agar WA bot menerima nomor sales maupun WA Utama secara konsisten.
 */
function draftDesignerNormalizePhone(?string $phone): string
{
    $digits = preg_replace('/[^0-9]/', '', (string)$phone);
    if ($digits === '') return '';
    if (str_starts_with($digits, '0')) return '62' . substr($digits, 1);
    if (str_starts_with($digits, '8')) return '62' . $digits;
    return $digits;
}

/**
 * Caption: tujuan akhir boleh berupa nomor pribadi atau ID grup; suffix grup
 * dipertahankan, sedangkan nomor pribadi memakai normalisasi telepon biasa.
 */
function draftDesignerNormalizeTarget(?string $target): string
{
    $target = trim((string)$target);
    if (str_contains($target, '@')) return preg_replace('/\s+/', '', $target);
    return draftDesignerNormalizePhone($target);
}

/**
 * Caption: planner murni menetapkan rantai identitas pengirim tanpa melakukan
 * request jaringan, sehingga urutannya dapat dikunci oleh tes kontrak.
 */
function draftDesignerFallbackPlan(
    string $ownerSession,
    string $designerNumber,
    string $salesPhone,
    string $mainPhone,
    array $readySessions
): array {
    $readySessions = array_values(array_unique(array_filter(array_map('strval', $readySessions))));
    if ($ownerSession !== '' && in_array($ownerSession, $readySessions, true)) {
        return [
            'mode' => 'direct',
            'session' => $ownerSession,
            'target_number' => $designerNumber,
            'manual_forward' => false,
        ];
    }

    if ($ownerSession !== 'main' && in_array('main', $readySessions, true)) {
        if ($salesPhone === '' || $salesPhone === $mainPhone) {
            throw new RuntimeException('WA sales offline dan nomor WA sales belum terdaftar.');
        }
        return [
            'mode' => 'sales_handoff',
            'session' => 'main',
            'target_number' => $salesPhone,
            'manual_forward' => true,
        ];
    }

    $activeSession = null;
    foreach ($readySessions as $sessionId) {
        if ($sessionId !== '' && $sessionId !== $ownerSession && $sessionId !== 'main') {
            $activeSession = $sessionId;
            break;
        }
    }
    if ($activeSession === null) {
        throw new RuntimeException('WA sales dan WA Utama offline; tidak ada sesi WA lain yang aktif.');
    }
    if ($mainPhone === '') {
        throw new RuntimeException('Nomor WA Utama belum tersedia untuk menerima handoff.');
    }

    return [
        'mode' => 'main_handoff',
        'session' => $activeSession,
        'target_number' => $mainPhone,
        'manual_forward' => true,
    ];
}

/**
 * Caption: status sesi dibaca langsung dari WA bot sekaligus mengambil nomor
 * akun, yang tetap dibutuhkan sebagai tujuan saat sesi Utama sedang offline.
 */
function draftDesignerSessionStatus(string $botUrl, string $apiKey, string $sessionId): array
{
    $ch = curl_init(rtrim($botUrl, '/') . '/sessions/' . urlencode($sessionId) . '/status?api_key=' . urlencode($apiKey));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    $body = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    $data = is_string($body) ? json_decode($body, true) : null;

    return [
        'ready' => $httpCode >= 200 && $httpCode < 300 && (bool)($data['isReady'] ?? false),
        'phone' => draftDesignerNormalizePhone((string)($data['phone'] ?? '')),
        'error' => $error !== '' ? $error : null,
    ];
}

/**
 * Caption: nomor pribadi sales dicari dari baris sesi yang sama agar WA Utama
 * tidak mengirim instruksi manual kepada sales yang keliru.
 */
function draftDesignerSalesPhone(PDO $pdo, string $ownerSession): string
{
    if ($ownerSession === '' || $ownerSession === 'main') return '';
    $stmt = $pdo->prepare("SELECT phone FROM WASales WHERE session_id=? LIMIT 1");
    $stmt->execute([$ownerSession]);
    return draftDesignerNormalizePhone((string)($stmt->fetchColumn() ?: ''));
}

/**
 * Caption: nomor WA Utama terakhir yang valid disimpan di database agar handoff
 * tetap mempunyai tujuan sesudah bot restart ketika sesi main masih offline.
 */
function draftDesignerRememberMainPhone(PDO $pdo, string $phone): void
{
    $phone = draftDesignerNormalizePhone($phone);
    if ($phone === '') return;
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO Settings (`key`, value, createdAt, updatedAt)
             VALUES ('wa_main_phone_cached', ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE value=VALUES(value), updatedAt=NOW()"
        );
        $stmt->execute([$phone]);
    } catch (Throwable $error) {
        // Cache membantu fallback, tetapi gangguan tabel Settings tidak boleh
        // mengubah hasil pemeriksaan sesi yang masih menyediakan nomor langsung.
    }
}

/** Caption: cache nomor utama dibaca fail-soft dan tidak pernah menjadi nomor tujuan akhir Joko. */
function draftDesignerCachedMainPhone(PDO $pdo): string
{
    try {
        $stmt = $pdo->query("SELECT value FROM Settings WHERE `key`='wa_main_phone_cached' LIMIT 1");
        return draftDesignerNormalizePhone((string)($stmt->fetchColumn() ?: ''));
    } catch (Throwable $error) {
        return '';
    }
}

/**
 * Caption: resolver runtime memeriksa sales dahulu, WA Utama kedua, kemudian
 * satu sesi aktif lain; urutan ini adalah kontrak fallback Desainer BCM.
 */
function draftDesignerResolveDelivery(
    PDO $pdo,
    string $botUrl,
    string $apiKey,
    string $ownerSession,
    string $designerNumber,
    array $waConfig = []
): array {
    if ($ownerSession === '') {
        throw new RuntimeException('Sesi WA sales/admin pemilik nota belum terdaftar.');
    }

    $statuses = [];
    $statuses[$ownerSession] = draftDesignerSessionStatus($botUrl, $apiKey, $ownerSession);
    if ($ownerSession !== 'main') {
        $statuses['main'] = draftDesignerSessionStatus($botUrl, $apiKey, 'main');
    }

    $ownerReady = (bool)($statuses[$ownerSession]['ready'] ?? false);
    $mainReady = $ownerSession === 'main'
        ? $ownerReady
        : (bool)($statuses['main']['ready'] ?? false);

    if (!$ownerReady && !$mainReady) {
        foreach (getWaSessionOrder($ownerSession) as $sessionId) {
            if ($sessionId === '' || $sessionId === $ownerSession || $sessionId === 'main') continue;
            $statuses[$sessionId] = draftDesignerSessionStatus($botUrl, $apiKey, $sessionId);
            if ($statuses[$sessionId]['ready']) break;
        }
    }

    $readySessions = [];
    foreach ($statuses as $sessionId => $status) {
        if (!empty($status['ready'])) $readySessions[] = $sessionId;
    }
    $configuredMainPhone = draftDesignerNormalizePhone((string)($waConfig['wa_main_phone'] ?? ''));
    $mainStatusPhone = $ownerSession === 'main'
        ? (string)($statuses[$ownerSession]['phone'] ?? '')
        : (string)($statuses['main']['phone'] ?? '');
    if ($mainStatusPhone !== '') draftDesignerRememberMainPhone($pdo, $mainStatusPhone);
    $cachedMainPhone = draftDesignerCachedMainPhone($pdo);
    $resolvedMainPhone = $mainStatusPhone !== ''
        ? $mainStatusPhone
        : ($configuredMainPhone !== '' ? $configuredMainPhone : $cachedMainPhone);

    return draftDesignerFallbackPlan(
        $ownerSession,
        draftDesignerNormalizeTarget($designerNumber),
        draftDesignerSalesPhone($pdo, $ownerSession),
        $resolvedMainPhone,
        $readySessions
    );
}

/**
 * Caption: satu baris instruksi dibatasi 72 karakter agar handoff tidak
 * memenuhi layar, termasuk bila nama sales atau nomor order sangat panjang.
 */
function draftDesignerShortInstruction(string $text): string
{
    $text = trim((string)preg_replace('/\s+/', ' ', $text));
    if (function_exists('mb_strimwidth')) {
        return mb_strimwidth($text, 0, 72, '…', 'UTF-8');
    }
    return strlen($text) <= 72 ? $text : substr($text, 0, 69) . '...';
}

/**
 * Caption: baris pertama handoff sengaja singkat; isi draft asli tetap utuh di
 * bawahnya agar penerima cukup meneruskan pesan dan tidak mengetik ulang order.
 */
function draftDesignerMessageForRoute(string $message, array $route, string $orderNumber, string $salesName): string
{
    if (($route['mode'] ?? 'direct') === 'direct') return $message;
    $instruction = ($route['mode'] ?? '') === 'main_handoff'
        ? "Teruskan ke Joko • {$orderNumber} • {$salesName}"
        : "Teruskan ke Joko • {$orderNumber}";
    return draftDesignerShortInstruction($instruction) . "\n\n" . $message;
}

/**
 * Caption: caption media handoff dibatasi pada tujuan dan nomor order supaya
 * chat sales/WA Utama tetap mudah dipindai saat beberapa job masuk bersamaan.
 */
function draftDesignerReferenceCaptionForRoute(array $route, int $index, string $orderNumber): string
{
    if (($route['mode'] ?? 'direct') === 'direct') {
        return draftDesignReferenceCaption($index, $orderNumber);
    }
    return draftDesignerShortInstruction("Ke Joko • {$orderNumber} • Ref {$index}");
}
