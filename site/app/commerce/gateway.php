<?php
if (!defined('AVTOM')) exit;

class CmTransient extends DomainException {}
class CmRequestRejected extends DomainException {}
function cm_http(string $verb,string $url,array $headers=[],?array $body=null,bool $binary=false,bool $form=false) {
    cm_require(str_starts_with($url,'https://')&&filter_var($url,FILTER_VALIDATE_URL)&&!parse_url($url,PHP_URL_USER),'Проверьте защищённый адрес подключения.');
    $test=cm_cfg('http');
    if(cfg('dev')&&$test instanceof Closure) return $test($verb,$url,$headers,$body,$binary,$form);
    cm_require(cm_cfg('network')===true,'Внешние подключения выключены. Обратитесь к администратору.');
    $ch=curl_init($url); $raw='';$max=$binary?12000000:6000000;
    $headers[]='Accept: '.($binary?'application/pdf':'application/json');
    if($body!==null){
        $headers[]='Content-Type: '.($form?'application/x-www-form-urlencoded':'application/json');
        curl_setopt($ch,CURLOPT_POSTFIELDS,$form?http_build_query($body,'','&'):cm_json($body));
    }
    $retry=0;
    curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$verb,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>18,CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_HEADERFUNCTION=>static function($c,$line)use(&$retry){
            if(str_starts_with($line,'HTTP/'))$retry=0;
            elseif(preg_match('/^(?:Retry-After|X-Ratelimit-Retry):(.+)$/iD',rtrim($line),$m))
                $retry=max($retry,cm_retry_delay($m[1],time()));
            return strlen($line);
        },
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
        cm_require(str_starts_with($location,'https://api-delivery.ozon.ru/')
            &&parse_url($location,PHP_URL_PATH)===parse_url($url,PHP_URL_PATH)
            &&!parse_url($location,PHP_URL_USER),'Служба доставки вернула другой адрес запроса.');
        curl_setopt($ch,CURLOPT_URL,$location);
    }
    cm_http_result($code,(bool)$success,$retry);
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
    if((!cfg('dev')&&(!CM_CANONICAL||!empty($g['sandbox'])))||($g['enabled']??false)!==true||cm_cfg('network')!==true)return false;
    if($method==='sbp'&&!($g['sbp']??false))return false;
    return cm_billing_ready($method,$g);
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
    return is_string($url)&&filter_var($url,FILTER_VALIDATE_URL)&&preg_match('~^https://[a-zA-Z0-9.-]+/~D',$url)&&in_array(parse_url($url,PHP_URL_HOST),$hosts,true)?$url:null;
}
function cm_pay_open(int $sale,int $customer):string {
    $p=cm_tx(function()use($sale,$customer){
        $o=cm_order($sale,$customer);
        cm_require($o['payment']==='pending'&&$o['total']>0&&cm_ready_payment($o['method']),'Проверьте статус и способ оплаты.');
        $p=q_one("SELECT * FROM cm_payment WHERE sale=? AND state IN ('opening','pending') ORDER BY id DESC LIMIT 1",[$sale]);
        if($p){
            $g=cm_billing_config($p);
            cm_require(!cm_billing_retry_at($p['id']),'Платёжный сервис попросил отложить проверку. Дождитесь сверки.');
            cm_require($p['state']==='pending'&&cm_invoice_url($p['gateway'],$g,$p['url']),'Магазин проверяет создание счёта. Дождитесь сверки перед повторной оплатой.');
            return $p;
        }
        $g=cm_payment_config($o['method']);
        // Validate local receipt constraints before reserving an invoice.
        cm_billing_basket($o,$g);
        $id=q_ins('cm_payment',['sale'=>$sale,'refund_profile'=>cm_payback_profile($o['method'],$g),'account_ref'=>cm_billing_account($o['method'],$g),'gateway'=>$o['method'],'nonce'=>cm_id(),'amount'=>$o['total'],'state'=>'opening','created'=>time()]);
        // The attempt and its reconciliation must survive a crash before the bank replies.
        cm_queue('payment',"payment:$id",compact('id'),90);
        return q_one('SELECT * FROM cm_payment WHERE id=?',[$id]);
    });
    if($p['url'])return $p['url'];
    try{
        [$external,$url]=cm_create_invoice($p);
    }catch(CmServiceWait $e){
        cm_billing_defer($p['id'],$e);
        throw $e;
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
    $method=$p['gateway'];$g=cm_billing_config($p);
    $basket=cm_billing_basket(cm_order($sale),$g);
    $return=site_url('/account/orders?check='.$p['id']);
    $amount=cm_decimal($p['amount']);$nonce=$p['nonce'];
    if(in_array($method,['yoo','sbp'],true)){
        $req=['amount'=>['value'=>$amount,'currency'=>'RUB'],'capture'=>true,'payment_method_data'=>['type'=>$method==='sbp'?'sbp':'bank_card'],
            'confirmation'=>['type'=>'redirect','return_url'=>$return],'description'=>"AVTO-M, заказ №$sale",'metadata'=>['nonce'=>$nonce,'sale'=>(string)$sale]];
        if($basket)$req['receipt']=['customer'=>['email'=>$basket['email']],'items'=>$basket['items'],'internet'=>true];
        $r=cm_http('POST','https://api.yookassa.ru/v3/payments',['Authorization: Basic '.base64_encode($g['shop'].':'.$g['secret']),'Idempotence-Key: '.$nonce],$req);
        $external=$r['id']??'';
        // Keep a mismatched response unbound so the owner can reconcile it by the correct bank ID.
        cm_yoo_check($p,$g,$r);
        $url=$r['status']==='pending'?($r['confirmation']['confirmation_url']??null):null;
    }elseif($method==='yandex'){
        $base=!empty($g['sandbox'])?'https://sandbox.pay.yandex.ru':'https://pay.yandex.ru';
        $r=cm_http('POST',$base.'/api/merchant/v1/orders',cm_yandex_headers($g,$nonce),cm_yandex_order($p,$basket,$return));
        $url=$r['data']['paymentUrl']??'';$external=$nonce;
    }elseif($method==='ozon-checkout'){
        [$external,$url]=cm_ozon_checkout_create($p,$g,$basket,$return);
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
    if($retry=cm_billing_retry_at($id))throw new CmTransient('Платёжный сервис просит подождать. Проверьте счёт после '.date('d.m.Y, H:i:s',$retry).'.');
    try{return cm_billing_status($p,$candidate);}
    catch(CmServiceWait $e){cm_billing_defer($id,$e);throw $e;}
}
function cm_billing_status(array $p,?string $candidate):string {
    $method=$p['gateway'];$g=cm_billing_config($p);
    $external=$p['external']??(in_array($method,['yandex','ozon-checkout'],true)?$p['nonce']:$candidate);
    cm_require($external,"Заказ №{$p['sale']} — откройте сверку платежа в заказе и укажите номер операции банка.");
    if(in_array($method,['yoo','sbp'],true)){
        $r=cm_http('GET','https://api.yookassa.ru/v3/payments/'.rawurlencode($external),['Authorization: Basic '.base64_encode($g['shop'].':'.$g['secret'])]);
        cm_require(($r['id']??'')===$external,'Номер платежа в ЮKassa отличается от ожидаемого.');
        cm_yoo_check($p,$g,$r);
        $paid=($r['status']??'')==='succeeded'&&($r['paid']??false)===true;
        $void=($r['status']??'')==='canceled';
    }elseif($method==='yandex'){
        $base=!empty($g['sandbox'])?'https://sandbox.pay.yandex.ru':'https://pay.yandex.ru';
        $r=cm_http('GET',$base.'/api/merchant/v1/orders/'.rawurlencode($external),cm_yandex_headers($g,cm_id()))['data']['order']??[];
        cm_require(($r['orderId']??'')===$p['nonce']&&($r['merchantId']??'')===$g['merchant']&&($r['currencyCode']??'')==='RUB'
            &&cm_billing_matches($r['cart']['total']['amount']??null,$p['amount'])&&(!isset($r['orderAmount'])||cm_billing_matches($r['orderAmount'],$p['amount']))
            &&($r['paymentMethod']['methodType']??'CARD')==='CARD','Проверьте магазин, сумму и номер заказа в Яндекс Пэй.');
        cm_require(in_array($r['paymentStatus']??'',['PENDING','AUTHORIZED','CONFIRMED','CAPTURED','VOIDED','FAILED'],true),
            'Проверьте статус заказа и возвраты в Яндекс Пэй.');
        $paid=($r['paymentStatus']??'')==='CAPTURED';$void=in_array($r['paymentStatus']??'',['VOIDED','FAILED'],true);
    }elseif($method==='ozon-checkout'){
        [$external,$paid,$void,$link]=cm_ozon_checkout_status($p,$g);
        $r=['url'=>$link];
    }else{
        $r=cm_bridge($g,'payment.get',['id'=>$external]);
        cm_require(($r['id']??'')===$external&&($r['nonce']??'')===$p['nonce']&&($r['currency']??'')==='RUB'
            &&cm_cents($r['amount']??'')===$p['amount']&&in_array($r['status']??null,['pending','paid','cancelled'],true),
            'Проверьте реквизиты и статус платежа Ozon Pay.');
        $paid=$r['status']==='paid';$void=$r['status']==='cancelled';
    }
    $url=cm_invoice_url($method,$g,match($method){
        'yoo','sbp'=>$r['confirmation']['confirmation_url']??null,
        'yandex'=>$r['paymentUrl']??null,
        default=>$r['url']??null
    });
    // A receipt observation is independent of whether funds were captured.
    $registration=in_array($method,['yoo','sbp'],true)?cm_receipt_observed($r):null;
    return cm_tx(function()use($p,$paid,$void,$external,$url,$registration){
        $now=q_one('SELECT state,external FROM cm_payment WHERE id=?',[$p['id']]);
        cm_require(!$now['external']||$now['external']===$external,'Уже привязана другая операция. Обновите заказ.');
        if(in_array($now['state'],['paid','cancelled'],true))return $now['state'];
        cm_require(!q_val('SELECT id FROM cm_payment WHERE external=? AND id<>?',[$external,$p['id']]),'Этот номер уже привязан к другому счёту.');
        $state=$paid?'paid':($void?'cancelled':'pending');
        q("UPDATE cm_payment SET external=?,state=?,url=COALESCE(url,?),receipt_registration=COALESCE(?,receipt_registration) WHERE id=?",
            [$external,$state,$state==='pending'?$url:null,$registration,$p['id']]);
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
    if(cm_cfg('network')!==true)return;
    if(isset($event['orderID'])){cm_ozon_checkout_hint($event);return;}
    // Only the YooKassa payment format is accepted here. Other providers
    // have separate contracts. In particular, plain JSON cannot stand in for JWT.
    $o=$event['object']??null;$ref=$o['id']??null;$meta=$o['metadata']??null;
    if(!is_string($ref)||!preg_match('/^[a-zA-Z0-9_-]{1,180}$/D',$ref)||!is_array($meta))return;
    $nonce=$meta['nonce']??null;$sale=$meta['sale']??null;
    if(!is_string($nonce)||!preg_match('/^[a-f0-9]{32}$/D',$nonce)||!is_string($sale))return;
    if(isset($event['event'])&&!in_array($event['event'],['payment.succeeded','payment.canceled','payment.waiting_for_capture'],true))return;
    $p=q_one("SELECT id,sale FROM cm_payment WHERE nonce=? AND gateway IN ('yoo','sbp') AND state IN ('pending','opening')
        AND (external IS NULL OR external=?) AND hint_received<=?",[$nonce,$ref,time()-30]);
    if($p&&(string)$p['sale']===$sale)cm_billing_hint_job($p['id'],$ref);
}
