<?php
/**
 * Авито по расписанию (из командной строки хостинга), раз в час:
 *   php /путь/к/сайту/app/jobs/avito.php
 * Пересобирает файл для Авито, готовит фото, обновляет профиль и статусы объявлений.
 * Ошибки связи пишутся в журнал раздела «Авито» и повторяются при следующем запуске.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/lib/bootstrap.php';
require_once APP_DIR.'/lib/job_budget.php';
$statusesOnly=in_array('--statuses-only',$argv,true);
if (!market_job_begin($statusesOnly ? 60 : 0)) { echo "busy\n"; exit; }
// Standalone status poll, even for manual catalogues. Never fall through to sending.
if ($statusesOnly) {
  echo shop_run('avito',static function() {
    $result=avito_poll_statuses();
    if (str_starts_with($result,'checked ') && empty(setting_raw('avito_sync')['live_error'])) {
      try { avito_inbound_table(); }
      catch (Throwable $e) { avito_log('Сверка описаний по таблице Авито отложена до следующей проверки.','warning'); }
    }
    if (($result==='recent' || str_starts_with($result,'checked ')) && empty(setting_raw('avito_sync')['live_error'])) {
      try {
        require_once APP_DIR.'/lib/avito_stock.php';
        avito_stock_poll('avito_api');
      } catch (Throwable $e) { log_err('Авито. Проверка отметки о нескольких штуках отложена.'); }
    }
    return $result;
  }),"\n";
  exit;
}
if (array_slice($argv,1)===['--verified-new']) {
  require_once APP_DIR.'/lib/mp_content.php';
  echo shop_run('avito',static function() {
    if (!setting_raw('avito_new_verified')) return '';
    try {
      $result=avito_new_verified_job();
      $note=match($result) {
        'cooldown'=>'Ожидаем следующего разрешённого запуска.',
        'waiting for status review','waiting for previous upload'=>'Ждём завершения загрузки и сверки статусов.',
        'no new items'=>'Нет готовых новых товаров WB.',
        ''=>'Отправка недоступна.',
        default=>'Запрос отправлен. Проверьте результат в истории Авито.',
      };
    } catch(Throwable $e) {
      $note=avito_human_error($e);avito_log('Новые товары WB. '.$note,'warning');$result='waiting';
    }
    setting_save('avito_new_last',['at'=>now(),'message'=>$note]);
    return $result;
  }),"\n";
  exit;
}
if (array_diff(array_slice($argv,1),['--metrics','--dispatch'])) exit(64);
if (in_array('--dispatch', $argv, true)) {
  try {
    if ($result = shop_run("avito","avito_dispatch")) echo 'avito: ' . $result . "\n";
  } catch (Throwable $error) {
    avito_log('Автозапуск: ' . avito_human_error($error), 'error');
    fwrite(STDERR, 'Авито: ' . avito_human_error($error) . "\n");
    exit(1);
  }
  exit;
}

try { require_once APP_DIR.'/lib/photo_scan.php'; $scan=gallery_scan_pending(120,[],15); echo 'photo scan: '.($scan['ready']??0)."\n"; } catch(Throwable $e){ log_err('photo scan cron: '.$e->getMessage()); }
echo shop_run('avito','avito_cron'), "\n";
