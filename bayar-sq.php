<?php
/** Pintu masuk publik SQ. Token diterima lewat POST agar tidak masuk log URL. */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/Order/JobQris.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; img-src 'self' data: blob:; style-src 'unsafe-inline'; script-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (!JobQris::available()) {
    http_response_code(503);
    exit('Pembayaran sedang tidak tersedia.');
}
header('X-Robots-Tag: noindex, nofollow, nosnippet');
// Tautan pendek langsung menampilkan nominal. Baca ulang status dan harga saat pelanggan memilih.
if (preg_match('~^/p/([BCDFGHJKLMNPQRSTVWXYZ]{3}[0-9]{3})$~D', $_SERVER['REQUEST_URI'] ?? '', $match)) {
    require_once __DIR__.'/app/Order/SqPaymentLink.php';
    $offer = SqPaymentLink::resolve(getDB(false), $match[1]);
    $submitted = isset($_POST['amount']);
    if ($submitted && (!isset($offer['token']) || !is_string($_POST['amount'])
        || !is_string($_POST['token'] ?? null) || !hash_equals($offer['token'], $_POST['token']))) {
        $offer = null;
    }
    if (!$offer) http_response_code(404);
    $quotation = isset($offer['token']);
    // QR bawaan penawaran hanya untuk perhitungan DP. Tampilkan QR setelah nominal dipilih.
    $qr = $quotation ? ($submitted ? BcmQris::choose($offer['net'], $_POST['amount']) : null) : ($offer['qr'] ?? null);
    $rp = static fn(int $n): string => 'Rp'.number_format($n, 0, ',', '.');
    ?>
    <!doctype html>
    <html lang="id"><head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Pembayaran Melalui QRIS · Barokah CNC Madura</title>
    <!-- Preview WhatsApp memakai ilustrasi tetap tanpa kode bayar, nominal, atau data pelanggan. -->
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Barokah CNC Madura">
    <meta property="og:title" content="Pembayaran Melalui QRIS · Barokah CNC Madura">
    <meta property="og:description" content="Buka tautan, pilih nominal, lalu pindai QRIS.">
    <meta property="og:image" content="https://job.barokahcncmadura.my.id/assets/link-previews/pembayaran-qris-2.34.67.jpg">
    <meta property="og:image:type" content="image/jpeg">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="Ilustrasi ponsel memindai kode pada kartu pembayaran QRIS">
    <style>
    *{box-sizing:border-box}
    body{margin:0;background:#f1f5f9;color:#172033;font:1rem/1.5 system-ui,sans-serif}
    main{margin:4vh auto;background:white;padding:clamp(16px,5vw,32px);max-width:28rem;border-radius:16px;overflow-wrap:anywhere}
    header{display:flex;align-items:center;gap:14px;color:#33455f;font-weight:650;font-size:.95rem;margin-bottom:18px}
    header img{width:24%;max-width:90px;height:auto;flex:none}header span{min-width:0}
    h1{text-wrap:balance;font-size:clamp(1.15rem,5.6vw,1.45rem);line-height:1.25;margin:8px 0}
    p{margin:8px 0 20px}button,summary,input,a{font:inherit;display:block;width:100%;min-height:50px;padding:13px 16px;border:1px solid #bccbd9;border-radius:10px;color:#18385b;background:white;margin:10px 0}
    button,summary,a{cursor:pointer;font-weight:650;text-decoration:none;text-align:center}
    button,summary{display:flex;align-items:center;justify-content:space-between;gap:4px 12px;flex-wrap:wrap}
    button,summary,.save{border-color:transparent;color:white;background:#155dc1}
    .dp{background:#ff981f;color:#301900}.full{background:#087849}
    button:enabled:hover,summary:hover,.save:hover{filter:brightness(.95)}
    button span:last-child{font-variant-numeric:tabular-nums}
    summary::-webkit-details-marker{display:none}summary::after{content:'+';font-size:1.3rem;line-height:1}
    details[open] summary::after{content:'−'}details form{padding-top:4px}details button{justify-content:center}
    :focus-visible{outline:3px solid #007db5;outline-offset:2px}
    .notice{padding:12px 14px;border-left:4px solid #bd7806;background:#fff7df;color:#654000;font-size:.94rem;margin:18px 0 0;border-radius:5px}
    .amount-field{border:1px solid #889db2;border-radius:10px;margin:8px 0}
    .currency{display:flex;align-items:center;padding-left:16px;color:#18385b;font-weight:650}
    .currency span{white-space:nowrap;flex:none}
    .amount-field input{flex:1;border:0;min-width:0;margin:0;background:transparent;font-variant-numeric:tabular-nums;padding-left:6px}
    .amount-field input::placeholder{font-weight:400;color:#63718a}
    .amount-field:focus-within{outline:2px solid #007db5}
    .amount-field input:focus-visible{outline:none}
    .amount-field.invalid{background:#fff5f5;border-color:#b42318;outline:2px solid #b42318}
    #amountError:not(:empty){padding:0 16px 10px;font-size:.95rem;font-weight:600}
    #amountHint{color:#475569}details button:disabled{background:#e2e8f0;color:#526276;border-color:#e2e8f0;cursor:not-allowed}
    [role=alert]{color:#a32a22}.back{border:0;text-decoration:underline}
    #code{text-align:center;margin:8px auto 16px}
    #code img{display:block;width:min(100%,340px);height:auto;margin:auto}
    .actions:not([hidden]){display:flex;flex-wrap:wrap;gap:10px}
    .actions>*{flex:1 1 9.5rem;justify-content:center;padding:12px 8px;margin:0}
    #share{background:white;color:#1554ad;border-color:#155dc1}
    #share:disabled{opacity:.6;cursor:wait}
    #shareStatus:not(:empty){margin-top:12px;font-size:.95rem}
    </style></head><body><main>
    <header><img src="/icons/logo-original.png" alt="BCM" width="1600" height="812"><span>Barokah CNC Madura</span></header>
    <?php if (!$offer): ?>
        <h1>Tautan tidak aktif</h1>
        <p>Hubungi sales untuk memeriksa tagihan sebelum membayar.</p>
    <?php elseif ($quotation && !$qr): ?>
        <h1>Pembayaran Melalui QRIS</h1>
        <p>Grand Total RAB = <strong><?= $rp($offer['net']) ?></strong></p>
        <form method="post">
            <input type="hidden" name="token" value="<?= $offer['token'] ?>">
            <button class="dp" name="amount" value="<?= $offer['min'] ?>"><span>DP 50%</span><span><?= $rp($offer['min']) ?></span></button>
            <?php if ($offer['net'] <= $offer['max']): ?>
                <button class="full" name="amount" value="<?= $offer['net'] ?>"><span>Lunasi</span><span><?= $rp($offer['net']) ?></span></button>
            <?php endif; ?>
        </form>
        <?php if ($offer['max'] > $offer['min']): ?>
        <details <?= $submitted ? 'open' : '' ?>>
            <summary>Nominal lain</summary>
            <form method="post">
                <input type="hidden" name="token" value="<?= $offer['token'] ?>">
                <label for="amount">Nominal pembayaran</label>
                <div class="amount-field" id="amountField">
                    <div class="currency">
                        <span>Rp</span>
                        <input id="amount" type="text" inputmode="numeric" autocomplete="off"
                            required aria-describedby="amountHint amountError" placeholder="<?= number_format($offer['min'],0,',','.') ?> – <?= number_format($offer['max'],0,',','.') ?>"
                            data-min="<?= $offer['min'] ?>" data-max="<?= $offer['max'] ?>">
                    </div>
                    <input id="amountValue" type="hidden" name="amount">
                    <div id="amountError" role="alert"><?= $submitted ? 'Periksa kembali nominal pembayaran.' : '' ?></div>
                </div>
                <small id="amountHint">Minimal <?= $rp($offer['min']) ?> dan maksimal <?= $rp($offer['max']) ?>.</small>
                <button disabled>Buat QRIS</button>
            </form>
        </details>
        <script>
        // Beri alasan di kolom nominal sebelum pelanggan mengirim formulir. Server tetap memeriksa ulang.
        const amount = document.getElementById('amount');
        const error = document.getElementById('amountError');
        const submit = amount.form.querySelector('button');
        const min = Number(amount.dataset.min);
        const max = Number(amount.dataset.max);
        const rupiah = n => 'Rp' + n.toLocaleString('id-ID');
        const amountValue = document.getElementById('amountValue');
        let previous = '';
        // Titik hanya untuk tampilan. Tolak tempelan ambigu agar desimal tidak berubah menjadi ribuan.
        function validateAmount(event) {
            const value = amount.value.trim().replace(/^Rp\s*/i, '');
            const grouped = /^[1-9]\d{0,2}(?:\.\d{3})+$/.test(value);
            const editing = previous.includes('.') && (event?.inputType?.startsWith('delete')
                || (event?.inputType === 'insertText' && /^\d$/.test(event.data)));
            const raw = grouped || editing ? value.replaceAll('.', '') : value;
            if (raw && /^\d{1,8}$/.test(raw) && !/^0\d/.test(raw)) {
                // Pertahankan posisi kursor ketika menyisipkan digit di tengah nominal.
                const right = amount.value.slice(amount.selectionStart).replace(/\D/g, '').length;
                const formatted = Number(raw).toLocaleString('id-ID');
                if (amount.value !== formatted) {
                    amount.value = formatted;
                    let caret = formatted.length;
                    for (let n = right; n && caret; ) if (formatted[--caret] !== '.') n--;
                    amount.setSelectionRange(caret, caret);
                }
            }
            let reason = '';
            if (raw !== '') {
                if (!/^[1-9][0-9]*$/.test(raw)) reason = 'Gunakan angka rupiah dengan titik ribuan yang benar.';
                else if (Number(raw) < min) reason = 'Minimal ' + rupiah(min) + '.';
                else if (Number(raw) > max) reason = 'Maksimal ' + rupiah(max) + '.';
            }
            previous = reason && !/^\d+$/.test(raw) ? '' : amount.value;
            error.textContent = reason;
            amount.setAttribute('aria-invalid', reason ? 'true' : 'false');
            document.getElementById('amountField').classList.toggle('invalid', Boolean(reason));
            submit.disabled = !raw || Boolean(reason);
            amountValue.value = submit.disabled ? '' : raw;
            return !submit.disabled;
        }
        // Lewati pemisah ribuan agar Backspace dan Delete selalu menghapus satu digit.
        amount.addEventListener('beforeinput', event => {
            const pos = amount.selectionStart;
            if (pos !== amount.selectionEnd) return;
            if (event.inputType === 'deleteContentBackward' && amount.value[pos - 1] === '.') {
                amount.setSelectionRange(pos - 1, pos - 1);
            } else if (event.inputType === 'deleteContentForward' && amount.value[pos] === '.') {
                amount.setSelectionRange(pos + 1, pos + 1);
            }
        });
        amount.addEventListener('input', validateAmount);
        amount.addEventListener('change', validateAmount);
        amount.form.addEventListener('submit', event => {
            if (!validateAmount()) event.preventDefault();
        });
        window.addEventListener('pageshow', () => {
            if (amount.value || !error.textContent) validateAmount();
        });
        </script>
        <?php endif; ?>
    <?php else: ?>
        <h1><?= $quotation ? 'Pembayaran Melalui QRIS' : 'Sisa pembayaran' ?></h1>
        <div id="code" role="status">Menyiapkan QRIS…</div>
        <div class="actions" hidden>
            <a class="save" download>Simpan QRIS</a>
            <button type="button" id="share">Bagikan QRIS</button>
        </div>
        <div id="shareStatus" role="status"></div>
        <script src="/assets/js/job-qris.js?v=2.34.58"></script>
        <script>
        // Satu gambar untuk tampilan, simpan dan bagikan. Siapkan berkas sebelum ketukan agar izin berbagi tetap aktif.
        const box = document.getElementById('code');
        const qr = <?= json_encode($qr, JSON_HEX_TAG) ?>;
        async function showPayment() {
            const blob = await JobQris.paymentPng(qr);
            const image = new Image();
            image.alt = 'QRIS Barokah CNC Madura';
            image.src = URL.createObjectURL(blob);
            await image.decode();
            const nominal = document.createElement('strong');
            nominal.textContent = 'Bayar Rp' + qr.amount.toLocaleString('id-ID');
            const save = document.querySelector('.save');
            save.href = image.src;
            save.download = 'QRIS-BCM-' + qr.amount + '.png';
            const share = document.getElementById('share');
            const status = document.getElementById('shareStatus');
            const help = 'Simpan QRIS, lalu pilih gambarnya dari galeri di aplikasi pembayaran.';
            box.replaceChildren(image, nominal);
            document.querySelector('.actions').hidden = false;
            share.addEventListener('click', async () => {
                status.textContent = '';
                try {
                    const file = new File([blob], save.download, {type: 'image/png'});
                    const data = {files: [file]};
                    if (!navigator.share || !navigator.canShare?.(data)) {
                        status.textContent = 'Browser ini tidak mendukung berbagi gambar. ' + help;
                        return;
                    }
                    share.disabled = true;
                    await navigator.share(data);
                } catch (error) {
                    if (error.name !== 'AbortError') status.textContent = 'Gambar belum dibagikan. ' + help;
                } finally {
                    share.disabled = false;
                }
            });
        }
        showPayment().catch(() => {
            box.textContent = 'QRIS belum tampil. Muat ulang halaman atau hubungi sales.';
        });
        </script>
        <?php if ($quotation): ?><a class="back" href="/p/<?= $match[1] ?>">Ubah nominal</a><?php endif; ?>
        <p>Periksa nama Barokah CNC Madura dan nominal sebelum membayar. Jika sudah membayar, jangan bayar lagi.</p>
    <?php endif; ?>
    <?php if ($offer): ?>
        <p class="notice"><strong>Setelah membayar, wajib kirim bukti transfer ke WhatsApp ini.</strong></p>
    <?php endif; ?>
    </main></body></html>
    <?php
    exit;
}
$offer = null;
$token = (string)($_POST['token'] ?? '');
if (preg_match('/^([1-9][0-9]{0,12})\\.[a-f0-9]{64}$/D', $token, $match)) {
    $pdo = getDB(false);
    $stmt = $pdo->prepare('SELECT id, quote_number, sales_name, assist_for_sales, total_price, diskon, createdAt, status, converted_jo_id FROM SalesQuotations WHERE id=?');
    $stmt->execute([$match[1]]);
    $sq = $stmt->fetch(PDO::FETCH_ASSOC);
    $candidate = $sq ? JobQris::offer($pdo, $sq) : null;
    if ($candidate && hash_equals($candidate['token'], $token)) $offer = $candidate;
}
if (!$offer && $_SERVER['REQUEST_METHOD'] === 'POST') http_response_code(404);
require JobQris::APP . '/checkout.php';
