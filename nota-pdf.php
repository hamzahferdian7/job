<?php
/**
 * GET /nota-pdf.php?id=53
 * GET /nota-pdf.php?id=53&download=1
 *
 * Generate nota job order dalam format PDF dari tabel JobDetails.
 * Auth: Bearer JWT / ?token=JWT, atau akses lokal/LAN seperti nota-print.php.
 */
ob_start();
require_once __DIR__ . '/db.php';

function nota_pdf_error(string $message, int $code = 400): void {
    if (ob_get_length()) ob_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message], JSON_UNESCAPED_SLASHES);
    exit;
}

function nota_pdf_base64url_decode(string $value): string|false {
    $value = strtr($value, '-_', '+/');
    $pad = strlen($value) % 4;
    if ($pad) $value .= str_repeat('=', 4 - $pad);
    return base64_decode($value, true);
}

function nota_pdf_verify_jwt(string $token): array|false {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;

    $sig = nota_pdf_base64url_decode($parts[2]);
    if ($sig === false) return false;

    $expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], JWT_SECRET, true);
    if (!hash_equals($expected, $sig)) return false;

    $payloadRaw = nota_pdf_base64url_decode($parts[1]);
    if ($payloadRaw === false) return false;

    $payload = json_decode($payloadRaw, true);
    if (!is_array($payload)) return false;
    if (isset($payload['exp']) && (int)$payload['exp'] < time()) return false;

    return $payload;
}

function nota_pdf_auth_payload(): array|false {
    $token = '';
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
        $token = trim($m[1]);
    } elseif (!empty($_GET['token'])) {
        $token = trim((string)$_GET['token']);
    }

    if ($token !== '') return nota_pdf_verify_jwt($token);

    // Di instalasi ini request publik biasanya membawa header Cloudflare.
    // Tanpa header tersebut dianggap akses lokal/LAN.
    return empty($_SERVER['HTTP_CF_CONNECTING_IP']) ? [] : false;
}

function nota_pdf_utf(?string $value): string {
    $value = trim((string)($value ?? ''));
    if ($value === '') return '-';
    return iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $value) ?: '-';
}

function nota_pdf_money($value): float {
    if (is_int($value) || is_float($value)) return (float)$value;
    $value = trim((string)($value ?? '0'));
    if ($value === '') return 0.0;
    if (is_numeric($value)) return (float)$value;
    return (float)preg_replace('/[^0-9.-]/', '', $value);
}

function nota_pdf_rp($value): string {
    return 'Rp ' . number_format(nota_pdf_money($value), 0, ',', '.');
}

function nota_pdf_date($value): string {
    $value = trim((string)($value ?? ''));
    if ($value === '' || $value === '0000-00-00' || $value === '0000-00-00 00:00:00') return '-';

    try {
        $dt = new DateTime($value);
        $days = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
        return $days[(int)$dt->format('w')] . ' ' . $dt->format('d/m/Y');
    } catch (Throwable $e) {
        return '-';
    }
}

function nota_pdf_items(string $raw): array {
    $data = json_decode($raw ?: '{}', true);
    if (!is_array($data)) return [];
    if (isset($data['items']) && is_array($data['items'])) return array_values($data['items']);

    $isList = array_keys($data) === range(0, count($data) - 1);
    return $isList ? array_values($data) : [];
}

function nota_pdf_extra_charges(string $raw): array {
    $data = json_decode($raw ?: '[]', true);
    if (!is_array($data)) return [];

    $rows = [];
    foreach ($data as $charge) {
        if (!is_array($charge)) continue;

        $name = trim((string)($charge['name'] ?? $charge['label'] ?? ''));
        $note = trim((string)($charge['note'] ?? $charge['notes'] ?? ''));
        $amount = nota_pdf_money($charge['amount'] ?? $charge['nominal'] ?? 0);
        $included = array_key_exists('included', $charge) ? (bool)$charge['included'] : true;

        if ($name === '' && $note === '' && $amount <= 0) continue;
        $rows[] = [
            'name' => $name !== '' ? $name : 'Biaya tambahan',
            'note' => $note,
            'amount' => max(0, $amount),
            'included' => $included,
        ];
    }

    return $rows;
}

