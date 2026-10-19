<?php

namespace App\Identity;

/**
 * Caption identitas: satu pemilik dapat memiliki beberapa nomor dan jabatan,
 * sehingga label perangkat tidak boleh disimpulkan hanya dari nama sales.
 */
final class OperationalIdentityRegistry
{
    private const PROFILES = [
        'hamzahferdian' => [
            'owner_name' => 'M. Hamzah Ferdian N',
            'primary' => [
                'session_id' => 'main',
                'role' => 'WA Utama',
                'phone_hint' => '877',
                'activity_note' => 'Paling sering aktif',
            ],
            'secondary' => [
                'session_id' => 'sales1',
                'role' => 'Sales 1',
                'phone_hint' => '12285',
                'activity_note' => '',
            ],
        ],
    ];

    /** Caption lookup: profil hanya memuat petunjuk nomor, bukan nomor telepon lengkap. */
    public static function find(string $salesIdentityKey): ?array
    {
        return self::PROFILES[$salesIdentityKey] ?? null;
    }
}
