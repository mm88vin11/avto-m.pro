<?php
if (!defined('AVTOM')) exit;

$term=trim((string)($_GET['q']??''));
$people=q_all('SELECT c.*, (SELECT COUNT(*) FROM cm_order o WHERE o.customer=c.id) sales,
 (SELECT COALESCE(SUM(bonus),0) FROM cm_ledger b WHERE b.customer=c.id) points
 FROM cm_customer c WHERE c.email LIKE ? OR c.name LIKE ? ORDER BY c.id DESC LIMIT 100',['%'.$term.'%','%'.$term.'%']);
$audience=q_val('SELECT COUNT(*) FROM cm_customer WHERE consent=1 AND verified=1');
$coupons=q_all('SELECT * FROM cm_coupon ORDER BY expires DESC');
$codes=[''=>'Без промокода'];
foreach($coupons as $c)if($c['quota']>0&&$c['expires']>=time())$codes[$c['code']]=$c['code'].' · '.cm_decimal($c['bp']).'%';
?>
<div class="cm-split">
<section class="cm-sheet"><div class="cm-top"><h2>Покупатели</h2><small>Подписаны · <?= $audience ?></small></div>
<form method="get" class="cm-actions"><?= cm_field('q','Имя или почта',$term,'text',false).cm_button('Найти',false) ?></form>
<?php if(!$people)cm_empty('По этим условиям покупателей пока нет.');
foreach($people as $c): ?>
<details><summary><?= h($c['name'].' · '.$c['email']) ?></summary>
<div class="cm-row"><span><?= $c['verified']?'Адрес подтверждён':'Ждём подтверждения' ?></span><span><?= $c['consent']?'Есть согласие на рассылку':'Без рассылки' ?></span>
<a href="/admin/commerce/orders?q=<?= rawurlencode($c['email']) ?>">Заказов · <?= $c['sales'] ?></a><b>Бонусы <?= cm_rub($c['points']) ?></b></div>
<?= cm_form('bonus',['id'=>$c['id'],'nonce'=>cm_id()]).cm_field('bonus','Сумма бонусов, ₽','','money').cm_end('Начислить бонусы',false,'data-confirm="Начислить бонусы этому клиенту?"') ?></details>
<?php endforeach ?></section>
<section class="cm-sheet"><h2>Промокоды</h2>
<?php foreach(array_slice($coupons,0,12) as $c)echo '<div class="cm-row"><b>'.h($c['code']).'</b><span>'.cm_decimal($c['bp']).'%</span><small>Осталось '.$c['quota'].' до '.date('d.m.Y',$c['expires']).'</small></div>'; ?>
<?= cm_form('coupon').cm_field('code','Новый код').cm_field('percent','Скидка, %','','money').cm_field('quota','Лимит заказов',1,'number',true,'min="1"').cm_field('expires','Действует по','','date').cm_end('Создать промокод',false) ?></section>
</div>
<section class="cm-sheet"><h2>Письмо подписчикам</h2><p>Будут выбраны клиенты с подтверждённым адресом и согласием на рассылку. Перед отправкой каждого письма проверим согласие повторно.</p>
<?= cm_form('campaign',['batch'=>cm_id()],'cm-stack').cm_field('subject','Тема').cm_field('body','Текст письма','','textarea') ?>
<div class="cm-grid"><?= cm_select('code','Промокод',$codes).cm_field('bonus','Начислить каждому, ₽','0','money').cm_check('confirm','Подтверждаю список и начисления',false,true).cm_button('Поставить в очередь · '.$audience,true,'data-confirm="Начислить бонусы и поставить рассылку в очередь?"') ?></div></form></section>