function nota_pdf_item_calc(array $item): array {
    $qty = max(1, (int)($item['qty'] ?? 1));
    $panjang = (float)str_replace(',', '.', (string)($item['panjang'] ?? 0));
    $lebar = (float)str_replace(',', '.', (string)($item['lebar'] ?? 0));
    $tebal = (float)str_replace(',', '.', (string)($item['tebal'] ?? 0));
    $hargaM2 = nota_pdf_money($item['harga_m2'] ?? 0);
    $hargaPcs = nota_pdf_money($item['harga_pcs'] ?? 0);

    if ($hargaPcs <= 0 && $panjang > 0 && $lebar > 0 && $hargaM2 > 0) {
        $hargaPcs = round(($panjang / 100) * ($lebar / 100) * $hargaM2);
    }

    $total = nota_pdf_money($item['total'] ?? 0);
    if ($total <= 0 && $hargaPcs > 0) $total = $hargaPcs * $qty;

    return [
        'qty' => $qty,
        'panjang' => $panjang,
        'lebar' => $lebar,
        'tebal' => $tebal,
        // Caption: metadata tangga diteruskan ke renderer PDF tanpa mengubah rumus harga lama.
        'jenis' => strtolower((string)($item['jenis'] ?? $item['type'] ?? '')),
        'arah_tangga' => strtolower((string)($item['arah_tangga'] ?? $item['arah'] ?? 'kanan')) === 'kiri' ? 'kiri' : 'kanan',
        // Caption: empat kode profil dibawa sampai renderer supaya PDF sesuai editor.
        'stair_ab' => (float)($item['stair_ab'] ?? 0),
        'stair_bc' => (float)($item['stair_bc'] ?? 0),
        'stair_cd' => (float)($item['stair_cd'] ?? 0),
        'stair_at' => (float)($item['stair_at'] ?? 0),
        'stair_dt' => (float)($item['stair_dt'] ?? 0),
        'stair_da' => (float)($item['stair_da'] ?? 0),
        'harga_pcs' => $hargaPcs,
        'total' => $total,
        'note' => trim((string)($item['catatan'] ?? $item['notes'] ?? '')),
    ];
}

function nota_pdf_num($value, int $decimals = 1): string {
    $value = (float)$value;
    if (abs($value - round($value)) < 0.01) return number_format($value, 0, ',', '.');
    return number_format($value, $decimals, ',', '.');
}

function nota_pdf_filename(string $orderNumber): string {
    $slug = preg_replace('/[^A-Za-z0-9_-]+/', '-', trim($orderNumber));
    $slug = trim($slug ?: 'nota-order', '-');
    return 'nota-' . $slug . '.pdf';
}

$payload = nota_pdf_auth_payload();
if ($payload === false) nota_pdf_error('Token tidak valid atau akses tidak diizinkan', 401);

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) nota_pdf_error('ID tidak valid');

try {
    $pdo = getDB();
    if (!empty($payload)) enforceInternetAccess($pdo, $payload);
} catch (Throwable $e) {
    nota_pdf_error('DB error', 500);
}

$stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? AND status != 'DELETE' LIMIT 1");
$stmt->execute([$id]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) nota_pdf_error('Nota tidak ditemukan', 404);

$items = nota_pdf_items((string)($job['ukuran_items'] ?? ''));
$extraCharges = nota_pdf_extra_charges((string)($job['extra_charges'] ?? ''));

$payments = [];
$paymentsTotal = 0.0;
try {
    $payStmt = $pdo->prepare("SELECT amount, method, notes, created_at FROM Payments WHERE job_id = ? AND amount > 0 ORDER BY created_at ASC, id ASC");
    $payStmt->execute([$id]);
    $payments = $payStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($payments as $payment) $paymentsTotal += nota_pdf_money($payment['amount'] ?? 0);
} catch (Throwable $e) {
    $payments = [];
}

$hasItemNotes = false;
$calculatedItems = [];
foreach ($items as $item) {
    if (!is_array($item)) continue;
    $calc = nota_pdf_item_calc($item);
    if ($calc['note'] !== '') $hasItemNotes = true;
    $calculatedItems[] = $calc;
}

