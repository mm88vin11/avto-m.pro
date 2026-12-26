<?php
if (!defined('AVTOM')) exit;

class CmTransient extends DomainException {}
function cm_http(string $verb,string $url,array $headers=[],?array $body=null,bool $binary=false) {
    cm_require(str_starts_with($url,'https://')&&filter_var($url,FILTER_VALIDATE_URL)&&!parse_url($url,PHP_URL_USER),'Проверьте защищённый адрес подключения.');
    $test=cm_cfg('http');
    if(cfg('dev')&&$test instanceof Closure) return $test($verb,$url,$headers,$body,$binary);
    cm_require(cm_cfg('network')===true,'Внешние подключения выключены. Обратитесь к администратору.');
    $ch=curl_init($url); $raw='';$max=$binary?12000000:6000000;
    $headers[]='Accept: '.($binary?'application/pdf':'application/json');
    if($body!==null){$headers[]='Content-Type: application/json';curl_setopt($ch,CURLOPT_POSTFIELDS,cm_json($body));}
    curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$verb,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>18,CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_WRITEFUNCTION=>static function($c,$chunk)use(&$raw,$max){
            if(strlen($raw)+strlen($chunk)>$max)return 0;
            $raw.=$chunk;return strlen($chunk);
        }]);
    // Ozon Delivery sometimes requires an additional same-origin cookie exchange.
    $ozon=str_starts_with($url,'https://api-delivery.ozon.ru/');
    if($ozon)curl_setopt($ch,CURLOPT_COOKIEFILE,'');
    for($pass=0;$pass<3;$pass++){
        $raw='';
        $success=curl_exec($ch);
        $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        if(!$ozon||!$success||!in_array($code,[302,307],true))break;
        $location=(string)curl_getinfo($ch,CURLINFO_REDIRECT_URL);
        cm_require(str_starts_with($location,'https://api-delivery.ozon.ru/'),'Служба доставки вернула сторонний адрес.');
        curl_setopt($ch,CURLOPT_URL,$location);
    }
    if(!$success||$code>=500||in_array($code,[408,429],true))throw new CmTransient("Сервис временно недоступен ($code). Проверьте статус операции.");
    cm_require($code>=200&&$code<300,in_array($code,[401,403])?"Нет доступа ($code). Проверьте ключ, права и тариф.":"Сервис отклонил запрос ($code). Сверьте обязательные поля.");
    if($binary)return $raw;
    if(trim($raw)==='')return [];
    $r=json_decode($raw,true);
    cm_require(is_array($r),'Сервис вернул неожиданный ответ. Обратитесь к специалисту.');
    return $r;
}
// Only fixed endpoints from the private server configuration, never form input.
function cm_bridge(array $api,string $action,array $data):array {
    cm_require(!empty($api['url'])&&!empty($api['token']),'Для операции нужен подключённый API.');
    $r=cm_http('POST',$api['url'],['Authorization: Bearer '.$api['token']],compact('action','data'));
    cm_require(($r['ok']??false)===true&&is_array($r['result']??null),'Партнёр не подтвердил операцию. Проверьте кабинет сервиса.');
    return $r['result'];
}
function cm_ready_payment(string $method):bool {
    $g=cm_cfg('payments',[])[$method==='sbp'?'yoo':$method]??[];
    if((!cfg('dev')&&!CM_CANONICAL)||empty($g['enabled'])||!cm_cfg('network'))return false;
    if($method==='sbp'&&!($g['sbp']??false))return false;
    return match($method){
        'yoo','sbp'=>!empty($g['shop'])&&!empty($g['secret']),
        'yandex'=>!empty($g['key'])&&!empty($g['merchant']),
        'ozon'=>!empty($g['url'])&&!empty($g['token'])&&!empty($g['hosts']),
        default=>false
    };
}
function cm_payment_config(string $method):array {
    cm_require(cm_ready_payment($method),'Оплата не подключена. Выберите другой способ.');
    return cm_cfg('payments')[$method==='sbp'?'yoo':$method];
}
function cm_pay_open(int $sale,int $customer):string {
    $p=cm_tx(function()use($sale,$customer){
        $o=cm_order($sale,$customer);
        cm_require($o['payment']==='pending'&&$o['total']>0&&cm_ready_payment($o['method']),'Проверьте статус и способ оплаты.');
        $p=q_one("SELECT * FROM cm_payment WHERE sale=? AND state IN ('opening','pending') ORDER BY id DESC LIMIT 1",[$sale]);
        if($p){
            cm_require($p['url']||time()-$p['created']<82800,'Счёт не подтверждён. Уточните оплату у менеджера.');
            return $p;
        }
        $id=q_ins('cm_payment',['sale'=>$sale,'gateway'=>$o['method'],'nonce'=>cm_id(),'amount'=>$o['total'],'state'=>'opening','created'=>time()]);
        return q_one('SELECT * FROM cm_payment WHERE id=?',[$id]);
    });
    if($p['url'])return $p['url'];
    $method=$p['gateway'];$g=cm_payment_config($method);
    $return=site_url('/account/orders?check='.$p['id']);
    $amount=cm_decimal($p['amount']);$nonce=$p['nonce'];
    if(in_array($method,['yoo','sbp'],true)){
        $req=['amount'=>['value'=>$amount,'currency'=>'RUB'],'capture'=>true,'payment_method_data'=>['type'=>$method==='sbp'?'sbp':'bank_card'],
            'confirmation'=>['type'=>'redirect','return_url'=>$return],'description'=>"AVTO-M, заказ №$sale",'metadata'=>['nonce'=>$nonce,'sale'=>(string)$sale]];
        $r=cm_http('POST','https://api.yookassa.ru/v3/payments',['Authorization: Basic '.base64_encode($g['shop'].':'.$g['secret']),'Idempotence-Key: '.$nonce],$req);
        $url=$r['confirmation']['confirmation_url']??'';$external=$r['id']??'';
        $hosts=$g['hosts']??['yoomoney.ru','yookassa.ru','payment.yandex.net','qr.nspk.ru'];
    }elseif($method==='yandex'){
        $base=!empty($g['sandbox'])?'https://sandbox.pay.yandex.ru':'https://pay.yandex.ru';
        $r=cm_http('POST',$base.'/api/merchant/v1/orders',['Authorization: Api-Key '.$g['key'],'X-Request-Id: '.$nonce],
            ['orderId'=>$nonce,'currencyCode'=>'RUB','merchantId'=>$g['merchant'],'availablePaymentMethods'=>['CARD'],
            'cart'=>['items'=>[['productId'=>(string)$sale,'title'=>"Заказ AVTO-M №$sale",'quantity'=>['count'=>'1'],'total'=>$amount]],
                'total'=>['amount'=>$amount]],'redirectUrls'=>['onSuccess'=>$return,'onError'=>$return,'onAbort'=>$return]]);
        $url=$r['data']['paymentUrl']??'';$external=$nonce;$hosts=['pay.yandex.ru','sandbox.pay.yandex.ru'];
    }else{
        $r=cm_bridge($g,'payment.create',compact('nonce','amount','sale','return')+['currency'=>'RUB']);
        $url=$r['url']??'';$external=$r['id']??'';$hosts=$g['hosts'];
    }
    cm_require($external!==''&&preg_match('~^https://[a-zA-Z0-9.-]+/~D',$url)&&in_array(parse_url($url,PHP_URL_HOST),$hosts,true),'Не получили безопасную ссылку оплаты. Проверьте счёт в кабинете.');
    q("UPDATE cm_payment SET external=?,url=?,state='pending' WHERE id=? AND state='opening'",[$external,$url,$p['id']]);
    cm_queue('payment','payment:'.$p['id'],['id'=>$p['id']],90);
    return $url;
}
function cm_verify_payment(int $id,?int $customer=null):string {
    $p=q_one('SELECT * FROM cm_payment WHERE id=?',[$id]);
    cm_require($p&&$p['external'],'Счёт не найден.');
    cm_order($p['sale'],$customer);
    if($p['state']==='paid')return 'paid';
    $method=$p['gateway'];$g=cm_payment_config($method);$external=$p['external'];
    if(in_array($method,['yoo','sbp'],true)){
        $r=cm_http('GET','https://api.yookassa.ru/v3/payments/'.rawurlencode($external),['Authorization: Basic '.base64_encode($g['shop'].':'.$g['secret'])]);
        cm_require(($r['id']??'')===$external&&($r['metadata']['nonce']??'')===$p['nonce']&&($r['amount']['currency']??'')==='RUB'&&cm_cents($r['amount']['value'])===$p['amount']
            &&(string)($r['recipient']['account_id']??'')===(string)$g['shop']&&(!($r['test']??false)||!empty($g['sandbox'])),'Реквизиты платежа не совпадают. Обратитесь к специалисту.');
        $paid=($r['status']??'')==='succeeded'&&($r['paid']??false)===true;
        $void=($r['status']??'')==='canceled';
    }elseif($method==='yandex'){
        $base=!empty($g['sandbox'])?'https://sandbox.pay.yandex.ru':'https://pay.yandex.ru';
        $r=cm_http('GET',$base.'/api/merchant/v1/orders/'.rawurlencode($external),['Authorization: Api-Key '.$g['key']])['data']['order']??[];
        cm_require(($r['orderId']??'')===$p['nonce']&&($r['currencyCode']??'')==='RUB'&&cm_cents($r['cart']['total']['amount']??'')===$p['amount'],'Проверьте сумму и номер заказа в Яндекс Пэй.');
        $paid=($r['paymentStatus']??'')==='CAPTURED';$void=in_array($r['paymentStatus']??'',['VOIDED','FAILED'],true);
    }else{
        $r=cm_bridge($g,'payment.get',['id'=>$external]);
        cm_require(($r['id']??'')===$external&&($r['nonce']??'')===$p['nonce']&&($r['currency']??'')==='RUB'&&cm_cents($r['amount']??'')===$p['amount'],'Проверьте реквизиты Ozon Pay.');
        $paid=$r['status']==='paid';$void=$r['status']==='cancelled';
    }
    return cm_tx(function()use($p,$paid,$void){
        if($paid) cm_paid($p['sale'],$p['amount'],$p['external']);
        $state=$paid?'paid':($void?'cancelled':'pending');
        q("UPDATE cm_payment SET state=? WHERE id=? AND state='pending'",[$state,$p['id']]);
        return $state;
    });
}
function cm_shipping(int $id):void {
    $o=cm_order($id);$g=cm_cfg('delivery',[])[$o['delivery']]??null;
    cm_require($g&&$g['enabled']&&$o['state']==='packed'&&!$o['tracking']&&$o['payment']==='paid','Нужен оплаченный, собранный заказ без отправления.');
    $items=q_all('SELECT sku,title,qty,price FROM cm_line WHERE sale=?',[$id]);
    $request=['reference'=>'avtom-'.$id,'address'=>$o['address'],'items'=>$items,'currency'=>'RUB','amount'=>$o['total']];
    if(($g['driver']??'')==='ozon-delivery'){
        $tracking=cm_ozon_shipping($o,$g);
    }elseif(($g['driver']??'')==='yandex-express'){
        // Recipient data and measured packages are mandatory. No fictitious dimensions.
        $parcel=q_one('SELECT * FROM cm_parcel WHERE sale=?',[$id]);
        cm_require($parcel&&!empty($g['sender']),'Заполните получателя и размеры упаковки.');
        $r=cm_http('POST','https://b2b.taxi.yandex.net/b2b/cargo/integration/v2/claims/create?request_id='.rawurlencode($request['reference']),
            ['Authorization: Bearer '.$g['token'],'Accept-Language: ru'],
            ['items'=>[['pickup_point'=>1,'dropoff_point'=>2,'title'=>"Заказ №$id",'quantity'=>1,'size'=>['length'=>$parcel['length']/100,'width'=>$parcel['width']/100,'height'=>$parcel['height']/100],'weight'=>$parcel['weight']/1000,'cost_value'=>cm_decimal($o['total']),'cost_currency'=>'RUB']],
            'route_points'=>[['point_id'=>1,'visit_order'=>1,'type'=>'source']+$g['sender'],['point_id'=>2,'visit_order'=>2,'type'=>'destination','address'=>['fullname'=>$o['address']],'contact'=>['name'=>$parcel['recipient'],'phone'=>$parcel['phone']]]],
            'client_requirements'=>['taxi_class'=>$g['class']??'courier'],'skip_client_notify'=>false]);
        $tracking=$r['id']??'';
    }else $tracking=cm_bridge($g,'shipping.create',$request+['parcel'=>q_one('SELECT * FROM cm_parcel WHERE sale=?',[$id])])['tracking']??'';
    cm_require($tracking,'Служба доставки не вернула номер заявки.');
    q_upd('cm_order',['tracking'=>cm_text($tracking),'updated'=>time()],$id);
    cm_notify($id,'Заявка на доставку №'.$tracking);
}


