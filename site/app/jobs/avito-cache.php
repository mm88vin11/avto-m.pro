<?php
/**
 * Prepare the first page of one Avito shop in the background. No seller
 * request, XML generation, publishing, status changes or cache of HTML.
 */
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
$opt=array_slice($argv,1);
$shop=null;
foreach($opt as $arg) {
  if ($arg==='--metrics') continue;
  if ($shop===null && preg_match('/^--shop=(0|[1-9][0-9]{0,8})$/D',$arg,$m)) { $shop=(int)$m[1]; continue; }
  $shop=null;
  break;
}
if ($shop===null) {
  fwrite(STDERR,"php app/jobs/avito-cache.php --shop=0 [--metrics]\n");
  exit(64);
}
umask(0077);
require dirname(__DIR__).'/lib/bootstrap.php';
require_once APP_DIR.'/lib/job_budget.php';
require_once APP_DIR.'/admin/list-cache.php';
if (!market_job_begin()) { echo "busy\n"; exit(75); }
$file=cfg('data_dir').'/avtom.sqlite';
if (!is_file($file)) { fwrite(STDERR,"Нет базы сайта.\n"); exit(1); }
$check=new PDO('sqlite:'.$file,null,null,[PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
if ((int)$check->query('PRAGMA user_version')->fetchColumn()!==DB_SCHEMA_VERSION ||
    $check->query("SELECT 1 FROM settings WHERE key='seed.photos_pending'")->fetchColumn()) {
  fwrite(STDERR,"Сначала завершите обновление сайта.\n"); exit(75);
}
unset($check);
db()->exec('PRAGMA query_only=ON');
if (!isset(shop_list('avito')[$shop])) { fwrite(STDERR,"Кабинет не найден.\n"); exit(1); }
shop_select('avito',$shop);
if (empty(setting_raw('avito')['feed_key']) ||
    q_val('SELECT 1 FROM products p LEFT JOIN avito_items a ON a.product_id=p.id WHERE a.product_id IS NULL LIMIT 1')) {
  echo "Сначала откройте кабинет Авито для назначения постоянных ID.\n"; exit(75);
}
$before=q_val('SELECT token FROM catalog_generation WHERE id=1');
$start=hrtime(true);
$page=admin_avito_page(['q'=>'','st'=>'','cat'=>0,'sort'=>''],1);
$elapsed=(hrtime(true)-$start)/1e6;
if ($before!==q_val('SELECT token FROM catalog_generation WHERE id=1')) {
  echo "Каталог изменился во время расчёта.\n"; exit(75);
}
// Read via the normal cache path so signature, store, and document expiry
// follow the exact rules used by the next interactive request.
$cached=admin_avito_page(['q'=>'','st'=>'','cat'=>0,'sort'=>''],1,static function() {
  fwrite(STDERR,"Кэш не записан или истёк. Повторите проверку.\n");
  exit(75);
});
if ($before!==q_val('SELECT token FROM catalog_generation WHERE id=1')
    || $cached[2]!==$page[2] || array_keys($cached[5])!==array_keys($page[5])) {
  fwrite(STDERR,"Каталог изменился перед проверкой кэша.\n"); exit(75);
}
printf("shop=%d count=%d page=%d elapsed=%.1fms\n",$shop,$page[2],count($page[5]),$elapsed);
