<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/lib/bootstrap.php';
require_once APP_DIR.'/lib/job_budget.php';
if (!market_job_begin()) { echo "busy\n"; exit; }
require_once APP_DIR . '/lib/mp_content.php';
if (!in_array('--requested-only',$argv,true)) {
  if (in_array('--enable-auto', $argv, true)) setting_save('mp_content_auto', true);
  require_once APP_DIR.'/lib/inbox.php';
  $eventsLock=fopen(cfg('data_dir').'/notifications.lock','c');
  if ($eventsLock && flock($eventsLock,LOCK_EX|LOCK_NB)) {
    try { inbox_sync(); setting_save('inbox_status',''); } catch(Throwable $e) { setting_save('inbox_status',$e->getMessage()); }
    try { deliver_admin_events(); } catch(Throwable $e) { log_err('Уведомления: '.$e->getMessage()); }
    fclose($eventsLock);
  }
  shop_run('mp',static function(){ mp_refresh_ratings(); });
  backup_auto();
}
echo mp_run_shops(in_array('--requested-only',$argv,true));
