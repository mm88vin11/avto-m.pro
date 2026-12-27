<?php
// Ozon Delivery API. No cURL, direct network or real credentials in this suite.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check')||function_exists('curl_init'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
$savedConfig=$GLOBALS['CFG']['commerce'];$savedUser=$GLOBALS['avtom_admin_user']??null;$savedSession=$_SESSION??[];
$savedSetting=q_val('SELECT value FROM settings WHERE key=?',[CM_CONN_KEY]);
try{
    $_SESSION=['csrf'=>'fixture'];
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    $cfg=&$GLOBALS['CFG']['commerce'];$key='qa-ozon-delivery';
    $cfg=['network'=>true,'test'=>true,'delivery'=>[$key=>['driver'=>'ozon-delivery','client'=>'merchant-test','secret'=>'fixture-secret',
        'label'=>'ПВЗ','point_id'=>123,'price'=>300,'limit'=>400,'enabled'=>false,'shipment_method_id'=>0]]];
    $mode='';$calls=0;$id=0;$received=false;
    $cfg['http']=static function($verb,$url,$headers,$body,$binary,$form)use(&$id,&$mode,&$calls,&$received,&$cfg,$key){
        ++$calls;check(!$binary&&!$form&&$verb==='POST'&&!db()->inTransaction());
        if($url==='https://xapi.ozon.ru/oauth/token'){
            $scope=$id?['delivery-api.posting','delivery-api.return']:['delivery-api.shipment-method'];
            check(!$headers&&$body===['client_id'=>'merchant-test','client_secret'=>'fixture-secret','grant_type'=>'client_credentials','scope'=>$scope]);
            if($mode==='oauth')return [];
            return ['access_token'=>'stub'];
        }
        check($headers===['Authorization: Bearer stub']);
        $method=['name'=>'Склад <Север>','shipment_method_id'=>42,'status'=>'active','is_bulky'=>false,'has_entrusted_acceptance'=>true,
            'type'=>['dropoff'=>['dropoff_point_id'=>1234,'return_point_id'=>567]],'arrival_pass_required'=>true,
            'full_address'=>'Москва, Тестовая, 5','phone_number'=>'private-phone','barcode'=>'private-barcode'];
        if($url===CM_OZON_DELIVERY.'v1/shipment-method/search'){
            check(($body['filters']??[])===['statuses'=>['active'],'name_search'=>'Склад']);
            if(isset($body['pagination']['cursor'])){
                check($body['pagination']===['limit'=>20,'cursor'=>'private-cursor']);
                return ['shipment_methods'=>[$method],'next_cursor'=>$mode==='loop'?'private-cursor':null];
            }
            check($body['pagination']===['limit'=>20]);
            if($mode==='duplicate')return ['shipment_methods'=>[$method,$method]];
            if($mode==='malformed')unset($method['is_bulky']);
            if($mode==='missing')unset($method['type']['dropoff']);
            return ['shipment_methods'=>[$method],'next_cursor'=>'private-cursor'];
        }
        if($url===CM_OZON_DELIVERY.'v1/shipment-method/info'){
            check($body===['shipment_method_ids'=>[42]]);
            if($mode==='blocked')$method['status']='blocked';
            if($mode==='other')$method['shipment_method_id']=43;
            if($mode==='changed')$method['type']['dropoff']['return_point_id']=568;
            if($mode==='error')$method['error']=['code'=>'DropoffPointIsNotActive','message'=>'private-error'];
            if($mode==='race')$cfg['delivery'][$key]['enabled']=true;
            if($mode==='timeout')throw new CmTransient('timeout');
            return ['shipment_methods'=>[$method]];
        }
        $declared=['amount'=>'204.05','currency_code'=>'RUB'];
        if($url===CM_OZON_DELIVERY.'v1/posting/info'){
            check($body===['posting_numbers'=>['OUT-100']]);
            $p=['order_number'=>'ORDER-100','posting_number'=>'OUT-100','posting_external_id'=>"avtom-$id-1",
                'delivery'=>['shipment_method_id'=>42],'declared_value'=>$declared];
            if($mode==='posted-order')$p['order_number']='ORDER-101';
            if($mode==='posted-number')$p['posting_number']='OUT-101';
            if($mode==='posted-external')unset($p['posting_external_id']);
            if($mode==='posted-method')$p['delivery']['shipment_method_id']=43;
            if($mode==='posted-amount')$p['declared_value']['amount']='204.06';
            return ['postings'=>[$p]];
        }
        if($url===CM_OZON_DELIVERY.'v1/return/info'){
            check($body===['return_numbers'=>['BACK-10']]);
            $r=['return_number'=>'BACK-10','return_external_id'=>"avtom-$id-1",'created_at'=>'2026-01-02T09:30:00Z',
                'return_type'=>'cancellation','status'=>$received?'received':'at_pickup_point','status_changed_at'=>$received?'2026-01-03T11:00:00Z':'2026-01-03T09:40:00.150Z',
                'shipment_method_id'=>42,'declared_value'=>$declared,'description'=>'private-goods','barcode'=>'private-barcode',
                'current_placement_address'=>'private-address','return_delivery_type'=>'return_point','dimensions'=>['weight_g'=>1000,'length_mm'=>200,'width_mm'=>150,'height_mm'=>100]];
            if($mode==='none')return ['returns'=>[]];
            if($mode==='duplicate')return ['returns'=>[$r,$r]];
            if($mode==='number')$r['return_number']='BACK-11';
            if($mode==='external')$r['return_external_id']='avtom-9999999-1';
            if($mode==='missing')unset($r['return_external_id']);
            if($mode==='amount')$r['declared_value']['amount']='204.06';
            if($mode==='currency')$r['declared_value']['currency_code']='USD';
            if($mode==='method')$r['shipment_method_id']=43;
            if($mode==='unknown')$r['status']='novel';
            if($mode==='future')$r['status_changed_at']='2099-10-10T15:00:00Z';
            if($mode==='stale')$r['status_changed_at']='2026-01-03T09:40:00.149Z';
            if($mode==='changed')$r['return_type']='client_return';
            if($mode==='regress'){$r['status']='moving';$r['status_changed_at']='2026-01-04T11:00:00Z';}
            return ['returns'=>[$r]];
        }
        if($url===CM_OZON_DELIVERY.'v1/return/status-history'){
            check($body===['return_number'=>'BACK-10']);
            if($mode==='timeout')throw new CmTransient('timeout');
            if($mode==='race')$cfg['delivery'][$key]['client']='other';
            if($mode==='invalid')return ['history'=>[]];
            $first=['return_status'=>$mode==='conflict'?'looking_for':'moving','changed_at'=>'2026-01-02T09:31:00Z'];
            if($mode==='terminal')$first['return_status']='received';
            $last=['return_status'=>'at_pickup_point','changed_at'=>'2026-01-03T09:40:00.15Z'];
            if($mode==='newer')$last['changed_at']='2026-01-03T09:40:00.151Z';
            if($mode==='ambiguous')$last['return_status']='moving';
            if($mode==='stale')return ['status_history'=>[$first]];
            return ['status_history'=>[$last,$first,$first]];
        }
        throw new LogicException('Unexpected Ozon endpoint');
    };
    $act=static fn(array $v)=>cm_admin_action($v+['key'=>$key,'revision'=>cm_conn_read()['revision']],'QA');
    $search=['task'=>'ozon_delivery_search','query'=>'Склад'];
    $choose=static fn()=>['task'=>'ozon_delivery_choose','method'=>42,'confirm'=>1,'token'=>$_SESSION['cm_ozon_selection']['token']];
    $view=static function()use($key){$api=cm_cfg('delivery')[$key];ob_start();require APP_DIR.'/commerce/admin_ozon_methods.php';return ob_get_clean();};
    $GLOBALS['avtom_admin_user']['role']='manager';reject(fn()=>$act($search));$GLOBALS['avtom_admin_user']['role']='owner';
    $cfg['network_lock']=true;reject(fn()=>$act($search));unset($cfg['network_lock']);
    reject(fn()=>$act(['revision'=>'old']+$search));check(!$calls);
    foreach(['oauth','duplicate','malformed'] as $mode)reject(fn()=>$act($search));
    $mode='missing';$act($search);reject(fn()=>$act($choose()));
    $mode='';$act($search);$html=$view();
    check(str_contains($html,'Склад &lt;Север&gt;')&&str_contains($html,'№1234')&&str_contains($html,'№567')&&str_contains($html,'Нужен пропуск'));
    check(!str_contains($html,'private-')&&!str_contains($html,'fixture-secret')&&!str_contains(cm_json($_SESSION),'private-phone'));
    $old=$choose();$next=['task'=>'ozon_delivery_next','token'=>$old['token']];
    $mode='loop';reject(fn()=>$act($next));$mode='';$act($next);reject(fn()=>$act($old));
    foreach([['method'=>43],['confirm'=>0],['token'=>'old']] as $bad)reject(fn()=>$act($bad+$choose()));
    $_SESSION['cm_ozon_selection']['expires']=time()-1;reject(fn()=>$act($choose()));$act($search);
    foreach(['blocked','changed','other','error','timeout','race'] as $mode)reject(fn()=>$act($choose()));
    $cfg['delivery'][$key]['enabled']=false;
    check(!cm_cfg('delivery')[$key]['shipment_method_id']);
    $mode='';$action=$choose();$act($action);reject(fn()=>$act($action));
    check(cm_cfg('delivery')[$key]['shipment_method_id']===42&&!cm_cfg('delivery')[$key]['enabled']);
    $cfg['delivery'][$key]['enabled']=true;
    $mode='blocked';$act(['task'=>'ozon_delivery_verify']);check(str_contains($view(),'Заблокирован'));$mode='';
    $act($search);reject(fn()=>$act($choose()));
    $cfg['delivery'][$key]['enabled']=false;
    $sale=q_ins('cm_order',['market'=>'site','shop'=>0,'remote'=>'qa-ozon-returns','version'=>1,'state'=>'shipped',
        'method'=>'yoo','payment'=>'paid','delivery'=>$key,'address'=>'ПВЗ','freight'=>30000,'subtotal'=>20406,'discount'=>1,
        'total'=>50405,'tracking'=>'OUT-100','created'=>time(),'updated'=>time()]);
    $act($search);reject(fn()=>$act($choose()));$cfg['delivery'][$key]['enabled']=true;
    $id=$sale;
    $incoming=['task'=>'ozon_delivery_return','id'=>$id,'posting'=>'OUT-100','waybill'=>'BACK-10','confirm'=>1];
    $count=$calls;reject(fn()=>$act($incoming));
    q_ins('cm_shipment',['sale'=>$id,'driver'=>'ozon-delivery','remote'=>'ORDER-100','tracking'=>'OUT-100','created'=>time(),
        'account_ref'=>cm_carrier_account(cm_cfg('delivery')[$key])]);
    $GLOBALS['avtom_admin_user']['role']='manager';reject(fn()=>$act($incoming));$GLOBALS['avtom_admin_user']['role']='owner';
    $cfg['delivery'][$key]['enabled']=false;reject(fn()=>$act($incoming));$cfg['delivery'][$key]['enabled']=true;
    $cfg['network_lock']=true;reject(fn()=>$act($incoming));unset($cfg['network_lock']);
    $cfg['delivery'][$key]['client']='other';reject(fn()=>$act($incoming));$cfg['delivery'][$key]['client']='merchant-test';
    foreach([['posting'=>'OUT-101'],['confirm'=>0],['waybill'=>'../invalid']] as $bad)reject(fn()=>$act($bad+$incoming));
    check($calls===$count);
    $state=static fn()=>array_map(static fn($table)=>hash('sha256',cm_json(q_all("SELECT * FROM $table ORDER BY rowid"))),
        ['cm_order','cm_shipment','cm_stock','cm_movement','cm_return','cm_payback','cm_ledger','cm_payment','cm_job']);
    $previous=$state();
    foreach(['posted-order','posted-number','posted-external','posted-method','posted-amount','none','duplicate','number','external',
        'missing','amount','currency','method','unknown','future','timeout','invalid','newer','ambiguous','terminal','race'] as $mode)reject(fn()=>$act($incoming));
    $cfg['delivery'][$key]['client']='merchant-test';
    $saved=static fn()=>q_one('SELECT * FROM cm_ozon_return WHERE sale=?',[$id]);
    check(!$saved());$mode='';$act($incoming);$act($incoming);
    $inbound=$saved()['id'];
    $refresh=['task'=>'ozon_delivery_refresh','id'=>$id,'inbound'=>$inbound];
    $events=static fn()=>q_all('SELECT * FROM cm_ozon_return_event WHERE inbound=? ORDER BY happened',[$inbound]);
    check(array_column($events(),'status')===['moving','at_pickup_point']&&$saved()['status']==='at_pickup_point');
    reject(fn()=>$act(['inbound'=>$inbound+1]+$refresh));
    $before=$saved();
    foreach(['timeout','newer','changed','stale','conflict'] as $mode)reject(fn()=>$act($refresh));
    check($before===$saved()&&count($events())===2);
    $received=true;$mode='conflict';reject(fn()=>$act($refresh));check($before===$saved());
    $mode='';$act($refresh);$act($refresh);
    $mode='regress';reject(fn()=>$act($refresh));
    check($saved()['status']==='received'&&count($events())===3&&$previous===$state());
    $shipment=cm_shipment($id);
    ob_start();require APP_DIR.'/commerce/admin_ozon_return.php';$html=ob_get_clean();
    check(str_contains($html,'Получен продавцом')&&str_contains($html,'В пути к продавцу')&&str_contains($html,'BACK-10'));
    check(!str_contains($html.cm_json($saved()).cm_json($events()),'private-'));
}finally{
    if($savedSetting===null)q('DELETE FROM settings WHERE key=?',[CM_CONN_KEY]);
    else q('INSERT OR REPLACE INTO settings(key,value) VALUES(?,?)',[CM_CONN_KEY,$savedSetting]);
    $_SESSION=$savedSession;$GLOBALS['CFG']['commerce']=$savedConfig;$GLOBALS['avtom_admin_user']=$savedUser;unset($GLOBALS['cm_conn_cache']);
}
