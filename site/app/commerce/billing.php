<?php
if(!defined('AVTOM'))exit;

const CM_OZON_CHECKOUT='https://payapi.ozon.ru/v1/';
const CM_OZON_VAT=['VAT_NONE'=>'Без НДС','VAT_0'=>'0 %','VAT_5'=>'5 %','VAT_7'=>'7 %','VAT_10'=>'10 %','VAT_22'=>'22 %',
    'VAT_10_110'=>'10/110','VAT_22_122'=>'22/122','VAT_5_105'=>'5/105','VAT_7_107'=>'7/107'];
function cm_billing_vats(string $method):array {
    if($method==='ozon-checkout')return CM_OZON_VAT;
    $max=$method==='yandex'?10:12;
    $codes=[];
    for($n=1;$n<=$max;$n++)$codes[$n]='Код '.$n;
    return $codes;
}
function cm_billing_hosts(array $g):bool {
    if(empty($g['hosts'])||!is_array($g['hosts']))return false;
    foreach($g['hosts'] as $h){
        if(!is_string($h)||!str_contains($h,'.')||!preg_match('/[a-z]$/D',$h)||strtolower($h)!==$h
            ||!filter_var($h,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))return false;
    }
    return true;
}
function cm_billing_mode(string $method,array $g):bool {
    if($method==='ozon')return true; // Legacy adapter handles its own environment.
    $test=!empty($g['sandbox']);
    if($test&&!cfg('dev'))return false;
    if(!$test&&cfg('dev')&&!(cm_cfg('test')&&cm_cfg('http') instanceof Closure))return false;
    if(in_array($method,['yoo','sbp'],true)){
        $secret=(string)($g['secret']??'');
        if(str_starts_with($secret,$test?'live_':'test_'))return false;
    }
    return true;
}
function cm_billing_ready(string $method,array $g):bool {
    // In a private PHP configuration the literal string "false" is truthy.
    // Require boolean switches, including the separate contract confirmations.
    foreach(['enabled','sandbox','sbp','receipt','receipt_confirm','refund_api','refund_confirm'] as $key)
        if(array_key_exists($key,$g)&&!is_bool($g[$key]))return false;
    if($method==='ozon'&&(!empty($g['receipt'])||!empty($g['refund_api'])))return false;
    if(!cm_billing_mode($method,$g))return false;
    if(!empty($g['receipt'])){
        $codes=cm_billing_vats($method);
        if(empty($g['receipt_confirm'])||!isset($codes[$g['vat']??''],$codes[$g['delivery_vat']??'']))return false;
    }
    return match($method){
        'yoo','sbp'=>!empty($g['shop'])&&!empty($g['secret']),
        'yandex'=>!empty($g['key'])&&!empty($g['merchant']),
        'ozon-checkout'=>!empty($g['access'])&&!empty($g['secret'])&&cm_billing_hosts($g),
        'ozon'=>cm_conn_adapter($g)&&!empty($g['token'])&&cm_billing_hosts($g),
        default=>false
    };
}
// Access keys in Ozon Acquiring are scoped to one shop. A secret rotation
// within the same account must not reassign an outstanding payment.
function cm_billing_account(string $method,array $g):string {
    $identity=match($method){
        'yoo','sbp'=>$g['shop'],'yandex'=>$g['merchant'],'ozon-checkout'=>$g['access'],'ozon'=>$g['url']
    };
    return hash('sha256',cm_json([$method,(string)$identity,!empty($g['sandbox'])]));
}
function cm_billing_config(array $p):array {
    $g=cm_payment_config($p['gateway']);
    if(isset($p['account_ref']))cm_require(hash_equals($p['account_ref'],cm_billing_account($p['gateway'],$g)),
        'Магазин или режим оплаты изменился. Для сверки восстановите подключение, в котором создан счёт.');
    return $g;
}
// Same cumulative allocation as cm_return_value. Prices and sums remain in
// integer kopecks until serialization, including a split for odd remainders.
function cm_billing_rows(array $o,array $lines):array {
    $base=$o['subtotal']-$o['discount'];$gross=0;$paid=0;$rows=[];
    cm_require($o['subtotal']>0&&$base>=$o['bonus']&&$base-$o['bonus']+$o['freight']===$o['total'],'Проверьте расчёт заказа.');
    foreach($lines as $index=>$l){
        $groups=[];
        for($i=0;$i<$l['qty'];$i++){
            $gross+=$l['price'];
            $discounted=intdiv($gross*$base,$o['subtotal']);
            $net=$base?$discounted-intdiv($discounted*$o['bonus'],$base):0;
            $unit=$net-$paid;$paid=$net;
            $groups[$unit][]=$i;
        }
        $n=0;
        foreach($groups as $price=>$units){
            $rows[]=['id'=>($l['id']??($index+1)).'-'.(++$n),'line'=>$l['id']??null,'sku'=>$l['sku'],'name'=>$l['title'],
                'price'=>$price,'original'=>$l['price'],'qty'=>count($units),'units'=>$units,'service'=>false];
        }
    }
    cm_require($gross===$o['subtotal']&&$paid+$o['freight']===$o['total'],'Позиции и итог заказа не совпадают.');
    if($o['freight'])$rows[]=['id'=>'freight','name'=>'Доставка','price'=>$o['freight'],'original'=>$o['freight'],'qty'=>1,'service'=>true];
    return $rows;
}
function cm_billing_name(string $title):string {
    return mb_substr(trim(preg_replace('/\s+/u',' ',$title)),0,128);
}
function cm_billing_basket(array $o,array $g):array {
    $method=$o['method'];$receipt=!empty($g['receipt']);
    if(!$receipt&&$method!=='yandex')return [];
    $lines=$o['lines']??q_all('SELECT * FROM cm_line WHERE sale=? ORDER BY id',[$o['id']]);
    $rows=cm_billing_rows($o,$lines);
    if(in_array($method,['yoo','sbp'],true))
        cm_require(count($rows)<=80,'В чеке ЮKassa больше 80 позиций после скидок. Разделите заказ.');
    $items=[];
    foreach($rows as $row){
        ['id'=>$id,'name'=>$title,'price'=>$unit,'qty'=>$qty,'service'=>$service]=$row;
        cm_require($unit>0,'После скидок есть позиции с нулевой ценой. Уменьшите списание бонусов или выберите другой способ оплаты.');
        $vat=$g[$service?'delivery_vat':'vat']??'';
        $name=cm_billing_name($title);
        cm_require($name!=='','Проверьте названия товаров в заказе.');
        if($method==='yandex'){
            $item=['productId'=>$id,'title'=>$name,'quantity'=>['count'=>(string)$qty],'unitPrice'=>cm_decimal($row['original']),
                'discountedUnitPrice'=>cm_decimal($unit),'total'=>cm_decimal($unit*$qty)];
            if($receipt)$item['receipt']=['tax'=>(int)$vat,'measure'=>0,'paymentMethodType'=>1,'paymentSubjectType'=>$service?4:1];
        }elseif($method==='ozon-checkout'){
            $item=['extId'=>$id,'name'=>$name,'quantity'=>$qty,'price'=>['currencyCode'=>'643','value'=>(string)$unit],
                'type'=>$service?'TYPE_SERVICE':'TYPE_PRODUCT','vat'=>$vat];
        }else{
            $item=['description'=>$name,'quantity'=>$qty.'.000','amount'=>['value'=>cm_decimal($unit),'currency'=>'RUB'],
                'vat_code'=>(int)$vat,'payment_mode'=>'full_prepayment','payment_subject'=>$service?'service':'commodity','measure'=>'piece'];
        }
        $items[]=$item;
    }
    if(!$receipt)return ['items'=>$items];
    $email=q_val('SELECT email FROM cm_customer WHERE id=? AND verified=1',[$o['customer']]);
    cm_require(filter_var($email,FILTER_VALIDATE_EMAIL),'Проверьте подтверждённую почту для чека.');
    return compact('items','email');
}
function cm_billing_matches($value,int $amount):bool {
    return is_string($value)&&preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,2})?$/D',$value)&&cm_cents($value,2000000000)===$amount;
}
function cm_yoo_check(array $p,array $g,array $r,int $prior=0):void {
    $type=$p['gateway']==='sbp'?'sbp':'bank_card';
    cm_require(($r['metadata']['nonce']??'')===$p['nonce']&&($r['metadata']['sale']??'')===(string)$p['sale']
        &&($r['amount']['currency']??'')==='RUB'&&cm_billing_matches($r['amount']['value']??null,$p['amount'])
        &&(string)($r['recipient']['account_id']??'')===(string)$g['shop']&&($r['test']??null)===!empty($g['sandbox'])
        &&($r['payment_method']['type']??$type)===$type,'Реквизиты платежа не совпадают. Обратитесь к специалисту.');
    cm_require((!$prior&&!isset($r['refunded_amount']))||(($r['refunded_amount']['currency']??'')==='RUB'&&cm_billing_matches($r['refunded_amount']['value']??null,$prior)),
        'ЮKassa сообщает о возврате. Проверьте операцию в кабинете.');
    cm_require(in_array($r['status']??null,['pending','waiting_for_capture','succeeded','canceled'],true)
        &&(($r['status']!=='succeeded'&&$r['status']!=='canceled')||($r['paid']??null)===($r['status']==='succeeded')),
        'Проверьте статус платежа в ЮKassa.');
}
function cm_yandex_order(array $p,array $basket,string $return):array {
    $request=['orderId'=>$p['nonce'],'currencyCode'=>'RUB','availablePaymentMethods'=>['CARD'],
        'cart'=>['items'=>$basket['items'],'total'=>['amount'=>cm_decimal($p['amount'])]],
        'redirectUrls'=>['onSuccess'=>$return,'onError'=>$return,'onAbort'=>$return]];
    if(isset($basket['email']))$request['fiscalContact']=$basket['email'];
    return $request;
}
function cm_yandex_headers(array $g,string $nonce):array {
    $request=substr($nonce,0,8).'-'.substr($nonce,8,4).'-'.substr($nonce,12,4).'-'.substr($nonce,16,4).'-'.substr($nonce,20);
    return ['Authorization: Api-Key '.$g['key'],'X-Request-Id: '.$request];
}
function cm_ozon_checkout_id(array $p,array $g,array $item):string {
    $id=$item['id']??'';
    cm_require(is_string($id)&&$id!==''&&strlen($id)<=180&&($item['extId']??'')===$p['nonce']
        &&(!isset($p['external'])||$id===$p['external'])&&($item['isTestMode']??null)===!empty($g['sandbox']),
        'Проверьте ID заказа, счёт и тестовый режим в Ozon Pay Checkout.');
    return $id;
}
function cm_ozon_checkout_create(array $p,array $g,array $basket,string $return):array {
    $amount=['currencyCode'=>'643','value'=>(string)$p['amount']];
    $request=['accessKey'=>$g['access'],'extId'=>$p['nonce'],'amount'=>$amount,'paymentAlgorithm'=>'PAY_ALGO_SMS',
        'expiresAt'=>gmdate('Y-m-d\TH:i:s.000\Z',$p['created']+3600),'successUrl'=>$return,'failUrl'=>$return,
        'mode'=>$basket?'MODE_FULL':'MODE_SHORTENED','fiscalizationType'=>'FISCAL_TYPE_SINGLE','enableFiscalization'=>(bool)$basket];
    if($basket)$request+=['items'=>$basket['items'],'receiptEmail'=>$basket['email']];
    $request['requestSign']=hash('sha256',$request['accessKey'].$request['expiresAt'].$request['extId'].$request['fiscalizationType']
        .$request['paymentAlgorithm'].$amount['currencyCode'].$amount['value'].$g['secret']);
    $item=cm_http('POST',CM_OZON_CHECKOUT.'createOrder',[],$request)['order']??[];
    $id=cm_ozon_checkout_id($p,$g,$item);
    cm_require(($item['paymentAlgorithm']??'')==='PAY_ALGO_SMS'&&in_array($item['status']??'',['STATUS_NEW','STATUS_PAYMENT_PENDING'],true),
        'Проверьте способ и статус платежа в Ozon Pay Checkout.');
    return [$id,$item['payLink']??null];
}
function cm_ozon_checkout_status(array $p,array $g):array {
    // Query by the immutable merchant-side reference, also after a lost create response.
    $request=['extId'=>$p['nonce'],'accessKey'=>$g['access'],'requestSign'=>hash('sha256',$p['nonce'].$g['access'].$g['secret'])];
    $r=cm_http('POST',CM_OZON_CHECKOUT.'getOrderStatus',[],$request);
    $id=cm_ozon_checkout_id($p,$g,$r);
    $amount=$r['originalAmount']??[];$status=$r['status']??'';
    cm_require(($amount['currencyCode']??'')==='643'&&($amount['value']??null)===(string)$p['amount'],
        'Сумма или валюта в Ozon Pay Checkout не совпадает со счётом.');
    cm_require(in_array($status,['STATUS_NEW','STATUS_PAYMENT_PENDING','STATUS_AUTHORIZED','STATUS_PAID','STATUS_CANCELED','STATUS_EXPIRED'],true),
        'Проверьте статус заказа, возвраты и споры в Ozon Pay Checkout.');
    if($status==='STATUS_PAID'&&isset($r['remainingAmount']))
        cm_require(($r['remainingAmount']['currencyCode']??null)==='643'&&($r['remainingAmount']['value']??null)===(string)$p['amount'],
            'Остаток оплаты в Ozon Pay Checkout отличается от суммы заказа.');
    if($status==='STATUS_PAID'&&isset($r['paymentScheme']['paidWithMoney']))
        cm_require($r['paymentScheme']['paidWithMoney']===(string)$p['amount'],'Сумма списания в Ozon Pay Checkout отличается от суммы заказа.');
    $url=null;
    if(empty($p['url'])&&$status==='STATUS_PAYMENT_PENDING'){
        $item=cm_http('POST',CM_OZON_CHECKOUT.'getOrderDetails',[],$request)['item']??[];
        cm_require(cm_ozon_checkout_id($p,$g,$item)===$id&&($item['paymentAlgorithm']??'')==='PAY_ALGO_SMS'&&($item['status']??'')===$status,
            'Проверьте статус восстановленного счёта в Ozon Pay Checkout.');
        $url=$item['payLink']??null;
    }
    return [$id,$status==='STATUS_PAID',in_array($status,['STATUS_CANCELED','STATUS_EXPIRED'],true),$url];
}
// A signed order notification can move a read-only check forward. No amount,
// bank ID or payment result from the notification is written to the order.
function cm_ozon_checkout_hint(array $event):void {
    $g=cm_cfg('payments',[])['ozon-checkout']??[];$nonce=$event['extOrderID']??'';
    if(empty($g['enabled'])||empty($g['access'])||empty($g['notification_secret'])||($event['operationType']??'')!=='Payment'
        ||!is_string($nonce)||!preg_match('/^[a-f0-9]{32}$/D',$nonce)||!is_string($event['requestSign']??null)
        ||!is_string($event['orderID']??null)||($event['currencyCode']??null)!=='643'||!is_int($event['amount']??null)
        ||($event['testMode']??null)!==(int)!empty($g['sandbox']))return;
    $transaction=$event['transactionID']??$event['transactionUid']??$event['transactionUID']??null;
    if(!is_int($transaction)&&!is_string($transaction))return;
    $signature=hash('sha256',implode('|',[$g['access'],$event['orderID'],$transaction,$nonce,$event['amount'],'643',$g['notification_secret']]));
    if(!hash_equals($signature,$event['requestSign']))return;
    $id=q_val("SELECT id FROM cm_payment WHERE nonce=? AND gateway='ozon-checkout' AND state IN ('pending','opening')
        AND amount=? AND account_ref=? AND (external IS NULL OR external=?)",
        [$nonce,$event['amount'],cm_billing_account('ozon-checkout',$g),$event['orderID']]);
    if($id)cm_billing_hint_job($id);
}
// Each invoice has one durable, rate-limited status check. No notification
// may overwrite a running job, attach a payment ID or change the amount.
function cm_billing_hint_job(int $id,?string $candidate=null):void {
    cm_tx(function()use($id,$candidate){
        $p=q_one("SELECT * FROM cm_payment WHERE id=? AND state IN ('opening','pending')",[$id]);
        if(!$p||$p['hint_received']>time()-30)return;
        try{cm_billing_config($p);}catch(DomainException){return;}
        $payload=compact('id');
        if($candidate!==null){
            if($p['external']!==null&&$p['external']!==$candidate)return;
            if($p['external']===null)$payload['candidate']=$candidate;
        }
        $key="payment:$id";$now=time();
        cm_queue('payment',$key,$payload);
        if(cm_billing_retry_at($id)){
            // Preserve a missing YooKassa reference without shortening Retry-After.
            if(isset($payload['candidate'])){
                $old=json_decode(q_val('SELECT payload FROM cm_job WHERE uniq=?',[$key]),true);
                if(!isset($old['candidate']))q("UPDATE cm_job SET payload=? WHERE uniq=? AND state IN ('retry','review')",
                    [cm_json($payload),$key]);
            }
            q('UPDATE cm_payment SET hint_received=? WHERE id=?',[$now,$id]);
            return;
        }
        if(q("UPDATE cm_job SET state='pending',next=?,updated=?,payload=? WHERE uniq=? AND state IN ('pending','retry','review')",
            [$now,$now,cm_json($payload),$key])->rowCount())
            q("UPDATE cm_payment SET hint_received=? WHERE id=?",[$now,$id]);
    });
}

