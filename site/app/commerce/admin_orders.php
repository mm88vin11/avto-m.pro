<?php
if (!defined('AVTOM')) exit;

require_once __DIR__.'/unified_orders.php';
if(isset($_GET['unified'])){
    require __DIR__.'/admin_unified_orders.php';
    return;
}
if($id)echo cm_unified_back($_GET,'store',$id);
require_once __DIR__.'/dispatch_admin.php';
if(isset($_GET['dispatch'])){
    cm_dispatch_board($_GET);
    return;
}
if(isset($_GET['batch'])){
    require __DIR__.'/fulfill_pick_admin.php';
    return;
}
if(!$id):
$market=$_GET['market']??'';$state=$_GET['state']??'';$search=trim((string)($_GET['q']??''));
$offset=max(0,(int)($_GET['page']??1)-1)*40;
$where=['1=1'];$params=[];
$pay=(string)($_GET['pay']??'');
if(isset(CM_PAY[$pay])){$where[]='o.payment=?';$params[]=$pay;}
if(isset(CM_MARKETS[$market])){$where[]='o.market=?';$params[]=$market;}
if(isset(CM_STATE[$state])){$where[]='o.state=?';$params[]=$state;}
if($state==='live')$where[]="o.state<>'cancelled'";
$date=trim((string)($_GET['day']??''));
if($date!==''){
    $startDay=cm_fin_date($date);
    $where[]='o.created>=? AND o.created<?';$params[]=$startDay;$params[]=$startDay+86400;
}
if($search!==''){
    cm_wh_register();
    $where[]='(o.remote=? OR o.id=? OR c.email=? OR EXISTS(SELECT 1 FROM cm_line l WHERE l.sale=o.id AND wh_upper(l.sku)=wh_upper(?)) OR o.phone=? OR instr(wh_upper(o.recipient),wh_upper(?)) OR o.tracking=?)';
    $number=preg_replace('/[^0-9]/','',$search);
    $params=array_merge($params,array_fill(0,4,$search),[strlen($number)===11?'+7'.substr($number,1):'+'.$number,$search,$search]);
}
$orders=q_all("SELECT o.*,c.name,(SELECT batch FROM cm_pick_member WHERE sale=o.id AND active=1) batch, (SELECT SUM(qty) FROM cm_line WHERE sale=o.id) units FROM cm_order o LEFT JOIN cm_customer c ON o.customer=c.id WHERE ".implode(' AND ',$where)." ORDER BY o.id DESC LIMIT 41 OFFSET $offset",$params);
?>
<div class="cm-actions">
<?php if(is_owner()): ?><a class="cm-button" href="?unified=1">Общая лента заказов</a><?php endif ?>
<a href="?dispatch=1">Контроль отгрузки</a><a href="?batch=0">Группы подбора · <?= q_val("SELECT COUNT(*) FROM cm_pick_batch WHERE state='open'") ?> в работе</a><a href="<?= cm_page('fbo') ?>">Заказы со складов площадок</a></div>
<section class="cm-sheet">
<form class="cm-grid" method="get">
<?= cm_field('q','Заказ, артикул или контакт',$search,'text',false).cm_select('market','Площадка',[''=>'Все площадки']+CM_MARKETS,$market).cm_select('state','Статус',[''=>'Все статусы','live'=>'Без отменённых']+CM_STATE,$state).cm_field('day','Оформлены за день',$date,'date',false).cm_select('pay','Оплата',[''=>'Все оплаты']+CM_PAY,$pay).cm_button('Найти заказы') ?>
<?php if($params): ?><a href="<?= cm_page('orders') ?>">Сбросить фильтры</a><?php endif ?>
</form>
<?php if(!$orders): ?>
<h2><?= $params?'Заказов по этим условиям нет':'Заказов пока нет' ?></h2>
<p><?= $params?'Попробуйте изменить дату или условия поиска.':'Здесь появятся покупки с сайта и заказы из подключённых магазинов. Откройте заказ, чтобы собрать его и распечатать наклейки.' ?></p>
<?php if(is_owner()&&!$params): ?><div class="cm-actions"><a href="/admin/commerce/stock">Указать остатки</a><a href="/admin/commerce/jobs">Проверить подключения</a></div><?php endif ?>
<?php else: ?>
<?php $pickable=array_filter(array_slice($orders,0,40),fn($r)=>!$r['batch']&&$r['units']&&cm_pick_eligible($r));
if($pickable){
    echo cm_form('fulfill_pick_start',[],'cm-stack');
    echo '<div class="cm-row"><div><b>Сборка по коду</b><small>Отметьте заказы для подбора. Новые заказы перейдут на сборку.</small></div>'.cm_button('Начать подбор').'</div>';
} ?>
<table><thead><tr><th>Заказ</th><th>Создан</th><th>Источник</th><th>Штук</th><th>Итого</th><th>Оплата</th><th>Сборка</th></tr></thead><tbody>
<?php foreach(array_slice($orders,0,40) as $o): ?>
<tr>
<td data-title="Заказ"><a href="?id=<?= $o['id'] ?>">№<?= $o['id'] ?> · <?= h($o['recipient']?:($o['name']??$o['remote'])) ?></a></td>
<td data-title="Создан"><?= cm_time($o['created']) ?></td><td data-title="Источник"><?= CM_MARKETS[$o['market']] ?><?= $o['shop']?' · '.h(shop_list($o['market']==='avito'?'avito':'mp')[$o['shop']]??$o['shop']):'' ?></td>
<td data-title="Штук"><?= $o['units'] ?></td><td data-title="Итого"><b><?= cm_rub($o['total']) ?></b></td>
<td data-title="Оплата"><?= CM_PAY[$o['payment']] ?></td><td data-title="Сборка"><?= CM_STATE[$o['state']] ?>
<?php if($o['batch']): ?><a href="?batch=<?= $o['batch'] ?>">Группа №<?= $o['batch'] ?></a>
<?php elseif($o['units']&&cm_pick_eligible($o)): ?>
<label class="cm-check"><input type="checkbox" name="sales[<?= $o['id'] ?>]" value="<?= cm_pick_stamp($o) ?>" aria-label="В подбор заказ №<?= $o['id'] ?>">В подбор</label>
<?php endif ?></td></tr>
<?php endforeach ?></tbody></table>
<?php if($pickable){if(count($orders)>8)echo cm_button('Начать подбор');echo '</form>';} ?>
<?php if(count($orders)>40)echo '<a href="?'.h(http_build_query(['page'=>$offset/40+2]+$_GET)).'">Следующие заказы</a>';
if($offset)echo '<a href="?'.h(http_build_query(['page'=>$offset/40]+$_GET)).'">Предыдущие заказы</a>'; ?>
<?php endif ?></section>
<?php
$openRequests=(int)q_val("SELECT count(*) FROM cm_request WHERE state='new'");
if($openRequests)echo '<div class="cm-actions"><a href="/admin/commerce/requests?state=new">Новые запросы поставки · '.$openRequests.'</a></div>';
return;
endif;
$o=cm_order($id);
$customer=q_one('SELECT name,email FROM cm_customer WHERE id=?',[$o['customer']]);
$lines=q_all('SELECT * FROM cm_line WHERE sale=?',[$id]);
$siteOrder=$o['market']==='site';
$batch=cm_pick_active($id);
$partial=cm_pick_partial($id);
$work=!$batch&&!$partial&&cm_pick_eligible($o);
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
if(is_owner()&&$siteOrder)echo '<a href="/admin/commerce/settlement?sale='.$id.'">Задачи по заказу</a>';
if($n=q_val('SELECT count(*) FROM cm_return WHERE sale=?',[$id]))echo '<a href="/admin/commerce/returns?sale='.$id.'">Заявки на возврат · '.$n.'</a>'; ?></div>
<div class="cm-row"><span>Товары <?= cm_rub($o['subtotal']) ?></span><span>Скидка <?= cm_rub($o['discount']) ?></span><span>Бонусы <?= cm_rub($o['bonus']) ?></span><span>Доставка <?= cm_rub($o['freight']) ?></span><strong>Итого <?= cm_rub($o['total']) ?></strong><b><?= CM_PAY[$o['payment']] ?></b></div>
<?php cm_refund_list($id);cm_timeline($id);if($siteOrder&&is_owner())cm_receipt_panel($id); ?>
<?php
$invoice=is_owner()&&$siteOrder?q_one("SELECT * FROM cm_payment WHERE sale=? AND state IN ('opening','pending') ORDER BY id DESC LIMIT 1",[$id]):null;
if($invoice): ?>
<div class="cm-stack" id="invoice">
<h3>Сверка платежа</h3>
<p>Счёт №<?= $invoice['id'] ?> от <?= cm_time($invoice['created']) ?> · <?= cm_rub($invoice['amount']) ?> · <?= h(cm_method_name($invoice['gateway'])) ?></p>
<?php if($until=cm_billing_retry_at($invoice['id'])): ?>
<p>Платёжный сервис просит подождать до <?= date('d.m.Y, H:i:s',$until) ?> по Москве. До сверки не выставляйте новый счёт.</p>
<?php else:
try{$configured=cm_billing_config($invoice);}catch(DomainException){
    $configured=null;
    $provider=$invoice['gateway']==='sbp'?'yoo':$invoice['gateway'];
    echo '<p class="cm-warning">Для сверки восстановите подключение и реквизиты магазина, с которыми выставлен счёт. <a href="/admin/commerce/connections?section=payments&amp;key='.rawurlencode($provider).'">Проверить подключение</a></p>';
}
if($configured):
?>
<?= cm_form('payment_check',['id'=>$id,'payment_id'=>$invoice['id']],'cm-actions') ?>
<?php if(!$invoice['external']&&!in_array($invoice['gateway'],['yandex','ozon-checkout'],true)): ?>
<p>Магазин не получил номер операции. Найдите платёж в кабинете сервиса по заказу, времени и сумме. Если записи нет, уточните результат у сервиса.</p>
<?= cm_field('external','ID платежа в кабинете сервиса','','text',true,'maxlength="180"') ?>
<?php else: ?><span>Операция <?= h($invoice['external']??$invoice['nonce']) ?></span><?php endif ?>
<?= cm_end('Запросить статус платежа') ?>
<p class="cm-quiet">Сверка не списывает деньги. Оплату или отмену счёта подтверждает платёжная система.</p>
<?php endif ?>
<?php endif ?>
</div>
<?php elseif(is_owner()&&$siteOrder&&$o['payment']==='pending'&&($o['method']==='offline'||!q_val('SELECT 1 FROM cm_payment WHERE sale=?',[$id]))): ?>
<details><summary>Скидка и оплата</summary>
<?= cm_form('discount',['id'=>$id,'seen_total'=>$o['total'],'seen_discount'=>$o['discount']],'cm-actions').cm_field('discount','Дополнительная скидка, ₽','','money').cm_end('Применить скидку',false) ?>
<?php if($o['method']==='offline')echo cm_form('cash',compact('id'),'cm-actions').cm_field('amount','Получено, ₽','','money').cm_end('Подтвердить получение денег',true,'data-confirm="Оплата действительно получена?"'); ?>
</details>
<?php elseif(is_owner()&&$o['payment']==='refund_due'): ?>
<h3 id="payback">Возврат при отмене</h3>
<?php require_once __DIR__.'/admin_payback.php';if(!cm_admin_payback($id)): ?>
<details><summary>Записать уже выплаченные <?= cm_rub($o['total']) ?></summary>
<p>Сначала верните деньги через кассу или платёжный сервис. Запись документа не переводит деньги.</p>
<?= cm_form('refund',compact('id')).cm_field('ref','Номер чека или операции').cm_end('Записать возврат',false,'data-confirm="Выплата сверена с документом?"') ?>
</details>
<?php endif ?>
<?php endif ?>
</section>
<div class="cm-split">
<section class="cm-sheet"><div class="cm-row"><h2>Лист подбора</h2><strong>Собрано <?= array_sum(array_column($lines,'picked')) ?> из <?= array_sum(array_column($lines,'qty')) ?> шт.</strong></div>
<?php if($batch): ?>
<a class="cm-button cm-primary" href="<?= cm_pick_url($batch) ?>">Открыть подбор №<?= $batch ?></a>
<?php elseif(cm_pick_eligible($o)): ?>
<?= cm_form('fulfill_pick_start',['sales['.$id.']'=>cm_pick_stamp($o)],'cm-actions').cm_end($partial?'Продолжить проверку по коду':'Собирать по коду',false) ?>
<?php endif ?>
<?= cm_form('pick',['id'=>$id,'stamp'=>cm_pick_stamp($o)],'cm-stack') ?>
<?php foreach($lines as $l): ?>
<div class="cm-row"><div><a href="/admin/commerce/stock?sku=<?= rawurlencode($l['sku']) ?>"><?= h($l['sku']) ?></a><small><?= h($l['title']) ?></small><?= cm_package_note($l['id'],$l['qty']) ?></div>
<span><?= $l['qty'] ?> шт. × <?= cm_rub($l['price']) ?></span>
<?= $work?cm_check('picked['.$l['id'].']','В сборке',$l['picked']===$l['qty']):($l['picked']?'Собрано '.$l['picked'].' шт.':'') ?></div>
<?php endforeach ?>
<?php if($work)echo cm_button('Сохранить сборку',false); ?></form>
<div class="cm-actions">
<?php
$next=['packing'=>'packed','packed'=>($o['delivery']==='pickup'?'ready':'shipped'),'ready'=>'done','shipped'=>'done'][$o['state']]??'';
if(!$batch&&$next&&($siteOrder||$next==='packed')&&($next!=='packed'||cm_pick_eligible($o)))echo cm_form('state',compact('id')+['state'=>$next],'').cm_end(['packed'=>'Завершить сборку','ready'=>'Готов к выдаче','shipped'=>'Передано в доставку','done'=>'Покупатель получил заказ'][$next]);
if($siteOrder&&!cm_dispatch_active($id)&&in_array($o['state'],['new','packing','packed','ready'],true))echo cm_form('state',compact('id')+['state'=>'cancelled'],'').cm_end('Отменить заказ',false,'data-confirm="Подтвердить отмену и вернуть остатки?"');
?>
</div></section>
<?php cm_dispatch_documents($o,admin_user()['name'].' · №'.admin_user()['id']); ?>
</div>
<?php if($siteOrder&&$o['delivery']!=='pickup')require __DIR__.'/admin_shipping.php'; ?>
<section class="cm-sheet"><h2>Работа с заказом</h2><?php cm_comments($id); ?></section>
