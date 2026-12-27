<?php
if(!defined('AVTOM'))exit;

require_once __DIR__.'/shipping_events.php';

const CM_CDEK='https://api.cdek.ru/v2/';
const CM_OZON_DELIVERY='https://api-delivery.ozon.ru/';
const CM_YANDEX_CLAIMS='https://b2b.taxi.yandex.net/b2b/cargo/integration/v2/claims/';
const CM_SHIPPING_RATES=['cdek-v2','ozon-delivery'];

function cm_cdek_point($value):string {
    $code=strtoupper(cm_text($value,32));
    cm_require($code!=='0'&&preg_match('/^[A-Z0-9_-]+$/D',$code),'Проверьте код пункта выдачи СДЭК.');
    return $code;
}
function cm_cdek_config(array $api):void {
    cm_conn_required($api,['client','secret','from_code','tariff','phone','contact','address']);
    cm_int($api['from_code'],1,2147483647);
    cm_int($api['tariff'],1,2147483647);
    cm_phone($api['phone']);cm_recipient($api['contact']);cm_address(cm_text($api['address'],255));
    if(!empty($api['point']))cm_cdek_point($api['point']);
    cm_require(cm_cents($api['limit']??'')>0,'Укажите максимальную стоимость доставки СДЭК для магазина.');
}
function cm_cdek_ready(array $api):bool {
    try{cm_cdek_config($api);return true;}catch(DomainException $e){return false;}
}
function cm_shipping_postcode($value):string {
    $value=cm_text($value,6,true);
    cm_require(preg_match('/^[1-9][0-9]{5}$/D',$value),'Укажите шестизначный почтовый индекс для доставки СДЭК.');
    return $value;
}
function cm_shipping_point(array $api):string {
    if(!empty($api['dynamic_points']))return '';
    return match($api['driver']??''){
        'ozon-delivery'=>(string)cm_int($api['point_id']??'',1,99999999999),
        'cdek-v2'=>!empty($api['point'])?cm_cdek_point($api['point']):'',
        default=>''
    };
}
function cm_shipment(int $sale):?array {
    return q_one('SELECT * FROM cm_shipment WHERE sale=?',[$sale]);
}
// Fixed routes also bind the contract and dispatch location at checkout.
// A change of the merchant's spending limit alone does not redirect a parcel.
function cm_shipping_route_ref(array $api):string {
    $settings=match($api['driver']??'bridge'){
        'cdek-v2'=>[(int)($api['from_code']??0),$api['address']??'',(int)($api['tariff']??0)],
        'ozon-delivery'=>[(int)($api['shipment_method_id']??0)],
        'yandex-express'=>[$api['sender']['address']??[],$api['class']??'courier'],
        default=>[$api['token']??'']
    };
    return hash('sha256',cm_json([cm_carrier_account($api),cm_shipping_point($api),$settings]));
}
function cm_shipping_busy(int $id):bool {
    return (bool)q_val("SELECT 1 FROM cm_job WHERE uniq=? AND state IN ('running','pending','retry')",["delivery:$id"]);
}
function cm_shipping_transition(array $o,string $state):void {
    if(!in_array($state,['cancelled','shipped'],true))return;
    $s=cm_shipment($o['id']);
    if(!$s)return; // A queued job checks the order state again under the writer lock.
    cm_require($s['remote'],'Сначала сверьте создание отправления у перевозчика.');
    if($s['driver']==='bridge')return;
    $void=in_array($s['status'],['INVALID','REMOVED','CANCELED','canceled','cancelled','cancelled_by_taxi','cancelled_with_payment','returned_finish','failed'],true);
    if($state==='cancelled')cm_require($void,'Сначала отмените отправление в кабинете перевозчика и обновите статус доставки.');
    else{
        $blocked=in_array($s['status'],['forming_failed','not_accepted_to_delivery','estimating_failed','performer_not_found',
            'cancelled_with_items_on_hands','returning','return_arrived','ready_for_return_confirmation','returned'],true);
        cm_require(!$void&&!$blocked&&$s['tracking']&&$s['tracking']===$o['tracking'],
            'Сверьте номер и статус отправления перед передачей товара.');
    }
}
function cm_shipping_route(array $o,?string $driver=null):array {
    $api=cm_cfg('delivery',[])[$o['delivery']]??[];
    $api['driver']??='bridge';
    cm_require($o['market']==='site'&&$o['delivery']!=='pickup'&&cm_cfg('network')===true&&!empty($api['enabled'])
        &&isset(CM_CONN_DRIVERS[$api['driver']])&&($driver===null||$api['driver']===$driver),'Проверьте подключение службы доставки в заказе.');
    $s=cm_shipment($o['id']);
    if(!$s&&isset($o['route_ref']))cm_require(empty($api['dynamic_points'])&&hash_equals($o['route_ref'],cm_shipping_route_ref($api)),
        'Изменился договор, склад или способ отгрузки. Перед отправкой восстановите исходные настройки доставки.');
    if(isset($s['account_ref']))cm_require($s['account_ref']===cm_carrier_account($api),
        'Изменился аккаунт службы доставки. Для сверки восстановите исходное подключение.');
    return $api;
}
function cm_shipping_context(int $id):array {
    $o=cm_order($id);$api=cm_shipping_route($o);$driver=$api['driver'];
    cm_require($o['state']==='packed'&&$o['payment']==='paid'&&!$o['tracking']&&!cm_shipment($id),
        'Нужен оплаченный, собранный заказ без отправления или незавершённой заявки.');
    $p=q_one('SELECT * FROM cm_parcel WHERE sale=?',[$id]);
    cm_require($p,'Сохраните получателя и размеры посылки.');
    foreach(['length','width','height'] as $key)cm_int($p[$key],1,500);
    cm_int($p['weight'],1,100000);
    cm_require(cm_recipient($p['recipient'])===$p['recipient']&&cm_phone($p['phone'])===$p['phone'],
        'Проверьте имя и телефон получателя. Сохраните посылку заново.');
    $lines=q_all('SELECT id,sku,title,qty,price FROM cm_line WHERE sale=? ORDER BY id',[$id]);
    cm_require($lines,'В заказе нет товаров.');
    $point=cm_shipping_point($api);$destination='';
    if($o['point_details']!==''||!empty($api['dynamic_points'])){
        $saved=json_decode($o['point_details'],true);
        cm_require(!empty($api['dynamic_points'])&&($saved['carrier']??null)===cm_point_account($api),
            'Способ отгрузки изменился. Восстановите исходное подключение и проверьте ПВЗ.');
        $point=$driver==='cdek-v2'?cm_cdek_point($saved['code']):(string)cm_int($saved['code'],1,99999999999);
        $destination=cm_point_address($saved['address']);
        cm_require($o['address']===$destination.' · ПВЗ '.$point,'Проверьте сохранённый адрес пункта выдачи.');
    }elseif($point!=='')cm_require($o['address']===$api['label'].' · ПВЗ '.$point,'Пункт выдачи изменён. Сверьте адрес с покупателем.');
    if($driver==='cdek-v2'){
        cm_cdek_config($api);
        if(!$point)cm_shipping_postcode($o['shipping_postcode']);
    }
    $ref='avtom-'.$id;
    $digest=hash('sha256',cm_json([$o,$api,$p,$lines]));
    return compact('id','o','api','driver','p','lines','point','ref','digest','destination');
}
function cm_shipping_headers(array $api,string $purpose='shipping'):array {
    $driver=$api['driver'];
    if($driver==='yandex-express')$token=$api['token']??'';
    else{
        cm_conn_required($api,['client','secret']);
        $body=['client_id'=>$api['client'],'client_secret'=>$api['secret'],'grant_type'=>'client_credentials'];
        $auth=match($driver){
            'cdek-v2'=>cm_http('POST',CM_CDEK.'oauth/token',[],$body,false,true),
            'ozon-delivery'=>cm_http('POST','https://xapi.ozon.ru/oauth/token',[],$body+['scope'=>match($purpose){
                'points'=>['delivery-api.delivery-point'],
                'point-plan'=>['delivery-api.delivery-point','delivery-api.delivery','delivery-api.order'],
                'shipment-method'=>['delivery-api.shipment-method'],
                'return'=>['delivery-api.posting','delivery-api.return'],
                'shipping'=>['delivery-api.delivery','delivery-api.order','delivery-api.posting']
            }])
        };
        $token=$auth['access_token']??'';
    }
    cm_require(is_string($token)&&preg_match('/^[!-~]{1,8192}$/D',$token),'Проверьте ключи и доступ службы доставки.');
    $headers=['Authorization: Bearer '.$token];
    if($driver==='yandex-express')$headers[]='Accept-Language: ru';
    return $headers;
}
function cm_shipping_weights(array $lines,array $weights,int $gross):array {
    $out=[];$sum=0;
    foreach($lines as $l){
        $w=cm_int($weights[$l['id']]??'',1,$gross);
        $out[$l['id']]=$w;
        $sum+=$w*$l['qty'];
    }
    cm_require($sum<=$gross,'Масса всех товаров превышает массу посылки. Проверьте граммы и количество.');
    return $out;
}
// Distribute rounding differences across units of the same SKU. Declared values
// include the order discounts and exclude freight. Nothing is due on receipt.
function cm_cdek_items(array $ctx):array {
    ['o'=>$o,'p'=>$p,'lines'=>$lines]=$ctx;
    $weights=cm_shipping_weights($lines,json_decode($p['item_weights'],true)??[],$p['weight']);
    cm_require($o['total']>$o['freight'],'Проверьте объявленную стоимость товаров для СДЭК.');
    $items=[];
    foreach(cm_billing_rows($o,$lines) as $row){
        if($row['service'])continue;
        $items[]=['name'=>$row['name'],'ware_key'=>$row['sku'],'payment'=>['value'=>0],'weight'=>$weights[$row['line']],
            'amount'=>$row['qty'],'cost'=>$row['price']/100];
    }
    return $items;
}
function cm_cdek_plan(array $ctx,array $headers):array {
    ['o'=>$o,'api'=>$g,'p'=>$p,'point'=>$point,'ref'=>$ref]=$ctx;
    $items=cm_cdek_items($ctx);
    $destination='';
    if($point!==''){
        $rows=cm_http('GET',CM_CDEK.'deliverypoints?code='.rawurlencode($point).'&is_handout=true',$headers);
        $row=$rows[0]??[];$loc=$row['location']??[];
        cm_require(count($rows)===1&&($row['code']??'')===$point&&($row['type']??'')==='PVZ'&&($loc['country_code']??'')==='RU'
            &&($row['is_handout']??true)===true&&$p['weight']>1000*($row['weight_min']??0)
            &&(!isset($row['weight_max'])||$p['weight']<=1000*$row['weight_max']),'Пункт СДЭК недоступен для выдачи этой посылки.');
        $destination=cm_text($loc['address_full']??'',400);
        if(!empty($g['dynamic_points']))cm_require($destination===($ctx['destination']??''),
            'ПВЗ СДЭК изменился. Сверьте адрес с покупателем.');
        $to=['code'=>cm_int($loc['city_code']??'',1,2147483647)];
        $address=['delivery_point'=>$point];
    }else{
        $to=['country_code'=>'RU','postal_code'=>$o['shipping_postcode']];
        $address=['to_location'=>$to+['address'=>cm_address($o['address'])]];
    }
    $from=['code'=>(int)$g['from_code']];
    $pack=array_intersect_key($p,array_flip(['length','width','height','weight']));
    $query=['type'=>1,'from_location'=>$from,'to_location'=>$to,'packages'=>[$pack]];
    $list=cm_http('POST',CM_CDEK.'calculator/tarifflist',$headers,$query);
    $tariff=(int)$g['tariff'];$available=false;
    foreach($list['tariff_codes']??[] as $option){
        if(($option['tariff_code']??null)===$tariff&&in_array($option['delivery_mode']??null,$point?[2,4]:[1,3],true)
            &&empty($option['errors']))$available=true;
    }
    cm_require($available&&empty($list['errors']),'Тариф СДЭК недоступен для выбранного адреса, способа выдачи или габаритов.');
    $services=[['code'=>'INSURANCE','parameter'=>cm_decimal($o['total']-$o['freight'])]];
    $r=cm_http('POST',CM_CDEK.'calculator/tariff',$headers,$query+['tariff_code'=>$tariff,'services'=>$services]);
    cm_require(empty($r['errors'])&&($r['currency']??'')==='RUB'&&isset($r['total_sum'])&&is_numeric($r['total_sum']),
        'СДЭК не подтвердил итоговую стоимость в рублях.');
    $price=cm_cents($r['total_sum']);
    $min=cm_int($r['period_min']??'',0,365);$max=cm_int($r['period_max']??'',$min,365);
    $term="Рабочих дней от $min до $max";
    $body=$address+['type'=>1,'number'=>$ref,'tariff_code'=>$tariff,'from_location'=>$from+['address'=>$g['address']],
        'sender'=>['name'=>$g['contact'],'phones'=>[['number'=>cm_phone($g['phone'])]]],
        'recipient'=>['name'=>$p['recipient'],'phones'=>[['number'=>$p['phone']]]],
        'packages'=>[$pack+['number'=>'1','items'=>$items]]];
    return compact('price','term','destination','body');
}
function cm_ozon_plan(array $ctx,array $headers):array {
    ['id'=>$id,'o'=>$o,'api'=>$g,'p'=>$p,'point'=>$point,'ref'=>$ref]=$ctx;
    $recipient=['phone_number'=>$p['phone']];
    $client=cm_http('POST',CM_OZON_DELIVERY.'v2/delivery/check-client',$headers,$recipient);
    cm_require(($client['available']??false)===true&&is_array($client['available_delivery_types']??null)&&in_array('pick_point',$client['available_delivery_types'],true)
        &&is_bool($client['is_unregistered_recipient']??null)&&is_array($client['required_data']??null)&&!array_diff($client['required_data'],['email']),'Ozon не подтвердил доставку получателю в пункт выдачи.');
    if(in_array('email',$client['required_data'],true)||!empty($client['is_unregistered_recipient'])){
        cm_require(filter_var($p['email'],FILTER_VALIDATE_EMAIL),'Ozon запрашивает почту получателя. Уточните её и сохраните в посылке.');
        $recipient['email']=$p['email'];
    }
    $post=['request_id'=>$id,'shipment_method_id'=>cm_int($g['shipment_method_id']??'',1,99999999999),'cutoff_at'=>null,
        'declared_value'=>['amount'=>cm_decimal($o['total']-$o['freight']),'currency_code'=>'RUB'],
        'dimensions'=>['weight_g'=>$p['weight'],'length_mm'=>$p['length']*10,'width_mm'=>$p['width']*10,'height_mm'=>$p['height']*10]];
    $destination=!empty($g['dynamic_points'])?cm_point_confirm_ozon($headers,$post,$point,$ctx['destination']):'';
    $body=['postings'=>[$post],'delivery'=>['delivery_point'=>['delivery_point_id'=>(int)$point]]];
    $results=cm_http('POST',CM_OZON_DELIVERY.'v2/order/checkout',$headers,$body)['results']??[];
    $r=$results[0]??[];$q=$r['posting']??[];
    cm_require(is_array($results)&&array_is_list($results)&&count($results)===1&&($r['request_id']??null)===$id&&empty($r['error'])&&empty($r['errors']),
        'Ozon не подтвердил доставку. Проверьте ПВЗ и габариты.');
    $price=0;
    foreach(['estimated_delivery_cost','estimated_insurance_cost'] as $k){
        cm_require(($q[$k]['currency_code']??'')==='RUB'&&is_numeric($q[$k]['amount']??null),'Проверьте тариф и страховку Ozon в рублях.');
        $price+=cm_cents($q[$k]['amount']);
    }
    $term='Дней в пути · '.cm_int($q['estimated_delivery_days']??'',0,365);
    $body+=['order_external_id'=>$ref,'recipient'=>$recipient+['full_name'=>$p['recipient']]];
    $body['postings'][0]+=['posting_external_id'=>$ref.'-1','description'=>'Автозапчасти, заказ №'.$id];
    return compact('price','term','destination','body');
}
function cm_shipping_plan(array $ctx):array {
    ['id'=>$id,'o'=>$o,'api'=>$g,'p'=>$p,'driver'=>$driver,'ref'=>$ref]=$ctx;
    $headers=$driver==='bridge'?[]:cm_shipping_headers($g,!empty($g['dynamic_points'])?'point-plan':'shipping');
    if(in_array($driver,CM_SHIPPING_RATES,true)){
        $plan=$driver==='cdek-v2'?cm_cdek_plan($ctx,$headers):cm_ozon_plan($ctx,$headers);
        cm_require($plan['price']>0&&$plan['price']<=cm_cents($g['limit']??$g['price']),
            'Расчёт перевозчика '.cm_rub($plan['price']).'. Проверьте тариф и лимит в подключениях.');
        return $plan+compact('headers');
    }
    if($driver==='yandex-express'){
        cm_require(!empty($g['sender']),'Укажите отправителя Яндекс Доставки.');
        $body=['items'=>[['pickup_point'=>1,'dropoff_point'=>2,'title'=>"Заказ №$id",'quantity'=>1,
            'size'=>['length'=>$p['length']/100,'width'=>$p['width']/100,'height'=>$p['height']/100],
            'weight'=>$p['weight']/1000,'cost_value'=>cm_decimal($o['total']-$o['freight']),'cost_currency'=>'RUB']],
            'route_points'=>[['point_id'=>1,'visit_order'=>1,'type'=>'source']+$g['sender'],
                ['point_id'=>2,'visit_order'=>2,'type'=>'destination','external_order_id'=>$ref,
                 'address'=>['fullname'=>$o['address']],'contact'=>['name'=>$p['recipient'],'phone'=>$p['phone']]]],
            'client_requirements'=>['taxi_class'=>$g['class']??'courier'],'skip_client_notify'=>false];
        if(!empty($g['status_push'])){
            $ticket=cm_id();
            $callback=site_url('/shipping-notification?ticket='.$ticket.'&');
            cm_require(CM_CANONICAL&&str_starts_with($callback,'https://'),'Укажите постоянный HTTPS-адрес для уведомлений о доставке.');
            $body['callback_properties']=['callback_url'=>$callback];
            return compact('headers','body')+['price'=>null,'term'=>'','destination'=>'','callback_ref'=>hash('sha256',$ticket)];
        }
    }else{
        cm_require(cm_conn_adapter($g)&&!empty($g['token']),'Подключите адаптер доставки.');
        $items=array_map(static fn($l)=>array_diff_key($l,['id'=>1]),$ctx['lines']);
        $body=['reference'=>$ref,'address'=>$o['address'],'items'=>$items,'currency'=>'RUB','amount'=>$o['total'],
            'parcel'=>array_diff_key($p,['email'=>1,'item_weights'=>1])];
    }
    return compact('headers','body')+['price'=>null,'term'=>'','destination'=>''];
}

