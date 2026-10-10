<?php
/**
 * POST /wa-payment-check.php
 * Webhook dari WA bot: gambar masuk di session sales → cek apakah bukti TF
 * Hanya dipanggil dari localhost (127.0.0.1) oleh WA bot.
 *
 * Alur:
 *  1. Terima payload: { sessionId, direction, from (phone), type, media:{data,mimetype} }
 *  2. Cari job SIAP_JEMPUT milik customer dengan nomor HP pengirim
 *  3. Cari SalesQuotation dengan nomor HP pengirim
 *  4. OCR gambar via OpenRouter → ekstrak nominal
 *  5. Jika nominal ≈ sisa pembayaran job → tandai lunas + notif WA
 *  6. Jika ada SQ match → kirim notifikasi bukti TF ke WA utama
 */

// Hanya izinkan dari localhost
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'])) {
    http_response_code(403); exit;
}

require_once __DIR__ . '/db.php';

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!$data) exit;

// Validasi payload
if (($data['direction'] ?? '') !== 'in')   exit;
if (($data['type']      ?? '') !== 'image') exit;
$sessionId = trim($data['sessionId'] ?? '');
$fromPhone = trim($data['from']      ?? '');
$mediaData = $data['media']          ?? null;
if (!$sessionId || !$fromPhone || empty($mediaData['data'])) exit;

// Normalisasi nomor pengirim: ambil 9 digit terakhir untuk matching fleksibel
$phoneDigits = preg_replace('/\D/', '', $fromPhone);
$phoneSuffix = substr($phoneDigits, -9); // contoh: 812345678
if (strlen($phoneSuffix) < 8) exit;

$pdo = getDB();

function saveWaPaymentProof(string $imgBase64, string $mimetype, string $prefix, string $phoneSuffix): ?string {
    $buktiDir = __DIR__ . '/designs/bukti-tf';
    if (!is_dir($buktiDir)) @mkdir($buktiDir, 0777, true);
    $ext = str_contains(strtolower($mimetype), 'png') ? 'png' : 'jpg';
    $safePrefix = preg_replace('/[^A-Za-z0-9\-]/', '-', $prefix) ?: 'payment';
    $fname = strtolower($safePrefix) . '-tf-' . date('Ymd-His') . '-' . substr($phoneSuffix, -4) . '.' . $ext;
    $path = $buktiDir . '/' . $fname;
    $raw = preg_replace('/^data:image\/\w+;base64,/', '', $imgBase64);
    if (@file_put_contents($path, base64_decode($raw)) === false) return null;
    @chmod($path, 0644);
    return '/designs/bukti-tf/' . $fname;
}

// ── Match phone → job yang sudah siap/diantar tetapi belum lunas ───────────
$stmt = $pdo->prepare(
    "SELECT id, customer_name, order_number, sales_name, total_price, diskon, dp_amount
     FROM JobDetails
     WHERE status IN ('SIAP_JEMPUT','DALAM_PENGANTARAN','SELESAI')
       AND (is_paid IS NULL OR is_paid = 0)
       AND REGEXP_REPLACE(customer_phone, '[^0-9]', '') LIKE ?
     LIMIT 5"
);
$stmt->execute(['%' . $phoneSuffix]);
$jobs = $stmt->fetchAll();

// ── Match phone → SalesQuotations (PENAWARAN atau DEAL) ────────────────────
$sqStmt = $pdo->prepare(
    "SELECT id, quote_number, customer_name, customer_phone, total_price, sales_name, status
     FROM SalesQuotations
     WHERE status IN ('PENAWARAN','DEAL')
       AND REGEXP_REPLACE(customer_phone, '[^0-9]', '') LIKE ?
     ORDER BY createdAt DESC LIMIT 5"
);
$sqStmt->execute(['%' . $phoneSuffix]);
$sqs = $sqStmt->fetchAll();

// Jika tidak ada match di job maupun SQ → skip OCR, hemat biaya
if (!$jobs && !$sqs) exit;

