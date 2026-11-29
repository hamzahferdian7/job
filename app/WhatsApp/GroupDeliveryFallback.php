<?php

/**
 * Caption: grup operasional boleh beralih dari sesi pemilik nota ke WA Utama
 * agar pesan tim tetap masuk, tanpa pernah memakai identitas sales lain.
 */
function draftGroupSessionCandidates(?string $ownerSession): array
{
    $sessions = [trim((string)$ownerSession), 'main'];
    return array_values(array_unique(array_filter($sessions, static fn(string $session): bool => $session !== '')));
}