$total = nota_pdf_money($job['total_price'] ?? 0);
$diskon = nota_pdf_money($job['diskon'] ?? 0);
$dp = $paymentsTotal > 0 ? $paymentsTotal : nota_pdf_money($job['dp_amount'] ?? 0);
$grand = max(0, $total - $diskon);
$sisa = max(0, $grand - $dp);
$isPaid = !empty($job['is_paid']) || ($grand > 0 && $dp >= $grand);

$bahanMap = [
    'perusahaan' => 'Perusahaan',
    'pelanggan' => 'Pelanggan',
    'campuran' => 'Campuran',
];
$bahanDari = $bahanMap[$job['bahan_dari'] ?? ''] ?? ($job['bahan_dari'] ?? '-');

$statusMap = [
    'DP_MASUK' => 'DP Masuk',
    'PROSES_DESAIN' => 'Proses Desain',
    'REVIEW_DESAIN' => 'Ditinjau Pelanggan',
    'SVG_TO_DXF' => 'Convert SVG ke DXF',
    'ANTRI_CUTTING' => 'Antri Cutting',
    'PROSES_CUTTING' => 'Proses Cutting',
    'FINISHING' => 'Finishing',
    'QC' => 'Quality Control',
    'SIAP_JEMPUT' => (($job['delivery_method'] ?? 'PICKUP') === 'DELIVERY' ? 'Siap Diantar' : 'Siap Dijemput'),
    'DALAM_PENGANTARAN' => 'Dalam Pengantaran',
    'SELESAI' => 'Selesai',
];
$statusLabel = $statusMap[$job['status'] ?? ''] ?? ($job['status'] ?? '-');

if (!defined('FPDF_FONTPATH')) define('FPDF_FONTPATH', __DIR__ . '/fpdf/font/');
require_once __DIR__ . '/fpdf/fpdf.php';

class NotaOrderPDF extends FPDF {
    private string $orderNumber = '';

    public function setOrderNumber(string $orderNumber): void {
        $this->orderNumber = $orderNumber;
    }

    public function Header(): void {
        $this->SetFillColor(15, 23, 42);
        $this->Rect(0, 0, 210, 30, 'F');

        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Arial', 'B', 15);
        $this->SetXY(12, 7);
        $this->Cell(120, 7, nota_pdf_utf('Barokah CNC Madura'), 0, 1);

        $this->SetFont('Arial', '', 8);
        $this->SetX(12);
        $this->Cell(120, 4, nota_pdf_utf('Jln. Gilih, Dusun Bates, Desa Bulay, Galis, Pamekasan'), 0, 1);
        $this->SetX(12);
        $this->Cell(120, 4, nota_pdf_utf('085732750877'), 0, 1);

        $this->SetXY(130, 7);
        $this->SetFont('Arial', 'B', 18);
        $this->Cell(68, 8, nota_pdf_utf('NOTA ORDER'), 0, 1, 'R');
        $this->SetFont('Arial', '', 9);
        $this->SetX(130);
        $this->Cell(68, 5, nota_pdf_utf($this->orderNumber), 0, 1, 'R');

        $this->SetTextColor(0, 0, 0);
        $this->SetY(36);
    }

    public function Footer(): void {
        $this->SetY(-13);
        $this->SetDrawColor(220, 220, 220);
        $this->Line(12, $this->GetY(), 198, $this->GetY());
        $this->SetY(-10);
        $this->SetTextColor(120, 120, 120);
        $this->SetFont('Arial', 'I', 8);
        $this->Cell(0, 5, nota_pdf_utf('Dicetak: ' . date('d/m/Y H:i') . ' | Hal. ' . $this->PageNo() . '/{nb}'), 0, 0, 'C');
    }

    public function sectionTitle(string $title): void {
        $this->SetTextColor(15, 23, 42);
        $this->SetFont('Arial', 'B', 10);
        $this->Cell(0, 6, nota_pdf_utf($title), 0, 1);
    }

    public function nbLines(float $w, string $txt): int {
        $cw = $this->CurrentFont['cw'];
        if ($w == 0) $w = $this->w - $this->rMargin - $this->x;
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', $txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] === "\n") $nb--;

        $sep = -1;
        $i = 0;
        $j = 0;
        $l = 0;
        $nl = 1;

        while ($i < $nb) {
            $c = $s[$i];
            if ($c === "\n") {
                $i++;
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
                continue;
            }
            if ($c === ' ') $sep = $i;
            $l += $cw[$c] ?? 0;
            if ($l > $wmax) {
                if ($sep === -1) {
                    if ($i === $j) $i++;
                } else {
                    $i = $sep + 1;
                }
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
            } else {
                $i++;
            }
        }

        return $nl;
    }

