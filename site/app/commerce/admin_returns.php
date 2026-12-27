<?php
if (!defined('AVTOM')) exit;
$state=(string)($_GET['state']??'');
$sale=(int)($_GET['sale']??0);
$offset=min(1000000,max(0,(int)($_GET['page']??1)-1))*30;
$where=[];$params=[];
if($sale){$where[]='r.sale=?';$params[]=$sale;}
if(isset(CM_RET[$state])){$where[]='r.state=?';$params[]=$state;}
if($state==='due')$where[]="r.state='received' AND r.restock IS NOT NULL";
$rows=q_all('SELECT r.*,o.customer,o.phone,o.method,l.title,l.sku,c.email,f.ref,f.created payout,f.actor
 FROM cm_return r JOIN cm_order o ON o.id=r.sale JOIN cm_line l ON l.id=r.line JOIN cm_customer c ON c.id=o.customer
 LEFT JOIN cm_refund f ON f.claim=r.id '.($where?'WHERE '.implode(' AND ',$where):'')."
 ORDER BY (r.state IN ('closed','rejected')),r.id DESC LIMIT 31 OFFSET $offset",$params);
?>
<section class="cm-sheet"><form class="cm-grid" method="get">
<?= cm_field('sale','Номер заказа',$sale?:'','number',false,'min="1"').cm_select('state','Статус',[''=>'Все заявки','due'=>'Ожидают расчёта']+CM_RET,$state).cm_button('Показать заявки') ?>
</form>
<?php if(!$rows)cm_empty($where?'Заявок по этим условиям нет.':'Заявок пока нет. Покупатель может оформить возврат из полученного заказа.'); ?>
<?php if($where): ?><a href="/admin/commerce/returns">Все заявки</a><?php endif ?></section>
<?php foreach(array_slice($rows,0,30) as $r):
$next=['new'=>['approved'=>'Согласовать','rejected'=>'Отклонить'],'approved'=>['received'=>'Товар принят','rejected'=>'Отклонить']][$r['state']]??[];
?>
<section class="cm-sheet" id="claim-<?= $r['id'] ?>">
<div class="cm-row"><h2>Заявка №<?= $r['id'] ?></h2><a href="/admin/commerce/orders?id=<?= $r['sale'] ?>">Заказ №<?= $r['sale'] ?></a>
<strong><?= $r['state']==='received'&&$r['restock']!==null?'Ожидает расчёта':CM_RET[$r['state']] ?></strong></div>
<div class="cm-row"><span><?= cm_time($r['created']) ?></span><a href="mailto:<?= h($r['email']) ?>"><?= h($r['email']) ?></a>
<?php if($r['phone']): ?><a href="tel:<?= h($r['phone']) ?>"><?= h($r['phone']) ?></a><?php endif ?></div>
<p><b><?= h($r['sku'].' · '.$r['title'].' · '.$r['qty'].' шт.') ?></b></p><p><?= nl2br(h($r['reason'])) ?></p>
<?php if($note=cm_package_note($r['line'],$r['qty'])): ?>
<div><?= $note ?><small>При осмотре укажите число полных комплектов. Магазин вернёт в продажу детали из исходного состава.</small></div>
<?php endif ?>
<?php if($next): ?>
<div class="cm-actions"><?php foreach($next as $to=>$label) echo cm_form('return',['id'=>$r['id'],'state'=>$to],'').cm_end($label,$to!=='rejected','data-confirm="Подтвердить изменение статуса?"'); ?></div>
<?php elseif($r['state']==='received'&&$r['restock']===null): $due=cm_return_value($r); ?>
<h3>Осмотр товара</h3>
<p>За <?= $r['qty'] ?> шт. с учётом скидки к возврату <?= cm_rub($due['amount']) ?> и бонусы на <?= cm_rub($due['bonus']) ?>. При возврате всех товаров последняя заявка включает доставку.</p>
<?= cm_form('fulfill_inspect',['id'=>$r['id']],'cm-stack') ?>
<div class="cm-grid">
<?= cm_field('restock','В продажу, от 0 до '.$r['qty'],'','number',true,'min="0" max="'.$r['qty'].'"') ?>
<?= cm_field('decision','Причина списания или результат осмотра','','text',false,'maxlength="600"') ?>
</div>
<small>Укажите причину для негодных деталей. Остатки и баланс изменятся сразу. Повторный осмотр заблокирован.</small>
<?= cm_check('checked','Товар на складе, годные детали пересчитаны',false,true).cm_end('Записать осмотр',true,'data-confirm="Подтвердить осмотр и изменить остатки?"') ?>
<?php elseif($r['restock']!==null): ?>
<div class="cm-row"><b>В продажу <?= $r['restock'] ?> шт.</b><span>Списано <?= $r['qty']-$r['restock'] ?> шт.</span><small><?= h($r['inspector']).' · '.cm_time($r['inspected']) ?></small></div>
<?php if($r['decision']!==''): ?><p><?= h($r['decision']) ?></p><?php endif ?>
<div class="cm-row"><strong><?= $r['ref']===null?'К выплате':'Записано' ?> <?= cm_rub($r['amount']) ?></strong><span>Бонусы восстановлены на <?= cm_rub($r['bonus']) ?></span><span><?= h(cm_method_name($r['method'])) ?></span></div>
<?php if($r['ref']!==null): ?>
<small>Документ <?= h($r['ref'].' · '.$r['actor']).' · '.cm_time($r['payout']) ?></small>
<?php elseif(is_owner()): ?>
<?php require_once __DIR__.'/admin_payback.php';if(!cm_admin_payback($r['sale'],$r['id'])): ?>
<details><summary><?= $r['amount']?'Записать уже выданную сумму':'Записать акт без выплаты' ?></summary>
<p><?= $r['amount']?'Сначала верните деньги через кассу или платёжный сервис. Запись в системе не переводит деньги.':'Денежная выплата не требуется. Укажите нулевую сумму и номер акта возврата.' ?></p>
<?= cm_form('fulfill_settle',['id'=>$r['id']],'cm-stack') ?>
<div class="cm-grid"><?= cm_field('amount','Фактически возвращено, ₽','','money').cm_field('ref','Номер чека, операции или акта','','text',true,'maxlength="100"') ?></div>
<?= cm_check('checked','Сумма и номер сверены с документом',false,true).cm_end('Записать расчёт и закрыть заявку',true,'data-confirm="Сохранить документ и закрыть заявку?"') ?>
</details>
<?php endif ?>
<?php else: ?><p>Расчёт по документу регистрирует владелец.</p><?php endif ?>
<?php elseif($r['state']==='closed'): ?><small>Заявка из предыдущей версии. Сведения о выплате и осмотре не записаны.</small>
<?php endif ?></section>
<?php endforeach;
if(count($rows)>30)echo '<a href="?'.h(http_build_query(['page'=>$offset/30+2]+$_GET)).'">Следующие заявки</a>';
if($offset)echo '<a href="?'.h(http_build_query(['page'=>$offset/30]+$_GET)).'">Предыдущие заявки</a>';
