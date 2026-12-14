<?php
// Start php -S 127.0.0.1:8821 tools/qa-market-api.php first, then run php tools/qa-market.php.
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__.'/../site/app/lib/bootstrap.php';
require APP_DIR.'/lib/mp_content.php';
ini_set('display_errors','1');
ini_set('memory_limit','512M');
function check(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);}
$base='http://127.0.0.1:'.(int)($argv[1] ?? 8821);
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
q("UPDATE avito_items SET price_fixed=400 WHERE product_id IN (SELECT id FROM products WHERE sku NOT LIKE 'WB-%')");
$report=mp_import_content();
foreach(['WB','Ozon','Яндекс Маркет'] as $market) {
 check(($report['sources'][$market]['received']??0)===1000 && $report['sources'][$market]['matched']===1000, json_encode($report['errors'],JSON_UNESCAPED_UNICODE));
}
$catalog=avito_catalog(null,true);
check(count($catalog)===3000,'catalog count');
foreach($catalog as $row){
  $p=$row['p'];
  check(count($p['_mp_sources'])===1 && $row['in_feed'], 'catalog missing data '.$p['sku'].' '.implode('; ',$row['problems']));
  if (str_starts_with($p['sku'],'WB-')) {
    check($row['price']['wb']===1234.0 && $p['site_offer']['current']===1234,'WB price missing: '.$p['sku']);
  }
  $docs=product_public_documents($p);
  $fields=product_public_specs($p);
  check(count($docs)===1 && $fields['trade-tnved'][1]==='8708990000' && $fields['trade-okpd2'][1]==='29.32.30.000','public mismatch: '.$p['sku']);
}
require_once APP_DIR.'/admin/list-cache.php';
admin_avito_list();
$listed = admin_avito_list();
check(count($listed)===3000, 'admin list count');
foreach ($catalog as $id=>$entry) {
  $listRow = $listed[$id];
  check($listRow['st']===avito_status($entry) && $listRow['price']==$entry['price'] &&
    $listRow['ad']['Title']===$entry['ad']['Title'] && $listRow['oem_info']===$entry['oem_info'] &&
    $listRow['ad']['TNVED']===$entry['ad']['TNVED'] && $listRow['ad']['OKPD2']===$entry['ad']['OKPD2'],
    'cached list mismatch: '.$id);
}
unset($listed);
echo "OK: 3000 cached statuses, prices, titles, OEM and classification codes match full catalogue\n";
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
  if (str_starts_with($sku,'WB-')) check((int)$ad->Price===$catalog[$sites[$sku]]['price']['price'] && (int)$ad->Price>0, 'WB XML price missing');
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

$new=0;
foreach (['NEW-1','RENAMED-1'] as $offer) {
  $new=mp_resolve_product('wb','2537000001',$offer,'https://www.wildberries.ru/catalog/2537000001/detail.aspx')['id'];
  $facts=mp_product_facts(['Код ТН ВЭД'=>['8708990000'],'ОКПД 2'=>['29.32.30.000']]);
  mp_fill_card($new,$offer,'Газовый упор','Газовые упоры багажника','wb','https://www.wildberries.ru/catalog/2537000001/detail.aspx',
    'Hyundai Tucson (JM) SUV 2004-2010',[],['https://basket-01.wbbasket.ru/vol1/part1/2537000001/images/big/1.webp'],'Stellox','2537000001',false,'Автозапчасти',$facts);
  $first ??= $new;
  check($new && $first===$new, 'Renamed product duplicated');
}
$errors=[];
mp_refresh_prices(['wb_token'=>'fixture','ozon_client_id'=>'','ymarket_token'=>''],$errors);
$latest=products_all(true,true,[$new])[$new];
check($latest['site_offer']['current']===1234 && avito_wb_price($latest,setting_raw('mp_display_prices'),[])===1234.0, 'New WB listing lost price after rename');
check(count(avito_cars($latest))===1, 'New listing fitment missing');
check((int)q_val('SELECT COUNT(*) FROM products')===3001,'Duplicate after rename');
echo "OK: new WB product, nmID over 32-bit signed range, targeted price lookup and seller SKU change\n";

