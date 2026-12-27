<?php
if (!defined('AVTOM')) exit;
require_once __DIR__.'/fulfill_pick.php';
require_once __DIR__.'/dispatch.php';

function cm_phone($phone):string {
    $v=preg_replace('/[\s()\-]/u','',cm_text($phone,40,true));
    if(preg_match('/^[78]\d{10}$/D',$v))$v='+7'.substr($v,1);
    cm_require(preg_match('/^\+[1-9]\d{9,14}$/D',$v),'Укажите телефон с кодом страны, например +7 900 000-00-00.');
    return $v;
}
function cm_recipient($name):string {
    $name=cm_text($name,80,true);
    cm_require(preg_match('/\p{L}/u',$name)&&!preg_match('/[\r\n]/',$name),'Введите имя получателя.');
    return $name;
}
function cm_address($address):string {
    $address=cm_text($address,400,true);
    cm_require(mb_strlen($address)>=5&&preg_match('/\p{L}/u',$address),'Укажите город, улицу, дом и квартиру для доставки.');
    return $address;
}
function cm_delivery_name(array $o):string {
    return $o['delivery_label']?:($o['delivery']==='market'?'Доставка площадки':(cm_delivery()[$o['delivery']]['label']??$o['delivery']));
}
function cm_method_name(string $method):string {
    return ['offline'=>'Оплата при получении','yoo'=>'Карта','sbp'=>'СБП','yandex'=>'Яндекс Пэй','ozon-checkout'=>'Ozon Pay Checkout','ozon'=>'Ozon Pay','market'=>'Оплата на площадке'][$method]??$method;
}

