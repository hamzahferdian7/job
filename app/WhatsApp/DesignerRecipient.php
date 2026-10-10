<?php

/**
 * Caption: identitas awal Desainer BCM disediakan sebagai nilai aman saat
 * pengaturan lama belum mempunyai kolom tujuan khusus untuk Joko.
 */
const BCM_DESIGNER_JOKO = [
    'name' => 'Joko',
    'number' => '6285236812882',
];

/**
 * Caption: mode penerima hanya mengenal grup desain dan tujuan Desainer BCM
 * dari config server; payload browser tidak pernah boleh membawa nomor bebas.
 */
function draftDesignerRecipient(string $mode, string $groupNumber, ?string $bcmDesignerNumber = null): array
{
    $normalizedMode = strtolower(trim($mode));
    if ($normalizedMode === '' || $normalizedMode === 'group') {
        return [
            'mode' => 'group',
            'name' => 'grup desainer',
            'number' => trim($groupNumber),
            'session' => null,
            'requires_reference' => true,
        ];
    }

    if ($normalizedMode === 'joko') {
        // Caption: null menandai config versi lama dan mendapat default Joko;
        // string kosong dari form tetap kosong agar operator menerima peringatan.
        $configuredNumber = $bcmDesignerNumber === null
            ? BCM_DESIGNER_JOKO['number']
            : trim($bcmDesignerNumber);
        return [
            'mode' => 'joko',
            'name' => BCM_DESIGNER_JOKO['name'],
            'number' => $configuredNumber,
            'requires_reference' => false,
        ];
    }

    throw new InvalidArgumentException('Tujuan pengiriman draft tidak dikenal.');
}
