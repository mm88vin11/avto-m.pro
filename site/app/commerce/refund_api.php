<?php
if(!defined('AVTOM'))exit;

function cm_payback_profile(string $method,array $g):?string {
    if(!in_array($method,['yoo','sbp','yandex','ozon-checkout'],true))return null;
    return cm_json(empty($g['receipt'])?['receipt'=>false]:['receipt'=>true,'vat'=>$g['vat'],'delivery_vat'=>$g['delivery_vat']]);
}
function cm_payback_busy(int $sale):?array {
    return q_one("SELECT * FROM cm_payback WHERE sale=? AND state IN ('opening','pending')",[$sale])?:null;
}
function cm_payback_due(int $sale,?int $claim):array {
    $o=cm_order($sale);
    cm_require($o['market']==='site'&&$o['customer']&&$o['total']>0,'Проверьте оплату заказа покупателя.');
    $r=null;
    if($claim){
        $r=q_one("SELECT * FROM cm_return WHERE id=? AND sale=? AND state='received' AND restock IS NOT NULL",[$claim,$sale]);
        cm_require($r&&$r['amount']>0&&$r['unit_offset']!==null&&$o['payment']==='paid'&&$o['state']==='done'
            &&!q_val('SELECT 1 FROM cm_refund WHERE claim=?',[$claim]),'Проверьте осмотр и расчёт по заявке.');
        $amount=$r['amount'];
    }else{
        cm_require($o['state']==='cancelled'&&$o['payment']==='refund_due','Проверьте отмену заказа и сумму к возврату.');
        $amount=$o['total'];
    }
    $payments=q_all("SELECT * FROM cm_payment WHERE sale=? AND state='paid'",[$sale]);
    $p=$payments[0]??null;
    cm_require(count($payments)===1&&$p['external']&&$p['account_ref']&&$p['refund_profile']&&$p['gateway']===$o['method']&&$p['amount']===$o['total'],
        'Для этого платежа оформите возврат в кабинете сервиса.');
    $prior=q_val('SELECT COALESCE(SUM(amount),0) FROM cm_refund WHERE sale=?',[$sale]);
    cm_require($prior+$amount<=$p['amount'],'Сумма возвратов превышает платёж.');
    $version=q_val('SELECT MAX(id) FROM cm_payback WHERE sale=?',[$sale]);
    $revision=hash('sha256',cm_json([$sale,$claim,$r,$p,$o['updated'],$o['state'],$o['payment'],$version,$prior,$amount]));
    return compact('o','r','p','amount','prior','revision');
}
function cm_payback_ready(array $due):array {
    $p=$due['p'];$g=cm_billing_config($p);
    cm_require(!empty($g['refund_api'])&&!empty($g['refund_confirm'])&&cm_payback_profile($p['gateway'],$g)===$p['refund_profile'],
        'Проверьте разрешение на возвраты и исходные настройки кассы.');
    cm_require(empty($g['receipt'])||$p['gateway']!=='yandex','Для Яндекс Пэй с чеком выполните возврат в кабинете оператора.');
    return $g;
}
// Select exactly the units charged in this inspection. Split prices follow
// the same rounding and unit order as the invoice and the return calculator.
function cm_payback_rows(array $due):array {
    ['o'=>$o,'r'=>$claim,'amount'=>$amount]=$due;
    $lines=q_all('SELECT * FROM cm_line WHERE sale=? ORDER BY id',[$o['id']]);
    $rows=[];$sum=0;
    foreach(cm_billing_rows($o,$lines) as $row){
        if($claim){
            if($row['service']){
                if($sum===$amount)continue;
            }else{
                if($row['line']!==$claim['line'])continue;
                $row['qty']=count(array_filter($row['units'],static fn($i)=>$i>=$claim['unit_offset']&&$i<$claim['unit_offset']+$claim['qty']));
                if(!$row['qty'])continue;
            }
        }
        $sum+=$row['price']*$row['qty'];
        if($row['price'])$rows[$row['id']]=$row;
    }
    cm_require($rows&&$sum===$amount,'Сумма позиций отличается от суммы возврата. Сверьте расчёт вручную.');
    return $rows;
}
function cm_payback_id($id):string {
    cm_require(is_string($id)&&!in_array($id,['.','..'],true)&&preg_match('/^[a-zA-Z0-9._-]{1,100}$/D',$id),'Проверьте номер возврата у оператора.');
    return $id;
}
function cm_payback_seen(array $a,string $id):void {
    cm_require(empty($a['external'])||$a['external']===$id,'Номер банковской операции не совпадает с заявкой.');
}
function cm_payback_operation(array $a,array $p,array $g,bool $before):array {
    return match($p['gateway']){
        'yoo','sbp'=>cm_payback_yoo($a,$p,$g,$before),
        'ozon-checkout'=>cm_payback_ozon($a,$p,$g,$before),
        'yandex'=>cm_payback_yandex($a,$p,$g,$before),
        default=>throw new DomainException('Проверьте способ оплаты.')
    };
}
function cm_payback_start(int $sale,?int $claim,int $amount,string $revision,string $actor):int {
    cm_require(is_owner()&&!db()->inTransaction(),'Запрос возврата доступен владельцу только отдельной операцией.');
    $due=cm_payback_due($sale,$claim);
    cm_require(!cm_payback_busy($sale)&&$amount===$due['amount']&&hash_equals($due['revision'],$revision),
        'Сумма или состояние заявки изменились. Обновите страницу и сверьте выплаты.');
    $g=cm_payback_ready($due);$p=$due['p'];
    $a=compact('sale','claim','amount','actor','revision')+['prior'=>$due['prior'],'payment'=>$p['id'],'nonce'=>cm_id(),'state'=>'opening'];
    // Check the original payment and previous refunds before taking a durable lock.
    $info=cm_payback_operation($a,$p,$g,true);
    $rows=cm_payback_rows($due);
    $request=match($p['gateway']){
        'yoo','sbp'=>cm_payback_yoo_request($a,$due,$g,$rows),
        'ozon-checkout'=>cm_payback_ozon_request($a,$p,$g,$rows,$info),
        'yandex'=>cm_payback_yandex_request($a,$p,$rows,$info)
    };
    $id=cm_tx(function()use($a,$g){
        cm_conn_read(true);
        $now=cm_payback_due($a['sale'],$a['claim']);
        cm_require(!cm_payback_busy($a['sale'])&&$now['revision']===$a['revision']&&cm_payback_ready($now)===$g,
            'Данные изменились во время проверки. Обновите заказ.');
        $id=q_ins('cm_payback',$a+['created'=>time(),'updated'=>time()]);
        cm_queue('refund_status',"refund_status:$id",compact('id'),90);
        cm_log('Запрошен возврат',$a['sale'].' · '.cm_rub($a['amount']).' · '.$a['nonce'],$a['actor']);
        return $id;
    });
    // Only this path can send money. Even a crash before or after POST leaves
    // a single read-only job. No credentials or fiscal details enter its payload.
    try{
        $external=match($p['gateway']){
            'yoo','sbp'=>cm_payback_yoo_send($a,$p,$g,$request),
            'ozon-checkout'=>cm_payback_ozon_send($request),
            'yandex'=>cm_payback_yandex_send($a,$p,$g,$request)
        };
        q("UPDATE cm_payback SET state='pending',external=?,updated=? WHERE id=? AND state='opening'",[$external,time(),$id]);
    }catch(Throwable $e){
        if($e instanceof CmServiceWait)cm_billing_status_wait('refund_status',$id,$e);
        throw new DomainException('Ответ на запрос возврата не подтверждён. Повторная выплата заблокирована. Проверьте статус операции.');
    }
    return $id;
}
function cm_payback_poll(int $id):string {
    $a=q_one('SELECT * FROM cm_payback WHERE id=?',[$id]);
    cm_require($a,'Возврат не найден.');
    if(in_array($a['state'],['succeeded','cancelled'],true))return $a['state'];
    cm_billing_wait_guard("refund_status:$id");
    $due=cm_payback_due($a['sale'],$a['claim']);$p=$due['p'];
    cm_require($p['id']===$a['payment']&&$due['amount']===$a['amount']&&$due['prior']===$a['prior'],'Расчёт возврата изменился. Проверьте заказ.');
    $g=cm_billing_config($p);
    try{[$state,$external,$receipt_registration]=cm_payback_operation($a,$p,$g,false)+[2=>null];}
    catch(CmServiceWait $e){cm_billing_status_wait('refund_status',$id,$e);throw $e;}
    if($state==='pending')throw new CmTransient('Возврат ещё не подтверждён. Сверьте статус у оператора.');
    cm_payback_seen($a,$external);
    return cm_tx(function()use($a,$id,$state,$external,$receipt_registration){
        $now=q_one('SELECT * FROM cm_payback WHERE id=?',[$id]);
        if(in_array($now['state'],['succeeded','cancelled'],true))return $now['state'];
        cm_payback_seen($now,$external);
        cm_require(in_array($state,['succeeded','cancelled'],true),'Проверьте результат возврата.');
        q_upd('cm_payback',compact('state','external','receipt_registration')+['updated'=>time()],$id);
        // Removing the pending lock, registering the document, the ledger and
        // the claim transition all commit together.
        if($state==='succeeded'){
            if($a['claim'])cm_settle_return($a['claim'],$a['amount'],$external,$a['actor']);
            else cm_cancel_refund($a['sale'],$external,$a['actor']);
        }
        q("UPDATE cm_job SET state='done',updated=?,error='' WHERE uniq=?",[time(),"refund_status:$id"]);
        cm_log($state==='succeeded'?'Банк подтвердил возврат':'Банк отклонил возврат',$a['sale'].' · '.$external,$a['actor']);
        return $state;
    });
}
function cm_payback_cycle():void {
    if(cm_cfg('network')!==true)return;
    foreach(q_all("SELECT a.id FROM cm_payback a LEFT JOIN cm_job j ON j.uniq='refund_status:'||a.id
        WHERE a.state IN ('opening','pending') AND a.created>? AND (j.id IS NULL OR (j.state='review' AND j.updated<? AND j.next<=?))
        ORDER BY j.updated LIMIT 20",[time()-30*86400,time()-3600,time()]) as $a){
        $key='refund_status:'.$a['id'];
        cm_queue('refund_status',$key,$a);
        q("UPDATE cm_job SET next=?,state='pending',updated=?,attempts=0 WHERE uniq=? AND state='review' AND updated<? AND next<=?",
            [time(),time(),$key,time()-3600,time()]);
    }
}
function cm_payback_action(array $v,string $actor):array {
    cm_require(is_owner(),'Возвраты через платёжный сервис доступны только владельцу.');
    $sale=cm_int($v['sale']??'',1,2147483647);
    if($v['task']==='payback_check'){
        $id=cm_int($v['id']??'',1,2147483647);
        cm_require(q_val('SELECT 1 FROM cm_payback WHERE id=? AND sale=?',[$id,$sale]),'Возврат не найден.');
        $state=cm_payback_poll($id);
        return ['text'=>$state==='succeeded'?'Банк подтвердил возврат. Выплата записана.':'Оператор подтвердил отказ. Проверьте причину в его кабинете.'];
    }
    cm_require($v['task']==='payback_send'&&cm_conn_tick($v,'checked')&&cm_conn_tick($v,'fiscal'),
        'Подтвердите сумму, отсутствие выплаты и порядок оформления чека.');
    cm_payback_start($sale,cm_int($v['claim']??0,0,2147483647)?:null,cm_cents($v['amount']??'',2000000000),
        cm_text($v['revision']??'',64),$actor);
    return ['text'=>'Запрос отправлен. После подтверждения банка выплата будет записана автоматически.'];
}

// YooKassa API v3. A matching description identifies the operation after
// a lost POST response. The status, payment ID and amount are read again.
function cm_payback_yoo_headers(array $g):array {
    return ['Authorization: Basic '.base64_encode($g['shop'].':'.$g['secret'])];
}
function cm_payback_yoo_request(array $a,array $due,array $g,array $rows):array {
    $request=['payment_id'=>$due['p']['external'],'amount'=>['value'=>cm_decimal($a['amount']),'currency'=>'RUB'],
        'description'=>'AVTO-M '.$a['nonce']];
    if(!empty($g['receipt'])){
        $basket=cm_billing_basket($due['o'],$g);$items=[];
        $lines=q_all('SELECT * FROM cm_line WHERE sale=? ORDER BY id',[$a['sale']]);
        foreach(cm_billing_rows($due['o'],$lines) as $i=>$original){
            if(!isset($rows[$original['id']]))continue;
            $item=$basket['items'][$i];
            $item['quantity']=$rows[$original['id']]['qty'].'.000';
            // Cancellation returns the advance. A claim concerns goods already handed over.
            $item['payment_mode']=$a['claim']?'full_payment':'full_prepayment';
            $items[]=$item;
        }
        $request['receipt']=['customer'=>['email'=>$basket['email']],'items'=>$items,'internet'=>true];
    }
    return $request;
}
function cm_payback_yoo_match(array $a,array $p,array $r):string {
    $id=cm_payback_id($r['id']??null);
    cm_payback_seen($a,$id);
    cm_require(($r['description']??'')==='AVTO-M '.$a['nonce']&&($r['payment_id']??'')===$p['external']
        &&($r['amount']['currency']??'')==='RUB'&&cm_billing_matches($r['amount']['value']??null,$a['amount'])
        &&in_array($r['status']??'',['pending','canceled','succeeded'],true),'Проверьте номер, сумму и статус возврата в ЮKassa.');
    return $id;
}
function cm_payback_yoo_send(array $a,array $p,array $g,array $request):string {
    $headers=cm_payback_yoo_headers($g);$headers[]='Idempotence-Key: '.$a['nonce'];
    return cm_payback_yoo_match($a,$p,cm_http('POST','https://api.yookassa.ru/v3/refunds',$headers,$request));
}
function cm_payback_yoo(array $a,array $p,array $g,bool $before):array {
    $base='https://api.yookassa.ru/v3/';$headers=cm_payback_yoo_headers($g);
    $url=$base.'refunds?payment_id='.rawurlencode($p['external']);
    $found=null;$cursor=null;$sum=0;$seen=[];
    for($page=0;$page<5;$page++){
        $list=cm_http('GET',$url.($cursor?'&cursor='.rawurlencode($cursor):''),$headers);
        cm_require(is_array($list['items']??null),'Не удалось проверить операции ЮKassa.');
        foreach($list['items'] as $r){
            $id=cm_payback_id($r['id']??null);
            cm_require(!isset($seen[$id])&&($r['payment_id']??'')===$p['external']&&($r['amount']['currency']??'')==='RUB',
                'Список операций ЮKassa не совпадает с платежом.');
            $seen[$id]=true;
            if(($r['description']??'')==='AVTO-M '.$a['nonce']){
                cm_require(!$before&&$found===null,'Обнаружена повторная операция. Сверьте возвраты в ЮKassa.');
                $found=cm_payback_yoo_match($a,$p,$r);
                continue;
            }
            cm_require(in_array($r['status']??'',['succeeded','canceled'],true),'У этого платежа есть незавершённый возврат в ЮKassa.');
            if($r['status']==='succeeded')$sum+=cm_cents($r['amount']['value']??'',2000000000);
        }
        $cursor=$list['next_cursor']??null;
        if(!$cursor)break;
        cm_require(is_string($cursor)&&strlen($cursor)<=2048,'Проверьте список операций в ЮKassa.');
    }
    cm_require(!$cursor&&$sum===$a['prior'],'Предыдущие выплаты в ЮKassa отличаются от учёта магазина.');
    $state='pending';
    if(!$before&&$found){
        $r=cm_http('GET',$base.'refunds/'.rawurlencode($found),$headers);
        cm_require(cm_payback_yoo_match($a,$p,$r)===$found,'В ЮKassa изменился номер возврата.');
        $state=$r['status']==='canceled'?'cancelled':$r['status'];
    }
    $payment=cm_http('GET',$base.'payments/'.rawurlencode($p['external']),$headers);
    cm_require(($payment['id']??null)===$p['external']&&($payment['status']??'')==='succeeded'
        &&(!$before||($payment['refundable']??null)===true),'Платёж ЮKassa недоступен для возврата.');
    cm_yoo_check($p,$g,$payment,$sum+($state==='succeeded'?$a['amount']:0));
    return [$state,$found,!$before&&$found?cm_receipt_observed($r):null];
}

// Ozon Pay Checkout. refundOrder's empty response is never treated as a
// completed transfer. Only getOrderDetails can identify the merchant refund.
function cm_payback_ozon_money($money,int $expected):bool {
    return ($money['currencyCode']??null)==='643'&&($money['value']??null)===(string)$expected;
}
function cm_payback_ozon(array $a,array $p,array $g,bool $before):array {
    $body=['extId'=>$p['nonce'],'accessKey'=>$g['access'],'requestSign'=>hash('sha256',$p['nonce'].$g['access'].$g['secret'])];
    $s=cm_http('POST',CM_OZON_CHECKOUT.'getOrderStatus',[],$body);
    $data=cm_http('POST',CM_OZON_CHECKOUT.'getOrderDetails',[],$body);$o=$data['item']??[];
    cm_ozon_checkout_id($p,$g,$s);cm_ozon_checkout_id($p,$g,$o);
    $mode=json_decode($p['refund_profile'],true)['receipt']?'MODE_FULL':'MODE_SHORTENED';
    cm_require(($o['paymentAlgorithm']??null)==='PAY_ALGO_SMS'&&($o['mode']??null)===$mode&&empty($o['deliverySettings']['isEnabled'])
        &&($o['fiscalizationType']??null)==='FISCAL_TYPE_SINGLE'&&cm_payback_ozon_money($s['originalAmount']??null,$p['amount']),
        'Сумма, способ оплаты или фискализация Ozon не совпадают со счётом.');
    $ops=$data['operations']??[];
    if(isset($ops['operationType']))$ops=[$ops];
    cm_require(is_array($ops)&&array_is_list($ops),'Проверьте операции Ozon Банка.');
    $external=null;$state='pending';$seen=[];$known=0;
    foreach($ops as $op){
        cm_require(in_array($op['operationType']??'',['PAYMENT','REFUND'],true),'Проверьте отмены или оспаривание платежа Ozon.');
        if($op['operationType']!=='REFUND')continue;
        $uid=cm_payback_id($op['transactionUid']??null);
        cm_require(!isset($seen[$uid])&&in_array($op['status']??null,['REFUND_SUCCESS','REFUND_FAILED'],true),
            'Проверьте номер или статус возврата Ozon.');
        $seen[$uid]=true;
        if(($op['extId']??null)!==$a['nonce']){
            if($op['status']==='REFUND_SUCCESS'){
                // Details may contain a single operation. The verified balance
                // covers the full history, any reported subset must fit it.
                $value=$op['amount']['value']??null;
                cm_require(($op['amount']['currencyCode']??null)==='643'&&is_string($value)&&preg_match('/^[1-9]\d{0,9}$/D',$value),
                    'Проверьте валюту и сумму предыдущего возврата Ozon.');
                $known+=(int)$value;
                cm_require($known<=$a['prior'],'Предыдущие возвраты Ozon превышают учтённые выплаты.');
            }
            continue;
        }
        cm_require(!$before&&$external===null&&cm_payback_ozon_money($op['amount']??null,$a['amount']),'Проверьте сумму или статус возврата Ozon.');
        $external=$uid;
        $state=$op['status']==='REFUND_SUCCESS'?'succeeded':'cancelled';
    }
    $remaining=$p['amount']-$a['prior']-($state==='succeeded'?$a['amount']:0);
    $status=!$remaining?'STATUS_REFUNDED':($remaining===$p['amount']?'STATUS_PAID':'STATUS_PARTITIONAL_REFUND');
    cm_require(($s['status']??'')===$status&&($o['status']??'')===$status&&cm_payback_ozon_money($s['remainingAmount']??null,$remaining)
        &&cm_payback_ozon_money($o['remainingAmount']??null,$remaining),'Проверьте статус и остаток платежа в Ozon Банке.');
    return $before?$o:[$state,$external];
}
function cm_payback_ozon_request(array $a,array $p,array $g,array $rows,array $info):array {
    $body=['id'=>$p['external'],'extId'=>$a['nonce'],'accessKey'=>$g['access'],'amount'=>['value'=>(string)$a['amount'],'currencyCode'=>'643']];
    if($info['mode']==='MODE_FULL'){
        $positions=[];$seen=[];
        foreach($info['items']??[] as $item){
            $key=$item['extId']??'';if(!isset($rows[$key]))continue;
            $row=$rows[$key];$qty=$row['qty'];$price=$row['price'];
            cm_require(empty($item['needMark'])&&($item['type']??'')===($row['service']?'TYPE_SERVICE':'TYPE_PRODUCT')
                &&cm_payback_ozon_money($item['price']??null,$price),'Уточните цену, вид и маркировку позиции в Ozon Банке.');
            foreach($item['positions']??[] as $position){
                if(cm_payback_ozon_money($position['remainingAmount']??null,0))continue;
                $id=$position['id']??'';
                cm_require(is_string($id)&&preg_match('/^[0-9]{1,19}$/D',$id)&&!isset($seen[$id])&&empty($position['mark'])
                    &&cm_payback_ozon_money($position['remainingAmount']??null,$price)&&cm_payback_ozon_money($position['price']??null,$price),
                    'Сверьте суммы и номера позиций Ozon перед возвратом.');
                $seen[$id]=true;
                $positions[]=['id'=>$id,'amount'=>['currencyCode'=>'643','value'=>(string)$price]];
                if(!--$qty)break;
            }
            cm_require(!$qty,'Недостаточно позиций для возврата в Ozon Банке.');
            unset($rows[$key]);
        }
        cm_require(!$rows&&$positions,'В Ozon Банке нет всех выбранных позиций.');
        $body['positions']=$positions;
    }
    $body['requestSign']=hash('sha256',$body['id'].$body['extId'].$g['access'].'643'.$a['amount'].$g['secret']);
    return $body;
}
function cm_payback_ozon_send(array $request):?string {
    cm_http('POST',CM_OZON_CHECKOUT.'refundOrder',[],$request);
    return null;
}

// Yandex Pay reports the cart remaining after refunds. The allocation must
// match both that cart and the exact per-unit net prices from the invoice.
function cm_payback_ya_base(array $g):string {
    return (!empty($g['sandbox'])?'https://sandbox.pay.yandex.ru':'https://pay.yandex.ru').'/api/merchant/';
}
function cm_payback_ya_match(array $a,array $p,array $op):string {
    cm_require(($op['operationType']??'')==='REFUND'&&($op['orderId']??'')===$p['nonce']&&($op['externalOperationId']??'')===$a['nonce']
        &&cm_billing_matches($op['amount']??null,$a['amount'])&&in_array($op['status']??'',['PENDING','SUCCESS','FAIL'],true),
        'Проверьте номер, сумму и статус возврата в Яндекс Пэй.');
    $id=cm_payback_id($op['operationId']??null);
    cm_payback_seen($a,$id);
    return $id;
}
function cm_payback_yandex(array $a,array $p,array $g,bool $before):array {
    $url=cm_payback_ya_base($g).'v1/orders/'.rawurlencode($p['nonce']);
    $data=cm_http('GET',$url,cm_yandex_headers($g,cm_id()))['data']??[];$o=$data['order']??[];
    cm_require(($o['orderId']??null)===$p['nonce']&&($o['merchantId']??null)===$g['merchant']&&($o['currencyCode']??null)==='RUB'
        &&($o['paymentMethod']['methodType']??null)==='CARD'&&is_array($data['operations']??null),'Проверьте платёж, магазин и валюту Яндекс Пэй.');
    $external=null;$state='pending';$sum=0;$seen=[];
    foreach($data['operations'] as $op){
        if(($op['operationType']??null)!=='REFUND')continue;
        $uid=cm_payback_id($op['operationId']??null);
        cm_require(!isset($seen[$uid])&&($op['orderId']??'')===$p['nonce'],'Проверьте заказ и номера операций Яндекс Пэй.');
        $seen[$uid]=true;
        if(($op['externalOperationId']??null)===$a['nonce']){
            cm_require(!$before&&$external===null,'Номер операции Яндекс Пэй уже использован.');
            $external=cm_payback_ya_match($a,$p,$op);
            $state=match($op['status']){'SUCCESS'=>'succeeded','FAIL'=>'cancelled','PENDING'=>'pending'};
        }else{
            cm_require(in_array($op['status']??null,['SUCCESS','FAIL'],true),'В Яндекс Пэй есть незавершённый возврат.');
            if($op['status']==='SUCCESS')$sum+=cm_cents($op['amount']??'',2000000000);
        }
    }
    $remaining=$p['amount']-$a['prior']-($state==='succeeded'?$a['amount']:0);
    $status=!$remaining?'REFUNDED':($remaining===$p['amount']?'CAPTURED':'PARTIALLY_REFUNDED');
    cm_require($sum===$a['prior']&&($o['paymentStatus']??'')===$status&&cm_billing_matches($o['orderAmount']??null,$remaining)
        &&cm_billing_matches($o['cart']['total']['amount']??null,$remaining),'Проверьте предыдущие возвраты и остаток суммы в Яндекс Пэй.');
    return $before?$o:[$state,$external];
}
function cm_payback_yandex_request(array $a,array $p,array $rows,array $info):array {
    $request=['externalOperationId'=>$a['nonce'],'refundAmount'=>cm_decimal($a['amount'])];$cart=[];
    foreach($info['cart']['items']??[] as $line){
        $key=$line['productId']??'';if(!isset($rows[$key]))continue;
        $qty=$rows[$key]['qty'];$price=$rows[$key]['price'];
        cm_require(cm_int($line['quantity']['count']??0,1,99)>=$qty&&cm_billing_matches($line['discountedUnitPrice']??null,$price),
            'Сверьте количество и цены в корзине Яндекс Пэй.');
        $cart[]=['productId'=>$key,'quantityCount'=>(string)$qty];
        unset($rows[$key]);
    }
    cm_require(!$rows&&$cart,'Сверьте состав корзины в Яндекс Пэй.');
    if($a['prior']+$a['amount']<$p['amount'])$request['refundCart']=['items'=>$cart];
    return $request;
}
function cm_payback_yandex_send(array $a,array $p,array $g,array $request):string {
    $url=cm_payback_ya_base($g).'v2/orders/'.rawurlencode($p['nonce']).'/refund';
    $op=cm_http('POST',$url,cm_yandex_headers($g,$a['nonce']),$request)['data']['operation']??[];
    return cm_payback_ya_match($a,$p,$op);
}