$regular=['listing_id'=>'2537000001','current'=>1700,'old'=>null,'kind'=>'seller'];
$snap=['wb'=>['items'=>['2537000001'=>$regular],'archive'=>['listings'=>['2537000001'=>[
  'listing_id'=>'2537000001','current'=>1200,'old'=>1400,'kind'=>'promotion',
]]]]];
check(avito_wb_price($latest,$snap,[])===1700.0,'Expired discount displaced current seller price');
check(avito_wb_price($latest,$snap,['wb'=>['kind'=>'verified','current'=>1550]])===1550.0,'Manual price lost priority');
setting_save('mp_api',['wb_regular'=>'0']);
check(avito_wb_price($latest,$snap,[])===null,'Seller price opt-out ignored');
setting_save('mp_api',['promotion'=>'0']);
check(avito_wb_price($latest,$snap,[])===1700.0,'Regular WB price incorrectly depends on promotions');
$latest['links']['wb']='https://www.wildberries.ru/catalog/555555/detail.aspx';
check(avito_wb_price($latest,$snap,[])===null,'Conflicting nmID accepted');
echo "OK: current, manual, optional and conflicting WB prices\n";

$mainFeed=avito_feed_file();
$mainHash=hash_file('sha256',$mainFeed);
$mainUrl=avito_feed_url();
$second=shop_create('mp','Тест WB');
shop_select('mp',$second);
check(mp_api_settings()['wb_token']==='' && !setting_raw('mp_content_last'),'settings leak');
$GLOBALS['CFG']['wb_content_api']=$GLOBALS['CFG']['wb_prices_api']=$base.'/second';
setting_save('mp_api',['wb_token'=>'second']);
setting_save('wb_sales_attempt',time());
setting_save('mp_content_requested',['id'=>'second']);
$run=mp_run_shops(true);
shop_select('mp',$second);
check(!setting_raw('mp_content_requested') && (setting_raw('mp_content_last')['sources']['WB']['created']??0)===1,'Queue failure '.$run.json_encode(setting_raw('mp_content_last'),JSON_UNESCAPED_UNICODE));
$id=(int)q_val("SELECT id FROM products WHERE sku='SECOND-ITEM'");
$cards=products_all(true,true,[$id,$new]);
check($cards[$id]['site_offer']['current']===5678 && $cards[$new]['site_offer']['current']===1234,'WB prices crossed stores');
check(avito_codes($cards[$id])['pair']===['TNVED'=>'8708990000','OKPD2'=>'29.32.30.000'],'Nested product codes');
$repeat=mp_import_content();
check($repeat['sources']['WB']['matched']===1 && !$repeat['sources']['WB']['created'],'Second import duplicated item');
shop_select('mp',0);
$before=setting_raw('mp_display_prices')['wb'];
$errors=[];
mp_refresh_prices(['ymarket_business_id'=>'33','ymarket_token'=>'fixture','wb_token'=>'','ozon_client_id'=>''],$errors);
check(setting_raw('mp_display_prices')['wb']===$before,'Yandex-only sync replaced WB');
try {mp_resolve_product('wb','2537000002','SECOND-ITEM','https://www.wildberries.ru/catalog/2537000002/detail.aspx'); throw new RuntimeException('Cross-shop rebind');}
catch(DomainException $ok){}
echo "OK: second WB store, nested codes, scheduled import, repeat import, independent prices, cross-shop conflict, Yandex-only refresh\n";

$other=shop_create('avito','Второй кабинет');
shop_select('avito',$other);
check(!avito_settings()['enabled'] && !avito_configured() && !setting_raw('avito_token') && avito_feed_url()!==$mainUrl,'Avito defaults');
check(!q_val('SELECT COUNT(*) FROM avito_items'),'New account inherited listing state');
avito_settings_save(['address'=>'Москва, Тестовая улица, 2','contact_method'=>'В сообщениях']);
$testId=$sites['WB-1'];
avito_items([$testId]);
q('UPDATE avito_items SET test=1,price_fixed=1745 WHERE product_id=?',[$testId]);
avito_log('SECOND');
$feed2=avito_feed_build();
check($feed2['count']===1 && $feed2['file']!==$mainFeed && str_contains(file_get_contents($feed2['file']),'<Price>1745</Price>'),'Secondary XML '.json_encode($feed2));
check(avito_feed_fresh(),'Secondary feed cache cold');
shop_select('avito',0);
check(hash_file('sha256',$mainFeed)===$mainHash && avito_feed_url()===$mainUrl && !q_val("SELECT count(*) FROM avito_log WHERE text='SECOND'"),'Main feed or history overwritten');
check((int)q_val('SELECT price_fixed FROM avito_items WHERE product_id=?',[$testId])!==1745,'Selection leaked to main');
avito_touch();
shop_select('avito',$other);
check(!avito_feed_fresh(),'Secondary feed not invalidated');
echo "OK: Avito accounts isolate settings, history, item selection, XML file, prices and URL, shared catalog invalidates both feeds\n";
