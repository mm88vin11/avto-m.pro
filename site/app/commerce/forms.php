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
    foreach(q_all('SELECT * FROM cm_line WHERE sale=?',[$id]) as $l){
        echo '<div class="cm-row"><div>'.h($l['title']).'<small>'.h($l['sku']).'</small></div><span>'.$l['qty'].' шт.</span><b>'.cm_rub($l['qty']*$l['price']).'</b></div>';
        if($o['state']==='done'){
            echo '<details><summary>Оформить возврат</summary>'.cm_form('return',['line'=>$l['id']]).cm_field('qty','Количество',1,'number',true,'min="1" max="'.$l['qty'].'"').cm_field('reason','Причина','','textarea').cm_end('Отправить заявку').'</details>';
        }
    }
    echo '<div class="cm-row"><strong>Итого '.cm_rub($o['total']).'</strong><span>'.CM_PAY[$o['payment']].'</span><span>'.h(cm_delivery()[$o['delivery']]['label']??$o['delivery']).'</span></div>';
    if($o['tracking'])echo '<p>Заявка на доставку №'.h($o['tracking']).'</p>';
    if($o['payment']==='pending'&&$o['method']!=='offline'){
        echo cm_form('pay',['id'=>$id],'cm-row').cm_end('Оплатить '.cm_rub($o['total']));
        if($pid=q_val("SELECT id FROM cm_payment WHERE sale=? AND state='pending'",[$id]))echo cm_form('check',['id'=>$pid],'cm-row').cm_end('Проверить оплату',false);
    }
    if($o['state']==='new'&&$o['payment']==='pending'&&!q_val("SELECT id FROM cm_payment WHERE sale=? AND state IN ('pending','opening')",[$id]))
        echo cm_form('cancel',['id'=>$id],'cm-row').cm_end('Отменить заказ',false,'data-confirm="Отменить заказ и освободить резерв?"');
    echo '</article>';
}