// ── OCR: kirim gambar ke OpenRouter GPT-4o-mini ─────────────────────────────
$imgBase64 = $mediaData['data'];
$mimetype  = $mediaData['mimetype'] ?? 'image/jpeg';

$waConfig = file_exists(SETTINGS_FILE) ? (json_decode(file_get_contents(SETTINGS_FILE), true) ?: []) : [];
/**
 * Caption: kunci OCR hanya dibaca dari environment/config lokal server agar
 * secret integrasi tidak pernah menjadi bagian dari source atau backup GitHub.
 */
$orKey = trim((string)(getenv('OPENROUTER_API_KEY') ?: ($waConfig['openrouter_key'] ?? '')));
if ($orKey === '') {
    error_log('OCR pembayaran dilewati: OPENROUTER_API_KEY belum dikonfigurasi.');
    exit;
}

$ocrPrompt = 'Ini gambar bukti transfer bank. Ekstrak HANYA nominal/jumlah uang yang ditransfer. '
           . 'Jawab HANYA dengan angka bulat tanpa titik, koma, atau simbol mata uang. '
           . 'Contoh: 250000. Jika bukan bukti transfer atau tidak ada nominal, jawab 0.';

$ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode([
        'model'    => 'openai/gpt-4o-mini',
        'messages' => [[
            'role'    => 'user',
            'content' => [
                ['type' => 'text',      'text'      => $ocrPrompt],
                ['type' => 'image_url', 'image_url' => ['url' => "data:{$mimetype};base64,{$imgBase64}"]],
            ],
        ]],
        'max_tokens' => 20,
    ]),
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $orKey],
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_CONNECTTIMEOUT => 10,
]);
$ocrResp = curl_exec($ch);
curl_close($ch);

$ocrData = $ocrResp ? json_decode($ocrResp, true) : null;
$ocrText = trim($ocrData['choices'][0]['message']['content'] ?? '');
$nominal = (int) preg_replace('/\D/', '', $ocrText);

if ($nominal <= 0) exit; // Bukan bukti TF atau nominal tidak terbaca

// ── WA config ───────────────────────────────────────────────────────────────
$WA_BOT_URL  = rtrim($waConfig['wa_bot_url']    ?? 'http://127.0.0.1:3001', '/');
$WA_API_KEY  = $waConfig['wa_api_key']           ?? '';
$WA_GRP_PROD = $waConfig['grup_produksi']        ?? '';