    public function checkPageBreak(float $h): void {
        if ($this->GetY() + $h > $this->PageBreakTrigger) $this->AddPage($this->CurOrientation);
    }

    public function tableRow(array $data, array $widths, array $aligns, bool $fill = false, int $lineHeight = 5): void {
        $nb = 1;
        foreach ($data as $i => $text) {
            $nb = max($nb, $this->nbLines($widths[$i], (string)$text));
        }
        $h = $lineHeight * $nb + 2;
        $this->checkPageBreak($h);

        foreach ($data as $i => $text) {
            $w = $widths[$i];
            $a = $aligns[$i] ?? 'L';
            $x = $this->GetX();
            $y = $this->GetY();
            $this->Rect($x, $y, $w, $h, $fill ? 'FD' : 'D');
            $this->SetXY($x, $y + 1);
            $this->MultiCell($w, $lineHeight, nota_pdf_utf((string)$text), 0, $a);
            $this->SetXY($x + $w, $y);
        }
        $this->Ln($h);
    }
}

$pdf = new NotaOrderPDF('P', 'mm', 'A4');
$pdf->AliasNbPages();
$pdf->setOrderNumber((string)($job['order_number'] ?? ''));
$pdf->SetMargins(12, 36, 12);
$pdf->SetAutoPageBreak(true, 18);
$pdf->AddPage();

$leftX = 12;
$rightX = 108;
$boxW = 90;
$startY = $pdf->GetY();

$pdf->sectionTitle('Pelanggan');
$pdf->SetFont('Arial', 'B', 11);
$pdf->SetTextColor(15, 23, 42);
$pdf->MultiCell($boxW, 5, nota_pdf_utf($job['customer_name'] ?? '-'), 0, 'L');
$pdf->SetFont('Arial', '', 8.5);
$pdf->SetTextColor(71, 85, 105);
$pdf->MultiCell($boxW, 4.5, nota_pdf_utf($job['customer_address'] ?? '-'), 0, 'L');
$pdf->Cell($boxW, 4.5, nota_pdf_utf($job['customer_phone'] ?? '-'), 0, 1);

$pdf->SetXY($rightX, $startY);
$pdf->sectionTitle('Data Order');
$infoRows = [
    ['No. Order', $job['order_number'] ?? '-'],
    ['Tanggal', nota_pdf_date($job['date_in'] ?? '')],
    ['Deadline', nota_pdf_date($job['deadline'] ?? '')],
    ['Material', $job['material_type'] ?? '-'],
    ['Bahan Dari', $bahanDari],
    ['Sales', $job['sales_name'] ?? '-'],
    ['Status', $statusLabel],
];

$pdf->SetFont('Arial', '', 8.5);
foreach ($infoRows as [$label, $value]) {
    $pdf->SetX($rightX);
    $pdf->SetTextColor(100, 116, 139);
    $pdf->Cell(26, 4.7, nota_pdf_utf($label), 0, 0);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->Cell(64, 4.7, nota_pdf_utf((string)$value), 0, 1);
}

$pdf->SetY(max($pdf->GetY(), $startY + 45));
if (!empty($job['job_name'])) {
    $pdf->SetFont('Arial', 'B', 9);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->Cell(22, 5, nota_pdf_utf('Pekerjaan:'), 0, 0);
    $pdf->SetFont('Arial', '', 9);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->MultiCell(0, 5, nota_pdf_utf($job['job_name']));
    $pdf->Ln(2);
}

$pdf->sectionTitle('Detail Ukuran');

if ($hasItemNotes) {
    $widths = [9, 65, 35, 13, 30, 34];
    $headers = ['No', 'Deskripsi', 'Catatan', 'Qty', 'Harga/PCS', 'Jumlah'];
    $aligns = ['C', 'L', 'L', 'C', 'R', 'R'];
} else {
    $widths = [10, 86, 15, 35, 40];
    $headers = ['No', 'Deskripsi', 'Qty', 'Harga/PCS', 'Jumlah'];
    $aligns = ['C', 'L', 'C', 'R', 'R'];
}

