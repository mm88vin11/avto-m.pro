<?php
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__).'/lib/bootstrap.php';
require_once APP_DIR.'/lib/job_budget.php';
if (!market_job_begin()) { echo "busy\n"; exit; }

require APP_DIR.'/lib/photo_scan.php';
echo json_encode(gallery_scan_pending((int)($argv[1] ?? 100))).PHP_EOL;
