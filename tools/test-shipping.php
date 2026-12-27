<?php
// Offline provider fixtures. Never run against a real store.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
require_once APP_DIR.'/commerce/preflight.php';
$savedConfig=$GLOBALS['CFG']['commerce'];$savedUser=$GLOBALS['avtom_admin_user']??null;
$savedSession=$_SESSION??[];
db()->beginTransaction();
try{
    $_SESSION['csrf']='test-only';
    $GLOBALS['avtom_admin_user']=['role'=>'owner','name'=>'QA','id'=>101];
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['network'=>true,'test'=>true,'payments'=>['yoo'=>['enabled'=>true,'shop'=>'test','secret'=>'fixture']],
        'delivery'=>['ozon'=>['driver'=>'ozon-delivery','label'=>'ПВЗ','price'=>300,'limit'=>400,'client'=>'oz','secret'=>'test','point_id'=>123,'shipment_method_id'=>34,'enabled'=>true],
            'express'=>['driver'=>'yandex-express','status_push'=>true,'label'=>'Курьер','price'=>350,'token'=>'fixture','enabled'=>true,
                'sender'=>['address'=>['fullname'=>'Тестовый адрес'],'contact'=>['phone'=>'+79000000002','name'=>'Склад']]]],
        'http'=>static fn()=>throw new LogicException('Unexpected HTTP')];
    $act=static fn(array $v)=>cm_admin_action($v+['revision'=>cm_conn_read()['revision']],'QA');
    $cdek=['task'=>'conn_delivery','key'=>'cdek-v2','status_push'=>1,'price'=>'240,30','limit'=>'405','tariff'=>137,'label'=>'СДЭК до двери',
        'credential'=>['client'=>'test-client','secret'=>'test-secret'],'enabled'=>1,'confirm'=>1,'from_code'=>44,
        'address'=>'Улица, дом 2','phone'=>'+79000000001','contact'=>'Склад тест'];
    foreach([['limit'=>0],['confirm'=>0],['address'=>''],['tariff'=>0],['point'=>'a/b'],['credential'=>[]]] as $bad)
        reject(fn()=>$act($bad+$cdek));
    $act($cdek);
    $act(['key'=>'new-cdek','point'=>'msk10','label'=>'СДЭК, тестовый ПВЗ','tariff'=>136]+$cdek);
    check(cm_cfg('delivery')['cdek-msk10']['point']==='MSK10');
    check(isset(cm_delivery()['cdek-v2'])&&in_array('СДЭК до двери',cm_preflight()['delivery_options'],true));
    check(!str_contains(cm_json(cm_preflight()),'test-secret'));
    $buyer=cm_register('Клиент','shipping-test@example.invalid','fixture-password',false);
    q_upd('cm_customer',['verified'=>1],$buyer);
    $product=(int)q_val('SELECT id FROM products WHERE published=1 ORDER BY id DESC LIMIT 1');
    cm_stock($product,50,0,10203,'QA');
    $input=['items'=>[['id'=>$product,'qty'=>2]],'recipient'=>'Тестовый получатель','phone'=>'+79000000009','method'=>'yoo',
        'shipping_postcode'=>'109570','address'=>'Москва, Тестовая ул., дом 1'];
    $order=static function($key)use($buyer,$input){
        $v=['delivery'=>$key]+$input;
        $quote=cm_quote($buyer,$v);
        $id=cm_checkout($buyer,$v,cm_id(),hash('sha256',cm_json($quote)));
        cm_discount($id,1,'QA');
        cm_paid($id,$quote['total']-1,'QA');
        cm_state($id,'packing','QA');q('UPDATE cm_line SET picked=qty WHERE sale=?',[$id]);
        cm_state($id,'packed','QA');
        return $id;
    };
    $parcel=static fn($id)=>['task'=>'parcel','id'=>$id,'weight'=>500,'length'=>12,'width'=>23,'height'=>8,
        'weight_g'=>[q_val('SELECT id FROM cm_line WHERE sale=?',[$id])=>200]]+$input;
    $form=static fn($id)=>['task'=>'delivery','id'=>$id,'approval'=>cm_shipping_approval(cm_shipping_context($id))];
    $render=static function($id){
        $o=cm_order($id);$lines=q_all('SELECT * FROM cm_line WHERE sale=?',[$id]);
        ob_start();require APP_DIR.'/commerce/admin_shipping.php';return ob_get_clean();
    };
    reject(fn()=>cm_quote($buyer,['delivery'=>'cdek-v2','shipping_postcode'=>'999']+$input));
    reject(fn()=>cm_quote($buyer,['delivery'=>'cdek-v2','method'=>'offline']+$input));
    cm_entry($buyer,null,'Подарок',0,30000,'all-points-shipment');
    $gift=['bonus'=>'204.06']+$input;
    reject(fn()=>cm_quote($buyer,['delivery'=>'cdek-v2']+$gift));
    reject(fn()=>cm_quote($buyer,['delivery'=>'cdek-msk10']+$gift));
    check(cm_quote($buyer,['delivery'=>'pickup','method'=>'offline']+$gift)['total']===0);
    $id=$order('cdek-v2');
    q_upd('cm_order',['state'=>'packing'],$id);reject(fn()=>cm_shipping($id));
    q_upd('cm_order',['state'=>'packed','payment'=>'pending'],$id);reject(fn()=>cm_shipping($id));
    q_upd('cm_order',['payment'=>'paid'],$id);
    check(cm_order($id)['shipping_postcode']==='109570'&&cm_order($id)['freight']===24030);
    reject(fn()=>$act(['weight'=>399]+$parcel($id)));reject(fn()=>$act(['weight_g'=>[]]+$parcel($id)));
    foreach([['weight'=>100001],['width'=>0],['height'=>501],['packages'=>[[],[]]],['package_count'=>2],['parcels'=>[]]] as $extra)
        reject(fn()=>$act($extra+$parcel($id)));
    $act(['weight'=>100000,'width'=>500,'length'=>500,'height'=>500]+$parcel($id));
    check(cm_shipping_context($id)['p']['weight']===100000);
    q('UPDATE cm_parcel SET height=501 WHERE sale=?',[$id]);reject(fn()=>cm_shipping_context($id));
    $GLOBALS['avtom_admin_user']=['role'=>'manager','name'=>'QA','id'=>102];$act($parcel($id));
    $quote=['task'=>'shipping_quote','id'=>$id];
    reject(fn()=>$act($quote));reject(fn()=>cm_shipping_label($id));
    check(!str_contains($render($id),'Проверить тариф'));
    $GLOBALS['avtom_admin_user']=['role'=>'owner','name'=>'QA','id'=>101];
    check(str_contains($render($id),'Проверить тариф'));
    $act(['phone'=>'+79000000015']+$parcel($id));
    $changed=cm_shipping_context($id)['digest'];
    check(str_contains($render($id),'Контакты получателя изменены')&&str_contains($render($id),'confirm_recipient'));
    reject(fn()=>$act($quote));reject(fn()=>$act(['confirm_recipient'=>1,'contact_ref'=>'old']+$quote));
    $act(['phone'=>'+79000000012']+$parcel($id));
    reject(fn()=>$act(['confirm_recipient'=>1,'contact_ref'=>$changed]+$quote));
    $act($parcel($id));check(!str_contains($render($id),'confirm_recipient'));
    reject(fn()=>$act(['task'=>'delivery','id'=>$id]));
    $uuid='11111111-2222-4444-8888-999999999999';$print='22222222-4444-4444-8888-999999999999';
    $mode='';$created=0;$currency='RUB';$cost=376.80;$deliveryMode=3;
    $cfg['http']=static function($method,$url,$h,$body,$pdf,$form)use(&$id,&$created,&$mode,&$currency,&$cost,&$deliveryMode,$uuid,$print){
        check(str_starts_with($url,'https://api.cdek.ru/v2/'));
        $path=substr($url,strlen(CM_CDEK));
        if($path==='oauth/token'){
            check($method==='POST'&&$form&&$body===['client_id'=>'test-client','client_secret'=>'test-secret','grant_type'=>'client_credentials']);
            return ['access_token'=>'fixture'];
        }
        check(!$form&&$h===['Authorization: Bearer fixture']);
        $point=$deliveryMode===4;
        if($path==='deliverypoints?code=MSK10&is_handout=true'){
            check($method==='GET'&&$body===null);
            return [['code'=>'MSK10','type'=>'PVZ','weight_max'=>$mode==='limit'?0.2:4,'location'=>['city_code'=>44,'country_code'=>'RU','address_full'=>'Москва, тестовый ПВЗ']]];
        }
        if($path==='calculator/tarifflist'){
            check($method==='POST'&&$body['type']===1&&$body['packages'][0]['weight']===500&&!isset($body['recipient']));
            check($body['to_location']===($point?['code'=>44]:['country_code'=>'RU','postal_code'=>'109570']));
            return ['tariff_codes'=>[['tariff_code'=>$point?136:137,'delivery_mode'=>$deliveryMode]]];
        }
        if($path==='calculator/tariff'){
            check($method==='POST'&&$body['services'][0]===['code'=>'INSURANCE','parameter'=>'204.05']);
            return ['currency'=>$currency,'total_sum'=>$cost,'period_min'=>2,'period_max'=>5];
        }
        if($path==='orders'){
            $created++;
            check($method==='POST'&&$body['number']==="avtom-$id"&&$body['sender']['phones'][0]['number']==='+79000000001');
            check($point?($body['delivery_point']==='MSK10'&&!isset($body['to_location'])):($body['to_location']['postal_code']==='109570'&&!isset($body['delivery_point'])));
            $items=$body['packages'][0]['items'];
            check($items[0]['weight']===200&&$items[0]['payment']['value']===0&&array_column($items,'amount')===[1,1]);
            check(array_column($items,'cost')===[102.02,102.03]&&$body['packages'][0]['length']===12);
            if($mode==='timeout')throw new CmTransient('Timeout');
            return ['entity'=>['uuid'=>$uuid],'requests'=>[['type'=>'CREATE','state'=>'ACCEPTED']]];
        }
        if($path==='orders/'.$uuid){
            check($method==='GET'&&!$body);
            if($mode==='waiting')return ['entity'=>['uuid'=>$uuid],'requests'=>[['type'=>'CREATE','state'=>'WAITING']]];
            if(str_starts_with($mode,'invalid-'))return ['entity'=>['uuid'=>$uuid,'number'=>$mode==='invalid-number'?'wrong':"avtom-$id"],
                'requests'=>[['type'=>'CREATE','state'=>'INVALID','date_time'=>$mode==='invalid-future'?'2099-01-05T01:00:00Z':'2026-01-05T01:00:00Z']]];
            $events=[['code'=>'CREATED','name'=>'Создано','date_time'=>'2026-01-05T00:00:00+0300']];
            if($mode==='done')$events[]=['code'=>'ACCEPTED_AT_PICK_UP_POINT','name'=>'Доступно для выдачи','date_time'=>'2026-01-05T00:00:00Z'];
            if($mode==='done')$events[]=['code'=>'DELIVERED','name'=>'Доставлено','date_time'=>'2026-01-05T04:00:00Z'];
            return ['entity'=>['uuid'=>$uuid,'number'=>$mode==='wrong'?'other':"avtom-$id",'cdek_number'=>$point?'5555666':'5555444',
                'is_client_return'=>$mode==='client-return','statuses'=>$events]];
        }
        if($path==='print/barcodes'){
            check(cm_shipment($id)['print_requested']>0);
            reject(fn()=>cm_shipping_label($id));
            if($mode==='print-timeout')throw new CmTransient('Lost print response');
            check($method==='POST'&&$body['orders']===[['order_uuid'=>$uuid]]&&$body['format']==='A6');
            return ['entity'=>['uuid'=>$print],'requests'=>[['state'=>'ACCEPTED']]];
        }
        if($path==='print/barcodes/'.$print)return ['entity'=>['uuid'=>$print,'orders'=>[['order_uuid'=>$uuid]],'url'=>'https://ignored.example.invalid/']];
        if($path==='print/barcodes/'.$print.'.pdf'&&$pdf)return $mode==='wrong'?'html':'%PDF-1.5';
        throw new LogicException('Unexpected CDEK method');
    };
    $deliveryMode=2;reject(fn()=>$act($quote));$deliveryMode=3;
    $currency='EUR';reject(fn()=>$act($quote));$currency='RUB';
    $cost=480;reject(fn()=>$act($quote));$cost=376.80;
    $act($quote);check($created===0&&str_contains($render($id),'376,80 ₽'));
    $approval=$form($id);$act($parcel($id));reject(fn()=>$act($approval));
    $act($quote);q('UPDATE cm_shipping_quote SET created=0 WHERE sale=?',[$id]);reject(fn()=>$act($approval));
    $act($quote);$approval=$form($id);$act($approval);reject(fn()=>$act($approval));reject(fn()=>$act($parcel($id)));
    $job=q_one('SELECT * FROM cm_job WHERE uniq=?',["delivery:$id"]);
    $cost=377;reject(fn()=>cm_job($job));check(!cm_shipment($id)&&$created===0);$cost=376.80;
    check(cm_job($job)&&$created===1&&!cm_order($id)['tracking']&&cm_shipment($id)['remote']===$uuid);
    q("UPDATE cm_job SET state='review' WHERE id=?",[$job['id']]);
    reject(fn()=>cm_retry_job($job['id'],'QA'));
    reject(fn()=>cm_job($job));reject(fn()=>cm_state($id,'cancelled','QA'));reject(fn()=>cm_state($id,'shipped','QA'));
    q("UPDATE cm_job SET state='done' WHERE id=?",[$job['id']]);
    q('UPDATE cm_shipment SET next_check=0 WHERE sale=?',[$id]);cm_shipping_cycle();cm_shipping_cycle();
    $job=q_one('SELECT * FROM cm_job WHERE uniq=?',["shipping_status:$id"]);
    check($job['kind']==='shipping_status');
    $savedHTTP=$cfg['http'];$throttles=0;
    $cfg['http']=static function()use(&$throttles){$throttles++;throw new CmServiceWait(420,503);};
    reject(fn()=>cm_shipping_status($id));reject(fn()=>cm_shipping_status($id));
    check($throttles===1&&cm_billing_wait_until("shipping_status:$id")>=time()+410);
    q("UPDATE cm_job SET next=0 WHERE id=?",[$job['id']]);$cfg['http']=$savedHTTP;
    foreach(['wrong','waiting','invalid-number','invalid-future','client-return'] as $mode){
        reject(fn()=>cm_job($job));check(!cm_order($id)['tracking']&&!cm_shipment($id)['status']);
    }
    $mode='';check(cm_job($job));
    check(cm_order($id)['tracking']==='5555444'&&cm_shipment($id)['status']==='CREATED');
    $push=['type'=>'ORDER_STATUS','uuid'=>$uuid,'attributes'=>['number'=>"avtom-$id",'is_return'=>false,'cdek_number'=>'5555444',
        'code'=>'DELIVERED','status_date_time'=>'2026-01-05T04:00:00Z']];
    $statusJob=static fn($id)=>q_one('SELECT * FROM cm_job WHERE uniq=?',["shipping_status:$id"]);
    foreach([['type'=>'PRINT_FORM'],['uuid'=>[]],['uuid'=>$print],['attributes'=>['number'=>'avtom-999']+$push['attributes']],
        ['attributes'=>['is_reverse'=>true]+$push['attributes']],['attributes'=>['cdek_number'=>'wrong']+$push['attributes']],
        ['attributes'=>['status_date_time'=>'2100-01-01T00:00:00Z']+$push['attributes']]] as $bad){
        cm_shipping_hint([],$bad+$push);check($statusJob($id)['state']==='done');
    }
    cm_shipping_hint([],$push);check($statusJob($id)['state']==='pending');
    check(cm_shipment($id)['status']==='CREATED'&&cm_order($id)['state']==='packed');
    check(cm_job($statusJob($id)));check(cm_shipment($id)['next_check']<=time()+15&&cm_shipment($id)['status']==='CREATED');
    cm_shipping_hint([],$push);check($statusJob($id)['state']==='done');
    cm_shipping_hint([],['attributes'=>['status_date_time'=>'2026-01-05T04:00:02Z']+$push['attributes']]+$push);
    check($statusJob($id)['state']==='done');
    $mode='print-timeout';reject(fn()=>cm_shipping_label($id));reject(fn()=>cm_shipping_label($id));
    check(cm_shipment($id)['print_uuid']===null&&$created===1);
    q('UPDATE cm_shipment SET print_requested=0 WHERE sale=?',[$id]);$mode='';
    check(cm_shipping_label($id)===null);$mode='wrong';reject(fn()=>cm_shipping_label($id));$mode='';
    check(cm_shipping_label($id)==='%PDF-1.5');$mode='done';
    $act(['task'=>'shipping_status','id'=>$id]);cm_shipping_status($id);
    check(cm_shipment($id)['next_check']===null&&cm_order($id)['state']==='packed');
    check(q_val('SELECT count(*) FROM cm_shipping_event WHERE sale=?',[$id])===3);
    $mode='';reject(fn()=>cm_shipping_status($id));check(cm_shipment($id)['status']==='DELIVERED');
    ob_start();cm_customer_order(cm_order($id));$html=ob_get_clean();
    check(str_contains($html,'Доставлено')&&str_contains($html,'Доступно для выдачи')&&str_contains($html,'5555444')&&!str_contains($html,$uuid)&&!str_contains($html,'376,80'));
    check(str_contains($render($id),'Скачать этикетку'));
    $id=$order('cdek-msk10');$deliveryMode=4;
    check(cm_order($id)['shipping_postcode']===''&&str_ends_with(cm_order($id)['address'],'ПВЗ MSK10'));
    $act($parcel($id));$mode='limit';reject(fn()=>cm_shipping_quote($id));$mode='';
    check(cm_shipping_quote($id)['destination']==='Москва, тестовый ПВЗ');
    $mode='timeout';reject(fn()=>cm_shipping($id));reject(fn()=>cm_shipping($id));
    check($created===2&&cm_shipment($id)&&!cm_shipment($id)['remote']&&str_contains($render($id),'Сверить с перевозчиком'));
    $mode='wrong';reject(fn()=>cm_shipping_status($id,$uuid));check(!cm_shipment($id)['remote']);
    $mode='';reject(fn()=>cm_shipping_status($id,$uuid)); // UUID already belongs to the door order.
    $id=$order('ozon');$act($parcel($id));$mode='';$createCount=0;
    $cfg['http']=static function($method,$url,$h,$body,$pdf)use(&$id,&$mode,&$createCount){
        check($method==='POST');
        if($url==='https://xapi.ozon.ru/oauth/token'){
            check(in_array('delivery-api.posting',$body['scope'],true));return ['access_token'=>'token'];
        }
        check($h[0]==='Authorization: Bearer token');
        if($url===CM_OZON_DELIVERY.'v2/delivery/check-client'){
            check($body===['phone_number'=>'+79000000009']);
            return ['available'=>true,'is_unregistered_recipient'=>true,'required_data'=>['email'],'available_delivery_types'=>['pick_point']];
        }
        if($url===CM_OZON_DELIVERY.'v2/order/checkout'){
            check(!isset($body['recipient'])&&$body['postings'][0]['dimensions']['width_mm']===230);
            $posting=['estimated_delivery_cost'=>['amount'=>'350.00','currency_code'=>'RUB'],
                'estimated_insurance_cost'=>['amount'=>$mode==='limit'?'55':'8.50','currency_code'=>'RUB'],'estimated_delivery_days'=>3,'cutoff_at'=>'2026-07-16T12:00:00Z'];
            $row=['request_id'=>$id,'posting'=>$posting,'error'=>$mode==='error'?['message'=>'private']:null];
            return ['results'=>match($mode){'split-quote'=>[$row,$row],'wrong-shape'=>'bad',default=>[$row]}];
        }
        if($url===CM_OZON_DELIVERY.'v1/order/create'){
            $createCount++;
            check($body['recipient']['email']==='customer@example.invalid'&&preg_match('/^Idempotency-Key: [a-f0-9-]{36}$/D',$h[1]));
            $row=['request_id'=>$id,'posting_number'=>'POST-2','posting_external_id'=>"avtom-$id-1"];
            return ['order_number'=>'ORDER-2','order_external_id'=>"avtom-$id",'postings'=>$mode==='split-create'?[$row,['posting_number'=>'POST-3']]:[$row]];
        }
        if($url===CM_OZON_DELIVERY.'v1/posting/info'){
            check($body===['posting_numbers'=>['POST-2']]);
            return ['postings'=>[['order_number'=>$mode==='wrong'?'BAD':'ORDER-2','posting_number'=>'POST-2','posting_external_id'=>"avtom-$id-1",
                'status'=>'ready_for_shipping','status_changed_at'=>'2026-01-05T00:00:00.10Z']]];
        }
        if($url===CM_OZON_DELIVERY.'v1/posting/status-history'){
            check($body===['posting_number'=>'POST-2']);
            if($mode==='history-timeout')throw new CmTransient('Timeout');
            return ['history'=>[
                ['status'=>'created','status_changed_at'=>'2026-01-04T23:00:00Z'],
                ['status'=>'forming','status_changed_at'=>'2026-01-04T23:30:00Z'],
                ['status'=>'forming','status_changed_at'=>'2026-01-04T23:30:00Z'],
                ['status'=>'delivered','status_changed_at'=>'2026-01-05T00:00:00.11Z']
            ]];
        }
        if($url===CM_OZON_DELIVERY.'v1/posting/label'&&$pdf&&$body===['posting_number'=>'POST-2'])return '%PDF-1.4';
        throw new LogicException('Unexpected Ozon method');
    };
    reject(fn()=>cm_shipping_quote($id));$act(['email'=>'customer@example.invalid']+$parcel($id));
    $mode='error';reject(fn()=>cm_shipping_quote($id));$mode='limit';reject(fn()=>cm_shipping_quote($id));$mode='';
    check(cm_shipping_quote($id)['price']===35850);
    cm_shipping($id);reject(fn()=>cm_shipping($id));check(cm_order($id)['tracking']==='POST-2'&&$createCount===1);
    foreach(['forming_failed','not_accepted_to_delivery'] as $blocked){
        q('UPDATE cm_shipment SET status=? WHERE sale=?',[$blocked,$id]);
        reject(fn()=>cm_state($id,'shipped','QA'));
    }
    q("UPDATE cm_shipment SET status='' WHERE sale=?",[$id]);
    reject(fn()=>cm_shipping_label($id));$mode='wrong';reject(fn()=>cm_shipping_status($id));$mode='';
    $mode='history-timeout';cm_shipping_status($id);
    check(cm_shipment($id)['history_errors']===1&&cm_shipment($id)['status']==='ready_for_shipping');
    $mode='';cm_shipping_status($id);check(cm_shipping_label($id)==='%PDF-1.4');
    check(cm_shipment($id)['history_errors']===0&&q_val('SELECT count(*) FROM cm_shipping_event WHERE sale=?',[$id])===3);
    check(!q_val("SELECT 1 FROM cm_shipping_event WHERE sale=? AND status='delivered'",[$id]));
    check(str_contains($render($id),'Готово к отгрузке'));
    $id=$order('ozon');$act(['email'=>'customer@example.invalid']+$parcel($id));
    foreach(['split-quote','wrong-shape'] as $mode)reject(fn()=>cm_shipping_quote($id));
    $mode='';cm_shipping_quote($id);$mode='split-create';
    reject(fn()=>cm_shipping($id));reject(fn()=>cm_shipping($id));
    check($createCount===2&&cm_shipment($id)&&!cm_shipment($id)['remote']&&!cm_order($id)['tracking']);
    $id=$order('express');$act($parcel($id));$mode='';$claim=str_repeat('a',32);
    $ticket='';
    $cfg['http']=static function($method,$url,$h,$body)use($claim,$id,&$mode,&$ticket){
        check($method==='POST'&&$h===['Authorization: Bearer fixture','Accept-Language: ru']);
        if($url===CM_YANDEX_CLAIMS.'create?request_id=avtom-'.$id){
            check($body['items'][0]['size']['width']===0.23&&$body['items'][0]['weight']===0.5&&$body['items'][0]['cost_value']==='204.05');
            check($body['route_points'][1]['external_order_id']==="avtom-$id");
            $hook=$body['callback_properties']['callback_url'];
            check(str_starts_with($hook,site_url('/shipping-notification?ticket='))&&str_ends_with($hook,'&'));
            parse_str(parse_url($hook,PHP_URL_QUERY),$args);$ticket=$args['ticket'];
            throw new CmTransient('Timeout');
        }
        if($url===CM_YANDEX_CLAIMS.'info?claim_id='.$claim){
            check($body===null);
            return ['id'=>$claim,'updated_ts'=>$mode==='stale'?'2026-07-05T11:00:00.020Z':'2026-07-05T11:00:00.050Z','status'=>'pickuped',
                'route_points'=>[['type'=>'destination','external_order_id'=>$mode==='wrong'?'other':"avtom-$id"]]];
        }
        throw new LogicException('Unexpected Yandex method');
    };
    reject(fn()=>cm_shipping($id));reject(fn()=>cm_shipping($id));
    $reconcile=['task'=>'shipping_reconcile','id'=>$id,'candidate'=>$claim];
    $mode='wrong';reject(fn()=>$act($reconcile));check(!cm_shipment($id)['remote']);
    $mode='';$act($reconcile);check(cm_order($id)['tracking']===$claim&&cm_shipment($id)['title']==='Передано курьеру');
    $notice=['claim_id'=>$claim,'updated_ts'=>'2026-07-05T11:00:01.050Z','ticket'=>$ticket];
    cm_shipping_hint(['ticket'=>'wrong']+$notice,[]);check(!$statusJob($id));
    cm_shipping_hint(['claim_id'=>'other']+$notice,[]);check(!$statusJob($id));
    cm_shipping_hint(['updated_ts'=>'2026-07-05T11:00:00.010Z']+$notice,[]);check(!$statusJob($id));
    $cfg['delivery']['express']['status_push']=false;cm_shipping_hint($notice,[]);check(!$statusJob($id));
    $cfg['delivery']['express']['status_push']=true;cm_shipping_hint($notice,[]);cm_shipping_hint($notice,[]);
    check($statusJob($id)['state']==='pending'&&cm_shipment($id)['status']==='pickuped');
    check(!str_contains(cm_json($statusJob($id)),$ticket)&&!str_contains(cm_json(cm_shipment($id)),$ticket));
    check(cm_job($statusJob($id))&&cm_shipment($id)['next_check']<=time()+15);
    $mode='stale';reject(fn()=>cm_shipping_status($id));
    $cfg['network_lock']=true;reject(fn()=>cm_shipping_status($id));check(cm_delivery()===['pickup'=>['label'=>'Самовывоз','price'=>0]]);
    check(!str_contains(cm_json(q_all("SELECT payload,error FROM cm_job WHERE kind IN ('delivery','shipping_status')")),'test-secret'));
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$savedConfig;$GLOBALS['avtom_admin_user']=$savedUser;
    $_SESSION=$savedSession;unset($GLOBALS['cm_conn_cache']);
}
