<?php
declare(strict_types=1);

/** Caption: jalur OCR lama ditutup karena pencatatan otomatis wajib memakai mutasi BRImo. */
http_response_code(410);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['reason' => 'use_brimo_reconciliation']);
