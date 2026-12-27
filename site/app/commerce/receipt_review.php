<?php
if(!defined('AVTOM'))exit;

// Receipt review is local. It does not change money, stock, invoices or the job queue.
const CM_RECEIPT_REVIEW=['checked'=>'Сверено с чеком','missing'=>'Чека нет','mismatch'=>'Есть расхождение'];
const CM_RECEIPT_BANK=['pending'=>'обрабатывается','succeeded'=>'зарегистрирован','canceled'=>'регистрация отменена','unknown'=>'уточните в кабинете'];

function cm_receipt_observed(array $response):?string {
    if(!isset($response['receipt_registration']))return null;
    $state=$response['receipt_registration'];
    return is_string($state)&&isset(CM_RECEIPT_BANK[$state])?$state:'unknown';
}
function cm_receipt_profile(array $o,?array $payment):array {
    $method=$o['method'];
    if(in_array($method,['ozon','offline'],true))return [null,'Данные кассы проверяются отдельно.'];
    if($payment){
        // Never substitute current VAT settings for a historical invoice.
        $profile=json_decode($payment['refund_profile']??'',true);
        if(!is_bool($profile['receipt']??null))return [null,'Настройки чека не сохранились. Сверьте исходный счёт у оператора.'];
        if(!$profile['receipt'])return [null,'Счёт без передачи данных для чека. Сверьте документы внешней кассы.'];
        $source='Коды НДС из счёта №'.$payment['id'].'.';
    }elseif($o['payment']!=='pending'){
        return [null,'Исходный счёт не найден. Сверьте документы отдельно.'];
    }else{
        $g=cm_cfg('payments',[])[$method==='sbp'?'yoo':$method]??[];
        if(($g['receipt']??false)!==true||($g['receipt_confirm']??false)!==true)
            return [null,'Счёт ещё не выставлен. Передача данных для чека не подтверждена.'];
        $profile=$g;
        $source='Коды НДС из текущих настроек. До выставления счёта они могут измениться.';
    }
    $codes=cm_billing_vats($method);
    if(!isset($codes[$profile['vat']??''],$codes[$profile['delivery_vat']??'']))
        return [null,'Сверьте коды НДС у оператора.'];
    return [['goods'=>$codes[$profile['vat']],'service'=>$codes[$profile['delivery_vat']]],$source];
}
function cm_receipt_plan(int $sale,string $target='income'):array {
    cm_require(is_owner(),'Сверка чеков доступна владельцу.');
    $o=cm_order($sale);
    cm_require($o['market']==='site','Сверьте документы в кабинете площадки.');
    $online=$o['method']!=='offline';
    $invoices=q_all("SELECT id,state,gateway,amount,refund_profile,receipt_registration FROM cm_payment
        WHERE sale=? AND state IN ('paid','pending','opening') ORDER BY id DESC LIMIT 2",[$sale]);
    $p=$invoices[0]??null;
    [$tax,$source]=cm_receipt_profile($o,$p);
    $paid=in_array($o['payment'],['paid','refund_due','refunded'],true)&&$o['total']>0;
    $income=$online?'Оплата заказа':'Оплата при получении';
    if($online&&$tax&&$o['method']!=='ozon-checkout')$income='Полная предоплата';
    $docs=['income'=>['title'=>$income,'stage'=>'income','refund'=>null,'amount'=>$o['total'],'bank'=>$p['receipt_registration']??null]];
    if($online&&$paid&&$o['state']==='done')
        $docs['final']=['title'=>'Окончательный расчёт, если требуется','stage'=>'final','refund'=>null,'amount'=>$o['total'],'bank'=>null];
    foreach(q_all("SELECT r.id,r.amount,r.claim,b.receipt_registration FROM cm_refund r
        LEFT JOIN cm_payback b ON b.sale=r.sale AND b.claim IS r.claim AND b.state='succeeded'
        WHERE r.sale=? AND r.amount>0 ORDER BY r.id",[$sale]) as $r){
        $docs['refund-'.$r['id']]=['title'=>$r['claim']?'Возврат по заявке №'.$r['claim']:'Возврат при отмене',
            'stage'=>'refund','refund'=>$r['id'],'claim'=>$r['claim'],'amount'=>$r['amount'],'bank'=>$r['receipt_registration']];
    }
    cm_require(isset($docs[$target]),'Откройте актуальный документ в заказе.');
    $history=[];
    foreach(q_all('SELECT * FROM cm_receipt_review WHERE sale=? ORDER BY id DESC',[$sale]) as $review){
        $key=$review['refund']?'refund-'.$review['refund']:$review['stage'];
        $docs[$key]['last']??=$review;
        if($target===$key)$history[]=$review;
    }
    $doc=$docs[$target];$rows=[];$notes=[];
    if($o['total']===0)$notes[]='Нет денежной оплаты. Порядок расчёта бонусами уточните у специалиста по кассе.';
    if(count($invoices)>1||($p&&($p['gateway']!==$o['method']||$p['amount']!==$o['total']||($paid&&$p['state']!=='paid'))))
        $notes[]='Счёт и заказ расходятся. Сначала проверьте платёж.';
    try{
        $lines=q_all('SELECT * FROM cm_line WHERE sale=? ORDER BY id',[$sale]);
        $rows=cm_billing_rows($o,$lines);
        if(!empty($doc['claim'])){
            $claim=q_one("SELECT * FROM cm_return WHERE id=? AND sale=? AND state='closed'",[$doc['claim'],$sale]);
            cm_require(isset($claim['unit_offset']),'Для старого возврата нельзя восстановить состав. Сверьте исходный документ отдельно.');
            $rows=array_values(cm_payback_rows(['o'=>$o,'r'=>$claim,'amount'=>$doc['amount']]));
        }
        $sum=0;
        foreach($rows as $idx=>$line){
            $sum+=$line['price']*$line['qty'];
            $rows[$idx]['name']=cm_billing_name($line['name']);
            cm_require($rows[$idx]['name']!=='','В заказе нет названия одной из позиций.');
        }
        cm_require($sum===$doc['amount']&&$rows,'Сумма позиций отличается от документа. Сверьте расчёт.');
    }catch(DomainException $e){$rows=[];$notes[]=$e->getMessage();}
    if($tax&&in_array($o['method'],['yoo','sbp'],true)&&count($rows)>80)$notes[]='После распределения скидок в чеке ЮKassa больше 80 строк.';
    if($o['total']&&in_array(0,array_column($rows,'price'),true))$notes[]='Есть позиция с нулевой ценой. Сверьте скидки и бонусы с кассой.';
    $revision=hash('sha256',cm_json([$sale,$o['method'],$o['state'],$o['payment'],$p,$doc,$rows,$tax,$notes]));
    return compact('sale','docs','doc','history','source','tax','rows','notes','paid','revision')+['method'=>$o['method']];
}
function cm_receipt_action(array $v,string $actor):array {
    cm_require(is_owner(),'Сверка чеков доступна владельцу.');
    $sale=cm_int($v['sale']??0,1,2147483647);
    $target=cm_text($v['target']??'',32);
    $state=cm_text($v['review']??'',20,true);
    cm_require(isset(CM_RECEIPT_REVIEW[$state])&&cm_conn_tick($v,'checked'),'Выберите результат и подтвердите сверку.');
    $storage=cm_text($v['storage']??'',16,true);
    $document=cm_text($v['document']??'',10,true);
    if($storage==='')$storage=null;
    if($document==='')$document=null;
    $amount=cm_text($v['reported']??'',16,true);
    $reported=$amount===''?null:cm_cents($amount,2000000000);
    if($storage!==null||$document!==null||$state==='checked')
        cm_require(preg_match('/^[0-9]{16}$/D',$storage??'')&&$storage!==str_repeat('0',16)&&preg_match('/^[1-9][0-9]{0,9}$/D',$document??''),
            'Укажите 16 цифр номера ФН и номер ФД из чека.');
    if($state==='missing')cm_require($storage===null&&$reported===null,'Для отсутствующего чека оставьте номера и сумму пустыми.');
    return cm_tx(function()use($sale,$target,$state,$reported,$storage,$document,$actor,$v){
        $plan=cm_receipt_plan($sale,$target);
        $revision=$plan['revision'];$doc=$plan['doc'];$expected=$doc['amount'];$stage=$doc['stage'];$refund=$doc['refund'];
        cm_require($plan['paid']&&is_string($v['revision']??null)&&hash_equals($revision,$v['revision']),
            'Данные заказа или сверки изменились. Обновите страницу.');
        if($state==='checked'){
            cm_require(!$plan['notes']&&$reported===$expected,'Сверьте сумму и позиции. Если чек отличается, отметьте расхождение.');
            cm_require(!q_val("SELECT 1 FROM cm_receipt_review x WHERE x.storage=? AND x.document=? AND x.state='checked'
                AND NOT (x.sale=? AND x.stage=? AND x.refund IS ?)
                AND NOT EXISTS (SELECT 1 FROM cm_receipt_review y WHERE y.sale=x.sale AND y.stage=x.stage AND y.refund IS x.refund AND y.id>x.id)",
                [$storage,$document,$sale,$stage,$refund]),'Этот чек уже отмечен в другом документе. Сверьте ФН и ФД.');
        }
        if($last=$doc['last']??null)cm_require($last['state']!==$state||$last['reported']!==$reported||
            $last['storage']!==$storage||$last['document']!==$document,'Такой результат уже записан.');
        q_ins('cm_receipt_review',compact('sale','refund','stage','state','expected','reported','storage','document','actor','revision')+['created'=>time()]);
        cm_log('Сверка чека','Заказ №'.$sale.' · '.$doc['title'].' · '.CM_RECEIPT_REVIEW[$state],$actor);
        return ['text'=>'Результат сверки сохранён.','redirect'=>cm_page('orders').'?id='.$sale.'&receipt='.$target.'#receipts'];
    });
}
function cm_receipt_panel(int $sale):void {
    if(!is_owner())return;
    $target=is_string($_GET['receipt']??null)?$_GET['receipt']:'income';
    try{$plan=cm_receipt_plan($sale,$target);}
    catch(DomainException $e){cm_empty($e->getMessage());return;}
    require __DIR__.'/admin_receipt.php';
}
