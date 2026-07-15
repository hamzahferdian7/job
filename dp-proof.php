<?php
/**
 * Status Proof API — per-job, per-status thumbnail storage
 * GET  /dp-proof.php?jobId=X         → { proofs: { STATUS_ID: url, ... } }
 * POST /dp-proof.php                 → save { jobId, statusId, url }
 */
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

define('PROOF_INDEX', __DIR__ . '/payment/proof_index.json');

function loadIndex() {
    if (!file_exists(PROOF_INDEX)) return [];
    return json_decode(file_get_contents(PROOF_INDEX), true) ?: [];
}

function saveIndex($data) {
    file_put_contents(PROOF_INDEX, json_encode($data, JSON_PRETTY_PRINT));
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $jobId = (int)($_GET['jobId'] ?? 0);
    if (!$jobId) { echo json_encode(['proofs' => []]); exit; }
    $index = loadIndex();
    $proofs = $index[$jobId] ?? [];
    echo json_encode(['proofs' => $proofs]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $jobId   = (int)($body['jobId'] ?? 0);
    $statusId = preg_replace('/[^A-Z_]/', '', strtoupper($body['statusId'] ?? ''));
    $url      = trim($body['url'] ?? '');
    if (!$jobId || !$statusId || !$url) {
        http_response_code(400); echo json_encode(['error' => 'jobId, statusId, url wajib']); exit;
    }
    $index = loadIndex();
    if (!isset($index[$jobId])) $index[$jobId] = [];
    $index[$jobId][$statusId] = $url; // simpan URL terbaru per status
    saveIndex($index);
    echo json_encode(['success' => true]);
    exit;
}

http_response_code(405); echo json_encode(['error' => 'Method not allowed']);
