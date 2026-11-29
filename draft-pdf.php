<?php
/**
 * Draft Desain PDF Generator
 * GET /draft-pdf.php?id=xxx&token=yyy
 * Returns: application/pdf
 */

// ─── CONFIG ────────────────────────────────────────────────────────────────
// ───────────────────────────────────────────────────────────────────────────
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/Order/QuotationMalReference.php';

use App\Order\QuotationMalReference;

function verifyJwt($token, $secret) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return false;
    $sig = base64_decode(strtr($parts[2], '-_', '+/'));
    $expected = hash_hmac('sha256', $parts[0].'.'.$parts[1], $secret, true);
    return hash_equals($expected, $sig) ? json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) : false;
}

function jsonErr($msg, $code = 400) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['error' => $msg]);
    exit;
}

function fmtDate($d) {
    if (!$d) return '-';
    $months = ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agt','Sep','Okt','Nov','Des'];
    $t = strtotime($d);
    return date('d', $t) . ' ' . $months[(int)date('n', $t)-1] . ' ' . date('Y', $t);
}

function maskPhone($phone) {
    $digits = preg_replace('/\D/', '', $phone ?? '');
    if (strlen($digits) <= 4) return $digits ?: '-';
    return '****-' . substr($digits, -4);
}

function bahanStatusLabel($bahanDari) {
    $map = [
        'perusahaan' => 'Dari Perusahaan',
        'pelanggan'     => 'Dari Pelanggan',
        'campuran'         => 'Campuran',
    ];
    return $map[$bahanDari] ?? 'Dari Perusahaan';
}

function ic($str) {
    // Safe UTF-8 → windows-1252 conversion for FPDF
    return iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $str ?? '-') ?: '-';
}

// ─── VALIDATE ──────────────────────────────────────────────────────────────
$id    = (int)($_GET['id'] ?? 0);
$token = $_GET['token'] ?? '';

if (!$id) jsonErr('ID tidak valid', 400);
if (!$token || !($payload = verifyJwt($token, JWT_SECRET))) jsonErr('Token tidak valid', 401);

// ─── QUERY DB ──────────────────────────────────────────────────────────────
$pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8", DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
enforceInternetAccess($pdo, $payload);

$stmt = $pdo->prepare("SELECT * FROM JobDetails WHERE id = ? AND status != 'DELETE'");
$stmt->execute([$id]);
$job = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$job) jsonErr('Order tidak ditemukan', 404);

// Parse size/items
$sizeData  = json_decode($job['ukuran_items'] ?? '{}', true) ?: [];
$items     = $sizeData['items'] ?? [];
$firstItem   = ($sizeData['items'][0] ?? []);
$firstTebal  = isset($firstItem['tebal']) && $firstItem['tebal'] > 0
               ? rtrim(rtrim(number_format((float)$firstItem['tebal'], 2, '.', ''), '0'), '.') . 'mm' : '';
$materialDesc = trim(($job['material_type'] ?? '-') . ($firstTebal ? ' ' . $firstTebal : ''));
$bahanStatus = bahanStatusLabel($job['bahan_dari'] ?? '');
$phoneMasked = maskPhone($job['customer_phone'] ?? '');
$salesLabel = trim((string)($job['sales_name'] ?? '')) ?: '-';
$isBahanPelanggan = strtolower((string)($job['bahan_dari'] ?? '')) === 'pelanggan';
$accentColor = $isBahanPelanggan ? [190, 40, 40] : [26, 58, 122];
$infoFillColor = $isBahanPelanggan ? [255, 232, 232] : [240, 244, 255];
$infoDrawColor = $isBahanPelanggan ? [230, 120, 120] : [180, 200, 240];
$hasItemNotes = false;
foreach ($items as $item) {
    $jenis = strtolower((string)($item['jenis'] ?? $item['type'] ?? ''));
    if (trim((string)($item['catatan'] ?? $item['notes'] ?? '')) !== '' || in_array($jenis, ['tangga', 'stair', 'stairs'], true)) {
        $hasItemNotes = true;
        break;
    }
}

