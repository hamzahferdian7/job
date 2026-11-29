<?php
declare(strict_types=1);

use App\Identity\DashboardAdminRecovery;
use App\Identity\DashboardPasskeys;
use App\Identity\DashboardRecoveryMailer;

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/app/Identity/DashboardAdminRecovery.php';
require_once __DIR__ . '/app/Identity/DashboardPasskeys.php';
require_once __DIR__ . '/app/Identity/DashboardRecoveryMailer.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

/** Caption: keluaran publik hanya memuat status, tanpa kode, alamat, atau detail relay. */
function adminRecoveryJson(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        throw new DomainException('Metode tidak didukung.', 405);
    }
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    $body = $type === 'application/json' && is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true) : null;
    if (!is_array($body)) {
        throw new DomainException('Permintaan pemulihan tidak valid.', 400);
    }
    $action = $body['action'] ?? '';
    if ($action !== 'request' && $action !== 'reset') {
        throw new DomainException('Muat ulang Dashboard untuk memakai pemulihan melalui email.', 410);
    }
    $party = DashboardPasskeys::relyingParty($jobCfg('JOB_PASSKEY_ORIGIN'));
    if (!$party || $party['authority'] !== strtolower($_SERVER['HTTP_HOST'] ?? '')
        || $party['origin'] !== ($_SERVER['HTTP_ORIGIN'] ?? '')) {
        throw new DomainException('Buka Dashboard dari alamat HTTPS resmi untuk memulihkan password.', 403);
    }
    $account = $jobCfg('JOB_ADMIN_RECOVERY_USERNAME');
    $recipient = $jobCfg('JOB_ADMIN_RECOVERY_EMAIL');
    if ($account === '' || strlen(JWT_SECRET) < 32 || JWT_SECRET === 'change-me-long-random-secret') {
        throw new RuntimeException('Akun atau kunci pemulihan belum dikonfigurasi.');
    }
    $mailer = new DashboardRecoveryMailer($jobCfg('JOB_ADMIN_RECOVERY_SMTP_URL'), $jobCfg('JOB_ADMIN_RECOVERY_SMTP_USERNAME'),
        $jobCfg('JOB_ADMIN_RECOVERY_SMTP_PASSWORD'), $jobCfg('JOB_ADMIN_RECOVERY_SMTP_FROM'), $recipient);
    $recovery = new DashboardAdminRecovery(getDB(false), $account, JWT_SECRET);
    if ($action === 'request') {
        adminRecoveryJson(['requestId' => $recovery->issue($mailer->send(...))]);
    }
    $recovery->reset($body);
    adminRecoveryJson(['ok' => true]);
} catch (DomainException $error) {
    adminRecoveryJson(['error' => $error->getMessage()], $error->getCode());
} catch (Throwable $error) {
    // Jangan catat respons dari relay, karena dapat berisi tujuan, konfigurasi, atau isi pesan.
    error_log('[dashboard-admin-recovery] ' . get_class($error) . ' (' . $error->getCode() . ')');
    adminRecoveryJson(['error' => 'Pengiriman kode pemulihan belum tersedia. Hubungi pengelola Dashboard.'], 503);
}
