<?php
// Real local transactions in the disposable test database. No bank access.
if(PHP_SAPI!=='cli'||!defined('AVTOM')||!str_starts_with(basename(dirname(getcwd())),'avtom_test_')
    ||!cfg('dev')||!cm_cfg('test')||!function_exists('check')||function_exists('curl_init'))exit(2);
require_once APP_DIR.'/commerce/admin_actions.php';
require_once APP_DIR.'/commerce/forms.php';
require_once APP_DIR.'/commerce/admin_payback.php';
$saved=$GLOBALS['CFG']['commerce'];$staff=$GLOBALS['avtom_admin_user']??null;
try{
    $GLOBALS['avtom_admin_user']=['role'=>'owner'];
    $cfg=&$GLOBALS['CFG']['commerce'];
    $cfg=['network'=>true,'test'=>true,'payments'=>[],
        'delivery'=>['test'=>['driver'=>'yandex-express','price'=>'230.35','label'=>'Курьер','enabled'=>true]],
        'http'=>static fn()=>throw new LogicException('Unexpected refund request')];
    $buyer=cm_register('Покупатель','refund-api-check@example.invalid','fixture-password',false);
    q_upd('cm_customer',['verified'=>1],$buyer);
    cm_entry($buyer,null,'Подарок',0,50000,'refund-api-test');
    $product=q_val('SELECT id FROM products WHERE published=1 ORDER BY id DESC LIMIT 1');
    cm_stock($product,120,0,10003,'QA');
    $payment=['key'=>'yoo','credential'=>['shop'=>'fixture','secret'=>'test_fixture'],'enabled'=>1,'sandbox'=>1,'confirm'=>1,'refund_api'=>1];
    $save=static function($data){$patch=[];cm_conn_payment($data,$data['key'],[],$patch);return $patch;};
    reject(fn()=>$save($payment));check($save(['refund_confirm'=>1]+$payment)['payments']['yoo']['refund_api']);
    $scenario=0;
    foreach(['yoo','sbp','ozon-checkout','yandex'] as $method)foreach([false,true] as $partial){
        $scenario++;
        $key=$method==='sbp'?'yoo':$method;$yoo=$key==='yoo';$oz=$key==='ozon-checkout';
        $receipt=$yoo||($oz&&$partial);
        $g=['enabled'=>true,'sandbox'=>true,'sbp'=>true,'refund_api'=>true,'refund_confirm'=>true,
            'shop'=>'fixture','secret'=>'test_fixture','access'=>'bank-fixture','merchant'=>'ya-test','key'=>'ya-key',
            'hosts'=>['bank.example.invalid'],'receipt'=>$receipt,'receipt_confirm'=>$receipt,'vat'=>$oz?'VAT_5':1,'delivery_vat'=>$oz?'VAT_NONE':2];
        $cfg['payments']=[$key=>$g];
        $input=['items'=>[['id'=>$product,'qty'=>3]],'delivery'=>'test','address'=>'Москва, дом 1','method'=>$method,
            'bonus'=>'2.83','recipient'=>'Покупатель','phone'=>'+79000000001'];
        $sale=cm_checkout($buyer,$input,cm_id(),hash('sha256',cm_json(cm_quote($buyer,$input))));
        cm_discount($sale,319,'QA');
        $o=cm_order($sale);$total=$o['total'];$nonce=cm_id();$external=$key==='yandex'?$nonce:'payment-'.$scenario;
        $payment=q_ins('cm_payment',compact('sale','nonce','external')+['state'=>'paid','gateway'=>$method,'created'=>time(),'amount'=>$total,
            'account_ref'=>cm_billing_account($method,$g),'refund_profile'=>cm_payback_profile($method,$g)]);
        cm_paid($sale,$total,$external);
        $basket=cm_billing_basket($o,$g);
        $line=q_val('SELECT id FROM cm_line WHERE sale=?',[$sale]);
        if($partial)q_upd('cm_order',['state'=>'done'],$sale);
        else cm_state($sale,'cancelled','QA');
        $requests=[];$fault='';$calls=0;
        $money=static fn($n)=>['currencyCode'=>'643','value'=>(string)$n];
        $rub=static fn($n)=>['currency'=>'RUB','value'=>cm_decimal($n)];
        $cfg['http']=static function($verb,$url,$headers,$body,$pdf,$form)use(
            $method,$key,$oz,$yoo,$partial,$receipt,$nonce,$external,$total,$sale,$scenario,$basket,$money,$rub,&$requests,&$fault,&$calls){
            $calls++;check(!$pdf&&!$form);
            $paid=0;$ops=[];
            foreach($requests as $v){
                $amount=$v['amount'];$state=$v['state'];$op=$v['op'];$id=$v['id'];
                if($state==='succeeded')$paid+=$amount;
                if($fault==='wrong-amount')$amount++;
                if($yoo)$ops[]=['id'=>$id,'payment_id'=>$external,'description'=>'AVTO-M '.$op,
                    'amount'=>$rub($amount),'status'=>$state==='cancelled'?'canceled':$state];
                elseif($oz){
                    if($state!=='pending')$ops[]=['operationType'=>'REFUND','status'=>$state==='succeeded'?'REFUND_SUCCESS':'REFUND_FAILED',
                        'transactionUid'=>$id,'extId'=>$op,'amount'=>$money($amount)];
                }else $ops[]=['orderId'=>$nonce,'operationType'=>'REFUND','amount'=>cm_decimal($amount),'externalOperationId'=>$op,
                    'operationId'=>$id,'status'=>match($state){'pending'=>'PENDING','succeeded'=>'SUCCESS','cancelled'=>'FAIL'}];
            }
            $remaining=$total-$paid;$voiced=$fault==='wrong-balance'?$remaining+1:$remaining;
            if($oz&&$fault==='other-refund')$ops[]=['operationType'=>'REFUND','extId'=>'other','transactionUid'=>'other-1',
                'status'=>'REFUND_SUCCESS','amount'=>$money($total)];
            if($oz&&$fault==='unknown-status')$ops[]=['operationType'=>'REFUND','extId'=>'other','transactionUid'=>'other-2',
                'status'=>'UNKNOWN','amount'=>$money(1)];
            if($fault==='duplicate'&&$ops)$ops[]=$ops[0];
            if($yoo){
                check($headers[0]==='Authorization: Basic '.base64_encode('fixture:test_fixture'));
                $base='https://api.yookassa.ru/v3/';
                if($verb==='GET'){
                    check($body===null);
                    if($url===$base.'refunds?payment_id='.$external)return ['items'=>$ops];
                    if($url===$base.'payments/'.$external)return ['id'=>$external,'paid'=>true,'status'=>'succeeded','refundable'=>$fault!=='nonrefundable',
                        'recipient'=>['account_id'=>$fault==='wrong-account'?'other':'fixture'],'amount'=>$rub($total),'refunded_amount'=>$rub($total-$voiced),
                        'test'=>$fault!=='wrong-mode','metadata'=>['nonce'=>$nonce,'sale'=>(string)$sale],'payment_method'=>['type'=>$method==='sbp'?'sbp':'bank_card']];
                    foreach($ops as $op)if($url===$base.'refunds/'.$op['id'])return $op+['receipt_registration'=>'pending'];
                    throw new LogicException('Unexpected YooKassa path');
                }
                check($verb==='POST'&&$url===$base.'refunds'&&$body['payment_id']===$external);
                $op=substr($headers[1],strlen('Idempotence-Key: '));
                check(strlen($op)===32&&$body['description']==='AVTO-M '.$op);
                $amount=cm_cents($body['amount']['value']);$sum=0;
                check($body['amount']['currency']==='RUB'&&$body['receipt']['customer']['email']==='refund-api-check@example.invalid');
                foreach($body['receipt']['items'] as $item){
                    check($item['payment_mode']===($partial?'full_payment':'full_prepayment'));
                    $sum+=(int)$item['quantity']*cm_cents($item['amount']['value']);
                }
                check($sum===$amount);
            }elseif($oz){
                check($headers===[]&&$verb==='POST'&&$body['accessKey']==='bank-fixture');
                if($url!==CM_OZON_CHECKOUT.'refundOrder'){
                    check($body['extId']===$nonce&&$body['requestSign']===hash('sha256',$nonce.'bank-fixturetest_fixture'));
                    $item=['id'=>$external,'extId'=>$nonce,'isTestMode'=>$fault!=='wrong-mode','remainingAmount'=>$money($voiced),
                        'status'=>$remaining===0?'STATUS_REFUNDED':($paid?'STATUS_PARTITIONAL_REFUND':'STATUS_PAID')];
                    if($url===CM_OZON_CHECKOUT.'getOrderStatus')return $item+['originalAmount'=>$money($total)];
                    check($url===CM_OZON_CHECKOUT.'getOrderDetails');
                    $items=[];$n=0;
                    foreach($basket['items']??[] as $line){
                        $positions=[];
                        for($i=0;$i<$line['quantity'];$i++){
                            $id=(string)++$n;$returned=false;
                            foreach($requests as $req)if($req['state']==='succeeded'&&in_array($id,$req['positions'],true))$returned=true;
                            $positions[]=['id'=>$id,'price'=>$line['price'],'remainingAmount'=>$returned?$money(0):$line['price']];
                        }
                        $items[]=$line+['positions'=>$positions,'needMark'=>$fault==='marked'];
                    }
                    return ['item'=>$item+['items'=>$items,'mode'=>$receipt?'MODE_FULL':'MODE_SHORTENED','paymentAlgorithm'=>'PAY_ALGO_SMS',
                        'fiscalizationType'=>'FISCAL_TYPE_SINGLE'],'operations'=>count($ops)===1?$ops[0]:$ops];
                }
                $op=$body['extId'];$amount=(int)$body['amount']['value'];$positions=[];
                check($body['id']===$external&&$body['requestSign']===hash('sha256',$external.$op.'bank-fixture643'.$amount.'test_fixture'));
                check($body['amount']===$money($amount)||$body['amount']==$money($amount));
                if($receipt){
                    $sum=0;
                    foreach($body['positions'] as $row){$sum+=(int)$row['amount']['value'];$positions[]=$row['id'];}
                    check($sum===$amount&&count($positions)===count(array_unique($positions)));
                }else check(!isset($body['positions']));
            }else{
                $base='https://sandbox.pay.yandex.ru/api/merchant/';
                check($headers[0]==='Authorization: Api-Key ya-key'&&str_starts_with($headers[1],'X-Request-Id: '));
                if($verb==='GET'){
                    check($body===null&&$url===$base.'v1/orders/'.$nonce);
                    $order=['orderId'=>$nonce,'merchantId'=>$fault==='wrong-account'?'other':'ya-test','currencyCode'=>'RUB',
                        'cart'=>['total'=>['amount'=>cm_decimal($voiced)],'items'=>$basket['items']],'paymentMethod'=>['methodType'=>'CARD'],
                        'orderAmount'=>cm_decimal($remaining),'paymentStatus'=>!$remaining?'REFUNDED':($paid?'PARTIALLY_REFUNDED':'CAPTURED')];
                    return ['data'=>['order'=>$order,'operations'=>$ops]];
                }
                check($verb==='POST'&&$url===$base.'v2/orders/'.$nonce.'/refund');
                $op=$body['externalOperationId'];$amount=cm_cents($body['refundAmount']);
                if($amount===$remaining)check(!isset($body['refundCart']));
                else{
                    $items=$body['refundCart']['items'];
                    check(count($items)===1&&$items[0]['quantityCount']==='1'&&$items[0]['productId']===$basket['items'][0]['productId']);
                }
            }
            $id='refund-'.$scenario.'-'.(count($requests)+1);
            $requests[]=['op'=>$op,'id'=>$id,'amount'=>$amount,'positions'=>$positions??[],'state'=>'pending'];
            check(count($requests)===count(array_unique(array_column($requests,'op'))));
            if($fault==='timeout')throw new CmTransient('Timeout after transfer');
            if($yoo)return ['id'=>$id,'payment_id'=>$external,'description'=>'AVTO-M '.$op,'amount'=>$rub($amount),'status'=>'pending'];
            if($oz)return [];
            return ['data'=>['operation'=>['operationType'=>'REFUND','orderId'=>$nonce,'status'=>'PENDING',
                'operationId'=>$id,'externalOperationId'=>$op,'amount'=>cm_decimal($amount)]]];
        };
        $action=static fn($data)=>cm_admin_action($data,'QA owner');
        $checkJob=static fn($id)=>q_one('SELECT * FROM cm_job WHERE uniq=?',["refund_status:$id"]);
        foreach($partial?[1,2]:[0] as $qty){
            $claim=null;
            if($qty){
                $claim=cm_return($buyer,$line,$qty,'Тест возврата');
                foreach(['approved','received'] as $state)cm_return_update($claim,$state,'QA');
                cm_inspect_return($claim,$qty,'','QA');
            }
            $due=cm_payback_due($sale,$claim);$amount=$due['amount'];
            $send=['task'=>'payback_send','sale'=>$sale,'claim'=>$claim??0,'amount'=>cm_decimal($amount),
                'revision'=>$due['revision'],'checked'=>1,'fiscal'=>1];
            $previous=$calls;
            $GLOBALS['avtom_admin_user']=['role'=>'manager'];reject(fn()=>$action($send));
            $GLOBALS['avtom_admin_user']=['role'=>'owner'];
            foreach(['fiscal'=>0,'checked'=>0,'revision'=>'old','amount'=>'0.01'] as $field=>$bad)reject(fn()=>$action([$field=>$bad]+$send));
            $cfg['payments'][$key]['refund_api']=false;reject(fn()=>$action($send));$cfg['payments'][$key]=$g;
            if(!$partial){
                q_upd('cm_payment',['refund_profile'=>null],$payment);reject(fn()=>$action($send));
                q_upd('cm_payment',['refund_profile'=>cm_payback_profile($method,$g)],$payment);
            }
            check($calls===$previous);
            $bad=['wrong-balance',$oz?'wrong-mode':'wrong-account'];
            if($yoo)array_push($bad,'nonrefundable','wrong-mode');
            if($oz)array_push($bad,'other-refund','unknown-status');
            if($due['prior'])$bad[]='duplicate';
            if($oz&&$partial)$bad[]='marked';
            foreach($bad as $fault){reject(fn()=>$action($send));check(!cm_payback_busy($sale));}
            $fault='';$attempts=count($requests);
            if(!$partial){
                $action($send);$pending=cm_payback_busy($sale);
                $requests[$attempts]['state']='cancelled';
                check(cm_payback_poll($pending['id'])==='cancelled'&&!cm_payback_busy($sale));
                reject(fn()=>$action($send));
                $send['revision']=cm_payback_due($sale,$claim)['revision'];$attempts++;
            }
            if($qty===1){$fault='timeout';reject(fn()=>$action($send));}
            else $action($send);
            $a=cm_payback_busy($sale);$id=$a['id'];$job=$checkJob($id);
            check($a['state']===($fault==='timeout'?'opening':'pending')&&$requests[$attempts]['amount']===$amount);
            check($job['kind']==='refund_status'&&json_decode($job['payload'],true)===['id'=>$id]);
            reject(fn()=>$action($send));
            if($claim)reject(fn()=>cm_settle_return($claim,$amount,'outside','QA'));
            else reject(fn()=>cm_cancel_refund($sale,'outside','QA'));
            $fault='';reject(fn()=>cm_job($job));
            check($a['state']===cm_payback_busy($sale)['state']);
            cm_billing_status_wait('refund_status',$id,new CmServiceWait(300,429));
            q("UPDATE cm_job SET state='review',updated=0 WHERE id=?",[$job['id']]);cm_payback_cycle();
            check($checkJob($id)['state']==='review'&&cm_billing_wait_until('refund_status:'.$id)>=time()+295);
            reject(fn()=>cm_payback_poll($id));reject(fn()=>cm_retry_job($job['id'],'QA'));
            q("UPDATE cm_job SET next=0 WHERE id=?",[$job['id']]);cm_payback_cycle();
            check($checkJob($id)['state']==='pending');
            $requests[$attempts]['state']='succeeded';$fault='wrong-amount';
            reject(fn()=>cm_payback_poll($id));check(cm_payback_busy($sale)!==null);
            $fault='';$cfg['payments'][$key]['refund_api']=false;
            check(cm_job($job)&&!cm_payback_busy($sale)&&$checkJob($id)['state']==='done');
            check(q_val('SELECT receipt_registration FROM cm_payback WHERE id=?',[$id])===($yoo?'pending':null));
            check(cm_payback_poll($id)==='succeeded'&&count($requests)===$attempts+1);
            $cfg['payments'][$key]=$g;reject(fn()=>$action($send));
            check(q_val('SELECT SUM(amount) FROM cm_refund WHERE sale=?',[$sale])===$due['prior']+$amount);
            if($claim)check(q_val('SELECT state FROM cm_return WHERE id=?',[$claim])==='closed');
        }
        check(cm_order($sale)['payment']==='refunded'&&q_val('SELECT SUM(amount) FROM cm_refund WHERE sale=?',[$sale])===$total);
    }
}finally{
    $GLOBALS['CFG']['commerce']=$saved;$GLOBALS['avtom_admin_user']=$staff;unset($GLOBALS['cm_conn_cache']);
}
