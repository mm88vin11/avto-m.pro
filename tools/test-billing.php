<?php
// Synthetic responses only. No token, card or request leaves the isolated test process.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/preflight.php';
$saved=$GLOBALS['CFG']['commerce'];$staff=$GLOBALS['avtom_admin_user']??null;$dev=cfg('dev');
db()->beginTransaction();
try{
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['network'=>true,'test'=>true,'payments'=>[],
        'delivery'=>['test'=>['driver'=>'yandex-express','price'=>'230.35','label'=>'Курьер','enabled'=>true]],
        'http'=>static fn()=>throw new LogicException('Unexpected payment request')];
    $api='ozon-checkout';$host='checkout.example.invalid';
    $credentials=['access'=>'fixture-token-id','secret'=>'fixture-secret','notification_secret'=>'fixture-callback'];
    $save=static fn($v)=>cm_admin_action(['task'=>'conn_payment','revision'=>cm_conn_read()['revision']]+$v,'QA');
    $profile=['key'=>$api,'credential'=>$credentials,'enabled'=>1,'confirm'=>1,'sandbox'=>1];
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    reject(fn()=>$save($profile));
    foreach(['*.example.invalid','https://example.invalid','127.0.0.1','example.invalid/path','checkout.example.invalid:80'] as $bad)
        check(!cm_billing_hosts(['hosts'=>[$bad]]));
    $cfg['payments'][$api]=['hosts'=>[$host]];
    check(!cm_billing_mode('yoo',['sandbox'=>true,'secret'=>'live_placeholder']));
    check(!cm_billing_mode('yoo',['sandbox'=>false,'secret'=>'test_placeholder']));
    $emulator=$cfg['http'];unset($cfg['http']);
    foreach(['yoo','sbp','yandex','ozon-checkout'] as $method)check(!cm_billing_mode($method,['sandbox'=>false]));
    $cfg['http']=$emulator;
    $GLOBALS['avtom_admin_user']=['role'=>'manager'];reject(fn()=>$save($profile));
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];reject(fn()=>$save(['hosts'=>['other.example.invalid']]+$profile));
    $fiscal=['receipt'=>1,'vat'=>'VAT_5','delivery_vat'=>'VAT_NONE'];
    reject(fn()=>$save($fiscal+$profile));reject(fn()=>$save(['receipt_confirm'=>1,'vat'=>'bad']+$fiscal+$profile));
    $save(['receipt_confirm'=>1]+$fiscal+$profile);
    check(cm_ready_payment($api)&&isset(cm_methods()[$api]));
    $effective=cm_cfg('payments')[$api];
    foreach(['enabled','sandbox','sbp','receipt','receipt_confirm','refund_api','refund_confirm'] as $flag)
        check(!cm_billing_ready($api,[$flag=>'false']+$effective));
    $cfg['network']='false';check(!cm_ready_payment($api));$cfg['network']=true;
    check(!str_contains(cm_json(cm_preflight()),'fixture-'));
    $GLOBALS['CFG']['dev']=false;
    foreach(['yoo','sbp','yandex','ozon-checkout'] as $method)check(!cm_billing_mode($method,['sandbox'=>true]));
    reject(fn()=>$save($profile));check(!cm_ready_payment($api));$GLOBALS['CFG']['dev']=true;
    $buyer=cm_register('Клиент','billing-check@example.invalid','fixture-password',false);
    q_upd('cm_customer',['verified'=>1],$buyer);
    cm_entry($buyer,null,'Подарок',0,50000,'billing-gift');
    [$first,$second]=array_column(q_all('SELECT id FROM products WHERE published=1 ORDER BY id DESC LIMIT 2'),'id');
    cm_stock($first,70,0,10003,'QA');cm_stock($second,40,0,2931,'QA');
    $input=['items'=>[['id'=>$first,'qty'=>3],['id'=>$second,'qty'=>1]],'delivery'=>'test','address'=>'Москва, дом 1',
        'bonus'=>'2.83','recipient'=>'Тестовый покупатель','phone'=>'+79000000001'];
    $quote=cm_quote($buyer,['method'=>$api]+$input);
    $discounted=$quote['subtotal']-1;
    reject(fn()=>cm_quote($buyer,['method'=>$api,'bonus'=>cm_decimal($discounted)]+$input));
    $testOrder=['customer'=>$buyer,'method'=>'yoo','freight'=>0,'subtotal'=>81,'discount'=>0,'bonus'=>0,'total'=>81,
        'lines'=>array_fill(0,81,['qty'=>1,'price'=>1,'sku'=>'Q','title'=>'Пример'])];
    reject(fn()=>cm_billing_basket($testOrder,['receipt'=>true,'vat'=>1]));
    $sale=static function($method)use($input,$buyer){
        $v=compact('method')+$input;
        $quote=cm_quote($buyer,$v);
        $id=cm_checkout($buyer,$v,cm_id(),hash('sha256',cm_json($quote)));cm_discount($id,319,'QA');
        return $id;
    };
    $invoice=static fn($sale)=>q_one('SELECT * FROM cm_payment WHERE sale=? ORDER BY id DESC LIMIT 1',[$sale]);
    $total=3*10003+2931+23035-283-319;
    $mode='';$attempts=0;$issued=[];$result='STATUS_PAYMENT_PENDING';$reads=0;
    $cfg['http']=static function($verb,$url,$headers,$body,$pdf,$form)use($host,$credentials,$total,&$mode,&$attempts,&$issued,&$result,&$reads){
        check($verb==='POST'&&!$pdf&&!$form&&$headers===[]&&str_starts_with($url,'https://payapi.ozon.ru/v1/'));
        check($body['accessKey']===$credentials['access']&&!str_contains(cm_json($body),$credentials['secret']));
        if($url===CM_OZON_CHECKOUT.'createOrder'){
            $attempts++;$issued=$body;
            $expected=$credentials['access'].$body['expiresAt'].$body['extId'].'FISCAL_TYPE_SINGLEPAY_ALGO_SMS643'.$total.$credentials['secret'];
            check(hash('sha256',$expected)===$body['requestSign']&&strlen($body['extId'])===32&&str_ends_with($body['expiresAt'],'.000Z'));
            check($body['amount']===['currencyCode'=>'643','value'=>(string)$total]);
            check($body['paymentAlgorithm']==='PAY_ALGO_SMS'&&$body['successUrl']===$body['failUrl']);
            if($mode==='short'){
                check($body['mode']==='MODE_SHORTENED'&&$body['enableFiscalization']===false&&!isset($body['items'])&&!isset($body['receiptEmail']));
            }else{
                check($body['mode']==='MODE_FULL'&&$body['enableFiscalization']===true&&$body['receiptEmail']==='billing-check@example.invalid');
                $sum=0;
                foreach($body['items'] as $row){
                    check($row['price']['currencyCode']==='643'&&$row['vat']===($row['type']==='TYPE_SERVICE'?'VAT_NONE':'VAT_5'));
                    $sum+=$row['price']['value']*$row['quantity'];
                }
                check($sum===$total&&end($body['items'])['name']==='Доставка');
            }
            if($mode==='timeout')throw new CmTransient('Timeout');
            return ['order'=>['id'=>'ozon-'.$attempts,'extId'=>$issued['extId'],'isTestMode'=>$mode!=='wrong-create-mode','paymentAlgorithm'=>'PAY_ALGO_SMS',
                'status'=>'STATUS_PAYMENT_PENDING','payLink'=>$mode==='host'?'https://'.$host.'.bad.invalid/pay':'https://'.$host.'/pay']];
        }
        $reads++;
        check($body===['extId'=>$issued['extId'],'accessKey'=>$credentials['access'],
            'requestSign'=>hash('sha256',$issued['extId'].$credentials['access'].$credentials['secret'])]);
        $record=['id'=>$mode==='wrong-id'?'wrong':'ozon-'.$attempts,'extId'=>$mode==='wrong-session'?'wrong':$issued['extId'],
            'isTestMode'=>$mode!=='production','status'=>$result];
        if($url===CM_OZON_CHECKOUT.'getOrderStatus')return $record+['remainingAmount'=>['currencyCode'=>'643','value'=>(string)($total-($mode==='partial'?1:0))],'paymentScheme'=>['paidWithMoney'=>(string)($total-($mode==='wrong-payment'?1:0))],'originalAmount'=>[
            'currencyCode'=>$mode==='dollar'?'840':'643','value'=>(string)($total+($mode==='wrong-amount'?1:0))]];
        if($url===CM_OZON_CHECKOUT.'getOrderDetails')return ['item'=>$record+['payLink'=>'https://'.$host.'/restored','paymentAlgorithm'=>'PAY_ALGO_SMS']];
        throw new LogicException('Unexpected Ozon payment operation');
    };
    $id=$sale($api);$url=cm_pay_open($id,$buyer);$p=$invoice($id);
    check($url==='https://'.$host.'/pay'&&cm_pay_open($id,$buyer)===$url&&$attempts===1&&$p['amount']===$total);
    check($p['external']==='ozon-1'&&$p['nonce']===$issued['extId']&&!str_contains(cm_json($p),'fixture-'));
    $result='STATUS_PAID';
    foreach(['wrong-id','wrong-session','wrong-amount','wrong-payment','partial','dollar','production'] as $mode){
        reject(fn()=>cm_verify_payment($p['id'],$buyer));check(cm_order($id)['payment']==='pending');
    }
    $mode='';$before=$reads;
    $save(['credential'=>['access'=>'other-client']]+$profile);
    reject(fn()=>cm_verify_payment($p['id'],$buyer));reject(fn()=>cm_pay_open($id,$buyer));check($reads===$before);
    $save(['receipt_confirm'=>1]+$fiscal+$profile);
    $result='STATUS_AUTHORIZED';check(cm_verify_payment($p['id'],$buyer)==='pending');
    foreach(['STATUS_PARTITIONAL_REFUND','STATUS_REFUNDED','STATUS_PARTITION_CANCELED','STATUS_DISPUTED','STATUS_DISPUTING','UNKNOWN'] as $result){
        reject(fn()=>cm_verify_payment($p['id'],$buyer));
        check(cm_order($id)['payment']==='pending'&&$invoice($id)['state']==='pending');
    }
    $event=['operationType'=>'Payment','orderID'=>$p['external'],'extOrderID'=>$p['nonce'],'transactionID'=>34,'amount'=>$total,
        'currencyCode'=>'643','testMode'=>1,'status'=>'Completed'];
    $job=static fn($n)=>q_one('SELECT * FROM cm_job WHERE uniq=?',["payment:$n"]);
    cm_payment_hint(['requestSign'=>'wrong']+$event);check($job($p['id'])['next']>time());
    $sign=hash('sha256',implode('|',[$credentials['access'],$p['external'],34,$p['nonce'],$total,'643',$credentials['notification_secret']]));
    cm_payment_hint(['requestSign'=>$sign]+$event);
    check($job($p['id'])['next']<=time()&&cm_order($id)['payment']==='pending');
    q("UPDATE cm_job SET next=?,state='retry' WHERE uniq=?",[time()+600,'payment:'.$p['id']]);
    cm_payment_hint(['requestSign'=>$sign]+$event);
    check($job($p['id'])['state']==='retry'&&$job($p['id'])['next']>time()&&$invoice($id)['hint_received']>0);
    $result='STATUS_PAID';check(cm_job($job($p['id']))&&cm_order($id)['payment']==='paid');
    check(cm_verify_payment($p['id'])==='paid'&&q_val("SELECT count(*) FROM cm_ledger WHERE sale=? AND amount>0",[$id])===1);
    $mode='timeout';$id=$sale($api);reject(fn()=>cm_pay_open($id,$buyer));reject(fn()=>cm_pay_open($id,$buyer));
    $p=$invoice($id);check($attempts===2&&$p['state']==='opening');
    $result='STATUS_PAYMENT_PENDING';$mode='';check(cm_verify_payment($p['id'])==='pending');
    check(cm_pay_open($id,$buyer)==='https://'.$host.'/restored'&&$attempts===2);
    $result='STATUS_EXPIRED';check(cm_verify_payment($p['id'])==='cancelled');
    $mode='host';reject(fn()=>cm_pay_open($id,$buyer));check(!$invoice($id)['url']&&$attempts===3);
    $result='STATUS_CANCELED';check(cm_verify_payment($invoice($id)['id'])==='cancelled');
    $save($profile);$mode='short';check(cm_pay_open($id,$buyer)==='https://'.$host.'/pay'&&$attempts===4);
    $GLOBALS['CFG']['commerce']['network_lock']=true;reject(fn()=>cm_verify_payment($invoice($id)['id']));unset($cfg['network_lock']);
    $late=$invoice($id);
    cm_state($id,'cancelled','QA');$result='STATUS_PAID';
    check(cm_verify_payment($late['id'])==='paid'&&cm_order($id)['payment']==='refund_due');
    cm_cancel_refund($id,'bank-ref-1','QA');cm_cancel_refund($id,'bank-ref-1','QA');
    reject(fn()=>cm_cancel_refund($id,'bank-ref-2','QA'));
    check(cm_order($id)['payment']==='refunded'&&q_val('SELECT SUM(amount) FROM cm_refund WHERE sale=?',[$id])===$total);
    check(cm_verify_payment($late['id'])==='paid'&&cm_order($id)['payment']==='refunded');
    $save(['receipt_confirm'=>1]+$fiscal+$profile);
    $mode='wrong-create-mode';$id=$sale($api);
    reject(fn()=>cm_pay_open($id,$buyer));reject(fn()=>cm_pay_open($id,$buyer));
    check($attempts===5&&$invoice($id)['state']==='opening'&&$invoice($id)['url']===null);
    foreach(['yoo','sbp','yandex'] as $method){
        $ya=$method==='yandex';
        $payment=['key'=>$ya?'yandex':'yoo','credential'=>$ya?['merchant'=>'qa-shop','key'=>'yp-token']:['shop'=>'qa-shop','secret'=>'yk-token'],
            'receipt'=>1,'receipt_confirm'=>1,'vat'=>$ya?'6':'1','delivery_vat'=>$ya?'2':'3','enabled'=>1,'confirm'=>1,'sandbox'=>1];
        if(!$ya)$payment['sbp']=1;
        $save($payment);$id=$sale($method);$request=[];$wrong=false;
        $cfg['http']=static function($verb,$url,$headers,$body)use($method,$ya,$total,&$request,&$wrong){
            if($verb==='POST'){
                $request=$body;$sum=0;
                if($ya){
                    check($url==='https://sandbox.pay.yandex.ru/api/merchant/v1/orders'&&$headers[0]==='Authorization: Api-Key yp-token');
                    check(!isset($body['merchantId'])&&$body['availablePaymentMethods']===['CARD']&&$body['fiscalContact']==='billing-check@example.invalid');
                    $items=$body['cart']['items'];
                    foreach($items as $row){
                        $sum+=cm_cents($row['discountedUnitPrice'])*$row['quantity']['count'];
                        check($row['receipt']['paymentMethodType']===1&&$row['receipt']['tax']===($row['receipt']['paymentSubjectType']===4?2:6));
                    }
                    check($sum===$total&&count($items)===count(array_unique(array_column($items,'productId'))));
                    return ['data'=>['paymentUrl'=>'https://sandbox.pay.yandex.ru/pay']];
                }
                check($url==='https://api.yookassa.ru/v3/payments'&&$headers[0]==='Authorization: Basic '.base64_encode('qa-shop:yk-token'));
                check($body['payment_method_data']['type']===($method==='sbp'?'sbp':'bank_card')&&$body['receipt']['customer']['email']==='billing-check@example.invalid');
                foreach($body['receipt']['items'] as $row){
                    $sum+=cm_cents($row['amount']['value'])*(int)$row['quantity'];
                    check($row['payment_mode']==='full_prepayment'&&$row['vat_code']===($row['payment_subject']==='service'?3:1));
                }
                check($sum===$total&&$body['capture']===true);
                return ['id'=>'qa-'.$method,'test'=>true,'status'=>'pending','recipient'=>['account_id'=>'qa-shop'],'amount'=>$request['amount'],'metadata'=>$request['metadata'],'confirmation'=>['confirmation_url'=>'https://yookassa.ru/pay']];
            }
            check($verb==='GET');$account=$wrong==='seller'?'another':'qa-shop';
            if($ya)return ['data'=>['order'=>['merchantId'=>$account,
                'orderId'=>$wrong==='session'?'wrong':$request['orderId'],'currencyCode'=>$wrong==='currency'?'USD':'RUB',
                'paymentStatus'=>$wrong==='refund'?'PARTIALLY_REFUNDED':'CAPTURED','orderAmount'=>cm_decimal($total+($wrong==='amount'?1:0)),
                'paymentMethod'=>['methodType'=>$wrong==='method'?'SPLIT':'CARD']]+$request]];
            $r=['id'=>'qa-'.$method,'status'=>'succeeded','paid'=>true,'test'=>$wrong!=='test','metadata'=>$request['metadata'],
                'receipt_registration'=>$method==='sbp'?'canceled':'succeeded',
                'amount'=>$request['amount'],'recipient'=>['account_id'=>$account],'payment_method'=>$request['payment_method_data']];
            if($wrong==='method')$r['payment_method']['type']='cash';
            if($wrong==='refund')$r['refunded_amount']=['value'=>'0.01','currency'=>'RUB'];
            if($wrong==='amount')$r['amount']['value']=cm_decimal($total-1);
            if($wrong==='currency')$r['amount']['currency']='USD';
            if($wrong==='session')$r['metadata']['nonce']='wrong';
            if($wrong==='missing')unset($r['test']);
            if($wrong==='unpaid')$r['paid']=false;
            return $r;
        };
        cm_pay_open($id,$buyer);$p=$invoice($id);
        $meta=['sale'=>(string)$id,'nonce'=>$p['nonce']];
        $event=['event'=>'payment.succeeded','object'=>['id'=>$p['external'],'metadata'=>$meta,'paid'=>true]];
        cm_payment_hint(['orderId'=>$p['external']]);
        cm_payment_hint(['event'=>'refund.succeeded']+$event);
        foreach([['id'=>'..'],['id'=>'other'],['id'=>[]],['metadata'=>['sale'=>'9999']+$meta],['metadata'=>['nonce'=>cm_id()]+$meta]] as $bad)
            cm_payment_hint(['object'=>$bad+$event['object']]+$event);
        check($invoice($id)['hint_received']===0&&$job($p['id'])['next']>time());
        $cfg['network_lock']=true;cm_payment_hint($event);unset($cfg['network_lock']);
        check($invoice($id)['hint_received']===0);
        cm_payment_hint($event);
        check(($invoice($id)['hint_received']>0)===!$ya&&($job($p['id'])['next']<=time())===!$ya);
        check(cm_order($id)['payment']==='pending'&&json_decode($job($p['id'])['payload'],true)===['id'=>$p['id']]);
        q("UPDATE cm_job SET next=? WHERE uniq=?",[time()+600,'payment:'.$p['id']]);
        cm_payment_hint($event);check($job($p['id'])['next']>time());
        $errors=['seller','amount','session','currency','method','refund'];
        if(!$ya)$errors=array_merge($errors,['test','missing','unpaid']);
        foreach($errors as $wrong){
            reject(fn()=>cm_verify_payment($p['id']));check($invoice($id)['state']==='pending'&&$invoice($id)['receipt_registration']===null);
        }
        check(cm_order($id)['payment']==='pending');$wrong=false;check(cm_verify_payment($p['id'])==='paid');
        check($invoice($id)['receipt_registration']===($ya?null:($method==='sbp'?'canceled':'succeeded')));
    }
    $cfg['payments']['ozon']=['enabled'=>true,'url'=>'https://adapter.example.invalid/pay','token'=>'fixture','hosts'=>[$host]];
    check(!cm_billing_ready('ozon',['refund_api'=>true]+$cfg['payments']['ozon']));
    $id=$sale('ozon');$result='pending';$sent=[];
    $cfg['http']=static function($verb,$url,$headers,$body)use(&$sent,&$result,$host){
        check($verb==='POST'&&$url==='https://adapter.example.invalid/pay'&&$headers===['Authorization: Bearer fixture']);
        if($body['action']==='payment.create'){
            $sent=$body['data'];return ['ok'=>true,'result'=>['id'=>'contract-adapter','url'=>'https://'.$host.'/pay']];
        }
        check($body===['action'=>'payment.get','data'=>['id'=>'contract-adapter']]);
        return ['ok'=>true,'result'=>['id'=>'contract-adapter','status'=>$result]+$sent];
    };
    check(cm_pay_open($id,$buyer)==='https://'.$host.'/pay');$p=$invoice($id);
    foreach(['unknown','refunded','processing',null] as $result){
        reject(fn()=>cm_verify_payment($p['id']));check($invoice($id)['state']==='pending');
    }
    $result='pending';check(cm_verify_payment($p['id'])==='pending');
    $result='cancelled';check(cm_verify_payment($p['id'])==='cancelled'&&cm_order($id)['payment']==='pending');
    $waive=0;
    $cfg['http']=static function()use(&$waive){$waive++;throw new CmServiceWait(300,429);};
    reject(fn()=>cm_pay_open($id,$buyer));
    $p=$invoice($id);$deadline=cm_billing_retry_at($p['id']);
    check($p['state']==='opening'&&$deadline>=time()+295);
    reject(fn()=>cm_pay_open($id,$buyer));reject(fn()=>cm_verify_payment($p['id']));
    foreach([null,0,'',[],['fake'],(string)$p['id'].'x'] as $bad)check(cm_buyer_payment_check($buyer,$bad)[0]==='/account/orders');
    check(cm_buyer_payment_check($buyer+1,$p['id'])[0]==='/account/orders');
    [$path,$message]=cm_buyer_payment_check($buyer,$p['id']);
    check($path==='/account/orders?id='.$id&&str_contains($message,'Не платите повторно')&&!str_contains($message,'429'));
    check($waive===1&&cm_billing_retry_at($p['id'])===$deadline);
    $id=$sale('yoo');reject(fn()=>cm_pay_open($id,$buyer));
    $p=$invoice($id);$deadline=cm_billing_retry_at($p['id']);
    $hint=['event'=>'payment.succeeded','object'=>['id'=>'candidate-after-limit','metadata'=>['nonce'=>$p['nonce'],'sale'=>(string)$id]]];
    cm_payment_hint($hint);
    $queued=$job($p['id']);
    check($queued['state']==='retry'&&$queued['next']===$deadline&&json_decode($queued['payload'],true)['candidate']==='candidate-after-limit');
    check($invoice($id)['external']===null&&cm_order($id)['payment']==='pending'&&$waive===2);
    q("UPDATE cm_job SET next=? WHERE uniq=?",[time()-1,'payment:'.$p['id']]);
    $cfg['http']=static function($method,$url){
        check($method==='GET'&&$url==='https://api.yookassa.ru/v3/payments/candidate-after-limit');
        throw new CmServiceWait(360,503);
    };
    reject(fn()=>cm_verify_payment($p['id'],null,'candidate-after-limit'));
    check(cm_billing_retry_at($p['id'])>=time()+355&&cm_order($id)['payment']==='pending');
    q("UPDATE cm_job SET state='review' WHERE uniq=?",['payment:'.$p['id']]);
    reject(fn()=>cm_retry_job($queued['id'],'QA'));check(cm_billing_retry_at($p['id'])>=time()+355);
}finally{
    db()->rollBack();
    $GLOBALS['CFG']['commerce']=$saved;$GLOBALS['CFG']['dev']=$dev;$GLOBALS['avtom_admin_user']=$staff;unset($GLOBALS['cm_conn_cache']);
}
