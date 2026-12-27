<?php
if(!defined('AVTOM'))exit;

// This reader never creates a receipt, changes an invoice or certifies a fiscal document.
const CM_YOO_RECEIPT_CHECK='Проверьте исходный счёт, магазин и условия передачи чеков в ЮKassa.';
const CM_YOO_RECEIPT_CONFLICT='ЮKassa не подтвердила связь документов с платежом. Сверьте документы в кабинете.';
function cm_yoo_receipts_context(int $sale):array {
    cm_require(is_owner(),'Запросить чеки может владелец.');
    $plan=cm_receipt_plan($sale);
    cm_require($plan['paid']&&!$plan['notes']&&$plan['tax']&&in_array($plan['method'],['yoo','sbp'],true)
        &&cm_ready_payment($plan['method'])&&!cm_payback_busy($sale),CM_YOO_RECEIPT_CHECK);
    $p=q_one("SELECT id,sale,gateway,amount,external,account_ref,nonce,refund_profile FROM cm_payment WHERE sale=? AND state='paid'",[$sale]);
    cm_require($p&&$p['gateway']===$plan['method']&&$p['amount']===$plan['doc']['amount']&&$p['account_ref']
        &&preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/D',$p['external']??''),CM_YOO_RECEIPT_CHECK);
    $g=cm_billing_config($p);
    cm_require(!empty($g['receipt'])&&!empty($g['receipt_confirm']),CM_YOO_RECEIPT_CHECK);
    // Use the historical VAT codes and discounted unit prices, not today's settings.
    $profile=json_decode($p['refund_profile'],true);
    $expected=[];
    foreach($plan['rows'] as $row){
        $vat=(int)$profile[$row['service']?'delivery_vat':'vat'];
        $expected[]=[$row['name'],$row['qty'],$row['price'],$vat,$row['service']?'service':'commodity','full_prepayment','piece'];
    }
    sort($expected);
    $prior=q_val('SELECT COALESCE(SUM(amount),0) FROM cm_refund WHERE sale=?',[$sale]);
    cm_require($prior<=$p['amount'],CM_YOO_RECEIPT_CHECK);
    $revision=hash('sha256',cm_json([$plan['revision'],$p,$prior,cm_conn_read()['revision']]));
    return compact('sale','p','g','expected','prior','revision');
}
function cm_yoo_receipts_token(array $ctx):string {
    $now=time();$key=$ctx['revision'];
    $active=array_filter($_SESSION['cm_yoo_tokens']??[],static fn($entry)=>$entry['expires']>=$now);
    $active[$key]??=['token'=>cm_id(),'expires'=>$now+600];
    $_SESSION['cm_yoo_tokens']=array_slice($active,-20,null,true);
    return $active[$key]['token'];
}
function cm_yoo_receipts_cents($amount):int {
    $v=$amount['value']??null;
    cm_require(($amount['currency']??null)==='RUB'&&is_string($v)&&preg_match('/^\d{1,9}(?:\.\d\d?)?$/D',$v),
        'Сверьте валюту и суммы чека в ЮKassa.');
    return cm_cents($v,2000000000);
}
function cm_yoo_receipt_summary(array $r,array $ctx):array {
    $status=$r['status']??null;
    cm_require(in_array($status,['pending','succeeded','canceled'],true)&&!isset($r['refund_id']),CM_YOO_RECEIPT_CONFLICT);
    $items=$r['items']??null;$settlements=$r['settlements']??null;
    cm_require(is_array($items)&&array_is_list($items)&&$items&&count($items)<=100&&is_array($settlements)
        &&array_is_list($settlements)&&$settlements&&count($settlements)<=100,'Проверьте состав и суммы чека в кабинете ЮKassa.');
    $sum=0;$cashless=true;
    foreach($settlements as $part){
        $sum+=cm_yoo_receipts_cents($part['amount']??null);
        if(($part['type']??null)!=='cashless')$cashless=false;
    }
    $observed=[];$lineSum=0;
    foreach($items as $row){
        $qty=$row['quantity']??null;
        cm_require(is_string($qty)&&preg_match('/^[1-9][0-9]{0,5}(?:\.0{1,9})?$/D',$qty)
            &&is_string($row['description']??null)&&is_int($row['vat_code']??null),
            'Для этого чека проверьте наименования, ставки НДС и количество в кабинете ЮKassa.');
        $unit=cm_yoo_receipts_cents($row['amount']??null);
        $lineSum+=$unit*(int)$qty;
        $observed[]=[$row['description'],(int)$qty,$unit,$row['vat_code'],$row['payment_subject']??null,
            $row['payment_mode']??null,$row['measure']??null];
    }
    sort($observed);
    $same=$cashless&&$sum===$lineSum&&$sum===$ctx['p']['amount']&&$ctx['expected']===$observed;
    $storage=$r['fiscal_storage_number']??null;$document=$r['fiscal_document_number']??null;
    if($status!=='succeeded'||!is_string($storage)||!preg_match('/^\d{16}$/D',$storage)
        ||!(is_string($document)||is_int($document))||!preg_match('/^[1-9]\d{0,9}$/D',(string)$document)){
        $storage=$document=null;
    }
    return ['id'=>$r['id']]+compact('status','sum','same','storage','document');
}
function cm_yoo_receipts_read(array $ctx):array {
    ['p'=>$p,'g'=>$g]=$ctx;
    $headers=cm_payback_yoo_headers($g);
    $id=rawurlencode($p['external']);
    $payment=cm_http('GET','https://api.yookassa.ru/v3/payments/'.$id,$headers);
    cm_require(($payment['id']??null)===$p['external']&&($payment['status']??null)==='succeeded'
        &&($payment['payment_method']['type']??null)===($p['gateway']==='sbp'?'sbp':'bank_card'),CM_YOO_RECEIPT_CONFLICT);
    cm_yoo_check($p,$g,$payment,$ctx['prior']);
    $list=[];$cursor=null;$seen=[];$cursors=[];$other=0;
    for($page=0;$page<5;$page++){
        $url='https://api.yookassa.ru/v3/receipts?payment_id='.$id.'&limit=20';
        if($cursor!==null)$url.='&cursor='.rawurlencode($cursor);
        $r=cm_http('GET',$url,$headers);
        $rows=$r['items']??null;
        cm_require(($r['type']??null)==='list'&&is_array($rows)&&array_is_list($rows)&&count($rows)<=20,
            'Ответ ЮKassa неполный. Сверьте чеки в кабинете.');
        foreach($rows as $row){
            $ref=$row['id']??null;
            cm_require(is_string($ref)&&preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/D',$ref)&&!isset($seen[$ref])
                &&($row['payment_id']??null)===$p['external']&&(!isset($row['on_behalf_of'])||$row['on_behalf_of']===(string)$g['shop'])
                &&in_array($row['type']??null,['payment','refund'],true),CM_YOO_RECEIPT_CONFLICT);
            $seen[$ref]=true;
            // Return documents have their own fiscal and settlement workflow.
            if($row['type']==='refund'){$other++;continue;}
            $list[]=cm_yoo_receipt_summary($row,$ctx);
        }
        $cursor=$r['next_cursor']??null;
        if($cursor===null||$cursor==='')return compact('list','other')+['registration'=>cm_receipt_observed($payment)];
        cm_require(is_string($cursor)&&strlen($cursor)<=2048&&!isset($cursors[$cursor]),'ЮKassa вернула неполный список. Повторите проверку позже.');
        $cursors[$cursor]=true;
    }
    throw new DomainException('В этом платеже много чеков. Откройте полный список в кабинете ЮKassa.');
}
function cm_yoo_receipts_action(array $v,string $actor):array {
    cm_require(is_owner()&&cm_conn_tick($v,'confirm'),'Владелец должен подтвердить запрос чеков по выбранной оплате.');
    $sale=cm_int($v['sale']??0,1,2147483647);
    $ctx=cm_yoo_receipts_context($sale);
    $revision=$ctx['revision'];
    $proof=$_SESSION['cm_yoo_tokens'][$revision]??null;
    cm_require($proof&&$proof['expires']>=time()&&$proof['token']===($v['token']??null)
        &&$ctx['p']['id']===cm_int($v['payment']??0,1,2147483647),'Выбранный счёт или заказ изменился. Откройте сверку заново.');
    cm_require(($_SESSION['cm_yoo_wait']??0)<=time(),'ЮKassa просит подождать. Откройте заказ позже.');
    unset($_SESSION['cm_yoo_tokens'][$revision],$_SESSION['cm_yoo_report']);
    try{$result=cm_yoo_receipts_read($ctx);}
    catch(CmServiceWait $e){
        $_SESSION['cm_yoo_wait']=time()+max(60,$e->delay);
        throw $e;
    }
    cm_conn_read(true);
    cm_require(cm_yoo_receipts_context($sale)===$ctx,'Данные счёта изменились во время сверки. Проверьте заказ заново.');
    cm_log('Запрос чеков ЮKassa',"Заказ №$sale · счёт №".$ctx['p']['id'],$actor);
    $_SESSION['cm_yoo_report']=$result+compact('revision')+['checked'=>time()];
    return ['redirect'=>cm_page('orders').'?id='.$sale.'&receipt=income#yoo-receipts',
        'text'=>'Запрос завершён. Сверьте документы с кассой. Отметка в журнале не изменилась.'];
}
