<?php
// Start php -S 127.0.0.1:8828 tools/qa-shops-api.php first, then run php tools/qa-shops.php.
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../site/app/lib/bootstrap.php';
require APP_DIR.'/lib/mp_content.php';
ini_set('display_errors','1');
ini_set('memory_limit','512M');
function check(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);}
$base='http://127.0.0.1:'.(int)($argv[1] ?? 8828);
$dir=sys_get_temp_dir().'/avtom-mp-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create fixture directory');
register_shutdown_function(static function () use ($dir) {
  $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
  rmdir($dir);
});
$GLOBALS['CFG']=array_replace($GLOBALS['CFG'],['data_dir'=>$dir,'site_url'=>'https://avto-m.example',
  'wb_content_api'=>$base,'wb_prices_api'=>$base,'wb_public_price_api'=>$base.'/display','ozon_api'=>$base,'ymarket_api'=>$base,'mp_auto_fingerprint'=>false]);
$seed=new PDO('sqlite:'.$dir.'/avtom.sqlite');db_migrate($seed,0);unset($seed);
$catId=q_ins('categories',['name'=>'Газовые упоры багажника','slug'=>'gazovye-upory-bagazhnika']);
$brand=q_ins('brands',['name'=>'Stellox','slug'=>'stellox']);
$photo=q_ins('photos',['file'=>'fixture.webp']);
$rule=avito_cat_rules()[$catId];
$leaf=avito_leaves()[$rule['leaf']];
$rule['choose']=array_column(array_map(fn($f)=>['tag'=>$f['tag'],'value'=>$f['values'][0]],$leaf['choose']),'value','tag');
setting_save('avito_cats',[$catId=>$rule]);
$field=static fn($tag,$label,$req=false)=>['tag'=>$tag,'label'=>$label,'feed_format'=>['xml'],
  'content'=>[['field_type'=>'input','data_type'=>'string','required'=>$req]]];
setting_save('avito_field_schemas',[$leaf['slug']=>['at'=>now(),'fields'=>[
  $field('TNVED','ТН ВЭД',true),$field('OKPD2','ОКПД 2',true),$field('Certificate','Номер сертификата'),
  $field('Declaration','Номер декларации'),$field('PartNumber','Номер',true),$field('OriginalNumber','Номер оригинала',true),
]]]);
avito_settings_save(['mode'=>'all','address'=>'Москва, Тестовая улица, 1','contact_method'=>'В сообщениях']);
avito_settings_save(['no_wb'=>'site','mode'=>'all','contact_method'=>'В сообщениях','address'=>'Москва, Тестовая улица, 1']);
$other=shop_create('mp','Второй магазин');
foreach ([1=>0,2=>$other] as $n=>$id) {
  shop_select('mp',$id);
  setting_save('mp_api',['wb_token'=>"wb-$n",'ozon_client_id'=>"90$n",'ozon_api_key'=>"ozon-$n",'ymarket_business_id'=>"80$n",'ymarket_token'=>"ymarket-$n"]);
  setting_save('wb_sales_attempt',time());
}
foreach ([1,2] as $pass) {
  check(shop_queue_all()===2,'Expected both stores in queue');
  echo mp_run_shops(true),"\n";
  foreach(shop_list('mp') as $id=>$name) {
    shop_select('mp',$id);
    $report=setting_raw('mp_content_last');
    check(count($report['sources'])===3 && array_sum(array_column($report['sources'],$pass===1?'created':'matched'))===3,json_encode($report,JSON_UNESCAPED_UNICODE));
  }
  shop_select('mp',0);
  check((int)q_val('SELECT count(*) FROM products')===6,'count mismatch');
  foreach(avito_catalog(null,true) as $row) {
    $sku=$row['p']['sku'];
    [$code,$n]=explode('-',$sku);
    $price=['WB'=>1000,'OZON'=>2000,'YMARKET'=>3000][$code]+(int)$n;
    check($row['in_feed'] && $row['ad']['Price']===$price && $row['ad']['TNVED']==='8708990000' && $row['ad']['OKPD2']==='29.32.30.000',
      $sku.' '.json_encode([$row['problems'],$row['reason']??'', $row['price'],$row['ad']],JSON_UNESCAPED_UNICODE));
  }
  $feed=avito_feed_build();
  $xml=simplexml_load_file($feed['file']);
  $ids=array_map('strval',$xml->xpath('//Ad/Id'));
  check(count(array_unique($ids))===6 && count($ids)===6,'wrong combined feed');
  if ($pass===2) check($ids===$previous,'IDs changed after repeated sync');
  $previous=$ids;
}
echo "OK: 2 WB, 2 Ozon, 2 Yandex stores, scheduled twice, 6 distinct prices, photos, code pairs and stable IDs in common XML\n";
