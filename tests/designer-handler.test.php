<?php

require_once dirname(__DIR__) . '/app/Design/DesignerHandler.php';

use App\Design\DesignerHandler;

function handlerAssert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

/** Caption regresi: semua variasi riwayat kirim ke Joko tetap masuk tanggung jawab Desainer BCM. */
$direct = DesignerHandler::fromDraftRouteNote('Kirim ke Joko (Desainer BCM) via WA sales pemilik nota');
$handoff = DesignerHandler::fromDraftRouteNote('WA sales offline; WA Utama menitipkan draft untuk diteruskan ke Joko');
handlerAssert($direct['key'] === DesignerHandler::DESIGNER_BCM, 'Kiriman langsung Joko harus menjadi Desainer BCM.');
handlerAssert($handoff['display'] === 'Desainer BCM (Joko)', 'Fallback Joko harus mempertahankan nama pelaksana saat ini.');

/** Caption default operasional: kiriman grup dan riwayat kosong ditangani Irfan. */
$group = DesignerHandler::fromDraftRouteNote('Detail order dan referensi dikirim ke grup desain');
$legacy = DesignerHandler::fromDraftRouteNote(null);
handlerAssert($group['key'] === DesignerHandler::IRFAN, 'Kiriman grup desain harus ditangani Irfan.');
handlerAssert($legacy['display'] === 'Irfan', 'Job lama tanpa riwayat tujuan harus tetap memiliki penanggung jawab.');

echo "designer-handler: Joko menjadi Desainer BCM, selainnya menjadi Irfan\n";
