<?php
// This suite uses real local transactions but never a provider network connection.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check')||function_exists('curl_init'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
require_once APP_DIR.'/commerce/preflight.php';
$savedConfig=$GLOBALS['CFG']['commerce'];$savedUser=$GLOBALS['avtom_admin_user']??null;$savedSession=$_SESSION??[];
try{
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];$_SESSION=['csrf'=>'fixture'];
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['network'=>true,'test'=>true,'payments'=>['yoo'=>['enabled'=>true,'shop'=>'test','secret'=>'fixture','sandbox'=>true]],
        'delivery'=>['ozon-one'=>['enabled'=>true,'label'=>'Ozon у дома','price'=>300,'driver'=>'ozon-delivery','point_id'=>91]],
        'http'=>static fn()=>throw new LogicException('Unexpected HTTP')];
    $buyer=cm_register('Клиент','points-check@example.invalid','fixture-password',false);
    q_upd('cm_customer',['verified'=>1],$buyer);
    [$a,$b]=q_all('SELECT id,sku FROM products WHERE published=1 ORDER BY id DESC LIMIT 2');
    cm_stock($a['id'],30,0,10709,'QA');cm_stock($b['id'],30,0,20101,'QA');
    cm_entry($buyer,null,'Подарок',0,9000,'point-check');
    $input=['items'=>[['id'=>$a['id'],'qty'=>2],['id'=>$b['id'],'qty'=>1]],'recipient'=>'Тестовый получатель',
        'phone'=>'+79000000009','method'=>'yoo','bonus'=>'2.20','point_query'=>'Москва Садовая','ozon_check'=>1];
    $settings=['task'=>'conn_delivery','price'=>350,'tariff'=>136,'from_code'=>44,'address'=>'Улица, дом 2','phone'=>'+79000000001','contact'=>'Иван Иванов',
        'shipment_method_id'=>501,'credential'=>['client'=>'qa-client','secret'=>'fixture'],'padding'=>2,'tare'=>300,'auto_rate'=>1,'limit'=>470,'enabled'=>1,'confirm'=>1];
    $act=static fn(array $v)=>cm_admin_action($v,'QA');
    $sizes=['task'=>'points_sizes','route'=>'search-cdek','sizes'=>$a['sku'].';450;20;11;5'];
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];reject(fn()=>$act($sizes));$GLOBALS['avtom_admin_user']=['role'=>'owner'];
    reject(fn()=>$act(['sizes'=>$sizes['sizes']."\n".'bad;1;0;bad;4']+$sizes));
    check(!q_val('SELECT 1 FROM cm_parcel_size WHERE product=?',[$a['id']]));
    $act(['sizes'=>$a['sku'].';1000;500;500;5']+$sizes);
    $stack=[['product'=>$a['id'],'sku'=>$a['sku'],'qty'=>99]];$padding=['tare'=>1000,'padding'=>0];
    $max=cm_point_package($stack,$padding);
    check($max['height']===495&&$max['weight']===100000&&$max['length']===500&&$max['width']===500);
    reject(fn()=>cm_point_package($stack,['tare'=>1001]+$padding));
    reject(fn()=>cm_point_package($stack,['padding'=>1]+$padding));
    $act(['sizes'=>$a['sku'].';500;100;90;500']+$sizes);
    check(cm_point_package([['qty'=>1]+$stack[0]],$padding)['height']===500);
    reject(fn()=>cm_point_package([['qty'=>2]+$stack[0]],$padding));
    $act($sizes);
    $first=true;
    foreach(['search-cdek','search-ozon'] as $route){
        $oz=$route==='search-ozon';$key=$oz?'101':'MSK101';$address='Россия, Москва, Садовая, 11';
        $save=static function($data)use($route){
            $patch=[];cm_conn_delivery($data,$route,cm_effective_config(),$patch);
            $GLOBALS['CFG']['commerce']['delivery'][$route]=$patch['delivery'][$route];
        };
        $setup=['label'=>$route,'key'=>$route]+$settings;
        reject(fn()=>$save(['tare'=>0]+$setup));reject(fn()=>$save(['limit'=>0]+$setup));
        $save($setup);
        check(!isset(cm_delivery()[$route])&&isset(cm_delivery()['ozon-one']));
        $run=['task'=>'points_refresh','route'=>$route,'checked'=>1];
        reject(fn()=>$act(['checked'=>0]+$run));
        $mode='';$calls=0;$orders=0;$rate='345.25';
        $cfg['http']=static function($verb,$url,$headers,$body,$binary,$form)use(
            $oz,$key,$address,&$mode,&$calls,&$orders,&$rate){
            $calls++;check(!$binary&&!db()->inTransaction());
            if($url===($oz?'https://xapi.ozon.ru/oauth/token':CM_CDEK.'oauth/token')){
                check($verb==='POST'&&$form===!$oz&&$body['client_id']==='qa-client');
                if($oz)check(in_array($body['scope']??[],[['delivery-api.delivery-point'],['delivery-api.delivery-point','delivery-api.delivery','delivery-api.order']],true));
                return ['access_token'=>'fixture'];
            }
            check(!$form&&$headers[0]==='Authorization: Bearer fixture');
            $current=$mode==='moved'?'Москва, Новый адрес':$address;
            if($oz){
                check($verb==='POST');
                if($url===CM_OZON_DELIVERY.'v1/delivery-point/list'){
                    $page=$body['pagination']['cursor']??null;check($body['pagination']['limit']===500);
                    if($page)return ['delivery_points'=>[['delivery_point_id'=>131,'shipment_method_ids'=>[45]]]];
                    return ['delivery_points'=>[['delivery_point_id'=>101,'shipment_method_ids'=>[501]],['delivery_point_id'=>125,'shipment_method_ids'=>[501]]],'next_cursor'=>'next'];
                }
                if($url===CM_OZON_DELIVERY.'v1/delivery-point/info'){
                    check(in_array($body['delivery_point_ids'],[[101,125],[101]],true));
                    $rows=[['delivery_point_id'=>101,'type'=>'pvz','is_active'=>$mode!=='closed','full_address'=>$current]];
                    if(count($body['delivery_point_ids'])>1)$rows[]=['delivery_point_id'=>125,'type'=>'postamat','is_active'=>true,'full_address'=>'Не выдавать'];
                    return ['delivery_points'=>$rows];
                }
                if($url===CM_OZON_DELIVERY.'v2/delivery/check-client'){
                    check($body===['phone_number'=>'+79000000009']);
                    return ['available'=>true,'required_data'=>['email'],'is_unregistered_recipient'=>true,'available_delivery_types'=>['pick_point']];
                }
                $parcel=$body['postings'][0];
                check($parcel['declared_value']===['amount'=>'412.99','currency_code'=>'RUB']);
                check($parcel['dimensions']===['weight_g'=>2000,'length_mm'=>300,'width_mm'=>160,'height_mm'=>230]);
                if($url===CM_OZON_DELIVERY.'v1/delivery-point/check-availability'){
                    check($body['delivery_point_ids']===[101]&&$body['shipment_method_id']===501&&!isset($parcel['shipment_method_id']));
                    return ['results'=>[['request_id'=>$parcel['request_id'],'delivery_point_id'=>$mode==='wrong'?43:101,'error'=>null]]];
                }
                check($body['delivery']['delivery_point']['delivery_point_id']===101);
                if($url===CM_OZON_DELIVERY.'v2/order/checkout'){
                    check(!isset($body['recipient']));
                    if($mode==='timeout')throw new CmTransient('Timeout');
                    return ['results'=>[['request_id'=>$parcel['request_id'],'posting'=>['estimated_delivery_days'=>3,
                        'estimated_delivery_cost'=>['amount'=>$rate,'currency_code'=>'RUB'],'estimated_insurance_cost'=>['amount'=>'1.10','currency_code'=>'RUB']]]]];
                }
                if($url===CM_OZON_DELIVERY.'v1/order/create'){
                    check($body['recipient']['email']==='buyer@example.invalid');$orders++;
                    return ['order_number'=>'order-qa','postings'=>[['request_id'=>$parcel['request_id'],'posting_number'=>'posting-qa']]];
                }
            }else{
                $point=['code'=>'MSK101','type'=>'PVZ','is_handout'=>$mode!=='closed',
                    'location'=>['country_code'=>'RU','address_full'=>$current,'postal_code'=>'127000','city_code'=>44]];
                if($url===CM_CDEK.'deliverypoints?country_code=RU&type=PVZ&is_handout=true&size=100&page=0'){
                    check($verb==='GET'&&$body===null);
                    unset($point['is_handout']);
                    return [$point,['code'=>'MSK11','type'=>'POSTAMAT']+$point];
                }
                if($url===CM_CDEK.'deliverypoints?code=MSK101&is_handout=true')return [$point];
                check($verb==='POST');
                $p=$body['packages'][0];check($p['weight']===2000&&$p['length']===30&&$p['width']===16&&$p['height']===23);
                if($url===CM_CDEK.'calculator/tarifflist'){
                    check($body['to_location']===['code'=>44]);
                    return ['tariff_codes'=>[['tariff_code'=>$mode==='wrong'?137:136,'delivery_mode'=>4]]];
                }
                if($url===CM_CDEK.'calculator/tariff'){
                    if($mode==='timeout')throw new CmTransient('Timeout');
                    check($body['services'][0]['parameter']==='412.99');
                    return ['currency'=>'RUB','total_sum'=>$rate,'period_min'=>2,'period_max'=>5];
                }
                if($url===CM_CDEK.'orders'){
                    check($body['delivery_point']==='MSK101'&&!isset($body['to_location']));$orders++;
                    return ['entity'=>['uuid'=>'aabb1122-2222-4444-8888-999999999999'],'requests'=>[['state'=>'ACCEPTED']]];
                }
            }
            throw new LogicException('Unexpected operation');
        };
        $act($run);reject(fn()=>$act($run));check($calls===0);
        $job=static function()use($route){
            $s=q_one('SELECT * FROM cm_point_sync WHERE route=?',[$route]);
            return q_one('SELECT * FROM cm_job WHERE uniq=?',['points:'.$s['loading'].':'.$s['page']]);
        };
        $firstJob=$job();
        check(cm_job($firstJob));
        $before=$calls;check(cm_job($firstJob)&&$calls===$before);
        if($oz){check(!isset(cm_delivery()[$route]));check(cm_job($job()));}
        check(isset(cm_delivery()[$route]));
        $prior=cm_points_active($route,cm_cfg('delivery')[$route]);
        $act($run);check(cm_points_active($route,cm_cfg('delivery')[$route])===$prior);
        cm_job($job());
        if($oz){
            check(cm_points_active($route,cm_cfg('delivery')[$route])===$prior);
            cm_job($job());
        }
        check(cm_points_active($route,cm_cfg('delivery')[$route])!==$prior);
        check(!q_val('SELECT 1 FROM cm_point WHERE generation=?',[$prior]));
        reject(fn()=>cm_points_search($buyer,$route,'а'));
        reject(fn()=>cm_points_search($buyer,$route,'Не выдавать'));
        $result=cm_points_search($buyer,$route,$input['point_query']);
        check(count($result['choices'])===1&&current($result['choices'])['code']===$key);
        $v=['delivery'=>$route,'point_choice'=>array_key_first($result['choices'])]+$input;
        reject(fn()=>cm_quote($buyer,['point_choice'=>$key]+$v));
        reject(fn()=>cm_quote($buyer,['point_query'=>'Новгород']+$v));
        reject(fn()=>cm_quote($buyer+1,$v));
        $_SESSION['cm_points']['expire']=time()-1;reject(fn()=>cm_quote($buyer,$v));$_SESSION['cm_points']=$result;
        if($oz)reject(fn()=>cm_quote($buyer,['ozon_check'=>0]+$v));
        if($first){
            reject(fn()=>cm_quote($buyer,$v));$first=false;
            $save(['auto_rate'=>0]+$setup);
            check(cm_quote($buyer,$v)['freight']===35000);
            $save($setup);
            $act(['sizes'=>$b['sku'].';800;26;12;9']+$sizes);
        }
        foreach(['wrong','closed','moved','timeout'] as $mode)reject(fn()=>cm_quote($buyer,$v));
        $mode='';$rate='490.00';
        try{cm_quote($buyer,$v);check(false);}
        catch(DomainException $e){
            check(str_contains($e->getMessage(),'другой ПВЗ')&&!str_contains($e->getMessage(),'490')&&!str_contains($e->getMessage(),'лимит'));
        }
        $rate='345.25';
        $q=cm_quote($buyer,$v);$hash=hash('sha256',cm_json($q));$nonce=cm_id();
        check($q['address']===$address.' · ПВЗ '.$key&&$q['freight']===($oz?34635:34525)&&$orders===0);
        $rate='346.25';reject(fn()=>cm_checkout($buyer,$v,$nonce,$hash));
        $rate='345.25';$mode='moved';reject(fn()=>cm_checkout($buyer,$v,$nonce,$hash));
        $mode='';$sale=cm_checkout($buyer,$v,$nonce,$hash);$before=$calls;
        check(cm_checkout($buyer,$v,$nonce,$hash)===$sale&&$before===$calls);
        check(cm_order($sale)['point_details']===$q['point_details']&&$orders===0);
        cm_paid($sale,$q['total'],'test');cm_state($sale,'packing','QA');q('UPDATE cm_line SET picked=qty WHERE sale=?',[$sale]);cm_state($sale,'packed','QA');
        $weights=[];
        foreach(q_all('SELECT * FROM cm_line WHERE sale=?',[$sale]) as $l)$weights[$l['id']]=$l['product']===$a['id']?450:800;
        $parcel=['task'=>'parcel','id'=>$sale,'weight'=>2000,'width'=>16,'length'=>30,'height'=>23,'weight_g'=>$weights,'email'=>'buyer@example.invalid'];
        $act($parcel+$input);
        $mode='moved';reject(fn()=>cm_shipping_quote($sale));
        $mode='';cm_shipping_quote($sale);
        $approval=cm_shipping_approval(cm_shipping_context($sale));
        $delivery=['task'=>'delivery','id'=>$sale,'approval'=>$approval];
        if($oz)reject(fn()=>$act($delivery));
        $act($delivery+['confirm_recipient'=>1,'contact_ref'=>cm_shipping_context($sale)['digest']]);
        $mode='wrong';reject(fn()=>cm_shipping($sale));check(!cm_shipment($sale));
        $mode='';cm_shipping($sale);reject(fn()=>cm_shipping($sale));check($orders===1);
        $cfg['delivery'][$route]['client']='another';
        reject(fn()=>cm_shipping_status($sale));check(!isset(cm_delivery()[$route]));
        $cfg['delivery'][$route]['client']='qa-client';
        q('UPDATE cm_point_sync SET completed=? WHERE route=?',[time()-260000,$route]);
        check(!isset(cm_delivery()[$route]));
        cm_points_cycle();check($job()['kind']==='delivery_points');
        $cfg['delivery'][$route]['enabled']=false;
    }
}finally{
    $_SESSION=$savedSession;$GLOBALS['CFG']['commerce']=$savedConfig;$GLOBALS['avtom_admin_user']=$savedUser;unset($GLOBALS['cm_conn_cache']);
}