$pdf->SetFillColor(30, 41, 59);
$pdf->SetDrawColor(30, 41, 59);
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('Arial', 'B', 8);
foreach ($headers as $i => $header) {
    $pdf->Cell($widths[$i], 7, nota_pdf_utf($header), 1, 0, $aligns[$i], true);
}
$pdf->Ln();

$pdf->SetFont('Arial', '', 8);
$pdf->SetTextColor(30, 41, 59);
$pdf->SetDrawColor(226, 232, 240);

if (!$calculatedItems && !$extraCharges) {
    $pdf->Cell(array_sum($widths), 12, nota_pdf_utf('Belum ada item'), 1, 1, 'C');
} else {
    foreach ($calculatedItems as $idx => $item) {
        $fill = $idx % 2 === 1;
        $pdf->SetFillColor($fill ? 248 : 255, $fill ? 250 : 255, $fill ? 252 : 255);
        $isTangga = in_array($item['jenis'], ['tangga', 'stair', 'stairs'], true);
        // Caption: profil lengkap dicantumkan singkat sesudah jumlah anak dan arah naik.
        $profile = [];
        foreach (['AB' => 'stair_ab', 'AT' => 'stair_at', 'BC' => 'stair_bc', 'CD' => 'stair_cd', 'DT' => 'stair_dt', 'DA' => 'stair_da'] as $code => $field) {
            $value = $item[$field];
            if ($value > 0) $profile[] = $code . ' ' . nota_pdf_num($value) . 'cm';
        }
        $profileCaption = count($profile) >= 5 ? ' · ' . implode(', ', $profile) : '';
        $prefix = $isTangga
            ? 'Tangga (naik ' . $item['arah_tangga'] . $profileCaption . ') - '
            : '';
        $desc = $prefix . 'Panjang ' . nota_pdf_num($item['panjang']) . 'cm x Tinggi ' . nota_pdf_num($item['lebar']) . 'cm x Tebal ' . nota_pdf_num($item['tebal']) . 'mm';
        if ($hasItemNotes) {
            $row = [
                (string)($idx + 1),
                $desc,
                $item['note'] !== '' ? $item['note'] : '-',
                (string)$item['qty'],
                nota_pdf_rp($item['harga_pcs']),
                nota_pdf_rp($item['total']),
            ];
        } else {
            $row = [
                (string)($idx + 1),
                $desc,
                (string)$item['qty'],
                nota_pdf_rp($item['harga_pcs']),
                nota_pdf_rp($item['total']),
            ];
        }
        $pdf->tableRow($row, $widths, $aligns, $fill);
    }
    // Caption: biaya tambahan menjadi baris Nota; kolom Qty dan Harga/PCS sengaja kosong.
    foreach ($extraCharges as $chargeIndex => $charge) {
        $rowNumber = count($calculatedItems) + $chargeIndex + 1;
        $description = $charge['name'];
        if ($charge['note'] !== '') $description .= ' - ' . $charge['note'];
        if (!$charge['included']) $description .= ' (info)';
        if ($hasItemNotes) {
            $row = [
                (string)$rowNumber,
                $description,
                '',
                '',
                '',
                $charge['included'] ? nota_pdf_rp($charge['amount']) : '-',
            ];
        } else {
            $row = [
                (string)$rowNumber,
                $description,
                '',
                '',
                $charge['included'] ? nota_pdf_rp($charge['amount']) : '-',
            ];
        }
        $fill = ($rowNumber - 1) % 2 === 1;
        $pdf->SetFillColor($fill ? 248 : 255, $fill ? 250 : 255, $fill ? 252 : 255);
        $pdf->tableRow($row, $widths, $aligns, $fill);
    }
}

$pdf->Ln(4);
if ($pdf->GetY() > 212) $pdf->AddPage();
$summaryY = $pdf->GetY();

$pdf->SetXY($leftX, $summaryY);
$pdf->sectionTitle('Pembayaran');
$pdf->SetFont('Arial', '', 8);
$pdf->SetTextColor(71, 85, 105);

