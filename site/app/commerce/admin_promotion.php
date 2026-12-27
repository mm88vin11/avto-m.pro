<?php
if(!defined('AVTOM'))exit;
$deal=cm_deal_input($_GET);$analysis=cm_deal_report($visible,$deal);
$settings=['promo'=>1,'discount'=>cm_decimal($deal['discount']),'growth'=>cm_decimal($deal['growth']),'budget'=>cm_decimal($deal['budget']),'basis'=>$deal['mode']];
$percent=static fn($bp)=>$bp===null?'—':str_replace('.',',',cm_decimal($bp)).'%';
$count=count($analysis['rows']);
$localPage=min(max(1,(int)($_GET['chunk']??1)),max(1,(int)ceil($count/25)));
?>
<section class="cm-sheet">
<a href="<?= $link() ?>">← К прибыли по товарам</a>
<h2>Стоит ли запускать акцию</h2>
<p>Прогноз по фильтру отчёта с <?= date('d.m.Y',$period['from']) ?> по <?= date('d.m.Y',$period['to']-1) ?> · <?= h($channels[$dates['channel']]??'Все магазины') ?> · <?= h(CM_MIX_VIEW[$filter['view']]) ?>
<?= $filter['sku']!==''?' · артикул содержит «'.h($filter['sku']).'»':'' ?>. Цены и остатки сохранятся без изменений.</p>
<?php if(array_sum($analysis['omitted'])): ?>
<p>Пропущено артикулов · <?= array_sum($analysis['omitted']) ?>.
Требуют сверки · <?= $analysis['omitted']['unknown'] ?>. Нет оплаченных товаров после возврата · <?= $analysis['omitted']['empty'] ?>.</p>
<?php endif ?>
<?php if(!$count): ?><p>В этой группе пока нет товаров с доступным расчётом. Выберите другой период или сверьте заказы.</p></section><?php return; endif ?>
<form method="get" class="cm-stack" action="<?= $base ?>#forecast">
<?php foreach(['mix'=>1,'promo'=>1]+$filter+$dates as $k=>$value)echo cm_hidden($k,$value); ?>
<div class="biz-fields">
<?= cm_field('discount','Дополнительная скидка, %',$settings['discount'],'money')
.cm_field('growth','Ожидаемый рост продаж, %',$settings['growth'],'money')
.cm_field('budget','Разовая реклама, ₽',$settings['budget'],'money') ?>
</div>
<div class="cm-actions">
<?= cm_select('basis','Затраты на одну продажу',['flat'=>'Не меняются','fee'=>'Комиссия и эквайринг снижаются вместе с ценой'],$deal['mode']) ?>
<?= cm_button('Рассчитать акцию') ?><a href="<?= $link(['promo'=>1]) ?>">Сбросить условия</a>
</div></form></section>
<section class="cm-sheet" id="forecast">
<div class="cm-row">
<h2><?= $analysis['delta']>0?'Прибыль вырастет':($analysis['delta']<0?'Прибыль снизится':'Прибыль останется прежней') ?></h2>
<span>Расчёт по <?= $count ?> арт. · с оценкой затрат <?= $analysis['estimated'] ?></span></div>
<div class="biz-report">
<div><small>Текущая прибыль</small><strong><?= cm_rub($analysis['before']) ?></strong><small>Продано · <?= $analysis['units'] ?> шт.</small></div>
<div><small>Прогноз прибыли</small><strong><?= cm_rub($analysis['profit']) ?></strong><small>Маржа · <?= $analysis['margin']===null?'—':str_replace('.',',',(string)$analysis['margin']).'%' ?></small></div>
<div><small>Изменение прибыли</small><strong><?= cm_rub($analysis['delta']) ?></strong><small>С учётом рекламы <?= cm_rub($deal['budget']) ?></small></div>
<div><small>Рост для сохранения прибыли</small><strong><?= $percent($analysis['need']) ?></strong>
<small><?= $analysis['neededUnits']!==null?'Ориентир · '.$analysis['neededUnits'].' шт.':'Недостижимо при росте до 1000%' ?></small></div>
</div>
<?php if($analysis['earned']<=0): ?><p class="cm-warning">После скидки товары вместе не дают положительной прибыли. Увеличение объёма не покроет расходы. Проверьте убыточные позиции.</p>
<?php elseif($analysis['budgetLimit']<0): ?><p>Даже без рекламы при таком объёме не хватает <?= cm_rub(-$analysis['budgetLimit']) ?> до прежней прибыли.</p>
<?php else: ?><p>При росте продаж на <?= $percent($deal['growth']) ?> на рекламу можно потратить до <?= cm_rub($analysis['budgetLimit']) ?> и сохранить прежнюю прибыль.</p><?php endif ?>
<details><summary>Из чего сложился прогноз</summary>
<?php foreach(['Выручка за период'=>$analysis['revenue'],'Из неё стоимость товаров без доставки'=>$analysis['eligible'],
    'Дополнительная скидка при прежнем объёме'=>$analysis['cut'],'Экономия на удержаниях при прежнем объёме'=>$analysis['saved'],
    'Прибыль при прежнем объёме до рекламы'=>$analysis['earned'],'Выручка при ожидаемом росте'=>$analysis['newRevenue']] as $title=>$amt): ?>
<div class="cm-row"><span><?= $title ?></span><b><?= cm_rub($amt) ?></b></div>
<?php endforeach ?>
<p>Постоянные расходы за период исключены. Скидку применяем к стоимости товаров после уже учтённых скидок и возвратов. Доставку покупателю оставляем без скидки. По желанию уменьшаем комиссию и эквайринг пропорционально изменению выручки. Доли товаров и расходы на единицу считаем постоянными. Новую рекламу вычитаем один раз.</p>
<p>Рост для выхода в ноль · <?= $analysis['breakeven']===null?'невозможно до 1000%':$percent($analysis['breakeven']) ?>. Прогноз условный. Перед запуском проверьте остатки, тарифы и допустимые цены.</p>
</details></section>
<section class="cm-sheet">
<h2>Вклад при текущем объёме</h2>
<p>Убыточных артикулов после скидки · <?= $analysis['losses'] ?>. В таблице нет разовой рекламы и прироста заказов.</p>
<table><thead><tr><th>Артикул</th><th>Прибыль сейчас</th><th>Скидка</th><th>Экономия</th><th>Новая прибыль</th></tr></thead><tbody>
<?php foreach(array_slice($analysis['rows'],25*($localPage-1),25,true) as $id=>$r): ?>
<tr><td data-title="Артикул"><a href="<?= $link(['detail'=>$id]) ?>"><?= h($r['sku']) ?></a></td>
<td data-title="Прибыль сейчас"><?= ($r['est']?'≈ ':'').cm_rub($r['before']) ?></td>
<td data-title="Скидка"><?= cm_rub($r['cut']) ?></td><td data-title="Экономия"><?= cm_rub($r['saved']) ?></td>
<td data-title="Новая прибыль"><strong><?= cm_rub($r['profit']) ?></strong></td></tr>
<?php endforeach ?></tbody></table>
<?php if($count>25): ?><nav class="cm-row" aria-label="Артикулы акции">
<?php if($localPage>1): ?><a href="<?= $link($settings+['chunk'=>$localPage-1]) ?>">← Назад</a><?php endif ?>
<span><?= $localPage ?> из <?= (int)ceil($count/25) ?></span>
<?php if(25*$localPage<$count): ?><a href="<?= $link($settings+['chunk'=>$localPage+1]) ?>">Дальше →</a><?php endif ?>
</nav><?php endif ?></section>