// ══════════════════════════════════════════════════════════════════════════════
// BAGIAN 1: Proses job siap/diantar → tandai lunas
// ══════════════════════════════════════════════════════════════════════════════
if ($jobs) {
    // Baca setting toleransi dari DB
    $tolPctRow = $pdo->query("SELECT value FROM Settings WHERE `key`='payment_tolerance_pct' LIMIT 1")->fetchColumn();
    $tolMaxRow = $pdo->query("SELECT value FROM Settings WHERE `key`='payment_tolerance_max' LIMIT 1")->fetchColumn();
    if ($tolMaxRow === false) $tolMaxRow = $pdo->query("SELECT value FROM Settings WHERE `key`='payment_tolerance_min' LIMIT 1")->fetchColumn();
    $tolPct = $tolPctRow !== false ? (float)$tolPctRow / 100 : 0.10;
    $tolMax = $tolMaxRow !== false ? (float)$tolMaxRow : 50000;

    foreach ($jobs as $job) {
        $sisa = (float)$job['total_price']
              - (float)($job['diskon']    ?? 0)
              - (float)($job['dp_amount'] ?? 0);
        if ($sisa <= 0) continue; // sudah lunas

        // Lebih bayar → selalu cocok. Kurang bayar → cek toleransi (% dengan cap maks Rp)
        if ($nominal < $sisa) {
            $toleransi = min($sisa * $tolPct, $tolMax);
            if (($sisa - $nominal) > $toleransi) continue; // kurang bayar di luar toleransi
        }

	        // ── COCOK — insert Payments + alokasikan lebih bayar jika ada ───
	        try {
	            $proofUrl = saveWaPaymentProof($imgBase64, $mimetype, $job['order_number'], $phoneSuffix);
	            $allocation = recordPaymentWithAllocation(
	                $pdo,
	                (int)$job['id'],
	                (float)$nominal,
	                'transfer',
	                $proofUrl,
	                'Auto TF dari WA ' . ($sessionId ?: '-'),
	                'Pelunasan auto-detect',
	                true,
	                true
	            );
	            foreach ($allocation['affected_job_ids'] ?: [(int)$job['id']] as $affectedJobId) {
	                notifySSE('job_changed', ['action' => 'payment', 'id' => (int)$affectedJobId]);
	                enqueueJobIntegrationSync($pdo, (int)$affectedJobId, true, false);
	                $affectedAmount = (int)$affectedJobId === (int)$job['id'] ? (float)($allocation['source_amount'] ?? $nominal) : 0.0;
	                foreach (($allocation['allocations'] ?? []) as $allocationRow) {
	                    if ((int)($allocationRow['job_id'] ?? 0) === (int)$affectedJobId) {
	                        $affectedAmount = (float)($allocationRow['amount'] ?? 0);
	                        break;
	                    }
	                }
	                shopNotifyWaGroupForJob($pdo, (int)$affectedJobId, 'payment', [
	                    'event_key' => 'payment:auto-wa:' . ((int)($allocation['source_payment_id'] ?? 0) ?: (int)$job['id']) . ':' . (int)$affectedJobId,
	                    'payment_id' => (int)($allocation['source_payment_id'] ?? 0),
	                    'amount' => $affectedAmount > 0 ? $affectedAmount : $nominal,
	                    'method' => 'transfer',
	                    'actor' => 'Auto TF dari WA ' . ($sessionId ?: '-'),
	                    'note' => 'Pelunasan auto-detect',
	                ]);
	            }
        } catch (Throwable $e) { continue; }

        // Hitung komisi jika SQ asal ada CommissionConfig
        try { calculateCommission($pdo, $job['id']); } catch (Exception $e) { /* silent */ }

        // ── Kirim notifikasi WA ke grup produksi ────────────────────────────
        if ($WA_GRP_PROD && $WA_API_KEY) {
            $sisaFmt = 'Rp ' . number_format(round($sisa), 0, ',', '.');
            $msg = getMsgTemplate('pelunasan_otomatis', [
                'nama_pelanggan' => $job['customer_name'],
                'nomor_order'    => $job['order_number'],
                'sisa_tagihan'   => $sisaFmt,
                'nama_sales'     => $job['sales_name'],
            ]);
            if (!empty($allocation['allocations'])) {
                $allocLines = [];
                foreach ($allocation['allocations'] as $a) {
                    $allocLines[] = '- ' . $a['order_number'] . ': Rp ' . number_format(round((float)$a['amount']), 0, ',', '.');
                }
                $msg .= "\n\n*Alokasi sisa TF:*\n" . implode("\n", $allocLines);
            }

            // Kirim ke grup produksi dari WA sales penanggung jawab dulu, lalu fallback.
            $preferredSession = findWaSessionForSales($pdo, $job['sales_name'] ?? '');
            sendWaToGrup($WA_BOT_URL, $WA_API_KEY, '/send-message', [
                'number'  => $WA_GRP_PROD,
                'message' => $msg,
            ], 'Notif pelunasan ' . $job['order_number'], $preferredSession);
        }

        break; // satu job saja per pengirim per cek
    }
}

