<?php
// Start php -S 127.0.0.1:8821 tools/qa-market-api.php first, then run php tools/qa-market.php.
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../site/app/lib/bootstrap.php';
require APP_DIR.'/lib/mp_content.php';
ini_set('display_errors','1');
ini_set('memory_limit','512M');
function check(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);}
$base='http://127.0.0.1:8821';
$dir=sys_get_temp_dir().'/avtom-mp-'.bin2hex(random_bytes(8));
if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create fixture directory');
register_shutdown_function(static function () use ($dir) {
  $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
  rmdir($dir);
});
$GLOBALS['CFG']=array_replace($GLOBALS['CFG'],['data_dir'=>$dir,'site_url'=>'https://avto-m.example',
  'wb_content_api'=>$base,'wb_prices_api'=>$base,'ozon_api'=>$base,'ymarket_api'=>$base,'mp_auto_fingerprint'=>false]);
$seed=new PDO('sqlite:'.$dir.'/avtom.sqlite');db_migrate($seed,0);unset($seed);
$catId=q_ins('categories',['name'=>'Газовые упоры багажника','slug'=>'fixture-struts']);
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
setting_save('mp_api',['wb_token'=>'fixture','ozon_client_id'=>'fixture','ozon_api_key'=>'fixture','ymarket_business_id'=>'33','ymarket_token'=>'fixture']);
setting_save('wb_sales_attempt',time());
$sites=[];
db()->beginTransaction();
foreach(['WB','OZ','YM'] as $prefix) for($i=1;$i<=1000;$i++){
  $sku=$prefix.'-'.$i;
  $id=q_ins('products',['sku'=>$sku,'name'=>'Газовый упор '.$sku,'slug'=>strtolower($sku),'published'=>1,'category_id'=>$catId,'brand_id'=>$brand,'oem'=>'OEM-'.$sku]);
  if($prefix==='WB') mp_link_set($id,'wb','https://www.wildberries.ru/catalog/'.(100000+$i).'/detail.aspx');
  q_ins('product_photos',['product_id'=>$id,'photo_id'=>$photo]);
  $sites[$sku]=$id;
}
db()->commit();
avito_items(array_values($sites));
q('UPDATE avito_items SET price_fixed=400');
$report=mp_import_content();
foreach(['WB','Ozon','Яндекс Маркет'] as $market) {
 check(($report['sources'][$market]['received']??0)===1000 && $report['sources'][$market]['matched']===1000, json_encode($report['errors'],JSON_UNESCAPED_UNICODE));
}
$catalog=avito_catalog(null,true);
check(count($catalog)===3000,'catalog count');
foreach($catalog as $row){
  $p=$row['p'];
  check(count($p['_mp_sources'])===1 && $row['in_feed'], 'catalog missing data '.$p['sku'].' '.implode('; ',$row['problems']));
  $docs=product_public_documents($p);
  $fields=product_public_specs($p);
  check(count($docs)===1 && $fields['trade-tnved'][1]==='8708990000' && $fields['trade-okpd2'][1]==='29.32.30.000','public mismatch: '.$p['sku']);
}
$wbLast=mp_product_payloads($sites['WB-1000'],'wb')['wb']['card']['data'];
check($wbLast['extraField']['fixture']===1000,'last raw Wildberries field lost');
$ymLast=mp_product_sources([$sites['YM-1000']])[$sites['YM-1000']]['ymarket'];
check(!$ymLast['attributes_complete'] && !$ymLast['documents_complete'] && count($ymLast['documents'])===1, 'card-only Yandex data incomplete');
$feed=avito_feed_build();
$xml=simplexml_load_file($feed['file']);
check($feed['count']===3000 && count($xml->Ad)===3000,'XML count');
$seen=[];
foreach($xml->Ad as $ad){
  $id=(string)$ad->Id;
  check(!isset($seen[$id]),'duplicate id');
  $seen[$id]=true;
  $sku=(string)$ad->PartNumber;
  check(isset($sites[$sku]) && (string)$ad->OriginalNumber==='OEM-'.$sku,'SKU or OEM mismatch');
  check((string)$ad->TNVED==='8708990000' && (string)$ad->OKPD2==='29.32.30.000','export code mismatch');
  check(str_ends_with((string)$ad->Certificate,'29151') || str_ends_with((string)$ad->Declaration,'29152'),'export missing document');
}
echo "OK: imported 1000 WB, 1000 Ozon, 1000 Yandex API products; 3000 public cards and 3000 unique Avito XML entries\n";

$GLOBALS['CFG']['ozon_api']=$base.'/partial';
$errors=[];
$rows=iterator_to_array(mp_ozon_content(['ozon_client_id'=>'fixture','ozon_api_key'=>'fixture'],$errors));
if(count($rows)!==1000 || !str_contains(implode(' ',$errors),'1 из 1000') || !str_contains(implode(' ',$errors),'fixture outage'))throw new Exception(json_encode($errors));
foreach($rows as $row)if($row[11] || $row[12] || !in_array('ЕАЭС RU Д-TEST.AA01.29152',array_column($row[10]['documents'],'number')) || !$row[10]['codes']['OKPD2'])throw new Exception('partial data missing');
echo "OK: 1000 partial products with document and OKPD2 after 503, truncated first document and 4 short pages for second\n";