// Parse design_file (array of image URLs or base64 data URLs)
$images = json_decode($job['desain_referensi'] ?? '[]', true) ?: [];
$images = QuotationMalReference::filterReferenceGallery($images, $job['ukuran_items'] ?? null);

// ─── GENERATE PDF ──────────────────────────────────────────────────────────
define('FPDF_FONTPATH', __DIR__ . '/fpdf/font/');
require_once __DIR__ . '/fpdf/fpdf.php';

class DraftPDF extends FPDF {
    private $orderNum = '';
    private $accentColor = [26, 58, 122];

    function setOrderNum($n) { $this->orderNum = $n; }
    function setAccentColor(array $rgb) { $this->accentColor = $rgb; }

    function Header() {
        $this->SetFillColor($this->accentColor[0], $this->accentColor[1], $this->accentColor[2]);
        $this->Rect(0, 0, 210, 28, 'F');
        $this->SetFont('Arial', 'B', 16);
        $this->SetTextColor(255, 255, 255);
        $this->SetXY(10, 6);
        $this->Cell(0, 8, 'DRAFT DESAIN', 0, 1, 'L');
        $this->SetFont('Arial', '', 9);
        $this->SetXY(10, 15);
        $this->Cell(0, 6, 'Barokah CNC Madura  |  ' . $this->orderNum, 0, 1, 'L');
        $this->SetTextColor(0, 0, 0);
        $this->SetY(32);
    }

    function Footer() {
        $this->SetY(-12);
        $this->SetFont('Arial', 'I', 8);
        $this->SetTextColor(150, 150, 150);
        $this->Cell(0, 6, 'Draft Desain - Harap dikonversi ke vector sebelum diproses   |   Hal. ' . $this->PageNo(), 0, 0, 'C');
    }
}

$pdf = new DraftPDF('P', 'mm', 'A4');
$pdf->setOrderNum($job['order_number']);
$pdf->setAccentColor($accentColor);
$pdf->SetMargins(12, 32, 12);
$pdf->SetAutoPageBreak(true, 18);
$pdf->AddPage();

// ── INFO ORDER ────────────────────────────────────────────────────────────
// Info box: 4 data rows × 6mm + header 9mm + padding = ~38mm
$pdf->SetFillColor($infoFillColor[0], $infoFillColor[1], $infoFillColor[2]);
$pdf->SetDrawColor($infoDrawColor[0], $infoDrawColor[1], $infoDrawColor[2]);
$pdf->Rect(12, 32, 186, 38, 'FD');

// Title row
$pdf->SetFont('Arial', 'B', 11);
$pdf->SetTextColor($accentColor[0], $accentColor[1], $accentColor[2]);
$pdf->SetXY(16, 34);
$pdf->Cell($isBahanPelanggan ? 116 : 0, 7, ic($job['job_name']), 0, 1);
if ($isBahanPelanggan) {
    $pdf->SetFillColor(190, 40, 40);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetDrawColor(150, 20, 20);
    $pdf->SetXY(134, 34);
    $pdf->Cell(58, 7, 'BAHAN DARI PELANGGAN', 1, 1, 'C', true);
}

// Data grid: 4 rows × 2 columns
$pdf->SetFont('Arial', '', 9);
$lW = 32; $v1W = 55; $v2W = 0; // label, val-left, val-right (fills remaining)
$xL = 16; $xR = 103;
$rows = [
    ['No. Order', $job['order_number'],         'Material',     ic($materialDesc)],
    ['Pelanggan', ic($job['customer_name']),    'Sales',        ic($salesLabel)],
    ['Alamat',    ic($job['customer_address'] ?? '-'), 'Status Bahan', ic($bahanStatus)],
    ['Telepon',   $phoneMasked,                  'Deadline',     fmtDate($job['deadline'])],
];
$y = 43;
foreach ($rows as $row) {
    $pdf->SetXY($xL, $y);
    $pdf->SetTextColor(100, 100, 100); $pdf->Cell($lW, 5, $row[0] . ':', 0, 0);
    $pdf->SetTextColor(20, 20, 20);   $pdf->Cell($v1W, 5, $row[1], 0, 0);
    $pdf->SetTextColor(100, 100, 100); $pdf->Cell($lW, 5, $row[2] . ':', 0, 0);
    $pdf->SetTextColor(20, 20, 20);   $pdf->Cell(0, 5, $row[3], 0, 1);
    $y += 6;
}

