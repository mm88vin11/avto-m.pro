<?php
// Offline fixture. Never run against an installation.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$oldUser=$GLOBALS['avtom_admin_user']??null;
$session=$_SESSION??[];$get=$_GET;$post=$_POST;$cfg=$GLOBALS['CFG']['commerce'];
db()->beginTransaction();
try{
    $owner=['role'=>'owner','name'=>'Тест','id'=>15];
    $manager=['role'=>'manager','name'=>'Менеджер','id'=>16,'permissions'=>'["commerce"]'];
    $GLOBALS['avtom_admin_user']=$owner;
    $_SESSION=['csrf'=>'test'];$_POST=[];
    $secret='fixture-'.cm_id();
    $api=['token'=>$secret,'url'=>'https://vendor.example.invalid/offer',
        'rest'=>['host'=>'vendor.example.invalid','fields'=>array_combine(array_keys(CM_SUPPLIER_FIELDS),array_keys(CM_SUPPLIER_FIELDS))]];
    $GLOBALS['CFG']['commerce']=['test'=>true,'network'=>false,'suppliers'=>['s56'=>$api]];
    $cfg56=&$GLOBALS['CFG']['commerce'];
    cm_conn_read(true);
    $supplier=cm_supplier(['name'=>'Тест расписания','tiers'=>'0=50','visible'=>1,'delay'=>1,'connector'=>'s56']);
    $other=cm_supplier(['name'=>'Тест без расписания','tiers'=>'0=50','visible'=>1,'delay'=>0]);
    $data=['sku'=>'00-56/К','brand'=>'ВОСТОК','title'=>'Упор багажника','qty'=>15,'days'=>1,'cost'=>700];
    for($i=0;$i<103;$i++)cm_offer($supplier,['brand'=>'ДРУГОЙ-'.$i]+$data);
    $source=cm_offer($supplier,$data);
    $pair=cm_public_offers('00-56/к','восток');
    check(count(cm_public_offers('00-56/К'))===100);
    check(count($pair)===1&&$pair[0]['id']===$source&&$pair[0]['eta']===2);
    check(cm_request_offer($source)===$pair[0]);
    check(!array_intersect(array_keys($pair[0]),['supplier','cost','tiers','fields','name','connector','description','supplier_slot']));
    check(cm_public_offers('00-56/К','ВОСТОК-2')===[]);
    check(cm_public_offers('0056К','ВОСТОК')===[]);
    q_upd('cm_supplier',['visible'=>0],$supplier);
    reject(fn()=>cm_request_offer($source));
    q_upd('cm_supplier',['visible'=>1],$supplier);
    $save=fn($changes=[])=>cm_admin_action($changes+['supplier'=>$supplier,'task'=>'supplier_review_calendar','revision'=>0,
        'enabled'=>'1','week'=>array_fill(0,5,'1'),'cutoff'=>'14:00','departure'=>'16:30','workdays'=>1,
        'holidays'=>"2027-01-04\n2027-01-05",'working'=>'2027-01-02'],'Склад');
    $GLOBALS['avtom_admin_user']=$manager;
    reject(fn()=>$save());
    $GLOBALS['avtom_admin_user']=$owner;
    foreach([['cutoff'=>'24:00'],['departure'=>'13:59'],['week'=>[]],['week'=>[7=>1]],['holidays'=>'2027-02-29'],
        ['working'=>'2027-01-05'],['supplier'=>999999],['working'=>str_repeat('2027-01-02 ',161)]] as $v)reject(fn()=>$save($v));
    $save();
    reject(fn()=>$save());
    $slot=fn($date,$days=1,$supplierId=null)=>cm_vendor_slot(['supplier'=>$supplierId??$supplier,'days'=>$days,'delay'=>1],cm_vendor_routes(strtotime($date)));
    $before=$slot('2027-01-01 13:59:59');
    $after=$slot('2027-01-01 14:00:00');
    check($before['arrival']==='2027-01-03'&&$before['dispatch']==='01.01.2027 в 16:30 МСК'&&$before['eta']===2);
    check($after['arrival']==='2027-01-07'&&$after['dispatch']==='02.01.2027 в 16:30 МСК'&&$after['eta']===6);
    check($slot('2027-01-03 10:00:00',0)['arrival']==='2027-01-07');
    check($slot('2027-01-01 14:00:00',1,$other)['arrival']==='2027-01-03');
    check($slot('2027-01-01 14:00:00',365)['eta']>365);
    check(cm_supply_offer_stamp(cm_request_offer($source))!==cm_supply_offer_stamp($pair[0]));
    $display=static function($params){
        $_GET=$params;$id=0;$result=[];$sku='';
        ob_start();require APP_DIR.'/commerce/admin_suppliers.php';return ob_get_clean();
    };
    check(str_contains($display(['calendar'=>$supplier]),'Ближайшая отгрузка'));
    $rank=cm_vendor_rank([['supplier'=>$supplier,'days'=>1,'delay'=>1,'cost'=>500,'id'=>1],
        ['supplier'=>$other,'days'=>2,'delay'=>1,'cost'=>600,'id'=>2]],cm_vendor_routes(strtotime('2027-01-01 14:00:00')),true);
    check($rank[0]['id']===2);
    $save(['revision'=>1,'workdays'=>0]);
    check($slot('2027-01-01 14:00:00')['arrival']==='2027-01-04');
    $save(['revision'=>2,'enabled'=>0]);
    check($slot('2027-01-01 14:00:00')['arrival']==='2027-01-03');
    $product=cm_product_draft($source);
    cm_stock($product,0,0,119000,'Склад');
    $alternative=cm_offer($other,['days'=>1,'cost'=>800]+$data);
    $preview=fn()=>cm_admin_action(['task'=>'procurement_preview','deadline'=>date('Y-m-d',strtotime('+14 days')),
        'targets'=>[['sku'=>$data['sku'],'qty'=>2]]],'Склад');
    $accept=fn($plan)=>cm_admin_action(['task'=>'procurement_apply','confirm'=>'1','token'=>$plan['token']],'Склад');
    $p=$preview();
    $save(['revision'=>3,'holidays'=>date('Y-m-d').' '.date('Y-m-d',strtotime('+1 day')),'working'=>'']);
    reject(fn()=>$accept($p));
    $plan=$preview();
    check($plan['procurement']['total']===140000&&$plan['procurement']['comparison']['speed']['sum']===160000);
    check($plan['procurement']['arrival']===cm_request_offer($source)['arrival']);
    $accept($plan);
    $purchase=q_val('SELECT max(id) FROM cm_purchase WHERE supplier=?',[$supplier]);
    $line=q_one('SELECT * FROM cm_purchase_line WHERE purchase=?',[$purchase]);
    check($line['days']===cm_request_offer($source)['eta']&&$line['supplier_slot']!==''&&!cm_wh_changed_terms($purchase));
    $save(['revision'=>4,'enabled'=>0]);
    check(cm_wh_changed_terms($purchase)===1);
    reject(fn()=>cm_wh_purchase_action(['id'=>$purchase,'task'=>'wh_order','rev'=>1],'Склад'));
    cm_wh_purchase_action(['id'=>$purchase,'task'=>'wh_order','rev'=>1,'agreed'=>'1'],'Склад');
    check(q_one('SELECT * FROM cm_purchase_line WHERE purchase=?',[$purchase])===$line);

    $weight=q_ins('attributes',['code'=>'v56-diameter','name'=>'Диаметр для теста','type'=>'number','unit'=>'мм']);
    $mat=q_ins('attributes',['code'=>'v56-mat','name'=>'Состав корпуса для теста','type'=>'text']);
    $secretAttr=q_ins('attributes',['code'=>'v56-hidden','name'=>'Скрытый тест','type'=>'text','in_card'=>0]);
    $reg=q_ins('attributes',['code'=>'v56-reg','name'=>'ОКПД2','type'=>'text']);
    $attrs=['v56-diameter'=>['unit'=>'мм','value'=>'56,8'],'Состав корпуса для теста'=>'Сталь',
        'v56-hidden'=>'секретно','v56-reg'=>'неверный код','photos'=>'https://example.invalid/image.jpg'];
    check(count(cm_vendor_attributes($attrs))===2);
    check(!cm_vendor_attributes(['v56-diameter'=>['unit'=>'см','value'=>20]]));
    check(!cm_vendor_attributes(['v56-diameter'=>['unit'=>'мм','value'=>'6мм']]));
    check(!cm_vendor_attributes([['code'=>'v56-mat','name'=>'Цвет','value'=>'Зелёный']]));
    check(!cm_vendor_attributes(['v56-mat'=>'https://example.invalid/']));
    check(!cm_vendor_attributes(['v56-mat'=>'<img src="data:image/png;base64,AAAA">']));
    check(!cm_vendor_attributes([['code'=>'v56-mat','value'=>'А'],['code'=>'v56-mat','value'=>'Б']]));
    $raw=['sku'=>'00-DRAFT/56','title'=>'<b>Стойка</b>','description'=>'<p>Стальная</p>','currency'=>'RUB',
        'attributes'=>$attrs,'photos'=>['https://example.invalid/image.jpg']]+$data;
    $calls=0;
    $cfg56['http']=static function($method,$url)use(&$raw,&$calls){
        if($method!=='GET'||!str_starts_with($url,'https://vendor.example.invalid/offer?'))throw new LogicException('Unapproved destination');
        ++$calls;return $raw;
    };
    $load=fn()=>cm_supplier_load($supplier,'00-DRAFT/56','ВОСТОК');
    $offer=$load();
    $stored=q_val('SELECT fields FROM cm_supplier_card WHERE offer=?',[$offer]);
    check(count(json_decode($stored,true))===2&&!str_contains($stored,'https')&&!str_contains($stored,$secret));
    $html=$display(['review_offer'=>$offer]);
    check(str_contains($html,'Стальная')&&str_contains($html,'56.8 мм')&&!str_contains($html,$secret)&&!str_contains($html,'<b>Стойка</b>'));
    $review=cm_vendor_card($offer);
    check(count($review['attrs'])===2&&$review['o']['title']==='Стойка');
    $create=fn($values=[])=>cm_admin_action($values+['task'=>'supplier_review_create','offer'=>$offer,'stamp'=>$review['stamp'],
        'confirm'=>'1','attr'=>[$weight=>'1'],'description'=>'1'],'Склад');
    $GLOBALS['avtom_admin_user']=$manager;
    reject(fn()=>cm_vendor_card($offer));
    reject(fn()=>$create());
    $GLOBALS['avtom_admin_user']=$owner;
    reject(fn()=>$create(['attr'=>[$secretAttr=>'1']]));
    reject(fn()=>$create(['stamp'=>'obsolete']));
    reject(fn()=>$create(['confirm'=>'0']));
    $oldScope=cm_supplier_scope('s56',$api);
    $cfg56['suppliers']['s56']['token']='rotated';
    check($oldScope!==cm_supplier_scope('s56',$cfg56['suppliers']['s56']));
    reject(fn()=>$create());
    $cfg56['suppliers']['s56']['token']=$secret;
    check(!q_val('SELECT id FROM products WHERE sku=?',[$raw['sku']]));
    $res=$create();
    $draft=q_val('SELECT id FROM products WHERE sku=?',[$raw['sku']]);
    check($res['redirect']==='/admin/products/'.$draft);
    check(q_one('SELECT name,description,published FROM products WHERE id=?',[$draft])===['name'=>'Стойка','description'=>'Стальная','published'=>0]);
    check(q_all('SELECT attribute_id,value_num FROM product_attrs WHERE product_id=?',[$draft])===[['attribute_id'=>$weight,'value_num'=>56.8]]);
    check(!q_val('SELECT 1 FROM product_photos WHERE product_id=?',[$draft])&&$calls===1);
    check(cm_cost($draft)['cost']===70000);
    check(q_val('SELECT actor FROM cm_supplier_check WHERE product=?',[$draft])==='Склад');
    reject(fn()=>$create());
    cm_offer($supplier,$raw);
    check(!cm_vendor_card($offer)['attrs']);
    $load();
    check(count(cm_vendor_card($offer)['attrs'])===2);
    q_upd('cm_supplier',['connector'=>''],$supplier);
    check(!cm_vendor_card($offer)['attrs']&&$calls===2);
}finally{
    db()->rollBack();
    $GLOBALS['avtom_admin_user']=$oldUser;$GLOBALS['CFG']['commerce']=$cfg;
    $_SESSION=$session;$_GET=$get;$_POST=$post;
    unset($GLOBALS['cm_conn_cache']);
}