function cm_billing_retry_at(int $id):int {
    return cm_billing_wait_until("payment:$id");
}
function cm_billing_wait_until(string $key):int {
    // Regular pending-payment retries can be accelerated by a notification.
    // The worker records service backoff separately from that normal delay.
    return (int)q_val("SELECT next FROM cm_job WHERE uniq=? AND state IN ('retry','review') AND next>? AND error IN (?,?)",
        [$key,time(),(new CmServiceWait(60,429))->getMessage(),(new CmServiceWait(60,503))->getMessage()]);
}
function cm_billing_wait_guard(string $key):void {
    if($until=cm_billing_wait_until($key))throw new CmTransient('Сервис просит подождать до '.date('d.m.Y, H:i:s',$until).' по Москве. Затем повторите проверку.');
}
function cm_billing_status_wait(string $kind,int $id,CmServiceWait $e):void {
    cm_require(in_array($kind,['payment','shipping_status','refund_status'],true),'Проверьте вид операции.');
    $now=time();$key="$kind:$id";
    cm_queue($kind,$key,compact('id'),$e->delay);
    // Running checks are rescheduled by the worker itself. Only status checks may be reactivated.
    $states=$kind==='payment'?"'pending','retry','review'":"'pending','retry','review','done','skipped'";
    q("UPDATE cm_job SET state='retry',next=MAX(next,?),updated=?,error=? WHERE uniq=? AND state IN ($states)",
        [$now+$e->delay,$now,$e->getMessage(),$key]);
}
function cm_billing_defer(int $id,CmServiceWait $e):void {
    cm_billing_status_wait('payment',$id,$e);
}
function cm_buyer_payment_problem(int $sale,int $customer,Throwable $error):string {
    if(!$error instanceof DomainException)cm_safe($error);
    $order=cm_order($sale,$customer);
    if($order['payment']==='paid')return "Заказ №$sale уже оплачен.";
    if($order['state']==='cancelled')return "Заказ №$sale отменён. Если деньги списаны, свяжитесь с магазином.";
    $invoice=q_one("SELECT id FROM cm_payment WHERE sale=? AND state IN ('pending','opening')",[$sale]);
    if(!$invoice)return "Счёт для заказа №$sale открыть не удалось. Попробуйте позже или свяжитесь с магазином.";
    if(cm_billing_retry_at($invoice['id']))return "Проверка оплаты заказа №$sale отложена по запросу банка. Не платите повторно.";
    return "Оплата заказа №$sale пока не подтверждена. Если деньги списаны, не платите повторно. Проверьте статус позже.";
}
function cm_buyer_payment_check(int $customer,$reference):array {
    $id=is_scalar($reference)&&preg_match('/^[1-9]\d{0,9}$/D',(string)$reference)?(int)$reference:0;
    $sale=q_val("SELECT o.id FROM cm_payment p JOIN cm_order o ON o.id=p.sale
        WHERE p.id=? AND o.customer=? AND o.market='site'",[$id,$customer]);
    if(!$sale)return ['/account/orders','Счёт не найден. Найдите заказ по номеру или артикулу в этом аккаунте.'];
    $path='/account/orders?id='.$sale;
    if(!rate_hit('cm-payment:'.$customer,12,60))return [$path,'Много проверок оплаты. Повторите через минуту.'];
    try{$state=cm_verify_payment($id,$customer);}
    catch(Throwable $e){return [$path,cm_buyer_payment_problem($sale,$customer,$e)];}
    $o=cm_order($sale,$customer);
    $text=match($o['payment']){
        'refund_due'=>cm_payback_busy($sale)?'Заказ отменён. Магазин проверяет возврат денег.':'Заказ отменён. Магазину нужно вернуть деньги.',
        'refunded'=>'Возврат зарегистрирован. Срок зачисления уточните в банке.',
        'paid'=>'Платёж подтверждён.',
        'void'=>$state==='cancelled'?'Заказ и счёт отменены.':'Заказ отменён. Магазин проверяет платёж. Не платите повторно.',
        default=>$state==='cancelled'?'Банк отменил этот счёт.':'Банк обрабатывает платёж. Дождитесь подтверждения.'
    };
    return [$path,"Заказ №$sale. ".$text];
}
