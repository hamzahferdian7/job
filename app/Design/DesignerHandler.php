<?php

namespace App\Design;

/** Caption penanggung jawab: tujuan draft awal menentukan desainer yang menangani Nota sampai alur desain selesai. */
final class DesignerHandler
{
    public const IRFAN = 'irfan';
    public const DESIGNER_BCM = 'designer-bcm';

    /** Caption kompatibilitas: riwayat lama ke Joko tetap dikenali sebagai pekerjaan Desainer BCM. */
    public static function fromDraftRouteNote(?string $note): array
    {
        $isDesignerBcm = preg_match('/(?:desainer\s+bcm|\bjoko\b)/iu', (string)$note) === 1;

        if ($isDesignerBcm) {
            return [
                'key' => self::DESIGNER_BCM,
                'label' => 'Desainer BCM',
                'person' => 'Joko',
                'display' => 'Desainer BCM (Joko)',
            ];
        }

        return [
            'key' => self::IRFAN,
            'label' => 'Irfan',
            'person' => 'Irfan',
            'display' => 'Irfan',
        ];
    }
}
