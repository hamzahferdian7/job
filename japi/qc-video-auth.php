<?php
declare(strict_types=1);

http_response_code(403);
if (!isset($_SERVER['BCM_QC_REQUEST'])) exit;
require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/TikTok/QcVideoAccess.php';
if (QcVideoAccess::valid($_SERVER['BCM_QC_REQUEST'])) http_response_code(204);
