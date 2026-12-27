<?php
if (!defined('AVTOM')) exit;

if(isset($_GET['marketing'])||isset($result['marketing'])){
    require __DIR__.'/admin_marketing.php';
    return;
}
$term=trim((string)($_GET['q']??''));
if($id){
    $person=q_one('SELECT id,name,email,phone,address,created,consent,verified FROM cm_customer WHERE id=?',[$id]);
    cm_require($person,'Клиент не найден.');
    $balance=cm_balance($id);
    $stats=q_one("SELECT COUNT(*) orders,SUM(CASE WHEN state='done' THEN total ELSE 0 END) paid,
        SUM(CASE WHEN state='done' THEN (SELECT coalesce(SUM(amount),0) FROM cm_refund f WHERE f.sale=o.id) ELSE 0 END) refunds
        FROM cm_order o WHERE customer=?",[$id]);
    $orders=q_all('SELECT * FROM cm_order WHERE customer=? ORDER BY id DESC LIMIT 10',[$id]);
    $cars=q_all('SELECT * FROM cm_car WHERE customer=? ORDER BY id DESC',[$id]);
    $entries=q_all('SELECT * FROM cm_ledger WHERE customer=? ORDER BY id DESC LIMIT 30',[$id]);
?>
<a href="/admin/commerce/crm">Все покупатели</a>
<section class="cm-sheet">
<div class="cm-row"><h2><?= h($person['name']) ?></h2><span>Клиент №<?= $id ?> с <?= date('d.m.Y',$person['created']) ?></span></div>
<div class="cm-row"><a href="mailto:<?= h($person['email']) ?>"><?= h($person['email']) ?></a>
<?php if($person['phone']): ?><a href="tel:<?= h($person['phone']) ?>"><?= h($person['phone']) ?></a><?php endif ?>
<span><?= $person['verified']?'Почта подтверждена':'Почта не подтверждена' ?></span><span><?= $person['consent']?'Подписан на рассылку':'Без рассылки' ?></span></div>
<?php if($person['address'])cm_empty($person['address']); ?>
<div class="cm-row"><b>Получено товаров с доставкой на <?= cm_rub(($stats['paid']??0)-($stats['refunds']??0)) ?></b><span>Выплачено по возвратам <?= cm_rub($stats['refunds']??0) ?></span>
<span>К выплате <?= cm_rub($balance['money']) ?></span><span>Бонусы <?= cm_rub($balance['points']) ?></span></div>
<?php $sales=q_one('SELECT * FROM cm_crm_sales WHERE customer=?',[$id]);
$consents=q_all('SELECT * FROM cm_crm_consent WHERE customer=? ORDER BY id DESC LIMIT 25',[$id]); ?>
<?php if($sales): ?>
<div class="biz-report">
<div>Покупок на сайте<strong><?= $sales['purchases'] ?></strong></div>
<div>Средний чек<strong><?= cm_rub((int)round($sales['turnover']/$sales['purchases'])) ?></strong></div>
<div>Первое получение<strong><?= date('d.m.Y',$sales['first_received']) ?></strong></div>
<div>Последнее получение<strong><?= date('d.m.Y',$sales['received']) ?></strong></div>
</div>
<small>Полученные заказы с положительной суммой после возвратов.</small>
<?php endif ?>
<details><summary>История согласия на рассылку</summary>
<?php if(!$consents)cm_empty('Изменений подписки пока нет.');
foreach($consents as $e): ?>
<div class="cm-row"><strong><?= $e['active']?'Подписка включена':'Подписка отключена' ?></strong>
<span><?= h(CM_CRM_CONSENT_SOURCE[$e['source']]??'Источник не указан') ?></span>
<span><?= $e['occurred']?cm_time($e['occurred']):'Дата неизвестна' ?></span>
<?php if($e['campaign']): ?><a href="?marketing=history&amp;run=<?= $e['campaign'] ?>">Письмо №<?= $e['campaign'] ?></a><?php endif ?>
</div>
<?php endforeach ?>
</details>
<?= cm_form('bonus',compact('id')+['nonce'=>cm_id()]).cm_field('bonus','Сумма бонусов, ₽','','money').cm_end('Начислить бонусы',false,'data-confirm="Начислить бонусы этому клиенту?"') ?>
</section>
<div class="cm-split"><section class="cm-sheet">
<div class="cm-row"><h2>Последние заказы</h2><a href="/admin/commerce/orders?q=<?= rawurlencode($person['email']) ?>">Все заказы · <?= $stats['orders'] ?></a></div>
<?php if(!$orders)cm_empty('Заказов пока нет.');
foreach($orders as $o): ?>
<div class="cm-row"><div><a href="/admin/commerce/orders?id=<?= $o['id'] ?>">№<?= $o['id'] ?> · <?= cm_time($o['created']) ?></a>
<small><?= h(trim($o['recipient'].' '.$o['phone'])) ?></small><small><?= h(cm_destination($o)) ?></small></div>
<span><?= CM_STATE[$o['state']] ?><small><?= CM_PAY[$o['payment']] ?></small></span><b><?= cm_rub($o['total']) ?></b></div>
<?php endforeach ?>
<?php if($cars): ?><h3>Автомобили</h3>
<?php foreach($cars as $car)cm_empty($car['model'].' · '.$car['year'].' · '.$car['engine']);endif ?>
<?php if($entries): ?><details><summary>Последние операции по балансу</summary>
<?php foreach($entries as $e): ?><div class="cm-row"><div><?= h($e['kind']) ?><small><?= cm_time($e['created']) ?></small></div>
<?php if($e['sale']): ?><a href="/admin/commerce/orders?id=<?= $e['sale'] ?>">№<?= $e['sale'] ?></a><?php endif ?>
<b><?= cm_rub($e['amount']?:$e['bonus']) ?></b></div><?php endforeach ?></details><?php endif ?>
</section>
<section class="cm-sheet"><h2>История общения</h2><?php cm_comments($id,true); ?></section></div>
<?php $letters=q_all('SELECT c.id,c.subject,c.starts,m.state FROM cm_mkt_status m JOIN cm_mkt_campaign c ON c.id=m.campaign WHERE m.customer=? ORDER BY c.id DESC LIMIT 10',[$id]);
if($letters): ?><section class="cm-sheet"><h2>Рассылки покупателю</h2>
<?php foreach($letters as $letter): ?><div class="cm-row"><a href="?marketing=history&amp;run=<?= $letter['id'] ?>"><?= h($letter['subject']) ?></a>
<span><?= cm_time($letter['starts']) ?></span><b><?= CM_MKT_STATES[$letter['state']] ?></b></div><?php endforeach ?>
</section><?php endif; return;
}
$offset=min(1000000,max(0,(int)($_GET['page']??1)-1))*40;
$number=preg_replace('/[^0-9]/','',$term);
if(strlen($number)===11&&$number[0]==='8')$number='7'.substr($number,1);
$number=$number!==''?'%'.$number.'%':'-';
cm_wh_register();
$people=q_all("SELECT c.id,c.name,c.email,c.verified,c.consent,c.phone,
 (SELECT COUNT(*) FROM cm_order o WHERE o.customer=c.id) sales,
 (SELECT COALESCE(SUM(bonus),0) FROM cm_ledger b WHERE b.customer=c.id) points
 FROM cm_customer c WHERE c.email LIKE ? OR wh_upper(c.name) LIKE wh_upper(?) OR c.phone LIKE ? OR EXISTS
 (SELECT 1 FROM cm_order o WHERE o.customer=c.id AND (o.phone LIKE ? OR wh_upper(o.recipient) LIKE wh_upper(?)))
 ORDER BY c.id DESC LIMIT 41 OFFSET $offset",['%'.$term.'%','%'.$term.'%',$number,$number,'%'.$term.'%']);
$audience=q_val('SELECT COUNT(*) FROM cm_customer WHERE consent=1 AND verified=1');
$coupons=q_all('SELECT * FROM cm_coupon ORDER BY expires DESC');
?>
<div class="cm-actions"><a class="cm-button cm-primary" href="?marketing=compose">Подготовить рассылку</a>
<a class="cm-button" href="?marketing=history">История и отложенные письма</a>
<a class="cm-button" href="?marketing=settings">Настройки рассылок</a></div>
<?php $summary=cm_crm_summary(); ?>
<section class="cm-sheet">
<div class="cm-row"><h2>Повторные покупки</h2><small>За всё время · заказы сайта</small></div>
<div class="biz-report">
<div>Покупателей<strong><?= $summary['customers'] ?></strong></div>
<div>Вернулись за покупкой<strong><?= $summary['repeat'] ?></strong></div>
<div>Доля повторных<strong><?= cm_crm_fraction($summary['repeat'],$summary['customers']) ?></strong></div>
<div>Их оборот<strong><?= cm_rub($summary['repeat_sales']) ?></strong></div>
</div>
<small>Считаются полученные заказы сайта с доставкой за вычетом возвратов. Покупатель считается повторным со второго заказа с положительной суммой. Оборот включает все его покупки.</small>
<?php if($summary['customers']): ?>
<h3>Подготовить письмо для группы</h3>
<div class="cm-actions">
<a class="cm-button" href="?marketing=compose&amp;group=first">Одна покупка</a>
<a class="cm-button" href="?marketing=compose&amp;group=return">Нет покупок 90 дней</a>
<?php if($summary['repeat']): ?>
<a class="cm-button" href="?marketing=compose&amp;group=repeat">Две покупки и больше</a>
<a class="cm-button" href="?marketing=compose&amp;group=top">Две покупки и оборот от <?= cm_rub($summary['cutoff']) ?></a>
<?php endif ?>
</div>
<small>В письмо попадут только подписчики с подтверждённой почтой. Условия можно изменить до предпросмотра.</small>
<?php endif ?>
<?php if($summary['repeat']): ?>
<details><summary>Кто вернулся и принёс больше всего оборота</summary>
<p>Порог <?= cm_rub($summary['cutoff']) ?> рассчитан по верхним 20% повторных покупателей. При одинаковой сумме учитываем всех на границе. Здесь показаны первые десять по обороту.</p>
<?php foreach(q_all('SELECT s.*,c.name,c.verified,c.consent FROM cm_crm_sales s JOIN cm_customer c ON c.id=s.customer WHERE s.purchases>=2 ORDER BY s.turnover DESC,s.customer LIMIT 10') as $best): ?>
<div class="cm-row">
<div><a href="?id=<?= $best['customer'] ?>"><?= h($best['name']) ?> · №<?= $best['customer'] ?></a><small><?= $best['verified']&&$best['consent']?'Есть подписка':'Без рассылки' ?></small></div>
<span>Покупок · <?= $best['purchases'] ?></span><span>Последняя · <?= date('d.m.Y',$best['received']) ?></span><strong><?= cm_rub($best['turnover']) ?></strong>
</div>
<?php endforeach ?>
</details>
<?php endif ?>
</section>
<div class="cm-split">
<section class="cm-sheet"><div class="cm-top"><h2>Покупатели</h2><small>Подписаны · <?= $audience ?></small></div>
<form method="get" class="cm-actions"><?= cm_field('q','Имя, телефон или почта',$term,'text',false).cm_button('Найти',false) ?></form>
<?php if(!$people)cm_empty('По этим условиям покупателей пока нет.');
foreach(array_slice($people,0,40) as $c): ?>
<div><a href="?id=<?= $c['id'] ?>"><strong><?= h($c['name'].' · '.$c['email']) ?></strong></a>
<details><summary>Заказов · <?= $c['sales'] ?> · Бонусы <?= cm_rub($c['points']) ?></summary>
<div class="cm-row"><span><?= $c['verified']?'Адрес подтверждён':'Ждём подтверждения' ?></span><span><?= $c['consent']?'Есть согласие на рассылку':'Без рассылки' ?></span>
<a href="/admin/commerce/orders?q=<?= rawurlencode($c['email']) ?>">Заказов · <?= $c['sales'] ?></a><b>Бонусы <?= cm_rub($c['points']) ?></b></div>
<?= cm_form('bonus',['id'=>$c['id'],'nonce'=>cm_id()]).cm_field('bonus','Сумма бонусов, ₽','','money').cm_end('Начислить бонусы',false,'data-confirm="Начислить бонусы этому клиенту?"') ?></details></div>
<?php endforeach;
if(count($people)>40)echo '<a href="?'.h(http_build_query(['page'=>$offset/40+2,'q'=>$term])).'">Следующие клиенты</a>';
if($offset)echo '<a href="?'.h(http_build_query(['page'=>$offset/40,'q'=>$term])).'">Предыдущие клиенты</a>'; ?></section>
<section class="cm-sheet"><h2>Промокоды</h2>
<?php foreach(array_slice($coupons,0,12) as $c)echo '<div class="cm-row"><b>'.h($c['code']).'</b><span>'.cm_decimal($c['bp']).'%</span><small>Осталось '.$c['quota'].' до '.date('d.m.Y',$c['expires']).'</small></div>'; ?>
<?= cm_form('coupon').cm_field('code','Новый код').cm_field('percent','Скидка, %','','money').cm_field('quota','Лимит заказов',1,'number',true,'min="1"').cm_field('expires','Действует по','','date').cm_end('Создать промокод',false) ?></section>
</div>
