<?php
// Included only by the isolated offline commerce runner.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
require_once APP_DIR.'/commerce/preflight.php';
$savedConfig=$GLOBALS['CFG']['commerce'];
$savedUser=$GLOBALS['avtom_admin_user']??null;
$savedSession=$_SESSION??[];
$savedQuery=$_GET;
$jobs=q_val('SELECT COUNT(*) FROM cm_job');
$marketplace=setting_global('mp_api');
$secret='fixture-secret-'.bin2hex(random_bytes(9));
$adapter='https://fixture-adapter.example.invalid/private';
$execute=static function(array $request){
    return cm_admin_action($request+['revision'=>cm_conn_read()['revision']],'QA');
};
db()->beginTransaction();
try{
    $_SESSION['csrf']='test-only';
    $GLOBALS['CFG']['commerce']=[
        'test'=>true,'network'=>false,'mail'=>false,'storefront'=>false,
        'http'=>static function(){throw new LogicException('No HTTP during setup');},
        'channels'=>['wb.0'=>['warehouse'=>73,'categories'=>[999=>['category'=>73]]]],
        'payments'=>['yoo'=>['shop'=>'42','secret'=>'fallback-value','sandbox'=>true],
            'ozon'=>['url'=>$adapter,'hosts'=>['payment.example.invalid']]],
        'suppliers'=>['vendor'=>['url'=>$adapter,'enabled'=>false]],
        'ai'=>['url'=>$adapter,'enabled'=>false]
    ];
    $general=['task'=>'conn_general','hold_minutes'=>0,'supplier_interval'=>'900','offer_ttl'=>'3600'];
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];
    reject(fn()=>$execute($general));
    reject(fn()=>cm_connections_action($general,'QA'));
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    reject(fn()=>$execute(['task'=>'conn_unsupported']));
    reject(fn()=>$execute(['network'=>'1']+$general));
    reject(fn()=>$execute(['hold_minutes'=>'14']+$general));
    reject(fn()=>$execute(['supplier_interval'=>60]+$general));
    reject(fn()=>$execute(['mail'=>'1']+$general));
    $v1=cm_conn_read()['revision'];
    $execute(['hold_minutes'=>30,'confirm'=>1]+$general);
    check(cm_cfg('hold_minutes')===30&&cm_cfg('supplier_interval')===900&&cm_cfg('offer_ttl')===3600);
    reject(fn()=>$execute(['revision'=>$v1]+$general));
    $GLOBALS['CFG']['commerce']['network_lock']=true;
    reject(fn()=>$execute(['network'=>'1','confirm'=>1]+$general));
    $GLOBALS['CFG']['commerce']['network_lock']=false;
    $execute(['mail'=>1,'network'=>1,'storefront'=>1,'confirm'=>1]+$general);
    check(cm_cfg('network')===true&&cm_cfg('mail')===true&&cm_cfg('storefront')===true);
    $GLOBALS['CFG']['commerce']['network_lock']=true;
    check(cm_cfg('network')===false);
    $execute($general);
    $GLOBALS['CFG']['commerce']['network_lock']=false;
    check(cm_cfg('network')===false);
    $channel=['task'=>'conn_channel','key'=>'wb.0','warehouse'=>'100','since'=>date('Y-m-d\TH:i:s',time()-900),'order'=>1,'stock'=>1,'confirm'=>1];
    reject(fn()=>$execute(['key'=>'wb.999999']+$channel));
    reject(fn()=>$execute(['confirm'=>0]+$channel));
    reject(fn()=>$execute(['since'=>'']+$channel));
    reject(fn()=>$execute(['since'=>'2025-02-30T12:00']+$channel));
    reject(fn()=>$execute(['since'=>date('Y-m-d\TH:i',time()+3600)]+$channel));
    reject(fn()=>$execute(['warehouse'=>0]+$channel));
    reject(fn()=>$execute(['key'=>'avito.0','publish'=>1]+$channel));
    $execute($channel);
    $feed=cm_feed('wb',0);
    check($feed['warehouse']===100&&$feed['order']===true&&$feed['stock']===true&&!$feed['publish']);
    check($feed['since']===strtotime($channel['since'])&&$feed['categories'][999]['category']===73);
    $shop=q_ins('integration_shops',['name'=>'Test connector','kind'=>'mp']);
    $execute(['key'=>"ozon.$shop",'warehouse'=>'1020003080073000']+$channel);
    check(cm_feed('ozon',$shop)['warehouse']===1020003080073000);
    reject(fn()=>$execute(['key'=>"ozon.$shop",'warehouse'=>'9223372036854775808']+$channel));
    reject(fn()=>$execute(['key'=>"ym.$shop",'campaign'=>333]+$channel));
    $execute(['key'=>"ym.$shop",'campaign'=>333,'stock'=>0]+$channel);
    check(cm_feed('ym',$shop)['campaign']===333&&cm_feed('wb',0)['warehouse']===100);
    reject(fn()=>$execute(['key'=>"avito.$shop"]+$channel));
    $execute(['key'=>'avito.0','review'=>1,'reply'=>1]+$channel);
    check(cm_feed('avito',0)['reply']&&!cm_feed('avito',0)['publish']&&!cm_feed('avito',0)['question']);
    $local=q_val('SELECT id FROM categories LIMIT 1');
    $category=['task'=>'conn_category','local'=>$local,'key'=>'ozon.0','category'=>42,'type'=>8,'defaults'=>'{"attributes":[]}'];
    reject(fn()=>$execute(['defaults'=>'[]']+$category));
    reject(fn()=>$execute(['defaults'=>'{"url":"example"}']+$category));
    reject(fn()=>$execute(['type'=>0]+$category));
    $execute($category);
    check(cm_feed('ozon',0)['categories'][$local]===['category'=>42,'type'=>8,'defaults'=>['attributes'=>[]]]);
    reject(fn()=>$execute(['task'=>'conn_remove_category']+$category));
    $execute(['task'=>'conn_remove_category','confirm'=>1]+$category);
    check(!isset(cm_cfg('channels')['ozon.0']['categories'][$local]));
    $payment=['task'=>'conn_payment','key'=>'yoo','sandbox'=>1,'sbp'=>1];
    reject(fn()=>$execute(['enabled'=>1]+$payment));
    reject(fn()=>$execute(['credential'=>'not-an-array']+$payment));
    reject(fn()=>$execute(['credential'=>['secret'=>"bad\r\nheader"]]+$payment));
    reject(fn()=>$execute(['credential'=>['secret'=>$secret],'remove_secret'=>1]+$payment));
    $execute(['credential'=>['secret'=>$secret],'enabled'=>1,'confirm'=>1]+$payment);
    $encrypted=q_val('SELECT value FROM settings WHERE key=?',[CM_CONN_KEY]);
    check(!str_contains($encrypted,$secret)&&!str_contains($encrypted,'credential'));
    $execute(['credential'=>['secret'=>'']]+$payment);
    check(cm_cfg('payments')['yoo']['secret']===$secret&&cm_cfg('payments')['yoo']['shop']==='42');
    check(cfg('commerce')['payments']['yoo']['secret']==='fallback-value'&&cm_cfg('http') instanceof Closure);
    $execute(['remove_secret'=>1]+$payment);
    check(cm_cfg('payments')['yoo']['secret']==='');
    $execute(['task'=>'conn_payment','key'=>'yandex','credential'=>['merchant'=>$secret,'key'=>$secret],'sandbox'=>1]);
    $execute(['task'=>'conn_payment','key'=>'ozon','credential'=>['token'=>$secret],'enabled'=>1,'confirm'=>1]);
    check(cm_cfg('payments')['ozon']['url']===$adapter&&cm_cfg('payments')['ozon']['hosts']===['payment.example.invalid']);
    $route=['task'=>'conn_delivery','key'=>'new-ozon','point_id'=>101,'shipment_method_id'=>8,'price'=>'251,90','limit'=>399,
        'credential'=>['client'=>$secret,'secret'=>$secret],'label'=>'ПВЗ № 101','enabled'=>1,'confirm'=>1];
    reject(fn()=>$execute(['driver'=>'other']+$route));
    reject(fn()=>$execute(['confirm'=>0]+$route));
    reject(fn()=>$execute(['price'=>'-20']+$route));
    $execute($route);
    check(cm_cfg('delivery')['ozon-101']['price']==='251.90'&&cm_cfg('delivery')['ozon-101']['driver']==='ozon-delivery');
    reject(fn()=>$execute($route));
    $execute(['task'=>'conn_delivery','key'=>'express','class'=>'courier','label'=>'Курьер','address'=>'Город, улица, дом','contact'=>'Склад',
        'phone'=>'+79000000000','price'=>0,'credential'=>['token'=>$secret],'enabled'=>1,'confirm'=>1]);
    check(cm_cfg('delivery')['express']['sender']['contact']['name']==='Склад');
    $vendor=['task'=>'conn_supplier','key'=>'vendor','label'=>'Запчасти','enabled'=>1,'credential'=>['token'=>$secret],'confirm'=>1];
    reject(fn()=>$execute(['key'=>'unknown']+$vendor));
    reject(fn()=>$execute(['url'=>'https://example.invalid/']+$vendor));
    $execute($vendor);
    check(cm_cfg('suppliers')['vendor']['url']===$adapter);
    reject(fn()=>$execute(['rest'=>['host'=>'other.example.invalid']]+$vendor));
    $rest=['host'=>'fixture-adapter.example.invalid','header'=>'X-Api-Key','request'=>['sku'=>'article','brand'=>'make'],
        'rows'=>['data','items'],'fields'=>['sku'=>'item.no','brand'=>'factory','title'=>'caption','cost'=>'purchase',
        'currency'=>'unit','qty'=>'available','days'=>'lead']];
    $api=&$GLOBALS['CFG']['commerce']['suppliers']['vendor'];
    $api['rest']=$rest;
    reject(fn()=>cm_supplier_rest_config(['url'=>'https://other.example.invalid/']+$api));
    reject(fn()=>cm_supplier_rest_config(['url'=>'http://fixture-adapter.example.invalid/']+$api));
    reject(fn()=>cm_supplier_rest_config(['rest'=>['header'=>'Host']+$rest]+$api));
    reject(fn()=>cm_supplier_rest_config(['rest'=>['fields'=>['cost'=>'value']]+$rest]+$api));
    $supplier=cm_supplier(['name'=>'REST test','tiers'=>'0=50','delay'=>0,'connector'=>'vendor']);
    $part=['item.no'=>'001/X&Y','factory'=>'ABC','caption'=>'Фильтр','purchase'=>'55,30','unit'=>'RUB','available'=>4,'lead'=>2];
    $reply=['data'=>['items'=>[['factory'=>'XYZ']+$part,$part]]];
    $requests=[];
    $GLOBALS['CFG']['commerce']['http']=static function($method,$url,$headers,$body)use(&$requests,&$reply){
        $requests[]=[$method,$url,$headers,$body];return $reply;
    };
    $offer=cm_supplier_load($supplier,'001/x&y','abc');
    check(q_val('SELECT cost FROM cm_offer WHERE id=?',[$offer])===5530);
    check($requests[0]===['GET',$adapter.'?article=001%2FX%26Y&make=ABC',['X-Api-Key: '.$secret],null]);
    $reply=['data'=>['items'=>[$part,$part]]];
    reject(fn()=>cm_supplier_load($supplier,'001/X&Y','ABC'));
    $reply=['data'=>['items'=>[['unit'=>'EUR','purchase'=>99]+$part]]];
    reject(fn()=>cm_supplier_load($supplier,'001/X&Y','ABC'));
    reject(fn()=>cm_supplier_load($supplier,'001/X&Y','OTHER'));
    check(q_val('SELECT cost FROM cm_offer WHERE id=?',[$offer])===5530);
    $api['rest']=['method'=>'POST','header'=>'Authorization','rows'=>[]]+$rest;
    $reply=['purchase'=>66]+$part;
    check(cm_supplier_load($supplier,'001/X&Y','ABC')===$offer&&q_val('SELECT cost FROM cm_offer WHERE id=?',[$offer])===6600);
    check(end($requests)===['POST',$adapter,['Authorization: Bearer '.$secret],['article'=>'001/X&Y','make'=>'ABC']]);
    $api['rest']['host']='other.example.invalid';
    $count=count($requests);
    reject(fn()=>cm_supplier_load($supplier,'001/X&Y','ABC'));
    check(count($requests)===$count);
    $api['rest']=$rest;
    unset($api);
    $GLOBALS['CFG']['commerce']['http']=static function(){throw new LogicException('No HTTP during setup');};
    $ai=['task'=>'conn_ai','model'=>'model/test','credential'=>['key'=>$secret],'enabled'=>1,'confirm'=>1];
    reject(fn()=>$execute(['url'=>$adapter]+$ai));
    reject(fn()=>$execute(['hosts'=>[]]+$ai));
    $execute($ai);
    check(cm_cfg('ai')['model']==='model/test'&&cm_cfg('ai')['url']===$adapter);
    check(setting_global('mp_api')===$marketplace&&$jobs===q_val('SELECT COUNT(*) FROM cm_job'));
    $output=cm_json(cm_preflight()).cm_json(q_all("SELECT * FROM cm_event WHERE event='Настройки продаж'"));
    check(!str_contains($output,$secret)&&!str_contains($output,$adapter));
    $_GET=['section'=>'payments','key'=>'yandex'];
    ob_start();
    try{require APP_DIR.'/commerce/admin_connections.php';}finally{$html=ob_get_clean();}
    check(str_contains($html,'credential[merchant]')&&!str_contains($html,$secret)&&!str_contains($html,$adapter));
    $execute(['enabled'=>0]+$ai);
    $execute(['enabled'=>0]+$vendor);
    check(cm_cfg('ai')===[]&&!isset(cm_cfg('suppliers')['vendor']));
    // Authentication failure must close all functions, even if the base file enables them.
    $GLOBALS['CFG']['commerce']['network']=true;
    $bytes=base64_decode(setting_global(CM_CONN_KEY),true);
    $bytes[13]=$bytes[13]^"\x01";
    setting_save(CM_CONN_KEY,base64_encode($bytes));
    reject(fn()=>cm_conn_read(true));
    check(cm_cfg('network')===false&&cm_cfg('payments',[])===[]&&in_array(CM_CONN_ERROR,cm_preflight()['notes'],true));
    reject(fn()=>$execute($general));
}finally{
    db()->rollBack();
    unset($GLOBALS['cm_conn_cache'],$GLOBALS['avtom_settings_cache'][CM_CONN_KEY]);
    $GLOBALS['CFG']['commerce']=$savedConfig;
    $GLOBALS['avtom_admin_user']=$savedUser;
    $_SESSION=$savedSession;
    $_GET=$savedQuery;
}
