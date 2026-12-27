<?php
if (!defined('AVTOM')) exit;

function cm_hidden(string $name,$v):string {
    return '<input type="hidden" name="'.h($name).'" value="'.h($v).'">';
}
function cm_form(string $act,array $hidden=[],string $cls='cm-grid',string $action=''):string {
    $s='<form method="post" class="'.h($cls).'"'.($action?' action="'.h($action).'"':'').'>'.csrf_field().cm_hidden('task',$act);
    foreach($hidden as $k=>$v)$s.=cm_hidden($k,$v);
    return $s;
}
function cm_field(string $name,string $label,$v='',string $type='text',bool $required=true,string $attrs=''):string {
    $x='<label class="cm-field"><span>'.h($label).'</span>';
    $params=' name="'.h($name).'"'.($required?' required':'').' '.$attrs;
    if($type==='textarea')return $x.'<textarea rows="3"'.$params.'>'.h($v).'</textarea></label>';
    if($type==='money')$params.=' inputmode="decimal"';
    return $x.'<input type="'.h($type==='money'?'text':$type).'"'.$params.' value="'.h($v).'"></label>';
}
function cm_select(string $name,string $label,array $values,$chosen=null,string $attrs=''):string {
    $s='<label class="cm-field"><span>'.h($label).'</span><select name="'.h($name).'" '.$attrs.'>';
    foreach($values as $k=>$v)$s.='<option value="'.h($k).'"'.((string)$k===(string)$chosen?' selected':'').'>'.h($v).'</option>';
    return $s.'</select></label>';
}
function cm_check(string $name,string $label,bool $on=false,bool $req=false):string {
    return '<label class="cm-check"><input type="checkbox" value="1" name="'.h($name).'"'.($on?' checked':'').($req?' required':'').'>'.h($label).'</label>';
}
function cm_button(string $label,bool $primary=true,string $attrs=''):string {
    return '<button type="submit" class="cm-button'.($primary?' cm-primary':'').'" '.$attrs.'>'.h($label).'</button>';
}
function cm_end(string $label,bool $primary=true,string $attrs=''):string {return cm_button($label,$primary,$attrs).'</form>';}
function cm_nav(array $tabs,string $current,string $base):void {
    echo '<nav class="cm-nav" aria-label="Разделы">';
    foreach($tabs as $k=>$v)echo '<a href="'.h($base.$k).'"'.($current===$k?' aria-current="page"':'').'>'.h($v).'</a>';
    echo '</nav>';
}
function cm_time(int $t):string {return date('d.m.Y, H:i',$t);}
function cm_empty(string $text):void {echo '<p class="cm-quiet">'.h($text).'</p>';}
function cm_customer_order(array $o):void {
    $id=$o['id'];
    echo '<article class="cm-sheet"><div class="cm-row"><h2>Заказ №'.$id.'</h2><span>'.cm_time($o['created']).'</span><b>'.CM_STATE[$o['state']].'</b></div>';
    if($o['recipient'])echo '<p>'.h($o['recipient'].' · '.$o['phone']).'</p>';
    echo '<p>'.h(cm_destination($o)).'</p>';
    foreach(q_all("SELECT l.*,qty-COALESCE((SELECT SUM(qty) FROM cm_return r WHERE r.line=l.id AND r.state<>'rejected'),0) available FROM cm_line l WHERE sale=?",[$id]) as $l){
        echo '<div class="cm-row"><div>'.h($l['title']).'<small>'.h($l['sku']).'</small></div><span>'.$l['qty'].' шт.</span><b>'.cm_rub($l['qty']*$l['price']).'</b></div>';
        if($o['state']==='done'&&$o['payment']==='paid'&&$l['available']>0){
            echo '<details><summary>Оформить возврат</summary>'.cm_form('return',['line'=>$l['id'],'token'=>cm_id()],'cm-stack')
                .cm_field('qty','Количество, до '.$l['available'].' шт.',1,'number',true,'min="1" max="'.$l['available'].'"')
                .cm_field('reason','Причина возврата','','textarea',true,'maxlength="1200"').cm_end('Отправить заявку').'</details>';
        }
    }
    echo '<div class="cm-row"><strong>Итого '.cm_rub($o['total']).'</strong><span>'.h(cm_buyer_payment_caption($o)).'</span>';
    if($o['total']&&($o['method']!=='offline'||$o['payment']!=='pending'))echo '<span>'.h(cm_method_name($o['method'])).'</span>';
    echo '</div>';
    if($o['discount']||$o['bonus']||$o['freight'])cm_empty('Скидка '.cm_rub($o['discount']).' · Бонусы '.cm_rub($o['bonus']).' · Доставка '.cm_rub($o['freight']));
    cm_refund_list($id);
    if(in_array($o['payment'],['refund_due','refunded'],true)||q_val('SELECT 1 FROM cm_return WHERE sale=?',[$id]))
        echo '<a href="/account/returns?sale='.$id.'">Возвраты по заказу</a>';
    if($o['payment']==='void'&&q_val("SELECT 1 FROM cm_payment WHERE sale=? AND state IN ('opening','pending')",[$id])){
        cm_empty('Если деньги уже списаны, сообщите магазину номер заказа. Не оплачивайте отменённый заказ.');
        echo '<a href="/contacts">Связаться с магазином</a>';
    }
    cm_timeline($id);
    if($o['market']==='site'&&$o['delivery']!=='pickup')cm_shipping_summary($o);
    if($o['payment']==='pending'&&$o['method']!=='offline'){
        cm_buyer_invoice_actions($o);
    }
    if($o['state']==='new'&&$o['payment']==='pending'&&!q_val("SELECT id FROM cm_payment WHERE sale=? AND state IN ('pending','opening')",[$id]))
        echo cm_form('cancel',['id'=>$id],'cm-row').cm_end('Отменить заказ',false,'data-confirm="Отменить заказ и освободить резерв?"');
    echo '<div class="cm-actions"><a href="/account/balance?sale='.$id.'">Платежи и бонусы</a>';
    if($o['market']==='site'&&in_array($o['state'],['done','cancelled'],true))
        echo '<a class="cm-button" href="/checkout?repeat='.$id.'">Повторить заказ</a>';
    echo '</div></article>';
}
function cm_buyer_payment_caption(array $o):string {
    $id=$o['id'];
    if($o['payment']==='pending'){
        if($o['method']==='offline')return 'Оплата при получении';
        if(q_val("SELECT 1 FROM cm_payment WHERE sale=? AND state IN ('opening','pending')",[$id]))return 'Оплата пока не подтверждена';
    }
    if($o['payment']==='void'){
        if(q_val("SELECT 1 FROM cm_payment WHERE sale=? AND state IN ('opening','pending')",[$id]))return 'Магазин проверяет оплату';
        return 'Оплата не требуется';
    }
    if($o['payment']==='refund_due')
        return cm_payback_busy($id)?'Проверяем возврат денег':'Магазину нужно вернуть '.cm_rub($o['total']);
    if($o['payment']==='refunded')return $o['total']?'Магазин оформил возврат':'Возврат без денежной выплаты';
    if($o['payment']==='paid'){
        if(!$o['total'])return $o['bonus']?'Оплачено бонусами':'Оплата не требуется';
        if($a=cm_payback_busy($id))return 'Проверяем возврат '.cm_rub($a['amount']);
        if(q_val('SELECT 1 FROM cm_refund WHERE sale=?',[$id]))return 'Часть товаров возвращена';
    }
    return CM_PAY[$o['payment']];
}
function cm_buyer_invoice_actions(array $o):void {
    $id=$o['id'];
    $p=q_one("SELECT * FROM cm_payment WHERE sale=? AND state IN ('opening','pending') ORDER BY id DESC LIMIT 1",[$id]);
    $support='<a href="/contacts">Связаться с магазином</a>';
    try{$g=$p?cm_billing_config($p):cm_payment_config($o['method']);}
    catch(DomainException){
        cm_empty($p?'Проверка счёта временно недоступна. Не платите повторно. Сообщите магазину номер заказа.':
            'Оплата временно недоступна. Попробуйте позже или сообщите магазину номер заказа.');
        echo $support;return;
    }
    if(!$p){echo cm_form('pay',['id'=>$id],'cm-row').cm_end('Оплатить '.cm_rub($o['total']));return;}
    if($retry=cm_billing_retry_at($p['id'])){
        cm_empty('Следующая проверка возможна после '.date('d.m.Y, H:i:s',$retry).' по Москве. Дождитесь ответа банка.');
        echo $support;return;
    }
    $link=$p['state']==='pending'&&cm_invoice_url($p['gateway'],$g,$p['url']);
    $check=$p['external']||in_array($p['gateway'],['yandex','ozon-checkout'],true);
    if(!$link)cm_empty('Магазин сверяет счёт с платёжной системой. Если деньги списаны, не платите повторно.');
    elseif($check)cm_empty('Если деньги списаны, нажмите «Проверить оплату». Не платите повторно.');
    echo '<div class="cm-actions">';
    if($check)echo cm_form('check',['id'=>$p['id']],'').cm_end('Проверить оплату',false);
    if($link)echo cm_form('pay',['id'=>$id],'').cm_end('Продолжить оплату · '.cm_rub($o['total']));
    else echo $support;
    echo '</div>';
}
function cm_destination(array $o):string {
    $label=cm_delivery_name($o);
    if($o['address']==='')return $label;
    return str_starts_with($o['address'],$label.' · ПВЗ ')?$o['address']:$label.' · '.(!empty($o['shipping_postcode'])?$o['shipping_postcode'].', ':'').$o['address'];
}
function cm_timeline(int $sale):void {
    $events=q_all('SELECT * FROM cm_history WHERE sale=? ORDER BY id DESC',[$sale]);
    if(!$events)return;
    echo '<details><summary>История заказа · '.count($events).'</summary>';
    foreach($events as $event){
        echo '<div class="cm-row"><small>'.cm_time($event['created']).'</small><b>'.CM_STATE[$event['state']].'</b><span>'.CM_PAY[$event['payment']].' · '.cm_rub($event['total']).'</span>';
        if($event['tracking'])echo '<span>Заявка №'.h($event['tracking']).'</span>';
        echo '</div>';
    }
    echo '</details>';
}
function cm_comments(int $id,bool $profile=false):void {
    $where=$profile?'customer':'sale';
    $rows=q_all("SELECT * FROM cm_comment WHERE $where=? ORDER BY id DESC LIMIT 30",[$id]);
    echo cm_form($profile?'fulfill_customer':'fulfill_note',compact('id'),'cm-stack').cm_field('body','Заметка для сотрудников','','textarea',true,'maxlength="1200"').cm_end('Добавить заметку',false);
    foreach($rows as $r){
        echo '<div class="cm-row"><div><small>'.h($r['actor']).' · '.cm_time($r['created']).'</small><p>'.nl2br(h($r['body'])).'</p></div>';
        if($profile&&$r['sale'])echo '<a href="/admin/commerce/orders?id='.$r['sale'].'">Заказ №'.$r['sale'].'</a>';
        echo '</div>';
    }
}
function cm_refund_list(int $sale):void {
    foreach(q_all('SELECT * FROM cm_refund WHERE sale=? ORDER BY id DESC',[$sale]) as $f){
        $caption=$f['amount']?'Возврат '.cm_rub($f['amount']):'Возврат без выплаты';
        echo '<div class="cm-row"><b>'.$caption.'</b><span>'.($f['claim']?'Заявка №'.$f['claim']:'Отмена заказа').'</span><small>Документ '.h($f['ref']).' · '.cm_time($f['created']).'</small></div>';
    }
}