// ── TABEL UKURAN ──────────────────────────────────────────────────────────
$pdf->SetY(74);
$pdf->SetFont('Arial', 'B', 10);
$pdf->SetTextColor($accentColor[0], $accentColor[1], $accentColor[2]);
$pdf->Cell(0, 6, 'Detail Ukuran', 0, 1);

$cols = $hasItemNotes
    ? ['No' => 8, 'Panjang (cm)' => 32, 'Lebar/Tinggi (cm)' => 38, 'Tebal (mm)' => 25, 'QTY' => 14, 'Catatan' => 69]
    : ['No' => 10, 'Panjang (cm)' => 46, 'Lebar/Tinggi (cm)' => 52, 'Tebal (mm)' => 42, 'QTY' => 36];

$pdf->SetFillColor($accentColor[0], $accentColor[1], $accentColor[2]);
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('Arial', 'B', 8);
$pdf->SetDrawColor(200, 200, 200);
foreach ($cols as $h => $w) {
    $pdf->Cell($w, 7, $h, 1, 0, 'C', true);
}
$pdf->Ln();

$pdf->SetFont('Arial', '', 8);
$pdf->SetTextColor(30, 30, 30);
$fill = false;
foreach ($items as $i => $item) {
    $pdf->SetFillColor($fill ? 245 : 255, $fill ? 247 : 255, $fill ? 255 : 255);
    // Caption: kolom catatan tangga membawa keenam kode profil untuk pemeriksaan ukuran produksi.
    $jenis = strtolower((string)($item['jenis'] ?? $item['type'] ?? ''));
    $isTangga = in_array($jenis, ['tangga', 'stair', 'stairs'], true);
    $catatanRaw = trim((string)($item['catatan'] ?? $item['notes'] ?? ''));
    if ($isTangga) {
        $arah = strtolower((string)($item['arah_tangga'] ?? $item['arah'] ?? 'kanan')) === 'kiri' ? 'kiri' : 'kanan';
        $profile = [];
        foreach (['AB' => 'stair_ab', 'AT' => 'stair_at', 'BC' => 'stair_bc', 'CD' => 'stair_cd', 'DT' => 'stair_dt', 'DA' => 'stair_da'] as $code => $field) {
            $value = $item[$field] ?? 0;
            if ((float)$value > 0) $profile[] = $code . ' ' . rtrim(rtrim(number_format((float)$value, 2, ',', ''), '0'), ',') . 'cm';
        }
        $captionTangga = 'Tangga, naik ' . $arah . (count($profile) >= 5 ? ', ' . implode(', ', $profile) : '');
        $catatanRaw = trim($captionTangga . ($catatanRaw !== '' ? ' - ' . $catatanRaw : ''));
    }
    $catatan = ic($catatanRaw);
    $pdf->Cell($cols['No'], 6, $i + 1, 1, 0, 'C', $fill);
    $pdf->Cell($cols['Panjang (cm)'], 6, number_format((float)($item['panjang'] ?? 0), 1), 1, 0, 'C', $fill);
    $pdf->Cell($cols['Lebar/Tinggi (cm)'], 6, number_format((float)($item['lebar']   ?? 0), 1), 1, 0, 'C', $fill);
    $pdf->Cell($cols['Tebal (mm)'], 6, number_format((float)($item['tebal']   ?? 0), 1), 1, 0, 'C', $fill);
    $pdf->Cell($cols['QTY'], 6, $item['qty'] ?? 1, 1, 0, 'C', $fill);
    if ($hasItemNotes) {
        $pdf->Cell($cols['Catatan'], 6, $catatan, 1, 1, 'L', $fill);
    } else {
        $pdf->Ln();
    }
    $fill = !$fill;
}