function cm_ozon_shipping(array $o,array $g):string {
    $id=$o['id'];
    $parcel=q_one('SELECT * FROM cm_parcel WHERE sale=?',[$id]);
    $point=$g['point_id']??0;
    cm_require($o['address']===$g['label'].' · ПВЗ '.$point,'Пункт выдачи изменён. Сверьте адрес с покупателем.');
    cm_require($parcel&&$point&&$g['shipment_method_id']&&$g['client']&&$g['secret'],'Для Ozon нужны данные получателя, ПВЗ и способ отгрузки.');
    $auth=cm_http('POST','https://xapi.ozon.ru/oauth/token',[],['client_id'=>$g['client'],'client_secret'=>$g['secret'],'grant_type'=>'client_credentials','scope'=>['delivery-api.all']]);
    cm_require(!empty($auth['access_token']),'Проверьте доступ Ozon Доставки.');
    $headers=['Authorization: Bearer '.$auth['access_token']];
    $post=['request_id'=>$id,'shipment_method_id'=>(int)$g['shipment_method_id'],'cutoff_at'=>null,
        'declared_value'=>['amount'=>cm_decimal($o['total']-$o['freight']),'currency_code'=>'RUB'],
        'dimensions'=>['weight_g'=>$parcel['weight'],'length_mm'=>$parcel['length']*10,'width_mm'=>$parcel['width']*10,'height_mm'=>$parcel['height']*10]];
    $body=['recipient'=>['phone_number'=>$parcel['phone']],'postings'=>[$post],'delivery'=>['delivery_point'=>['delivery_point_id'=>(int)$point]]];
    $api='https://api-delivery.ozon.ru/v1/order/';
    $quote=cm_http('POST',$api.'checkout',$headers,$body)['results'][0]??[];
    $cost=$quote['posting']['estimated_delivery_cost']??[];
    $ins=$quote['posting']['estimated_insurance_cost']??['amount'=>'0','currency_code'=>'RUB'];
    cm_require(($quote['request_id']??null)===$id&&empty($quote['errors'])&&($cost['currency_code']??'')==='RUB'&&($ins['currency_code']??'')==='RUB','Ozon не подтвердил доставку. Проверьте ПВЗ и габариты.');
    cm_require(cm_cents($cost['amount'])+cm_cents($ins['amount'])<=cm_cents($g['limit']??$g['price']),'Тариф Ozon выше лимита. Проверьте стоимость до отправки.');
    $body['order_external_id']='avtom-'.$id;
    $body['recipient']['full_name']=$parcel['recipient'];
    $body['postings'][0]+=['posting_external_id'=>'avtom-'.$id.'-1','description'=>'Автозапчасти, заказ №'.$id];
    $hash=hash('sha256',site_url().'/order/'.$id);
    $uuid=substr($hash,0,8).'-'.substr($hash,8,4).'-4'.substr($hash,13,3).'-8'.substr($hash,17,3).'-'.substr($hash,20,12);
    $headers[]='Idempotency-Key: '.$uuid;
    $r=cm_http('POST',$api.'create',$headers,$body);
    cm_require(!empty($r['order_number'])&&($r['postings'][0]['request_id']??null)===$id,'Ozon не вернул номер отправления. Сверьте заказ в кабинете.');
    return (string)$r['order_number'];
}
