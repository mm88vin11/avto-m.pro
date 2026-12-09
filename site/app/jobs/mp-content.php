<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/lib/bootstrap.php';
require_once APP_DIR . '/lib/mp_content.php';
if (in_array('--requested-only', $argv, true)) {
  mp_refresh_ratings();
  $requested = setting_raw('mp_content_requested');
  if (!$requested) exit;
  $report = mp_import_content(is_array($requested) && !empty($requested['restore_deleted']), ($requested['source'] ?? '')==='ymarket' ? 'ymarket' : '');
  if (($report['status'] ?? '') !== 'busy') {
    q('DELETE FROM settings WHERE key=? AND value=?', ['mp_content_requested', json_encode($requested)]);
  }
  exit;
}

if (in_array('--enable-auto', $argv, true)) setting_save('mp_content_auto', true);
require_once APP_DIR.'/lib/inbox.php';
$eventsLock=fopen(cfg('data_dir').'/notifications.lock','c');
if ($eventsLock && flock($eventsLock,LOCK_EX|LOCK_NB)) {
  try { inbox_sync(); setting_save('inbox_status',''); } catch(Throwable $e) { setting_save('inbox_status',$e->getMessage()); }
  try { deliver_admin_events(); } catch(Throwable $e) { log_err('Уведомления: '.$e->getMessage()); }
  fclose($eventsLock);
}
mp_refresh_ratings();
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
$report = mp_import_content(is_array($requested) && !empty($requested['restore_deleted']), ($requested['source'] ?? '')==='ymarket' ? 'ymarket' : '');
if ($requested && $report['status'] !== 'busy') q('DELETE FROM settings WHERE key=? AND value=?', ['mp_content_requested', json_encode($requested)]);