// ══════════════════════════════════════════════════════════════════════════════
// BAGIAN 2: Proses SalesQuotations → kirim notifikasi bukti TF ke WA utama
// ══════════════════════════════════════════════════════════════════════════════
if ($sqs && $WA_API_KEY) {
    // Simpan gambar bukti TF ke file (WA bot butuh URL, bukan base64)
    $buktiDir = __DIR__ . '/designs/bukti-tf';
    if (!is_dir($buktiDir)) @mkdir($buktiDir, 0777, true);
    $buktiExt = str_contains($mimetype, 'png') ? 'png' : 'jpg';
    $buktiFname = 'sq-bukti-' . date('Ymd-His') . '-' . substr($phoneSuffix, -4) . '.' . $buktiExt;
    $buktiPath = $buktiDir . '/' . $buktiFname;
    file_put_contents($buktiPath, base64_decode($imgBase64));
    @chmod($buktiPath, 0644);
    $buktiUrl = 'http://127.0.0.1:3003/designs/bukti-tf/' . $buktiFname;

    // Cari nomor WA utama (main session) dari WA bot API
    $mainPhone = null;
    $mainResp = @file_get_contents($WA_BOT_URL . '/sessions/main/status?api_key=' . urlencode($WA_API_KEY));
    $mainData = $mainResp ? json_decode($mainResp, true) : null;
    if ($mainData && ($mainData['phone'] ?? '')) {
        $mainPhone = $mainData['phone'];
    }

    if ($mainPhone) {
        foreach ($sqs as $sq) {
            $nomFmt   = 'Rp ' . number_format($nominal, 0, ',', '.');
            $totalFmt = 'Rp ' . number_format((float)$sq['total_price'], 0, ',', '.');

            $caption = getMsgTemplate('bukti_tf_sq', [
                'nomor_sq'        => $sq['quote_number'],
                'nama_pelanggan'  => $sq['customer_name'],
                'nominal'         => $nomFmt,
                'total_penawaran' => $totalFmt,
                'nama_sales'      => $sq['sales_name'] ?: '-',
            ]);

            // Tentukan session pengirim: pakai session sales, fallback ke main
            // Asisten sales selalu pakai WA utama (main)
            $sqSession = 'main';
            $sqIsAsisten = false;
            if ($sq['sales_name']) {
                try {
                    $aStmt = $pdo->prepare("SELECT permissions FROM DashboardUsers WHERE name = ? OR username = ? LIMIT 1");
                    $aStmt->execute([$sq['sales_name'], $sq['sales_name']]);
                    $aPerms = $aStmt->fetchColumn();
                    if ($aPerms && str_contains($aPerms, 'job_asisten_sales')) $sqIsAsisten = true;
                } catch (PDOException $e) {}
            }
            if (!$sqIsAsisten && $sq['sales_name']) {
                try {
                    $sStmt = $pdo->prepare("SELECT session_id FROM WASales WHERE user_name = ? LIMIT 1");
                    $sStmt->execute([$sq['sales_name']]);
                    $sid = $sStmt->fetchColumn();
                    if ($sid) {
                        $stResp = @file_get_contents("{$WA_BOT_URL}/sessions/" . urlencode($sid) . "/status?api_key=" . urlencode($WA_API_KEY));
                        $stData = $stResp ? json_decode($stResp, true) : null;
                        if ($stData && ($stData['isReady'] ?? false)) $sqSession = $sid;
                    }
                } catch (PDOException $e) {}
            }

            // Kirim bukti TF + caption ke WA utama
            $chSq = curl_init($WA_BOT_URL . '/send-media');
            curl_setopt_array($chSq, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
                CURLOPT_POSTFIELDS     => json_encode([
                    'api_key'     => $WA_API_KEY,
                    'number'      => $mainPhone,
                    'mediaUrl'    => $buktiUrl,
                    'caption'     => $caption,
                    'session'     => $sqSession,
                    'fromSession' => $sqSession,
                ]),
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_TIMEOUT        => 15,
            ]);
            curl_exec($chSq);
            curl_close($chSq);

            break; // satu SQ saja per pengirim per cek
        }
    }
}

http_response_code(200);
echo json_encode(['ok' => true]);
