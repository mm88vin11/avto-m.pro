<?php
/**
 * Optional single queue for CLI cron. No args = help, no database, no network.
 * --live can change the public catalogue and feeds. --publish is an additional
 * explicit opt-in for Avito profile actions on a configured automatic account.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$options = array_slice($argv,1);
if (!in_array('--live',$options,true) || array_diff($options,['--live','--publish','--metrics'])) {
  fwrite(STDERR, "Рабочий запуск изменяет каталог сайта. Для проверки без записи используйте tools/avito-audit.php.\n".
    "php app/jobs/sync.php --live [--publish] [--metrics]\n");
  exit(64);
}
require dirname(__DIR__).'/lib/bootstrap.php';
require_once APP_DIR.'/lib/job_budget.php';
require_once APP_DIR.'/lib/mp_content.php';
require_once APP_DIR.'/lib/photo_scan.php';
require_once APP_DIR.'/lib/sync_queue.php';
if (!market_job_begin()) { echo "busy\n"; exit; }
$status=market_sync_queue(in_array('--publish',$options,true));
try {
  require_once APP_DIR.'/lib/mp_rating_queue.php';
  $ratings=mp_rating_queue_step();
  if ($ratings!=='') echo $ratings,"\n";
} catch (Throwable $error) {
  fwrite(STDERR,"Не удалось обновить оценки магазина.\n");
}
exit($status);
