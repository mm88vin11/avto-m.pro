<?php
if(!defined('AVTOM'))exit;

$balance=cm_balance($cid);
try{$report=cm_wallet_report($cid,$_GET);}catch(DomainException $e){
    echo '<p class="cm-warning">'.h($e->getMessage()).'</p><a href="/account/balance">Все операции</a>';return;
}
$selected=['days'=>$report['period'],'flow'=>$report['type']];
if($report['sale'])$selected['sale']=$report['sale'];
$makeLink=fn($params)=>h('/account/balance?'.http_build_query($params+$selected));
$totals=$report['totals'];
?>
<section class="cm-sheet cm-money">
<h2>Баланс сейчас</h2>
<div class="cm-money-totals">
<div><small>Бонусы для оплаты</small><strong><?= cm_rub($balance['points']) ?></strong></div>
<div><small>Магазину осталось вернуть</small><strong><?= cm_rub($balance['money']) ?></strong></div>
</div>
<p>Бонусы можно списать при оформлении покупки. Если магазин уже зарегистрировал возврат, срок зачисления зависит от банка.</p>
</section>
<section class="cm-sheet">
<div class="cm-row"><h2><?= $report['sale']?'Операции по заказу №'.$report['sale']:'История операций' ?></h2>
<?php if($report['sale']): ?><a href="/account/balance">Все заказы</a><?php endif ?></div>
<form method="get" class="cm-buyer-filter">
<?= $report['sale']?cm_hidden('sale',$report['sale']):'' ?>
<?= cm_select('days','Период',[0=>'За всё время',30=>'30 дней',90=>'90 дней',365=>'365 дней'],$report['period']) ?>
<?= cm_select('flow','Вид операции',CM_WALLET_LABELS,$report['type']) ?>
<?= cm_button('Применить') ?>
</form>
<div class="cm-money-totals">
<?php foreach(['incoming'=>'Поступило','spent'=>'Оплачено заказов','refunded'=>'Выплачено возвратов','added'=>'Начислено бонусов','used'=>'Списано бонусов'] as $key=>$name): ?>
<div><small><?= $name ?></small><b><?= cm_rub($totals[$key]) ?></b></div>
<?php endforeach ?>
</div>
<small>Итоги за период включают все виды операций. Поступление и оплата одного заказа отражают движение одной суммы. Второго списания нет.</small>
<div class="cm-row"><strong><?= h(CM_WALLET_LABELS[$report['type']]) ?> · <?= $report['total'] ?></strong>
<?php if($report['total']): ?><a href="<?= $makeLink(['download'=>1]) ?>">Скачать операции CSV</a><?php endif ?></div>
<?php if(!$report['entries'])cm_empty('По этим условиям пока нет операций.'); ?>
<?php foreach($report['entries'] as $e): ?>
<article class="cm-money-entry">
<div><strong><?= h($e['kind']) ?></strong><small><?= cm_time($e['created']) ?></small></div>
<div class="cm-money-value">
<?php foreach(['amount'=>'','bonus'=>'бонусами'] as $k=>$unit)if($e[$k]): ?>
<b><?= ($e[$k]>0?'+':'−').cm_rub(abs($e[$k])) ?></b><?php if($unit): ?><small><?= $unit ?></small><?php endif ?>
<?php endif ?>
</div>
<?php if($e['sale']): ?>
<details><summary>Заказ №<?= $e['sale'] ?> · состав</summary>
<?php foreach($report['lines'][$e['sale']]??[] as $line): ?>
<div class="cm-row"><div><?= h($line['title']) ?><small><?= h($line['sku']) ?></small></div><span><?= $line['qty'] ?> шт. × <?= cm_rub($line['price']) ?></span></div>
<?php endforeach ?>
<small>Цены товаров указаны до вычета общей скидки и бонусов.</small>
<a href="/account/orders?id=<?= $e['sale'] ?>">Открыть заказ</a></details>
<?php endif ?>
</article>
<?php endforeach ?>
<?php if($report['pages']>1): ?>
<nav class="cm-row" aria-label="Страницы операций">
<?php if($report['page']>1): ?><a href="<?= $makeLink(['page'=>$report['page']-1]) ?>">← Назад</a><?php endif ?>
<span><?= $report['page'] ?> из <?= $report['pages'] ?></span>
<?php if($report['page']<$report['pages']): ?><a href="<?= $makeLink(['page'=>$report['page']+1]) ?>">Дальше →</a><?php endif ?>
</nav><?php endif ?>
</section>
