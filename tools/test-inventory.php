<?php
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!cfg('dev')||!cm_cfg('test')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$save=$GLOBALS['CFG']['commerce'];
$oldUser=$GLOBALS['avtom_admin_user']??null;
$oldSession=$_SESSION??[];$oldGet=$_GET;
db()->beginTransaction();
try{
    $cfg=&$GLOBALS['CFG']['commerce'];
    $wh=1020003080073000;
    check(cm_inventory_id((string)$wh)===$wh);
    foreach([0,-1,'001',1.2,true,'9223372036854775808','12x'] as $bad)reject(fn()=>cm_inventory_id($bad));
    $cfg['channels']=['wb.0'=>['stock'=>true,'warehouse'=>51],'ozon.0'=>['stock'=>true,'warehouse'=>$wh],
        'ym.0'=>['stock'=>true,'campaign'=>71],'avito.0'=>['stock'=>true]];
    $api=['wb_token'=>'fixture','ozon_api_key'=>'fixture','ozon_client_id'=>'222','ymarket_business_id'=>'333','ymarket_token'=>'fixture'];
    setting_save('mp_api',$api);
    [$product,$other]=array_column(q_all('SELECT id FROM products WHERE id NOT IN(SELECT product FROM cm_link)
        AND id NOT IN(SELECT product_id FROM avito_items) AND id NOT IN(SELECT product FROM cm_stock) LIMIT 2'),'id');
    cm_stock($product,15,4,10000,'QA');
    cm_stock($other,1,2,5000,'QA');
    $link=fn($product,$market,$remote,$warehouse)=>q_ins('cm_link',compact('product','market','remote','warehouse')+['shop'=>0,'enabled'=>1]);
    $wb=$link($product,'wb','522','51');
    $second=$link($other,'wb','523','51');
    $ozon=$link($product,'ozon','oz-5',(string)$wh);
    $ym=$link($product,'ym','005','71');
    $av=$link($product,'avito','409','');
    q_ins('avito_items',['product_id'=>$product,'ad_id'=>'inv','avito_id'=>409,'avito_status'=>'active']);
    $site=fn()=>q_all('SELECT * FROM cm_stock ORDER BY product');
    $before=$site();
    $n=fn()=>q_val("SELECT COUNT(*) FROM cm_job WHERE kind='stock'");
    $initial=$n();
    $row=fn($id)=>q_one('SELECT * FROM cm_inventory WHERE id=?',[$id]);
    $task=fn($c,$items,$operation='read',$extra=[])=>cm_admin_action(['task'=>'inventory_select','channel'=>$c.'.0',
        'operation'=>$operation,'ids'=>array_fill_keys($items,1)]+$extra,'QA');
    $confirm=fn($token,$ok=1,$group=0)=>cm_admin_action(['task'=>'inventory_confirm','token'=>$token,'confirm'=>$ok,'group_ok'=>$group],'QA');
    $job=fn($id)=>json_decode(q_val('SELECT payload FROM cm_job WHERE uniq=(SELECT job FROM cm_inventory WHERE id=?)',[$id]),true);
    $GLOBALS['avtom_admin_user']=['id'=>3,'role'=>'manager'];
    reject(fn()=>$task('wb',[$wb]));
    $GLOBALS['avtom_admin_user']=['id'=>4,'role'=>'owner'];
    reject(fn()=>$task('wb',[$ozon]));
    reject(fn()=>$task('wb',[]));
    reject(fn()=>$task('wb',[$wb],'preview'));
    $cfg['channels']['wb.0']['warehouse']=52;
    reject(fn()=>$task('wb',[$wb]));
    $cfg['channels']['wb.0']['warehouse']=51;
    q('UPDATE cm_link SET enabled=0 WHERE id=?',[$wb]);reject(fn()=>$task('wb',[$wb]));
    q('UPDATE cm_link SET enabled=1 WHERE id=?',[$wb]);
    $actual=14;$writes=0;
    $wbApi=function($verb,$url,$headers,$body)use(&$actual,&$writes){
        check($url==='https://marketplace-api.wildberries.ru/api/v3/stocks/51');
        if($verb==='PUT'){
            check($body===['stocks'=>[['chrtId'=>522,'amount'=>11]]]);$writes++;return [];
        }
        check($verb==='POST'&&in_array($body['chrtIds'],[[522],[522,523]],true));
        return ['stocks'=>[['chrtId'=>522,'amount'=>$actual]]];
    };
    $cfg['http']=$wbApi;
    $task('wb',[$wb,$second]);
    check($row($wb)['actual']===14&&$row($wb)['site']===11&&$row($second)['actual']===null&&$row($second)['error']!=='');
    reject(fn()=>$task('wb',[$wb,$second],'preview'));
    $cfg['channels']['wb.0']['stock']=false;
    reject(fn()=>$task('wb',[$wb],'preview'));
    $cfg['channels']['wb.0']['stock']=true;
    $cfg['http']=fn()=>['stocks'=>[['chrtId'=>522,'amount'=>1],['chrtId'=>522,'amount'=>2]]];
    reject(fn()=>$task('wb',[$wb]));
    check($row($wb)['actual']===null&&$row($wb)['error']!=='');
    $cfg['http']=fn()=>['stocks'=>[['chrtId'=>9999,'amount'=>10]]];
    reject(fn()=>$task('wb',[$wb]));
    $cfg['http']=fn()=>throw new CmTransient('Временно недоступно');
    reject(fn()=>$task('wb',[$wb]));
    check($row($wb)['error']==='Временно недоступно');
    $cfg['http']=$wbApi;
    $actual=11;$task('wb',[$wb]);reject(fn()=>$task('wb',[$wb],'preview'));
    $actual=14;$task('wb',[$wb]);
    $plan=$task('wb',[$wb],'preview');
    $token=$plan['token'];
    reject(fn()=>$confirm($token,0));reject(fn()=>$confirm('wrong'));
    $actual=15;reject(fn()=>$confirm($token));$actual=14;
    $token=$task('wb',[$wb],'preview')['token'];
    q('UPDATE cm_stock SET revision=revision+1 WHERE product=?',[$product]);
    reject(fn()=>$confirm($token));
    q('UPDATE cm_stock SET revision=revision-1 WHERE product=?',[$product]);
    $token=$task('wb',[$wb],'preview')['token'];
    setting_save('mp_api',['wb_token'=>'other']+$api);
    reject(fn()=>$confirm($token));
    setting_save('mp_api',$api);
    $token=$task('wb',[$wb],'preview')['token'];
    $task('wb',[$wb]);reject(fn()=>$confirm($token));
    q('UPDATE cm_inventory SET checked=1 WHERE id=?',[$wb]);
    reject(fn()=>$task('wb',[$wb],'preview'));
    $task('wb',[$wb]);
    $pending=cm_id();
    cm_queue('stock',$pending,['link'=>$wb,'revision'=>1]);
    reject(fn()=>$task('wb',[$wb],'preview'));
    q('DELETE FROM cm_job WHERE uniq=?',[$pending]);
    $plan=$task('wb',[$wb],'preview');
    check($writes===0&&$n()===$initial);
    $_GET=['channel'=>'wb.0'];
    $render=static function(array $result){ob_start();require APP_DIR.'/commerce/admin_inventory.php';return ob_get_clean();};
    check(str_contains($render([]),'На площадке больше на 3'));
    check(str_contains($render($plan),'Будет 11 шт.'));
    $confirm($plan['token']);
    reject(fn()=>$confirm($plan['token']));
    reject(fn()=>$task('wb',[$wb],'preview'));
    check($writes===0&&$n()===$initial+1);
    $j=$job($wb);
    $actual=0;check(!cm_stock_send($j)&&$writes===0);$actual=14;
    q('UPDATE cm_link SET binding_rev=2 WHERE id=?',[$wb]);
    check(!cm_stock_send($j)&&$writes===0);
    q('UPDATE cm_link SET binding_rev=1 WHERE id=?',[$wb]);
    check(cm_stock_send($j)&&$writes===1);

    $repeat=true;
    $cfg['http']=function($verb,$url,$headers,$body)use($wh,&$repeat,&$writes){
        if(str_ends_with($url,'/v3/product/info/list'))return ['items'=>[['offer_id'=>'oz-5','id'=>100]]];
        if(str_ends_with($url,'/v2/products/stocks')){
            check($body['stocks'][0]===['product_id'=>100,'offer_id'=>'oz-5','stock'=>11,'warehouse_id'=>$wh]);
            $writes++;return ['result'=>[['updated'=>true,'product_id'=>100,'warehouse_id'=>$wh]]];
        }
        check($verb==='POST'&&str_ends_with($url,'/v2/product/info/stocks-by-warehouse/fbs')&&$body['offer_id']===['oz-5']);
        if($body['cursor']===''||$repeat)return ['has_next'=>true,'cursor'=>'token','products'=>[
            ['offer_id'=>'oz-5','product_id'=>100,'warehouse_id'=>5,'free_stock'=>89]]];
        check($body['cursor']==='token');
        return ['has_next'=>false,'products'=>[['offer_id'=>'oz-5','warehouse_id'=>$wh,'product_id'=>100,'present'=>8,'reserved'=>3,'free_stock'=>5]]];
    };
    reject(fn()=>$task('ozon',[$ozon]));
    $repeat=false;$task('ozon',[$ozon]);check($row($ozon)['actual']===5);
    $confirm($task('ozon',[$ozon],'preview')['token']);
    check(cm_stock_send($job($ozon))&&$writes===2);

    q("DELETE FROM cm_inventory_route WHERE shop=0");
    $cfg['http']=fn()=>throw new Exception('A local migration must not call a marketplace.');
    $off=['campaign'=>71,'stock'=>false];$on=['campaign'=>71,'stock'=>true];
    reject(fn()=>cm_inventory_require_ym(0,$off,$on));
    $bareJob=['link'=>$ym,'revision'=>1];
    reject(fn()=>cm_stock_send($bareJob));
    cm_inventory_upgrade();
    $previous=cm_inventory_route(0,71);
    check($previous['target']['mode']==='legacy');
    $cfg['http']=function($verb,$url,$headers,$body){
        check($verb==='PUT'&&str_ends_with($url,'/v2/campaigns/71/offers/stocks'));
        check($body['skus'][0]['sku']==='005'&&$body['skus'][0]['items'][0]['count']===11);
        return ['status'=>'OK'];
    };
    check(cm_stock_send($bareJob));
    $legacyJob=['ym_route'=>$previous['stamp']]+$bareJob;
    cm_inventory_require_ym(0,$on,$off);
    $cfg['channels']['ym.0']=$off;
    check(!cm_inventory_route(0,71));
    reject(fn()=>cm_inventory_require_ym(0,$off,$on));

    $single=true;$reject=true;$foreign=false;
    $cfg['http']=function($verb,$url,$headers,$body)use(&$single,&$reject,&$foreign,&$writes){
        check($verb==='POST');
        if(str_ends_with($url,'/v4/businesses/333/offers/stocks/update')){
            $v=$body['offers'][0];
            check($v['offerId']==='005'&&$v['count']===11&&isset($v['updatedAt']));
            check($single?($v['partnerWarehouseId']===88&&!isset($v['campaignId'])):($v['campaignId']===71&&!isset($v['partnerWarehouseId'])));
            $writes++;
            return ['status'=>'OK','result'=>$reject?['rejectedOffers'=>[['offerId'=>'005']]]:[]];
        }
        if(str_ends_with($url,'/warehouses')){
            check($body===($single?['warehouseIds'=>[88]]:['campaignIds'=>[71]]));
            $data=$single?['models'=>[['campaignId'=>71,'apiAvailability'=>'AVAILABLE','placementType'=>'FBS']]]:['campaignId'=>71,'groupInfo'=>['id'=>19]];
            return ['status'=>'OK','result'=>['warehouses'=>[['id'=>88]+$data]]];
        }
        check(str_ends_with($url,$single?'/v3/businesses/333/offers/stocks':'/v2/campaigns/71/offers/stocks'));
        check($body['offerIds']===['005']&&!isset($body['limit']));
        $offers=[['offerId'=>'005','stocks'=>[['type'=>'FIT','count'=>31],['type'=>'AVAILABLE','count'=>3]]]];
        return ['status'=>'OK','result'=>$single?['partnerWarehouseId'=>$foreign?77:88,'offers'=>$offers]:
            ['warehouses'=>[['warehouseId'=>77,'offers'=>[]],['warehouseId'=>88,'offers'=>$offers]]]];
    };
    $route=fn($mode)=>cm_admin_action(['task'=>'inventory_route','channel'=>'ym.0','mode'=>$mode,'warehouse'=>88],'QA');
    $select=fn($token,$active=0,$group=0)=>cm_admin_action(['task'=>'inventory_route_confirm','token'=>$token,
        'confirm'=>1,'active_ok'=>$active,'group_ok'=>$group],'QA');
    $_GET=['channel'=>'ym.0'];
    $result=$route('single');
    check(str_contains($render($result),'Склад №88'));
    $token=$result['route']['token'];
    setting_save('mp_api',['ymarket_business_id'=>'666']+$api);
    reject(fn()=>$select($token));
    setting_save('mp_api',$api);
    $token=$route('single')['route']['token'];
    $select($token);reject(fn()=>$select($token));
    $saved=cm_inventory_route(0,71);
    check($saved['target']===['mode'=>'single','warehouse'=>88,'campaign'=>71]);
    check(str_contains($render([]),'Чтение со склада №88'));
    cm_inventory_require_ym(0,$off,$on);$cfg['channels']['ym.0']=$on;
    check(!cm_stock_send($bareJob)&&!cm_stock_send($legacyJob));
    $readYm=fn($mode)=>$task('ym',[$ym],'read',['mode'=>$mode,'warehouse'=>88]);
    $foreign=true;reject(fn()=>$readYm('single'));$foreign=false;
    $readYm('single');check($row($ym)['actual']===3);
    $confirm($task('ym',[$ym],'preview')['token']);
    reject(fn()=>cm_stock_send($job($ym)));
    $reject=false;check(cm_stock_send($job($ym)));
    q("UPDATE cm_job SET state='done' WHERE uniq=?",[$row($ym)['job']]);
    $regular=['ym_route'=>$saved['stamp']]+$bareJob;
    check(cm_stock_send($regular));
    setting_save('mp_api',['ymarket_business_id'=>'777']+$api);
    reject(fn()=>cm_stock_send($regular));
    setting_save('mp_api',$api);
    $single=false;
    $token=$route('group')['route']['token'];
    reject(fn()=>$select($token));reject(fn()=>$select($token,1));
    $select($token,1,1);
    check(!cm_stock_send($regular)&&!cm_stock_send($bareJob));
    $readYm('group');
    $plan=$task('ym',[$ym],'preview');reject(fn()=>$confirm($plan['token']));
    $confirm($plan['token'],1,1);check(cm_stock_send($job($ym)));
    $unlimited=true;
    $cfg['http']=function($verb,$url,$headers,$body)use(&$unlimited){
        check($verb==='POST'&&str_ends_with($url,'/stock-management/1/info')&&$body===['item_ids'=>[409],'strong_consistency'=>true]);
        return ['stocks'=>[['item_id'=>409,'quantity'=>4,'is_multiple'=>true,'is_unlimited'=>$unlimited,'is_out_of_stock'=>false]]];
    };
    $task('avito',[$av]);check($row($av)['actual']===null);
    reject(fn()=>$task('avito',[$av],'preview'));
    $unlimited=false;$task('avito',[$av]);check($row($av)['actual']===4);
    q("UPDATE avito_items SET excluded=1 WHERE product_id=?",[$product]);
    reject(fn()=>$task('avito',[$av],'preview'));
    cm_enqueue_stock($product);
    $queued=json_decode(q_val('SELECT payload FROM cm_job WHERE uniq=?',["stock:$ym:1"]),true);
    check($queued['ym_route']===cm_inventory_route(0,71)['stamp']);
    cm_inventory_require_ym(0,$on,$off);
    check(!cm_stock_send($queued));
    check($site()===$before&&$writes===6,'only reviewed, simulated sends');
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$save;
    $GLOBALS['avtom_admin_user']=$oldUser;
    $_SESSION=$oldSession;$_GET=$oldGet;
    unset($GLOBALS['avtom_settings_cache']['mp_api'],$GLOBALS['cm_conn_cache']);
}
