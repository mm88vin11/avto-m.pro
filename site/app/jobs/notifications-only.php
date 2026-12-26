<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/lib/bootstrap.php';
require_once APP_DIR.'/lib/inbox.php';
$lock = fopen(cfg('data_dir').'/notifications.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;
try {
  try {
    inbox_sync();
    setting_save('inbox_status','');
  } catch (Throwable $e) {
    setting_save('inbox_status',$e->getMessage());
  }
  deliver_admin_events();
} finally { fclose($lock); }
