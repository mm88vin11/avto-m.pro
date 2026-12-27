<?php
if(!defined('AVTOM'))exit;
$period=cm_fin_period($_GET);$filter=cm_mix_filter($_GET);
$dates=['from'=>date('Y-m-d',$period['from']),'to'=>date('Y-m-d',$period['to']-1),'channel'=>$period['channel']];
$link=fn(array $params=[])=>h($base.'?'.http_build_query($params+['mix'=>1]+$dates+$filter));
$visible=cm_mix_choose(cm_mix_report($period),$filter);
if(isset($_GET['promo'])){require __DIR__.'/admin_promotion.php';return;}
$per=30;$pages=max(1,(int)ceil(count($visible)/$per));
$page=min($pages,max(1,(int)($_GET['page']??1)));
$items=array_slice($visible,($page-1)*$per,$per,true);
$detail=(int)($_GET['detail']??0);
if($detail>0&&isset($visible[$detail])){
    $at=max(1,min(100000,(int)($_GET['orders_page']??1)));
    $current=$visible[$detail];$details=cm_mix_sales($period,$detail,$at);
    $orderLink=static fn($i)=>$link(['page'=>$page,'detail'=>$detail,'orders_page'=>$i]);
?>
<section class="cm-sheet">
<a href="<?= $link(['page'=>$page]) ?>">← К прибыли по товарам</a>
<h2><?= h($current['sku']) ?> · заказы и расходы</h2>
<p><?= date('d.m.Y',$period['from']) ?> — <?= date('d.m.Y',$period['to']-1) ?>. Показаны суммы по выбранному товару. Сверка открывает заказ целиком.</p>
<?php if(!$details['sales'])cm_empty('На этой странице нет заказов.'); ?>
<?php foreach($details['sales'] as $sale): ?>
<div class="cm-row">
<div><small><?= cm_time($sale['created']).' · '.h($channels[$sale['channel']]??$sale['channel']) ?></small>
<a href="<?= $base.'?sale='.$sale['id'] ?>">Открыть сверку №<?= $sale['id'] ?></a>
<?php if($sale['basis']==='incomplete'): ?><small><?= h($sale['issue']?:'Нужны подтверждённые суммы') ?></small><?php endif ?></div>
<?php foreach($sale['parts'] as $part): ?>
<div><strong><?= h($part['sku']) ?></strong><small>Выручка <?= cm_rub($part['rev']) ?> · вернули <?= $part['returns'] ?> шт.</small></div>
<?php if($part['profit']!==null): ?><details><summary>Прибыль <?= ($part['estimated']?'≈ ':'').cm_rub($part['profit']) ?></summary>
<?php foreach(CM_REAL as $k=>$label): ?><div class="cm-row"><span><?= $label ?></span><b><?= cm_rub($part['fees'][$k]) ?></b></div><?php endforeach ?>
</details><?php else: ?><span>Нужна сверка</span><?php endif ?>
<?php endforeach ?>
</div>
<?php endforeach ?>
<nav class="cm-row" aria-label="Заказы по артикулу">
<?php if($at>1): ?><a href="<?= $orderLink($at-1) ?>">← Назад</a><?php endif ?>
<?php if($details['more']): ?><a href="<?= $orderLink($at+1) ?>">Дальше →</a><?php endif ?>
</nav></section>
<?php return; }
$loss=array_filter($visible,fn($r)=>$r['loss']);
$pending=count(array_filter($visible,fn($r)=>$r['unknown']));
$received=array_sum(array_column($visible,'rev'));
$contribution=$pending?null:array_sum(array_column($visible,'profit'));
$labels=[];
if($items){
    $ids=implode(',',array_map('intval',array_keys($items)));
    foreach(q_all("SELECT id,sku,name FROM products WHERE id IN ($ids)") as $p)$labels[$p['id']]=$p;
}
?>
<div class="cm-row"><a href="<?= h($base.'?'.http_build_query($dates)) ?>">← К результатам продаж</a>
<?php if($visible): ?><div class="cm-actions"><a href="<?= $link(['fin_export'=>'mix']) ?>">Скачать выборку CSV</a><a class="cm-button" href="<?= $link(['promo'=>1]) ?>">Рассчитать акцию</a></div><?php endif ?></div>
<section class="cm-sheet">
<h2>Прибыль по товарам</h2>
<form method="get" class="cm-stack">
<?= cm_hidden('mix',1) ?>
<div class="biz-fields">
<?= cm_field('from','Дата начала',$dates['from'],'date').cm_field('to','Дата окончания',$dates['to'],'date')
.cm_select('channel','Магазин',[''=>'Все магазины']+$channels,$dates['channel']) ?>
</div>
<div class="biz-fields">
<?= cm_field('sku','Артикул в заказе',$filter['sku'],'text',false,'maxlength="120"').cm_select('view','Показатели',CM_MIX_VIEW,$filter['view'])
.cm_select('sort','Сортировка',CM_MIX_ORDER,$filter['sort']).cm_button('Применить фильтры') ?>
</div></form>
<?php if(!$visible): ?>
<p>Товары не найдены. Проверьте период и фильтры.</p>
<a href="<?= $link(['view'=>'all','sku'=>'']) ?>">Все товары за период</a>
<?php else: ?>
<div class="biz-report">
<div><small>Выручка · <?= count($visible) ?> арт.</small><strong><?= cm_rub($received) ?></strong></div>
<div><small>Прибыль до общих затрат</small><strong><?= cm_rub($contribution) ?></strong>
<?php if($pending): ?><a href="<?= $link(['view'=>'verify']) ?>">Сверить артикулы · <?= $pending ?></a><?php endif ?></div>
<div><small>Убыток · <?= count($loss) ?> арт.</small><strong><?= cm_rub(array_sum(array_column($loss,'profit'))) ?></strong>
<?php if($loss): ?><a href="<?= $link(['view'=>'loss']) ?>">Открыть убыточные</a><?php endif ?></div>
<div><small>Возвраты · <?= array_sum(array_column($visible,'returns')) ?> шт.</small><strong><?= cm_rub(array_sum(array_column($visible,'refund'))) ?></strong></div>
</div>
<?php endif ?>
<details><summary>Как считается прибыль по артикулу</summary>
<p>Берём полученные заказы по дате оформления. Возврат уменьшает выручку по конкретному товару, даже если его нельзя вернуть на склад. Скидку, бонусы и оплату доставки распределяем по стоимости позиций.</p>
<p>Каждую статью расходов делим по расчёту на дату продажи. Если его нет, для закупки используем известные затраты по всем позициям, для логистики количество штук, для остальных сумм стоимость позиций.</p>
<p>Знак ≈ означает оценку по тарифу либо распределение между несколькими позициями. Пока не хватает данных хотя бы по одному заказу, итоговую прибыль артикула оставляем пустой. В столбце «К цели» видна разница с плановой прибылью при наличии всех исходных данных.</p>
<p>Группа ABC относится к положительной выручке всех товаров этого периода и магазина. Поиск и сортировка её не меняют. Названия берём из текущего каталога, артикулы из заказов.</p>
</details></section>
<?php if(!$visible)return; ?>
<section class="cm-sheet">
<div class="cm-row"><h2>Артикулы</h2><span><?= (($page-1)*$per)+1 ?>–<?= ($page-1)*$per+count($items) ?> из <?= count($visible) ?></span></div>
<table class="biz-mix"><thead><tr><th>Товар</th><th>Продано</th><th>Выручка</th><th>Прибыль</th><th>Маржа</th><th>К цели</th></tr></thead>
<tbody>
<?php foreach($items as $id=>$r):
$name=$labels[$id]['name']??'';$prefix=$r['est']?'≈ ':'';
?>
<tr>
<td data-title="Товар"><strong><?= h($r['sku']) ?></strong><small><?= h($name) ?></small></td>
<td data-title="Продано"><?= $r['units'] ?> шт.<small>Заказов · <?= $r['count'] ?></small></td>
<td data-title="Выручка"><?= cm_rub($r['rev']) ?><small>ABC · <?= $r['class'] ?></small></td>
<td data-title="Прибыль"><?php if($r['unknown']): ?>
<span>Нужна сверка</span>
<?php else: ?><strong><?= $prefix.cm_rub($r['profit']) ?></strong><?php endif ?></td>
<td data-title="Маржа"><?= $r['margin']===null?'—':str_replace('.',',',(string)$r['margin']).'%' ?></td>
<td data-title="К цели"><?= cm_rub($r['gap']) ?></td>
</tr>
<tr class="biz-mix-detail"><td colspan="6">
<details><summary>Затраты и действия · <?= h($r['sku']) ?></summary>
<?php if($r['unknown']): ?><p>Требуют сверки заказов · <?= $r['unknown'] ?>. Откройте заказы и заполните недостающие суммы.</p>
<?php else: ?><div class="biz-report">
<?php foreach(CM_REAL as $key=>$label): ?>
<div><small><?= h($label) ?></small><b><?= $prefix.cm_rub($r['fees'][$key]) ?></b></div>
<?php endforeach ?></div><?php endif ?>
<?php if($r['returns']): ?><p>Принято возвратов · <?= $r['returns'] ?> шт. на <?= cm_rub($r['refund']) ?>. Из них снова на складе · <?= $r['restock'] ?> шт.</p><?php endif ?>
<?php if(count($r['aliases'])>1): ?><small>Артикулы за период · <?= h(implode(', ',array_keys($r['aliases']))) ?></small><?php endif ?>
<div class="cm-actions">
<a href="<?= $link(['detail'=>$id,'page'=>$page]) ?>">Заказы и расходы</a>
<?php if(isset($labels[$id]))foreach($r['channels'] as $key=>$_): ?>
<a href="<?= h(cm_page('cost').'?'.http_build_query(['sku'=>$labels[$id]['sku'],'channel'=>$key])) ?>">Рассчитать цену · <?= h($channels[$key]??$key) ?></a>
<?php endforeach ?>
</div></details>
</td></tr>
<?php endforeach ?></tbody></table>
<?php if($pages>1): ?><nav class="cm-row" aria-label="Артикулы отчёта">
<?php if($page>1): ?><a href="<?= $link(['page'=>$page-1]) ?>">← Назад</a><?php endif ?>
<span><?= $page ?> из <?= $pages ?></span><?php if($page<$pages): ?><a href="<?= $link(['page'=>$page+1]) ?>">Дальше →</a><?php endif ?>
</nav><?php endif ?>
</section>
