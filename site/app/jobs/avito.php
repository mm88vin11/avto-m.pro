<?php
/**
 * Авито по расписанию (из командной строки хостинга), раз в час:
 *   php /путь/к/сайту/app/jobs/avito.php
 * Пересобирает файл для Авито, готовит фото, обновляет профиль и статусы объявлений.
 * Ошибки связи пишутся в журнал раздела «Авито» и повторяются при следующем запуске.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/lib/bootstrap.php';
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