// Compute the difference of two cumulative allocations in integer kopecks.
// Allocate the discount first, then split the remainder into money and points.
// Independent of the order in which different lines arrive at the warehouse.
function cm_return_value(array $claim):array {
    $sale=$claim['sale'];$line=$claim['line'];$o=cm_order($sale);
    cm_require($o['market']==='site'&&$o['state']==='done'&&$o['payment']==='paid','Проверьте оплату и выдачу заказа.');
    $l=q_one('SELECT * FROM cm_line WHERE sale=? AND id=?',[$sale,$line]);
    $units=q_val('SELECT SUM(qty) FROM cm_line WHERE sale=?',[$sale]);
    $received=q_one('SELECT COALESCE(SUM(qty),0) units,COALESCE(SUM(CASE WHEN line=? THEN qty ELSE 0 END),0) same
        FROM cm_return WHERE sale=? AND restock IS NOT NULL',[$line,$sale]);
    cm_require($l&&$claim['qty']>0&&$received['same']+$claim['qty']<=$l['qty'],'Проверьте количество в заявке.');
    $start=q_val('SELECT COALESCE(SUM(price*qty),0) FROM cm_line WHERE sale=? AND id<?',[$sale,$line])+$l['price']*$received['same'];
    $end=$start+$l['price']*$claim['qty'];
    $base=$o['subtotal']-$o['discount'];
    cm_require($o['subtotal']>0&&$base>=$o['bonus']&&$end<=$o['subtotal']&&$base-$o['bonus']+$o['freight']===$o['total'],'Проверьте расчёт заказа.');
    $a=intdiv($start*$base,$o['subtotal']);
    $b=intdiv($end*$base,$o['subtotal']);
    $bonus=$base?intdiv($b*$o['bonus'],$base)-intdiv($a*$o['bonus'],$base):0;
    $freight=$units===$received['units']+$claim['qty']?$o['freight']:0;
    $amount=$b-$a-$bonus+$freight;
    return compact('amount','bonus','freight');
}
function cm_inspect_return(int $id,int $restock,string $decision,string $actor):void {
    cm_tx(function()use($id,$restock,$decision,$actor){
        $r=q_one('SELECT * FROM cm_return WHERE id=?',[$id]);
        cm_require($r&&$r['state']==='received'&&$r['restock']===null,'Товар ещё не получен или осмотр уже записан.');
        $restock=cm_int($restock,0,$r['qty']);
        $decision=cm_text($decision,600,$restock===$r['qty']);
        $sale=$r['sale'];$o=cm_order($sale);
        ['amount'=>$amount,'bonus'=>$bonus]=cm_return_value($r);
        if($restock)cm_package_restore(q_one('SELECT * FROM cm_line WHERE id=?',[$r['line']]),
            $restock,"Возврат №$id по заказу №$sale",$actor);
        $unit_offset=q_val('SELECT COALESCE(SUM(qty),0) FROM cm_return WHERE line=? AND restock IS NOT NULL',[$r['line']]);
        q_upd('cm_return',compact('restock','amount','bonus','decision','unit_offset')+['inspected'=>time(),'inspector'=>$actor,'updated'=>time()],$id);
        if($amount)cm_entry($o['customer'],$sale,"К возврату по заявке №$id",$amount,0,"due:$id");
        if($bonus)cm_entry($o['customer'],$sale,"Бонусы по возврату №$id",0,$bonus,"restore:$id");
        cm_log("Осмотр, в продажу $restock из ".$r['qty'],"Возврат №$id",$actor);
        cm_notify($sale,"Товар по заявке №$id проверен. К возврату ".cm_rub($amount).", восстановлено бонусов на ".cm_rub($bonus));
    });
}
function cm_refund_ref($ref):string {
    $value=cm_text($ref,100,true);
    cm_require(preg_match('/[\p{L}\d]/u',$value)&&!preg_match('/[\r\n]/',$value),'Укажите номер чека или операции возврата.');
    return $value;
}
function cm_record_refund(int $sale,?int $claim,int $amount,int $bonus,string $ref,string $actor):void {
    cm_require(!cm_payback_busy($sale),'Сначала дождитесь результата возврата через платёжный сервис.');
    $ref_key=mb_strtoupper($ref);
    cm_require(!q_val('SELECT id FROM cm_refund WHERE ref_key=?',[$ref_key]),'Этот номер операции уже указан в другом возврате.');
    $o=cm_order($sale);
    $paid=q_val('SELECT COALESCE(SUM(amount),0) FROM cm_refund WHERE sale=?',[$sale]);
    cm_require($o['customer']&&$amount>=0&&$paid+$amount<=$o['total'],'Сумма возвратов превышает оплату.');
    q_ins('cm_refund',compact('sale','claim','amount','bonus','ref','ref_key','actor')+['created'=>time()]);
    if($amount)cm_entry($o['customer'],$sale,$claim?"Выплата по заявке №$claim":'Возврат при отмене',-$amount,0,$claim?"payout:$claim":"refund:$sale");
    $full=$claim===null||q_val('SELECT SUM(qty) FROM cm_line WHERE sale=?',[$sale])===
        q_val('SELECT SUM(r.qty) FROM cm_refund f JOIN cm_return r ON r.id=f.claim WHERE f.sale=?',[$sale]);
    if($full){
        cm_require($paid+$amount===$o['total'],'Итог выплат не совпадает с оплатой.');
        q_upd('cm_order',['payment'=>'refunded','updated'=>time()],$sale);
    }
    cm_log('Запись о возврате '.cm_rub($amount),"Заказ №$sale · $ref",$actor);
    cm_notify($sale,$amount?'Магазин зарегистрировал выплату '.cm_rub($amount).' · '.$ref:'Возврат оформлен без денежной выплаты · '.$ref);
}
function cm_settle_return(int $id,int $amount,string $ref,string $actor):void {
    cm_tx(function()use($id,$amount,$ref,$actor){
        $ref=cm_refund_ref($ref);
        $old=q_one('SELECT * FROM cm_refund WHERE claim=?',[$id]);
        if($old&&$old['ref_key']===mb_strtoupper($ref)&&$old['amount']===$amount)return;
        $r=q_one('SELECT * FROM cm_return WHERE id=?',[$id]);
        cm_require($r&&$r['state']==='received'&&$r['restock']!==null&&$r['amount']===$amount,'Проверьте осмотр, сумму выплаты и статус заявки.');
        $o=cm_order($r['sale']);
        cm_require($o['state']==='done'&&$o['payment']==='paid','Проверьте оплату заказа.');
        cm_record_refund($r['sale'],$id,$amount,$r['bonus'],$ref,$actor);
        cm_return_update($id,'closed',$actor);
    });
}
function cm_cancel_refund(int $id,string $ref,string $actor):void {
    cm_tx(function()use($id,$ref,$actor){
        $ref=cm_refund_ref($ref);
        if(q_val('SELECT id FROM cm_refund WHERE sale=? AND claim IS NULL AND ref_key=?',[$id,mb_strtoupper($ref)]))return;
        $o=cm_order($id);
        cm_require($o['state']==='cancelled'&&$o['payment']==='refund_due','Проверьте отмену заказа и статус возврата.');
        cm_record_refund($id,null,$o['total'],0,$ref,$actor);
    });
}
function cm_fulfill_action(array $v,string $actor):array {
    if(str_starts_with($v['task']??'','fulfill_pick_'))return cm_pick_action($v,$actor);
    $id=cm_int($v['id']??0,1,2147483647);
    switch($v['task']){
        case 'fulfill_inspect':
            cm_require(in_array($v['checked']??null,[1,'1'],true),'Подтвердите, что осмотрели возвращённый товар.');
            cm_inspect_return($id,cm_int($v['restock']??'',0,99),$v['decision']??'',$actor);
            return ['text'=>'Осмотр записан. Годные детали учтены в остатках. Проверьте расчёт возврата.'];
        case 'fulfill_settle':
            cm_require(is_owner()&&in_array($v['checked']??null,[1,'1'],true),'Владелец должен сверить выплату с документом.');
            cm_settle_return($id,cm_cents($v['amount']??'',2000000000),$v['ref']??'',$actor);
            return ['text'=>'Расчёт по заявке записан.'];
        case 'fulfill_note':
        case 'fulfill_customer':
            $sale=null;$customer=null;
            if($v['task']==='fulfill_customer'){
                cm_require(is_owner()&&q_val('SELECT id FROM cm_customer WHERE id=?',[$id]),'Клиент не найден или доступ ограничен.');
                $customer=$id;
            }else{
                $sale=$id;$customer=cm_order($sale)['customer'];
            }
            $body=cm_text($v['body']??'',1200);
            q_ins('cm_comment',compact('sale','customer','body','actor')+['created'=>time()]);
            cm_log('Внутренняя заметка',$sale?"Заказ №$sale":"Клиент №$customer",$actor);
            return ['text'=>'Заметка добавлена. Её видят только сотрудники.'];
        default:throw new DomainException('Проверьте выбранное действие.');
    }
}
