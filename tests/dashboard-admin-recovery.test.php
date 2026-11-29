<?php
declare(strict_types=1);

use App\Identity\DashboardAdminRecovery;
use App\Identity\DashboardRecoveryMailer;

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Identity/DashboardAdminRecovery.php';
require_once dirname(__DIR__) . '/app/Identity/DashboardRecoveryMailer.php';

/** Caption: tes menolak berjalan tanpa DB fixture karena pengujian mengubah password dan status OTP. */
if (getenv('BCM_RECOVERY_FIXTURE') !== '1' || DB_NAME !== 'DashboardAdminRecoveryFixture' || DB_HOST !== 'localhost') {
    throw new RuntimeException('Gunakan database DashboardAdminRecoveryFixture pada MySQL lokal yang terisolasi.');
}
$pdo = getDB(false);
$pdo->exec('CREATE TABLE DashboardUsers (id INT PRIMARY KEY, username VARCHAR(80), password_hash VARCHAR(255), permissions JSON, updated_at DATETIME) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE AdminInfo (user_id INT PRIMARY KEY, plain_pw VARCHAR(100)) ENGINE=InnoDB');
$pdo->prepare('INSERT INTO DashboardUsers VALUES (?, ?, ?, ?, NOW())')
    ->execute([1, 'admin-otp-fixture', password_hash('password-awal-fixture', PASSWORD_DEFAULT), '["job_admin"]']);
$pdo->exec("INSERT INTO AdminInfo VALUES (1, 'legacy-fixture')");
DashboardAdminRecovery::installSchema($pdo);
$service = new DashboardAdminRecovery($pdo, 'admin-otp-fixture', 'only-for-admin-recovery-fixture');

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function denied(callable $action, int $status): void
{
    try { $action(); } catch (DomainException $error) {
        verify($error->getCode() === $status, 'Status penolakan tidak sesuai.');
        return;
    }
    throw new RuntimeException('Operasi pemulihan seharusnya ditolak.');
}

/** Caption: transport tes menangkap kode di memori dan tidak mengirim pesan keluar. */
$code = '';
$capture = static function (string $sent) use (&$code): void { $code = $sent; };
$requestId = $service->issue($capture);
verify((bool)preg_match('/^[0-9]{8}$/D', $code), 'Format OTP email harus 8 digit.');
$stored = $pdo->query('SELECT code_mac, request_hash, sent FROM DashboardAdminRecovery')->fetch();
verify($stored['code_mac'] !== $code && $stored['request_hash'] !== $requestId && (int)$stored['sent'] === 1,
    'Kode dan ID permintaan harus disimpan dalam bentuk hash.');
denied(fn() => $service->issue($capture), 429);

$input = ['requestId' => $requestId, 'code' => $code, 'password' => 'password-baru-fixture', 'confirm' => 'password-baru-fixture'];
denied(fn() => $service->reset(['confirm' => 'tidak-cocok'] + $input), 422);
denied(fn() => $service->reset(['code' => $code === '00000000' ? '99999999' : '00000000'] + $input), 422);
$service->reset($input);
verify(password_verify($input['password'], $pdo->query('SELECT password_hash FROM DashboardUsers')->fetchColumn()), 'Password baru gagal disimpan.');
verify((int)$pdo->query('SELECT COUNT(*) FROM AdminInfo')->fetchColumn() === 0, 'Salinan password lama masih tersimpan.');
denied(fn() => $service->reset($input), 409);

$pdo->exec('UPDATE DashboardAdminRecovery SET next_request=0');
$input['requestId'] = $service->issue($capture);
$input['code'] = $code;
$pdo->exec('UPDATE DashboardAdminRecovery SET expires_at=0');
denied(fn() => $service->reset($input), 409);
$pdo->exec('UPDATE DashboardAdminRecovery SET next_request=0');
$input['requestId'] = $service->issue($capture);
$wrongCode = $code === '00000000' ? '99999999' : '00000000';
for ($i = 0; $i < 5; $i++) denied(fn() => $service->reset(['code' => $wrongCode] + $input), 422);
denied(fn() => $service->reset(['code' => $code] + $input), 409);
$pdo->exec('UPDATE DashboardAdminRecovery SET next_request=0');
denied(fn() => $service->issue($capture), 429);

$pdo->exec('UPDATE DashboardAdminRecovery SET window_start=0');
try {
    $service->issue(static function (): never { throw new RuntimeException('SMTP fixture menolak email'); });
    throw new LogicException('Gagal SMTP seharusnya menghentikan terbitnya kode.');
} catch (RuntimeException $error) {
    verify($error->getMessage() === 'SMTP fixture menolak email', 'Kegagalan SMTP harus diteruskan.');
}
verify((int)$pdo->query('SELECT sent FROM DashboardAdminRecovery')->fetchColumn() === 0, 'Kode dengan pengiriman gagal tidak boleh aktif.');
try {
    new DashboardRecoveryMailer('smtp://localhost:587', 'fixture', '', 'sender@example.test', 'owner@example.test');
    throw new LogicException('Konfigurasi SMTP kosong seharusnya ditolak.');
} catch (RuntimeException $error) {
    verify($error->getMessage() === 'Pengirim OTP belum dikonfigurasi.', 'SMTP tidak boleh menandai pengirim kosong sebagai siap.');
}
echo "dashboard-admin-recovery: kode sekali pakai, kedaluwarsa, batas kirim/coba, dan gagal SMTP lulus\n";