// ── CATATAN ORDER ────────────────────────────────────────────────────────
if (!empty($job['notes'])) {
    $pdf->Ln(4);
    $pdf->SetFont('Arial', 'B', 10);
    $pdf->SetTextColor(26, 58, 122);
    $pdf->Cell(0, 6, 'Catatan / Keterangan', 0, 1);
    $pdf->SetFont('Arial', '', 9);
    $pdf->SetTextColor(40, 40, 40);
    $pdf->SetFillColor(255, 252, 230);
    $pdf->SetDrawColor(220, 180, 0);
    $pdf->MultiCell(0, 5, ic($job['notes']), 1, 'L', true);
}

// ── GAMBAR REFERENSI (LINKS) ──────────────────────────────────────────────
// Read public base_url from wa-config.json
$waConf   = [];
$confPath = __DIR__ . '/wa-config.json';
if (file_exists($confPath)) {
    $waConf = json_decode(file_get_contents($confPath), true) ?: [];
}
$baseUrl = rtrim($waConf['base_url'] ?? 'http://192.168.1.254:3003', '/');

// Collect public URLs for design images already saved by send-draft.php
$designLinks = [];
$designDir   = __DIR__ . '/designs/reference';
$imgExts     = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
$orderSlug   = preg_replace('/[^A-Za-z0-9\-]/', '-', $job['order_number']);
for ($n = 1; $n <= count($images); $n++) {
    foreach ($imgExts as $ext) {
        $fname = $orderSlug . '-' . $n . '.' . $ext;
        if (file_exists($designDir . '/' . $fname)) {
            $designLinks[] = $baseUrl . '/designs/reference/' . $fname;
            break;
        }
    }
}

if (!empty($designLinks)) {
    $pdf->Ln(6);
    $pdf->SetFont('Arial', 'B', 10);
    $pdf->SetTextColor(26, 58, 122);
    $pdf->Cell(0, 6, 'Gambar / Desain Referensi', 0, 1);
    $pdf->Ln(1);

    $pdf->SetFont('Arial', '', 8);
    $pdf->SetTextColor(100, 100, 100);
    $pdf->MultiCell(0, 4, ic('Buka link di bawah ini pada browser untuk melihat gambar referensi:'), 0, 'L');
    $pdf->Ln(2);

    foreach ($designLinks as $idx => $link) {
        $label = 'Gambar Referensi ' . ($idx + 1);
        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(40, 40, 40);
        $pdf->Cell(0, 5, $label, 0, 1);

        $pdf->SetFont('Arial', 'U', 9);
        $pdf->SetTextColor(0, 0, 200);
        $pdf->Write(5, $link, $link);
        $pdf->Ln(7);
    }
}

// ── TANDA TANGAN ─────────────────────────────────────────────────────────
$pdf->Ln(8);
$pdf->SetFont('Arial', '', 8);
$pdf->SetTextColor(100, 100, 100);
$pdf->SetDrawColor(180, 180, 180);
$pdf->Line(12, $pdf->GetY(), 85, $pdf->GetY());
$pdf->Line(125, $pdf->GetY(), 198, $pdf->GetY());
$pdf->SetXY(12, $pdf->GetY() + 2);
$pdf->Cell(73, 5, 'Admin / Finance', 0, 0, 'C');
$pdf->SetX(125);
$pdf->Cell(73, 5, 'Desainer', 0, 1, 'C');

// ─── OUTPUT ───────────────────────────────────────────────────────────────
$filename = preg_replace('/[^A-Za-z0-9\-]/', '_', $job['order_number']) . '.pdf';
$pdf->Output('I', $filename);
