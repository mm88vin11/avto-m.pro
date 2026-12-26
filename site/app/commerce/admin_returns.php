<?php
if (!defined('AVTOM')) exit;

$rows=q_all('SELECT r.*,o.customer,l.title,l.sku,c.email FROM cm_return r JOIN cm_order o ON o.id=r.sale JOIN cm_line l ON l.id=r.line JOIN cm_customer c ON c.id=o.customer ORDER BY r.id DESC LIMIT 100');
if(!$rows)echo '<section class="cm-sheet"><h2>Заявок на возврат пока нет</h2><p>Покупатель может выбрать товар в полученном заказе и указать причину возврата.</p></section>';
foreach($rows as $r):
$next=['new'=>['approved'=>'Согласовать','rejected'=>'Отклонить'],'approved'=>['received'=>'Товар принят','rejected'=>'Отклонить'],'received'=>['closed'=>'Закрыть после расчёта']][$r['state']]??[];
?>
<section class="cm-sheet"><div class="cm-row"><h2>Заявка №<?= $r['id'] ?></h2><a href="/admin/commerce/orders?id=<?= $r['sale'] ?>">Заказ №<?= $r['sale'] ?></a><strong><?= CM_RET[$r['state']] ?></strong></div>
<p><?= h($r['email'].' · '.$r['sku'].' · '.$r['title'].' · '.$r['qty'].' шт.') ?></p><p><?= nl2br(h($r['reason'])) ?></p>
<?php if($r['state']==='received')cm_empty('Проверьте состояние детали и верните деньги через сервис оплаты. Годный товар внесите в остатки после осмотра.'); ?>
<div class="cm-actions"><?php foreach($next as $state=>$label) echo cm_form('return',['id'=>$r['id'],'state'=>$state],'').cm_end($label,$state!=='rejected','data-confirm="Подтвердить изменение статуса?"'); ?></div></section>
<?php endforeach;
