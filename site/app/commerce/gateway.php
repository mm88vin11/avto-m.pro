<?php
if (!defined('AVTOM')) exit;

class CmTransient extends DomainException {}
class CmRequestRejected extends DomainException {}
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
    if(in_array($code,[400,401,403,422],true))
        throw new CmRequestRejected("Сервис отклонил запрос ($code). Проверьте реквизиты и обязательные поля.");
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
    if((!cfg('dev')&&(!CM_CANONICAL||!empty($g['sandbox'])))||empty($g['enabled'])||!cm_cfg('network'))return false;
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
function cm_invoice_url(string $method,array $g,$url):?string {
    $hosts=match($method){
        'yoo','sbp'=>$g['hosts']??['yoomoney.ru','yookassa.ru','payment.yandex.net','qr.nspk.ru'],
        'yandex'=>[!empty($g['sandbox'])?'sandbox.pay.yandex.ru':'pay.yandex.ru'],
        default=>$g['hosts']??[]
    };
    return is_string($url)&&preg_match('~^https://[a-zA-Z0-9.-]+/~D',$url)&&in_array(parse_url($url,PHP_URL_HOST),$hosts,true)?$url:null;
}
function cm_pay_open(int $sale,int $customer):string {
    $p=cm_tx(function()use($sale,$customer){
        $o=cm_order($sale,$customer);
        cm_require($o['payment']==='pending'&&$o['total']>0&&cm_ready_payment($o['method']),'Проверьте статус и способ оплаты.');
        $p=q_one("SELECT * FROM cm_payment WHERE sale=? AND state IN ('opening','pending') ORDER BY id DESC LIMIT 1",[$sale]);
        if($p){
            cm_require($p['state']==='pending'&&$p['url'],'Магазин проверяет создание счёта. Дождитесь сверки перед повторной оплатой.');
            return $p;
        }
        $id=q_ins('cm_payment',['sale'=>$sale,'gateway'=>$o['method'],'nonce'=>cm_id(),'amount'=>$o['total'],'state'=>'opening','created'=>time()]);
        // The attempt and its reconciliation must survive a crash before the bank replies.
        cm_queue('payment',"payment:$id",compact('id'),90);
        return q_one('SELECT * FROM cm_payment WHERE id=?',[$id]);
    });
    if($p['url'])return $p['url'];
    try{
        [$external,$url]=cm_create_invoice($p);
    }catch(CmRequestRejected $e){
        // An adapter error can still mask a successful downstream charge.
        if($p['gateway']==='ozon')throw $e;
        cm_tx(function()use($p){
            if(q("UPDATE cm_payment SET state='cancelled' WHERE id=? AND state='opening'",[$p['id']])->rowCount())
                q("UPDATE cm_job SET state='done',updated=? WHERE uniq=?",[time(),'payment:'.$p['id']]);
        });
        throw $e;
    }
    cm_require(is_scalar($external)&&(string)$external!=='','Сервис не вернул номер счёта. Магазин проверит оплату.');
    // Keep the bank ID even when its redirect cannot be used.
    $payable=cm_tx(function()use($p,$external,$url){
        $active=cm_order($p['sale'])['payment']==='pending';
        return q("UPDATE cm_payment SET external=?,url=COALESCE(url,?),state='pending'
            WHERE id=? AND (state='opening' OR (state='pending' AND external=?))",
            [$external,$active?$url:null,$p['id'],$external])->rowCount()&&$active;
    });
    cm_require($payable&&$url,'Не удалось открыть счёт. Проверьте статус заказа в кабинете.');
    return $url;
}
function cm_create_invoice(array $p):array {
    $sale=$p['sale'];
    $method=$p['gateway'];$g=cm_payment_config($method);
    $return=site_url('/account/orders?check='.$p['id']);
    $amount=cm_decimal($p['amount']);$nonce=$p['nonce'];
    if(in_array($method,['yoo','sbp'],true)){
        $req=['amount'=>['value'=>$amount,'currency'=>'RUB'],'capture'=>true,'payment_method_data'=>['type'=>$method==='sbp'?'sbp':'bank_card'],
            'confirmation'=>['type'=>'redirect','return_url'=>$return],'description'=>"AVTO-M, заказ №$sale",'metadata'=>['nonce'=>$nonce,'sale'=>(string)$sale]];
        $r=cm_http('POST','https://api.yookassa.ru/v3/payments',['Authorization: Basic '.base64_encode($g['shop'].':'.$g['secret']),'Idempotence-Key: '.$nonce],$req);
        $url=$r['confirmation']['confirmation_url']??'';$external=$r['id']??'';
    }elseif($method==='yandex'){
        $base=!empty($g['sandbox'])?'https://sandbox.pay.yandex.ru':'https://pay.yandex.ru';
        $r=cm_http('POST',$base.'/api/merchant/v1/orders',['Authorization: Api-Key '.$g['key'],'X-Request-Id: '.$nonce],
            ['orderId'=>$nonce,'currencyCode'=>'RUB','merchantId'=>$g['merchant'],'availablePaymentMethods'=>['CARD'],
            'cart'=>['items'=>[['productId'=>(string)$sale,'title'=>"Заказ AVTO-M №$sale",'quantity'=>['count'=>'1'],'total'=>$amount]],
                'total'=>['amount'=>$amount]],'redirectUrls'=>['onSuccess'=>$return,'onError'=>$return,'onAbort'=>$return]]);
        $url=$r['data']['paymentUrl']??'';$external=$nonce;
    }else{
        $r=cm_bridge($g,'payment.create',compact('nonce','amount','sale','return')+['currency'=>'RUB']);
        $url=$r['url']??'';$external=$r['id']??'';
    }
    return [$external,cm_invoice_url($method,$g,$url)];
}
function cm_verify_payment(int $id,?int $customer=null,?string $candidate=null):string {
    $p=q_one('SELECT * FROM cm_payment WHERE id=?',[$id]);
    cm_require($p,'Счёт не найден.');
    cm_order($p['sale'],$customer);
    if(in_array($p['state'],['paid','cancelled'],true))return $p['state'];
    $method=$p['gateway'];$g=cm_payment_config($method);
    $external=$p['external']??($method==='yandex'?$p['nonce']:$candidate);
    cm_require($external,"Заказ №{$p['sale']} — откройте сверку платежа в заказе и укажите номер операции банка.");
    if(in_array($method,['yoo','sbp'],true)){
        $r=cm_http('GET','https://api.yookassa.ru/v3/payments/'.rawurlencode($external),['Authorization: Basic '.base64_encode($g['shop'].':'.$g['secret'])]);
        cm_require(($r['id']??'')===$external&&($r['metadata']['nonce']??'')===$p['nonce']&&($r['metadata']['sale']??'')===(string)$p['sale']&&($r['amount']['currency']??'')==='RUB'&&cm_cents($r['amount']['value'])===$p['amount']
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
    $url=cm_invoice_url($method,$g,match($method){
        'yoo','sbp'=>$r['confirmation']['confirmation_url']??null,
        'yandex'=>$r['paymentUrl']??null,
        default=>$r['url']??null
    });
    return cm_tx(function()use($p,$paid,$void,$external,$url){
        $now=q_one('SELECT state,external FROM cm_payment WHERE id=?',[$p['id']]);
        cm_require(!$now['external']||$now['external']===$external,'Уже привязана другая операция. Обновите заказ.');
        if(in_array($now['state'],['paid','cancelled'],true))return $now['state'];
        cm_require(!q_val('SELECT id FROM cm_payment WHERE external=? AND id<>?',[$external,$p['id']]),'Этот номер уже привязан к другому счёту.');
        $state=$paid?'paid':($void?'cancelled':'pending');
        q("UPDATE cm_payment SET external=?,state=?,url=COALESCE(url,?) WHERE id=?",[$external,$state,$state==='pending'?$url:null,$p['id']]);
        if($paid)cm_paid($p['sale'],$p['amount'],$external);
        $id=$p['id'];
        if($state==='pending'){
            cm_queue('payment',"payment:$id",compact('id'),90);
            q("UPDATE cm_job SET state='pending',next=?,updated=?,attempts=0,error='',payload=? WHERE uniq=? AND state IN ('review','done')",
                [time()+90,time(),cm_json(compact('id')),"payment:$id"]);
        }else q("UPDATE cm_job SET state='done',updated=?,error='' WHERE uniq=?",[time(),"payment:$id"]);
        return $state;
    });
}
function cm_reconcile_payment(int $sale,int $id,string $candidate,string $actor):string {
    cm_require(is_owner()&&q_val('SELECT id FROM cm_payment WHERE id=? AND sale=?',[$id,$sale]),'Счёт не найден.');
    $state=cm_verify_payment($id,null,cm_text($candidate,180,true));
    cm_log('Сверка платежа',"Заказ №$sale, счёт №$id, $state",$actor);
    return match($state){'paid'=>'Банк подтвердил оплату.','cancelled'=>'Банк подтвердил отмену счёта.',default=>'Платёж в обработке. Магазин проверит его повторно.'};
}
// A notification is only a hint. Never bind a bank ID or mark an order paid from its contents.
function cm_payment_hint(array $event):void {
    $ref=$event['object']['id']??$event['orderId']??null;
    if(!is_string($ref)||$ref===''||strlen($ref)>180)return;
    $id=q_val("SELECT id FROM cm_payment WHERE external=? AND state='pending'",[$ref]);
    if(!$id){
        $nonce=$event['object']['metadata']['nonce']??$event['orderId']??null;
        if(!is_string($nonce)||!preg_match('/^[a-f0-9]{32}$/D',$nonce))return;
        $id=q_val("SELECT id FROM cm_payment WHERE nonce=? AND state='opening' AND gateway IN ('yoo','sbp','yandex')",[$nonce]);
    }
    if(!$id)return;
    $payload=['id'=>$id,'candidate'=>$ref];
    cm_queue('payment',"payment:$id",$payload);
    q("UPDATE cm_job SET state='pending',next=?,payload=? WHERE uniq=? AND state IN ('retry','pending','review')",
        [time(),cm_json($payload),"payment:$id"]);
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