if ($payments) {
    foreach ($payments as $payment) {
        $date = '-';
        if (!empty($payment['created_at'])) {
            try { $date = (new DateTime($payment['created_at']))->format('d/m H:i'); } catch (Throwable $e) {}
        }
        $label = trim($date . ' ' . strtoupper((string)($payment['method'] ?? '')));
        $pdf->SetX($leftX);
        $pdf->Cell(48, 5, nota_pdf_utf($label), 0, 0);
        $pdf->SetTextColor(15, 23, 42);
        $pdf->Cell(38, 5, nota_pdf_utf(nota_pdf_rp($payment['amount'] ?? 0)), 0, 1, 'R');
        $pdf->SetTextColor(71, 85, 105);

        $note = trim((string)($payment['notes'] ?? ''));
        if ($note !== '') {
            $pdf->SetX($leftX);
            $pdf->SetFont('Arial', 'I', 7);
            $pdf->MultiCell(86, 4, nota_pdf_utf($note), 0, 'L');
            $pdf->SetFont('Arial', '', 8);
        }
    }
} else {
    $pdf->Cell(86, 5, nota_pdf_utf('Belum ada riwayat pembayaran'), 0, 1);
}

$paymentBottom = $pdf->GetY();

$pdf->SetXY($rightX, $summaryY);
$pdf->sectionTitle('Ringkasan');
$pdf->SetFont('Arial', '', 8.5);

$summaryRows = [];
$summaryRows[] = ['Total Harga', nota_pdf_rp($total), false];
if ($diskon > 0) $summaryRows[] = ['Diskon', '-' . nota_pdf_rp($diskon), false];
$summaryRows[] = ['DP / Terbayar', nota_pdf_rp($dp), false];
$summaryRows[] = [$isPaid ? 'Status' : 'Sisa Tagihan', $isPaid ? 'LUNAS' : nota_pdf_rp($sisa), true];

foreach ($summaryRows as [$label, $value, $highlight]) {
    $pdf->SetX($rightX);
    if ($highlight) {
        $pdf->SetFillColor($isPaid ? 22 : 30, $isPaid ? 163 : 41, $isPaid ? 74 : 59);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->Cell(45, 8, nota_pdf_utf($label), 1, 0, 'L', true);
        $pdf->Cell(45, 8, nota_pdf_utf($value), 1, 1, 'R', true);
        $pdf->SetFont('Arial', '', 8.5);
    } else {
        $pdf->SetTextColor(71, 85, 105);
        $pdf->Cell(45, 5.5, nota_pdf_utf($label), 0, 0, 'L');
        $pdf->SetTextColor(15, 23, 42);
        $pdf->Cell(45, 5.5, nota_pdf_utf($value), 0, 1, 'R');
    }
}

$pdf->SetY(max($paymentBottom, $pdf->GetY()) + 6);

if (!empty($job['notes'])) {
    if ($pdf->GetY() > 245) $pdf->AddPage();
    $pdf->sectionTitle('Catatan');
    $pdf->SetFillColor(255, 251, 235);
    $pdf->SetDrawColor(252, 211, 77);
    $pdf->SetTextColor(69, 26, 3);
    $pdf->SetFont('Arial', '', 8.5);
    $pdf->MultiCell(0, 5, nota_pdf_utf($job['notes']), 1, 'L', true);
}

$pdf->Ln(10);
if ($pdf->GetY() > 245) $pdf->AddPage();
$signY = $pdf->GetY();
$pdf->SetDrawColor(180, 180, 180);
$pdf->Line(22, $signY + 18, 82, $signY + 18);
$pdf->Line(128, $signY + 18, 188, $signY + 18);
$pdf->SetFont('Arial', '', 8);
$pdf->SetTextColor(100, 100, 100);
$pdf->SetXY(22, $signY + 20);
$pdf->Cell(60, 5, nota_pdf_utf('Admin / Finance'), 0, 0, 'C');
$pdf->SetXY(128, $signY + 20);
$pdf->Cell(60, 5, nota_pdf_utf('Pelanggan'), 0, 1, 'C');

$filename = nota_pdf_filename((string)($job['order_number'] ?? 'nota-order'));
$mode = !empty($_GET['download']) ? 'D' : 'I';

if (ob_get_length()) ob_clean();
$pdf->Output($mode, $filename);