function cm_shipping_contact_changes(array $o,array $p):array {
    $changes=[];
    foreach(['recipient'=>'Имя','phone'=>'Телефон'] as $key=>$label)
        if($o[$key]!==$p[$key])$changes[$label]=[$o[$key],$p[$key]];
    if($p['email']!==''){
        $email=q_val('SELECT email FROM cm_customer WHERE id=? AND verified=1',[$o['customer']])??'';
        if(mb_strtolower($p['email'])!==mb_strtolower($email))$changes['Почта']=[$email,$p['email']];
    }
    return $changes;
}
function cm_shipping_confirm_contact(array $ctx,array $v):void {
    if(!cm_shipping_contact_changes($ctx['o'],$ctx['p']))return;
    cm_require(cm_conn_tick($v,'confirm_recipient')&&($v['contact_ref']??null)===$ctx['digest'],
        'Получатель отличается от данных покупателя. Обновите заказ и подтвердите согласованные контакты.');
}
function cm_shipping_quote(int $id,?array $action=null):array {
    cm_billing_wait_guard("delivery:$id");
    $ctx=cm_shipping_context($id);
    if($action!==null)cm_shipping_confirm_contact($ctx,$action);
    cm_require(in_array($ctx['driver'],CM_SHIPPING_RATES,true)&&!cm_shipping_busy($id),'Проверьте способ доставки и очередь.');
    q('DELETE FROM cm_shipping_quote WHERE sale=?',[$id]);
    $plan=cm_shipping_plan($ctx);
    return cm_tx(function()use($id,$ctx,$plan){
        cm_conn_read(true);
        cm_require(cm_shipping_context($id)['digest']===$ctx['digest']&&!cm_shipping_busy($id),'Посылка или условия изменились. Повторите расчёт.');
        $quote=['sale'=>$id,'digest'=>$ctx['digest'],'created'=>time()]+array_intersect_key($plan,array_flip(['price','term','destination']));
        q('DELETE FROM cm_shipping_quote WHERE sale=?',[$id]);
        q_ins('cm_shipping_quote',$quote);
        return $quote;
    });
}
function cm_shipping_approval(array $ctx,?array $plan=null):string {
    $quote=[];
    if(in_array($ctx['driver'],CM_SHIPPING_RATES,true)){
        $quote=q_one('SELECT * FROM cm_shipping_quote WHERE sale=?',[$ctx['id']]);
        cm_require($quote&&$quote['created']>=time()-900&&$quote['digest']===$ctx['digest'],'Проверьте тариф для текущей посылки. Расчёт действует 15 минут.');
        if($plan)foreach(['price','term','destination'] as $k)
            cm_require($quote[$k]===$plan[$k],'Условия доставки изменились. Запросите тариф ещё раз.');
    }
    return hash('sha256',cm_json([$ctx['digest'],$quote]));
}
function cm_shipping_identifier($value,bool $uuid=false):string {
    $value=cm_text($value,128,true);
    $pattern=$uuid?'/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD':'/^[A-Za-z0-9_-][A-Za-z0-9_.-]{0,127}$/D';
    cm_require(preg_match($pattern,$value),'Проверьте номер заявки в кабинете перевозчика.');
    return $value;
}
function cm_cdek_created(array $result):string {
    $request=$result['requests'][0]??[];
    cm_require(empty($result['errors'])&&empty($request['errors'])&&in_array($request['state']??'',['ACCEPTED','WAITING','SUCCESSFUL'],true),
        'СДЭК не подтвердил регистрацию. Сверьте результат операции в кабинете.');
    return cm_shipping_identifier($result['entity']['uuid']??'',true);
}
function cm_shipping_create(array $ctx,array $plan):array {
    ['id'=>$id,'api'=>$api,'driver'=>$driver,'ref'=>$ref]=$ctx;
    ['headers'=>$headers,'body'=>$body]=$plan;
    if($driver==='cdek-v2'){
        $remote=cm_cdek_created(cm_http('POST',CM_CDEK.'orders',$headers,$body));
        // Registration is asynchronous. A UUID is not a waybill number.
        return [$remote,null];
    }
    if($driver==='ozon-delivery'){
        $hash=hash('sha256',site_url().'/order/'.$id);
        $uuid=substr($hash,0,8).'-'.substr($hash,8,4).'-4'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20,12);
        $headers[]='Idempotency-Key: '.$uuid;
        $r=cm_http('POST',CM_OZON_DELIVERY.'v1/order/create',$headers,$body);$post=$r['postings'][0]??[];
        cm_require(is_array($r['postings']??null)&&array_is_list($r['postings'])&&count($r['postings'])===1&&($post['request_id']??null)===$id&&($r['order_external_id']??$ref)===$ref
            &&($post['posting_external_id']??$ref.'-1')===$ref.'-1','Ozon вернул другие реквизиты. Сверьте отправление в кабинете.');
        return [cm_shipping_identifier($r['order_number']??''),cm_shipping_identifier($post['posting_number']??'')];
    }
    if($driver==='yandex-express'){
        $r=cm_http('POST',CM_YANDEX_CLAIMS.'create?request_id='.rawurlencode($ref),$headers,$body);
        $tracking=cm_shipping_identifier($r['id']??'');
    }else $tracking=cm_text(cm_bridge($api,'shipping.create',$body)['tracking']??'');
    return [$tracking,$tracking];
}
function cm_shipping_tracking(int $id,string $number,string $driver):void {
    q_upd('cm_order',['tracking'=>$number,'updated'=>time()],$id);
    cm_notify($id,($driver==='yandex-express'?'Заявка на доставку':'Отправление').' №'.$number);
}
function cm_shipping(int $id):void {
    $ctx=cm_shipping_context($id);$driver=$ctx['driver'];
    $approval=cm_shipping_approval($ctx);
    $job=q_one('SELECT payload FROM cm_job WHERE uniq=?',["delivery:$id"]);
    if($job)cm_require((json_decode($job['payload'],true)['approval']??'')===$approval,'Заявка устарела. Подтвердите её заново в заказе.');
    $plan=cm_shipping_plan($ctx);
    // Finish all read-only requests first. Commit a unique guard before the
    // mutating call. A timeout, lost response or crash must leave the guard in place.
    cm_tx(function()use($id,$driver,$approval,$plan,$ctx){
        cm_conn_read(true);
        cm_require(cm_shipping_approval(cm_shipping_context($id),$plan)===$approval,'Условия изменились. Обновите данные заказа.');
        q_ins('cm_shipment',['sale'=>$id,'driver'=>$driver,'account_ref'=>cm_carrier_account($ctx['api']),'callback_ref'=>$plan['callback_ref']??null,'price'=>$plan['price'],'term'=>$plan['term'],'created'=>time()]);
    });
    try{
        [$remote,$tracking]=cm_shipping_create($ctx,$plan);
    }catch(CmRequestRejected $e){
        // An adapter can hide a downstream success even behind a 4xx.
        if($driver!=='bridge')q('DELETE FROM cm_shipment WHERE sale=? AND remote IS NULL',[$id]);
        throw $e;
    }
    cm_tx(function()use($id,$driver,$remote,$tracking){
        $next=$driver==='bridge'?null:time()+20;
        cm_require(q('UPDATE cm_shipment SET remote=?,tracking=?,next_check=? WHERE sale=? AND remote IS NULL',
            [$remote,$tracking,$next,$id])->rowCount(),'Заявка уже сверена. Обновите заказ.');
        if($tracking!==null)cm_shipping_tracking($id,$tracking,$driver);
        cm_log('Заявка на доставку зарегистрирована',"Заказ №$id");
    });
}
function cm_shipping_cycle():void {
    if(cm_cfg('network')!==true)return;
    // Reuse one status job per sale. A failed job stays visible for review.
    foreach(q_all('SELECT s.sale AS id FROM cm_shipment s LEFT JOIN cm_job j ON j.uniq=\'shipping_status:\'||s.sale
        WHERE s.next_check<=? AND (j.state IS NULL OR j.state IN (\'done\',\'skipped\')) ORDER BY s.next_check LIMIT 30',[time()]) as $row){
        $key='shipping_status:'.$row['id'];
        cm_queue('shipping_status',$key,$row);
        q("UPDATE cm_job SET state='pending',next=?,updated=?,attempts=0,error='' WHERE uniq=? AND state IN ('done','skipped')",[time(),time(),$key]);
    }
}

const CM_YANDEX_SHIPPING_STATUS=[
    'new'=>'Заявка создана','estimating'=>'Расчёт стоимости','estimating_failed'=>'Расчёт не удался',
    'ready_for_approval'=>'Ожидает подтверждения магазина','accepted'=>'Заявка подтверждена',
    'performer_lookup'=>'Поиск курьера','performer_draft'=>'Подбор курьера','performer_found'=>'Курьер едет к отправителю',
    'performer_not_found'=>'Курьер не найден','pickup_arrived'=>'Курьер у отправителя',
    'ready_for_pickup_confirmation'=>'Идёт передача курьеру','pickuped'=>'Передано курьеру','delivery_arrived'=>'Курьер у получателя',
    'ready_for_delivery_confirmation'=>'Ожидает подтверждения вручения','pay_waiting'=>'Ожидает оплаты',
    'delivered'=>'Вручено','delivered_finish'=>'Доставка завершена','returning'=>'Возвращается отправителю',
    'return_arrived'=>'Курьер в точке возврата','ready_for_return_confirmation'=>'Подтверждение возврата',
    'returned'=>'Возвращено','returned_finish'=>'Возврат завершён','cancelled_by_taxi'=>'Отменено курьером',
    'cancelled'=>'Отменено','cancelled_with_payment'=>'Отменено с возвратом','cancelled_with_items_on_hands'=>'Отменено без возврата товара',
    'failed'=>'Ошибка доставки'
];
const CM_OZON_SHIPPING_STATUS=[
    'created'=>'Отправление создано','forming'=>'Подтверждается','forming_failed'=>'Ошибка подтверждения',
    'ready_for_shipping'=>'Готово к отгрузке','in_container'=>'Добавлено в грузоместо','acceptance_in_progress'=>'Идёт приёмка',
    'on_way'=>'В пути','not_accepted_to_delivery'=>'Не принято в сортировочном центре','in_delivery_point'=>'В пункте выдачи',
    'in_courier_service'=>'У курьера Ozon','delivered'=>'Доставлено','canceled'=>'Отменено'
];
const CM_OZON_PRINTABLE=['ready_for_shipping','in_container','acceptance_in_progress'];
function cm_shipping_timestamp($value):int {
    $raw=cm_text($value,48);
    if(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:?\d\d)$/D',$raw)){
        try{
            $d=new DateTimeImmutable($raw);
            if($d->getTimestamp()>0&&$d->format('Y-m-d\TH:i:s')===substr($raw,0,19))return (int)$d->format('Uu');
        }catch(Exception $e){}
    }
    throw new DomainException('Служба доставки вернула неизвестную дату статуса.');
}
function cm_shipping_remote_status(array $s,array $headers,string $candidate):array {
    $ref='avtom-'.$s['sale'];$driver=$s['driver'];$remote=$s['remote'];$tracking=$s['tracking'];
    $mismatch='Номер отправления не совпадает с заказом. Проверьте данные перевозчика.';
    if($driver==='cdek-v2'){
        $remote=cm_shipping_identifier($remote??$candidate,true);
        $r=cm_http('GET',CM_CDEK.'orders/'.$remote,$headers);
        $entity=$r['entity']??[];
        cm_require(($entity['uuid']??'')===$remote&&empty($entity['is_return'])&&empty($entity['is_reverse'])
            &&empty($entity['is_client_return'])&&($entity['number']??$ref)===$ref,$mismatch);
        foreach($r['requests']??[] as $request){
            if(($request['type']??'')!=='CREATE')continue;
            if(($request['state']??'')==='INVALID'&&$s['remote']&&empty($entity['cdek_number'])){
                $at=cm_shipping_timestamp($request['date_time']??'');
                cm_require(!$s['tracking']&&$at<=(time()+300)*1000000,'Проверьте отказ в регистрации заказа СДЭК.');
                return ['remote'=>$remote,'tracking'=>null,'status'=>'INVALID','title'=>'Регистрация отклонена СДЭК','at'=>$at,'terminal'=>true];
            }
            if(in_array($request['state']??'',['ACCEPTED','WAITING'],true)&&empty($entity['cdek_number']))
                throw new CmTransient('СДЭК ещё регистрирует заказ. Повторите проверку позднее.');
        }
        cm_require(($entity['number']??'')===$ref,$mismatch);
        if(empty($entity['statuses'])||empty($entity['cdek_number']))throw new CmTransient('Ожидается накладная СДЭК.');
        $tracking=cm_shipping_identifier($entity['cdek_number']);
        $at=0;$history=[];
        cm_require(is_array($entity['statuses'])&&count($entity['statuses'])<=500,'Проверьте историю отправления СДЭК.');
        foreach($entity['statuses'] as $event){
            $time=cm_shipping_timestamp($event['date_time']??'');
            $code=cm_text($event['code']??'',80);$name=cm_text($event['name']??'',150);
            $history[]=[$code,$name,$time];
            if($time>$at){$at=$time;$status=$code;$title=$name;}
        }
        $terminal=in_array($status,['DELIVERED','REMOVED','INVALID','CANCELED'],true);
    }elseif($driver==='ozon-delivery'){
        $tracking=cm_shipping_identifier($tracking??$candidate);
        $rows=cm_http('POST',CM_OZON_DELIVERY.'v1/posting/info',$headers,['posting_numbers'=>[$tracking]])['postings']??[];
        $r=$rows[0]??[];
        cm_require(is_array($rows)&&array_is_list($rows)&&count($rows)===1&&($r['posting_number']??null)===$tracking
            &&($remote===null||($r['order_number']??null)===$remote)
            &&($r['posting_external_id']??($s['tracking']?$ref.'-1':''))===$ref.'-1',$mismatch);
        $remote=cm_shipping_identifier($r['order_number']??'');
        $status=$r['status']??'';$title=CM_OZON_SHIPPING_STATUS[$status]??'';
        $at=cm_shipping_timestamp($r['status_changed_at']??'');
        $terminal=in_array($status,['delivered','canceled'],true);
    }else{
        cm_require($driver==='yandex-express','Проверяйте отправление у перевозчика.');
        $tracking=$remote=cm_shipping_identifier($remote??$candidate);
        $r=cm_http('POST',CM_YANDEX_CLAIMS.'info?claim_id='.rawurlencode($remote),$headers);
        cm_require(($r['id']??'')===$remote,$mismatch);
        $destination=array_values(array_filter($r['route_points']??[],static fn($p)=>($p['type']??'')==='destination'));
        cm_require(count($destination)<=1&&($destination[0]['external_order_id']??($s['remote']?$ref:''))===$ref,$mismatch);
        $status=$r['status']??'';$title=CM_YANDEX_SHIPPING_STATUS[$status]??'';
        $at=cm_shipping_timestamp($r['updated_ts']??'');
        $terminal=in_array($status,['cancelled','cancelled_by_taxi','cancelled_with_payment','cancelled_with_items_on_hands','failed','delivered_finish','returned_finish'],true);
    }
    cm_require($title!==''&&(!$s['tracking']||$s['tracking']===$tracking),'Проверьте новый статус или номер отправления у перевозчика.');
    cm_require($at<=(time()+300)*1000000,'Перевозчик вернул дату из будущего. Проверьте время на сервере.');
    return compact('remote','tracking','status','title','at','terminal')+['history'=>$history??[]];
}
function cm_shipping_status(int $id,string $candidate=''):void {
    cm_billing_wait_guard("delivery:$id");
    cm_billing_wait_guard("shipping_status:$id");
    try{cm_shipping_read_status($id,$candidate);}
    catch(CmServiceWait $e){
        // A lost registration must never be recovered by guessing a waybill.
        if(!empty(cm_shipment($id)['remote']))cm_billing_status_wait('shipping_status',$id,$e);
        throw $e;
    }
}
function cm_shipping_read_status(int $id,string $candidate):void {
    $o=cm_order($id);$s=cm_shipment($id);
    $api=cm_shipping_route($o,$s['driver']??null);$driver=$api['driver'];
    // Older releases only recorded the Ozon order number or Yandex claim ID.
    $legacy=!$s;
    if($legacy&&$o['tracking']&&in_array($driver,['ozon-delivery','yandex-express'],true)){
        $s=['sale'=>$id,'driver'=>$driver,'remote'=>$o['tracking'],'tracking'=>$driver==='yandex-express'?$o['tracking']:null];
    }
    cm_require($s&&$driver!=='bridge'&&($s['remote']||$candidate!==''),'Сначала сверьте заявку со службой доставки.');
    $headers=cm_shipping_headers($api);
    $data=cm_shipping_remote_status($s,$headers,$candidate);
    $historyFailed=false;
    if($driver==='ozon-delivery'&&(($s['status_at']??0)<$data['at']||!empty($s['history_errors']))){
        try{$data['history']=cm_ozon_shipping_history($headers,$data);}
        catch(DomainException){$historyFailed=true;} // Keep the independently verified current state.
    }
    cm_tx(function()use($id,$data,$driver,$legacy,$s,$api,$historyFailed){
        cm_conn_read(true);
        cm_require(cm_carrier_account(cm_shipping_route(cm_order($id),$driver))===cm_carrier_account($api),
            'При проверке изменился аккаунт службы доставки. Обновите заказ.');
        ['remote'=>$remote,'tracking'=>$tracking,'status'=>$status,'title'=>$title,'at'=>$at,'terminal'=>$terminal]=$data;
        $sale=$id;$now=time();
        if($legacy){
            cm_require(!cm_shipment($id)&&cm_order($id)['tracking']===$s['remote'],'Обновите заказ.');
            q_ins('cm_shipment',compact('sale','driver')+['account_ref'=>cm_carrier_account($api),'created'=>$now]);
        }
        $current=cm_shipment($id);
        cm_require($current&&(!$current['remote']||$current['remote']===$remote)&&(!$current['tracking']||$current['tracking']===$tracking)
            &&!q_val('SELECT 1 FROM cm_shipment WHERE sale<>? AND driver=? AND (remote=? OR tracking=?)',[$id,$driver,$remote,$tracking]),
            'Номер уже привязан к другому отправлению. Сверьте заказ.');
        if($current['status_at']>$at||($current['status_at']===$at&&$current['status']!==$status))
            throw new CmTransient('Служба доставки вернула устаревшее состояние. Запросите статус позже.');
        $errors=$historyFailed?$current['history_errors']+1:0;
        $next=$terminal?null:$now+($driver==='yandex-express'?120:1800);
        if($errors&&$errors<=3)$next=$now+1800;
        // A callback can precede the carrier's read replica. Do a short
        // bounded recheck without trusting the callback as a status.
        if(!$terminal&&$current['hint_at']>$at&&$current['hint_received']>$now-90)$next=$now+15;
        q('UPDATE cm_shipment SET remote=?,tracking=?,status=?,title=?,status_at=?,checked=?,next_check=?,history_errors=? WHERE sale=?',
            [$remote,$tracking,$status,$title,$at,$now,$next,$errors,$id]);
        foreach($data['history']??[] as [$code,$name,$stamp]){
            if($stamp<$at)cm_shipping_event_insert($id,$code,$name,$stamp);
        }
        if($current['status']!==$status)cm_shipping_event_insert($id,$status,$title,$at);
        if($tracking&&cm_order($id)['tracking']!==$tracking)cm_shipping_tracking($id,$tracking,$driver);
        q("UPDATE cm_job SET state='done',error='',updated=? WHERE uniq IN (?,?) AND state IN ('review','retry','pending')",
            [$now,"delivery:$id","shipping_status:$id"]);
    });
}
function cm_shipping_summary(array $o):void {
    $s=cm_shipment($o['id']);
    if(!$s){
        if($o['tracking'])echo '<p>Заявка на доставку №'.h($o['tracking']).'</p>';
        return;
    }
    if(!$s['remote']){
        echo '<p>Уточняем регистрацию отправления у перевозчика.</p>';
        return;
    }
    $label=$s['driver']==='yandex-express'?'Заявка':'Отправление';
    echo '<div class="cm-row"><strong>'.($s['tracking']?$label.' №'.h($s['tracking']):'Заявка на доставку').'</strong>';
    echo '<span>'.h($s['title']?:($s['driver']==='bridge'?'Зарегистрировано':'Ожидаем подтверждения перевозчика')).'</span>';
    if($s['checked'])echo '<small>Проверено '.cm_time($s['checked']).'</small>';
    echo '</div>';
    if($s['next_check']&&$s['next_check']<time()-7200)
        echo '<p>Сведения о доставке могут быть устаревшими. Сверьте отправление у перевозчика.</p>';
    $events=q_all('SELECT * FROM cm_shipping_event WHERE sale=? ORDER BY created DESC,event_at DESC,id DESC LIMIT 30',[$o['id']]);
    if(count($events)>1){
        echo '<details><summary>История доставки</summary>';
        foreach($events as $event)echo '<div class="cm-row"><small>'.cm_time($event['created']).'</small><span>'.h($event['title']).'</span></div>';
        echo '</details>';
    }
}

function cm_shipping_label(int $id):?string {
    $o=cm_order($id);$s=cm_shipment($id);
    cm_require(is_owner()&&$s&&$s['remote']&&$s['tracking']&&$s['tracking']===$o['tracking']&&$o['state']!=='cancelled'
        &&in_array($s['driver'],CM_SHIPPING_RATES,true),'Сверьте отправление и доступ к этикеткам.');
    $api=cm_shipping_route($o,$s['driver']);
    if($s['driver']==='ozon-delivery'){
        cm_require(in_array($s['status'],CM_OZON_PRINTABLE,true),'Подтвердите отгрузку в Ozon и обновите статус.');
        $pdf=cm_http('POST',CM_OZON_DELIVERY.'v1/posting/label',cm_shipping_headers($api),['posting_number'=>$s['tracking']],true);
    }else{
        cm_require(!in_array($s['status'],['INVALID','REMOVED','CANCELED'],true),'Отправление СДЭК отменено или отклонено.');
        $headers=cm_shipping_headers($api);
        if(!$s['print_uuid']){
            // A short lease covers concurrent requests and a lost response.
            // An expired lease can start a new print job, never a new shipment.
            $started=time();
            cm_require(q("UPDATE cm_shipment SET print_requested=? WHERE sale=? AND remote=? AND print_uuid IS NULL
                AND (print_requested IS NULL OR print_requested<?) AND status NOT IN ('INVALID','REMOVED','CANCELED')",
                [$started,$id,$s['remote'],$started-120])->rowCount(),'Этикетка уже запрошена. Подождите две минуты и обновите заказ.');
            $r=cm_http('POST',CM_CDEK.'print/barcodes',$headers,['orders'=>[['order_uuid'=>$s['remote']]],'format'=>'A6','copy_count'=>1]);
            $uuid=cm_cdek_created($r);
            cm_require(q('UPDATE cm_shipment SET print_uuid=?,print_requested=NULL WHERE sale=? AND print_uuid IS NULL AND print_requested=?',
                [$uuid,$id,$started])->rowCount(),'Запрос печати уже изменился. Обновите заказ.');
            return null;
        }
        $uuid=cm_shipping_identifier($s['print_uuid'],true);
        $url=CM_CDEK.'print/barcodes/'.$uuid;
        $r=cm_http('GET',$url,$headers);$entity=$r['entity']??[];
        cm_require(($entity['uuid']??'')===$uuid&&($entity['orders'][0]['order_uuid']??'')===$s['remote'],
            'СДЭК вернул другую этикетку. Проверьте заявку на печать.');
        if(($r['requests'][0]['state']??'')==='INVALID'){
            q('UPDATE cm_shipment SET print_uuid=NULL WHERE sale=? AND print_uuid=?',[$id,$uuid]);
            throw new DomainException('СДЭК отклонил запрос печати. Проверьте данные заказа и запросите этикетку заново.');
        }
        if(empty($entity['url']))return null;
        // Do not follow URLs provided by the remote response.
        $pdf=cm_http('GET',$url.'.pdf',$headers,null,true);
    }
    cm_require(is_string($pdf)&&str_starts_with($pdf,'%PDF-')&&strlen($pdf)<=12000000,'Перевозчик не вернул этикетку PDF. Сверьте доступ и статус в кабинете.');
    return $pdf;
}
function cm_shipping_parcel(int $id,array $v):void {
    $o=cm_order($id);
    cm_require(!array_intersect(['parcels','packages','postings'],array_keys($v))&&in_array($v['package_count']??1,[1,'1'],true),
        'Для заказа можно оформить только одну посылку. Согласуйте разделение с покупателем до отправки.');
    cm_require($o['market']==='site'&&$o['delivery']!=='pickup'&&!$o['tracking']&&!cm_shipment($id)&&!cm_shipping_busy($id)
        &&in_array($o['state'],['new','packing','packed'],true),'Проверьте доставку и очередь перед изменением посылки.');
    $driver=cm_cfg('delivery',[])[$o['delivery']]['driver']??'bridge';
    $weight=cm_int($v['weight']??'',1,100000);$weights=[];$email='';
    if($driver==='cdek-v2'){
        cm_require(is_array($v['weight_g']??null),'Укажите массу каждой позиции для СДЭК.');
        $weights=cm_shipping_weights(q_all('SELECT id,qty FROM cm_line WHERE sale=? ORDER BY id',[$id]),$v['weight_g'],$weight);
    }elseif($driver==='ozon-delivery'){
        $email=cm_text($v['email']??'',254,true);
        cm_require($email===''||filter_var($email,FILTER_VALIDATE_EMAIL),'Проверьте адрес почты получателя.');
    }
    q('INSERT OR REPLACE INTO cm_parcel(sale,recipient,phone,length,width,height,weight,item_weights,email) VALUES(?,?,?,?,?,?,?,?,?)',
        [$id,cm_recipient($v['recipient']??''),cm_phone($v['phone']??''),cm_int($v['length']??'',1,500),cm_int($v['width']??'',1,500),
            cm_int($v['height']??'',1,500),$weight,cm_json($weights),$email]);
    q('DELETE FROM cm_shipping_quote WHERE sale=?',[$id]);
}
function cm_shipping_action(array $v,string $actor):array {
    $id=cm_int($v['id']??'',1,2147483647);$op=$v['task']??'';
    cm_require($op==='parcel'||is_owner(),'Управление доставкой доступно владельцу.');
    switch($op){
        case 'parcel':
            cm_tx(fn()=>cm_shipping_parcel($id,$v));
            $text='Данные посылки сохранены.';break;
        case 'shipping_quote':
            $rate=cm_shipping_quote($id,$v);
            $text='Расчёт перевозчика · '.cm_rub($rate['price']).'. Сверьте данные перед созданием заявки.';break;
        case 'delivery':
            cm_tx(function()use($id,$v){
                cm_conn_read(true);
                cm_billing_wait_guard("delivery:$id");
                $ctx=cm_shipping_context($id);
                cm_shipping_confirm_contact($ctx,$v);
                $approval=cm_shipping_approval($ctx);
                cm_require(hash_equals($approval,(string)($v['approval']??'')),'Обновите заказ и подтвердите актуальные условия.');
                cm_require(!cm_shipping_busy($id),'Создание заявки уже в очереди.');
                $key="delivery:$id";$payload=compact('id','approval');
                cm_queue('delivery',$key,$payload);
                q("UPDATE cm_job SET state='pending',next=?,updated=?,payload=?,attempts=0,error='' WHERE uniq=? AND state='review'",
                    [time(),time(),cm_json($payload),$key]);
                cm_require(cm_shipping_busy($id),'Проверьте предыдущую заявку на доставку.');
            });
            $text='Создание заявки в очереди. Проверьте подтверждение перевозчика в заказе.';break;
        case 'shipping_status':case 'shipping_reconcile':
            $candidate=$op==='shipping_reconcile'?cm_text($v['candidate']??'',128):'';
            cm_shipping_status($id,$candidate);
            $text='Статус доставки проверен.';break;
        default:throw new DomainException('Проверьте действие с посылкой.');
    }
    cm_log($op,"Заказ №$id",$actor);
    return compact('text');
}
