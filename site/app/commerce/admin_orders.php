<?php
if (!defined('AVTOM')) exit;

if(!$id):
$market=$_GET['market']??'';$state=$_GET['state']??'';$search=trim((string)($_GET['q']??''));
$offset=max(0,(int)($_GET['page']??1)-1)*40;
$where=['1=1'];$params=[];
$pay=(string)($_GET['pay']??'');
if(isset(CM_PAY[$pay])){$where[]='o.payment=?';$params[]=$pay;}
if(isset(CM_MARKETS[$market])){$where[]='o.market=?';$params[]=$market;}
if(isset(CM_STATE[$state])){$where[]='o.state=?';$params[]=$state;}
if($search!==''){
    cm_wh_register();
    $where[]='(o.remote=? OR o.id=? OR c.email=? OR EXISTS(SELECT 1 FROM cm_line l WHERE l.sale=o.id AND wh_upper(l.sku)=wh_upper(?)) OR o.phone=? OR instr(wh_upper(o.recipient),wh_upper(?)) OR o.tracking=?)';
    $number=preg_replace('/[^0-9]/','',$search);
    $params=array_merge($params,array_fill(0,4,$search),[strlen($number)===11?'+7'.substr($number,1):'+'.$number,$search,$search]);
}
$orders=q_all("SELECT o.*,c.name, (SELECT SUM(qty) FROM cm_line WHERE sale=o.id) units FROM cm_order o LEFT JOIN cm_customer c ON o.customer=c.id WHERE ".implode(' AND ',$where)." ORDER BY o.id DESC LIMIT 41 OFFSET $offset",$params);
?>
<section class="cm-sheet">
<form class="cm-grid" method="get">
<?= cm_field('q','Заказ, артикул или контакт',$search,'text',false).cm_select('market','Площадка',[''=>'Все площадки']+CM_MARKETS,$market).cm_select('state','Статус',[''=>'Все статусы']+CM_STATE,$state).cm_select('pay','Оплата',[''=>'Все оплаты']+CM_PAY,$pay).cm_button('Найти заказы') ?>
</form>
<?php if(!$orders): ?>
<h2><?= $params?'Заказов по этим условиям нет':'Заказов пока нет' ?></h2>
<p><?= $params?'<a href="/admin/commerce/orders">Сбросить фильтры</a>':'Здесь появятся покупки с сайта и заказы из подключённых магазинов. Откройте заказ, чтобы собрать его и распечатать наклейки.' ?></p>
<?php if(is_owner()&&!$params): ?><div class="cm-actions"><a href="/admin/commerce/stock">Указать остатки</a><a href="/admin/commerce/jobs">Проверить подключения</a></div><?php endif ?>
<?php else: ?>
<table><thead><tr><th>Заказ</th><th>Создан</th><th>Источник</th><th>Штук</th><th>Итого</th><th>Оплата</th><th>Сборка</th></tr></thead><tbody>
<?php foreach(array_slice($orders,0,40) as $o): ?>
<tr>
<td data-title="Заказ"><a href="?id=<?= $o['id'] ?>">№<?= $o['id'] ?> · <?= h($o['recipient']?:($o['name']??$o['remote'])) ?></a></td>
<td data-title="Создан"><?= cm_time($o['created']) ?></td><td data-title="Источник"><?= CM_MARKETS[$o['market']] ?><?= $o['shop']?' · '.h(shop_list($o['market']==='avito'?'avito':'mp')[$o['shop']]??$o['shop']):'' ?></td>
<td data-title="Штук"><?= $o['units'] ?></td><td data-title="Итого"><b><?= cm_rub($o['total']) ?></b></td>
<td data-title="Оплата"><?= CM_PAY[$o['payment']] ?></td><td data-title="Сборка"><?= CM_STATE[$o['state']] ?></td></tr>
<?php endforeach ?></tbody></table>
<?php if(count($orders)>40)echo '<a href="?'.h(http_build_query(['page'=>$offset/40+2]+$_GET)).'">Следующие заказы</a>';
if($offset)echo '<a href="?'.h(http_build_query(['page'=>$offset/40]+$_GET)).'">Предыдущие заказы</a>'; ?>
<?php endif ?></section>
<?php
$requests=q_all("SELECT r.*,s.sku,s.brand,c.email FROM cm_request r JOIN cm_offer s ON s.id=r.offer JOIN cm_customer c ON c.id=r.customer WHERE r.state='new' ORDER BY r.id");
if($requests){
    echo '<section class="cm-sheet"><h2>Запросы на поставку</h2>';
    foreach($requests as $r)echo '<div class="cm-row"><b>'.h($r['brand'].' '.$r['sku']).'</b><span>'.$r['qty'].' шт. × '.cm_rub($r['price']).'</span><a href="mailto:'.h($r['email']).'">'.h($r['email']).'</a>'.cm_form('request',['id'=>$r['id']],'').cm_end('Обработан',false).'</div>';
    echo '</section>';
}
return;
endif;
$o=cm_order($id);
$customer=q_one('SELECT name,email FROM cm_customer WHERE id=?',[$o['customer']]);
$lines=q_all('SELECT * FROM cm_line WHERE sale=?',[$id]);
$siteOrder=$o['market']==='site';
$work=in_array($o['state'],['new','packing'],true);
?>
<div class="cm-top"><a href="/admin/commerce/orders">Все заказы</a><span><?= cm_time($o['created']) ?></span></div>
<section class="cm-sheet">
<div class="cm-top"><h2>Заказ №<?= $id ?> · <?= CM_MARKETS[$o['market']] ?><?= $o['delivery']==='pickup'?' · Самовывоз':'' ?></h2><strong><?= CM_STATE[$o['state']] ?></strong></div>
<?php if($customer): ?>
<div class="cm-row"><strong><?= h($o['recipient']?:$customer['name']) ?></strong>
<?php if($o['phone']): ?><a href="tel:<?= h($o['phone']) ?>"><?= h($o['phone']) ?></a><?php endif ?>
<a href="mailto:<?= h($customer['email']) ?>"><?= h($customer['email']) ?></a>
<?php if(is_owner()): ?><a href="/admin/commerce/crm?id=<?= $o['customer'] ?>">Карточка клиента</a><?php endif ?></div>
<p><?= h(cm_destination($o)) ?></p>
<?php else: ?><p>Номер площадки <?= h($o['remote']) ?></p><?php endif ?>
<div class="cm-row"><span><?= h(cm_method_name($o['method'])) ?></span>
<?php if($o['coupon'])echo '<span>Промокод '.h($o['coupon']).'</span>';
if(is_owner()&&$o['state']==='done')echo '<a href="/admin/commerce/finance?sale='.$id.'">Расчёт прибыли</a>';
if($n=q_val('SELECT count(*) FROM cm_return WHERE sale=?',[$id]))echo '<a href="/admin/commerce/returns?sale='.$id.'">Заявки на возврат · '.$n.'</a>'; ?></div>
<div class="cm-row"><span>Товары <?= cm_rub($o['subtotal']) ?></span><span>Скидка <?= cm_rub($o['discount']) ?></span><span>Бонусы <?= cm_rub($o['bonus']) ?></span><span>Доставка <?= cm_rub($o['freight']) ?></span><strong>Итого <?= cm_rub($o['total']) ?></strong><b><?= CM_PAY[$o['payment']] ?></b></div>
<?php cm_refund_list($id);cm_timeline($id); ?>
<?php
$invoice=is_owner()&&$siteOrder?q_one("SELECT * FROM cm_payment WHERE sale=? AND state IN ('opening','pending') ORDER BY id DESC LIMIT 1",[$id]):null;
if($invoice): ?>
<div class="cm-stack">
<h3>Сверка платежа</h3>
<p>Счёт №<?= $invoice['id'] ?> от <?= cm_time($invoice['created']) ?> · <?= cm_rub($invoice['amount']) ?> · <?= h(cm_method_name($invoice['gateway'])) ?></p>
<?= cm_form('payment_check',['id'=>$id,'payment_id'=>$invoice['id']],'cm-actions') ?>
<?php if(!$invoice['external']&&$invoice['gateway']!=='yandex'): ?>
<p>Магазин не получил номер операции. Найдите платёж в кабинете сервиса по заказу, времени и сумме. Если записи нет, уточните результат у сервиса.</p>
<?= cm_field('external','ID платежа в кабинете сервиса','','text',true,'maxlength="180"') ?>
<?php else: ?><span>Операция <?= h($invoice['external']??$invoice['nonce']) ?></span><?php endif ?>
<?= cm_end('Запросить статус платежа') ?>
<p class="cm-quiet">Сверка не списывает деньги. Оплату или отмену счёта подтверждает платёжная система.</p>
</div>
<?php elseif(is_owner()&&$siteOrder&&$o['payment']==='pending'&&($o['method']==='offline'||!q_val('SELECT 1 FROM cm_payment WHERE sale=?',[$id]))): ?>
<details><summary>Скидка и оплата</summary>
<?= cm_form('discount',compact('id'),'cm-actions').cm_field('discount','Дополнительная скидка, ₽','','money').cm_end('Применить скидку',false) ?>
<?php if($o['method']==='offline')echo cm_form('cash',compact('id'),'cm-actions').cm_field('amount','Получено, ₽','','money').cm_end('Подтвердить получение денег',true,'data-confirm="Оплата действительно получена?"'); ?>
</details>
<?php elseif(is_owner()&&$o['payment']==='refund_due'): ?>
<p>Верните <?= cm_rub($o['total']) ?> через кассу или платёжный сервис. Запись в системе не переводит деньги.</p><?= cm_form('refund',compact('id')).cm_field('ref','Номер чека или операции').cm_end('Записать возврат',true,'data-confirm="Выплата сверена с документом?"') ?>
<?php endif ?>
</section>
<div class="cm-split">
<section class="cm-sheet"><div class="cm-row"><h2>Лист подбора</h2><strong>Собрано <?= array_sum(array_column($lines,'picked')) ?> из <?= array_sum(array_column($lines,'qty')) ?> шт.</strong></div>
<?= cm_form('pick',compact('id'),'cm-stack') ?>
<?php foreach($lines as $l): ?>
<div class="cm-row"><div><a href="/admin/commerce/stock?sku=<?= rawurlencode($l['sku']) ?>"><?= h($l['sku']) ?></a><small><?= h($l['title']) ?></small></div>
<span><?= $l['qty'] ?> шт. × <?= cm_rub($l['price']) ?></span>
<?= $work?cm_check('picked['.$l['id'].']','В сборке',$l['picked']===$l['qty']):($l['picked']?'Собрано':'') ?></div>
<?php endforeach ?>
<?php if($work)echo cm_button('Сохранить сборку',false); ?></form>
<div class="cm-actions">
<?php
$next=['packing'=>'packed','packed'=>($o['delivery']==='pickup'?'ready':'shipped'),'ready'=>'done','shipped'=>'done'][$o['state']]??'';
if($next&&($siteOrder||$next==='packed'))echo cm_form('state',compact('id')+['state'=>$next],'').cm_end(['packed'=>'Завершить сборку','ready'=>'Готов к выдаче','shipped'=>'Передано в доставку','done'=>'Покупатель получил заказ'][$next]);
if($siteOrder&&in_array($o['state'],['new','packing','packed','ready'],true))echo cm_form('state',compact('id')+['state'=>'cancelled'],'').cm_end('Отменить заказ',false,'data-confirm="Подтвердить отмену и вернуть остатки?"');
?>
</div></section>
<section class="cm-sheet"><h2>Печать</h2>
<?php $kinds=['pick'=>'Лист подбора','item'=>'Товарная'];if(in_array($o['market'],['ym','wb','ozon','avito']))$kinds['label']='Транспортная';
foreach($kinds as $key=>$v): ?><a href="?id=<?= $id ?>&amp;print=<?= $key ?>" target="_blank"><?= h($v.($key==='pick'?'':' наклейка')) ?></a><?php endforeach ?>
<p class="cm-quiet">Убедитесь, что принтер выдал документ. Затем отметьте печать.</p>
<?= cm_form('print',compact('id')).cm_select('kind','Документ',array_combine($kinds,$kinds)).cm_end('Печать подтверждена',false) ?>
<?php foreach(q_all('SELECT * FROM cm_print WHERE sale=? ORDER BY id DESC',[$id]) as $r)cm_empty($r['kind'].' · '.$r['actor'].' · '.cm_time($r['created'])); ?>
</section></div>
<?php if($siteOrder&&$o['delivery']!=='pickup'): $parcel=q_one('SELECT * FROM cm_parcel WHERE sale=?',[$id]); ?>
<section class="cm-sheet"><h2>Посылка</h2><p><?= h(cm_destination($o)) ?></p>
<?php if($o['tracking']): ?><p>Заявка №<?= h($o['tracking']) ?>. Проверьте подтверждение у службы доставки.</p>
<?php elseif(in_array($o['state'],['new','packing','packed'],true)):
echo cm_form('parcel',compact('id'));
foreach(['recipient'=>'Получатель','phone'=>'Телефон','length'=>'Длина, см','width'=>'Ширина, см','height'=>'Высота, см','weight'=>'Масса, г'] as $k=>$label)echo cm_field($k,$label,$parcel[$k]??($o[$k]??''));
echo cm_end('Сохранить посылку',false);
if(is_owner()&&$parcel&&$o['state']==='packed'&&$o['payment']==='paid')echo cm_form('delivery',compact('id'),'cm-actions').cm_end('Создать заявку на доставку',true,'data-confirm="Отправить данные в службу доставки?"');
endif ?></section><?php endif ?>
<section class="cm-sheet"><h2>Работа с заказом</h2><?php cm_comments($id); ?></section>
