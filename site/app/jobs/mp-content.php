<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/lib/bootstrap.php';
require_once APP_DIR . '/lib/mp_content.php';
if (in_array('--enable-auto', $argv, true)) setting_save('mp_content_auto', true);
backup_auto();
$last = setting_raw('mp_content_last');
$requested = setting_raw('mp_content_requested');
if (!$requested && setting_raw('mp_content_auto') === false) exit;
if (!$requested && isset($last['catalog_import']) && strtotime($last['at']) > time() - 86400) {
  $lastPrices = setting_raw('mp_prices_last_run');
  if (time() - max((int)($lastPrices['at'] ?? 0), strtotime($last['at'])) < 3600) exit;
  $lock = fopen(cfg('data_dir').'/mp-content.lock','c');
  if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) exit;
  try {
    $errors = [];
    mp_refresh_prices(mp_api_settings(),$errors);
    setting_save('mp_prices_last_run',['at'=>time(),'errors'=>$errors]);
  } finally { fclose($lock); }
  exit;
}
$report = mp_import_content();
if ($requested && $report['status'] !== 'busy') q('DELETE FROM settings WHERE key=? AND value=?', ['mp_content_requested', json_encode($requested)]);
