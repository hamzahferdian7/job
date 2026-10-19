<?php

/** Caption kontrak: dua nomor Ferdian wajib tetap memiliki jabatan yang berbeda. */

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Identity/OperationalIdentityRegistry.php';

use App\Identity\OperationalIdentityRegistry;

function operationalIdentityAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$profile = OperationalIdentityRegistry::find('hamzahferdian');
operationalIdentityAssert(is_array($profile), 'Profil M. Hamzah Ferdian N wajib tersedia.');
operationalIdentityAssert($profile['owner_name'] === 'M. Hamzah Ferdian N', 'Nama lengkap pemilik berubah.');
operationalIdentityAssert($profile['primary']['session_id'] === 'main', 'Nomor utama wajib memakai sesi main.');
operationalIdentityAssert($profile['primary']['role'] === 'WA Utama', 'Akhiran 877 wajib berjabatan WA Utama.');
operationalIdentityAssert($profile['primary']['phone_hint'] === '877', 'Petunjuk nomor WA Utama berubah.');
operationalIdentityAssert($profile['secondary']['session_id'] === 'sales1', 'Nomor kedua wajib memakai sesi sales1.');
operationalIdentityAssert($profile['secondary']['role'] === 'Sales 1', 'Akhiran 12285 wajib berjabatan Sales 1.');
operationalIdentityAssert($profile['secondary']['phone_hint'] === '12285', 'Petunjuk nomor Sales 1 berubah.');
operationalIdentityAssert(salesIdentityKey('M. Hamzah Ferdian N') === 'hamzahferdian', 'Nama lengkap wajib memakai identitas rekening Ferdian.');

echo "operational identity: WA Utama 877 dan Sales 1 12285 terpisah\n";
