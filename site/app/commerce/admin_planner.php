<?php
if(!defined('AVTOM'))exit;

$shops=cm_channels_list();
$baseArgs=['sku'=>$sku,'channel'=>$channel,'plan'=>1];
$href=fn($v=[])=>h(cm_page('cost').'?'.http_build_query($v+$baseArgs));
$previous=null;
if(!empty($_GET['saved'])){
    $previous=q_one('SELECT * FROM cm_scenario WHERE id=? AND product=? AND channel=?',[(int)$_GET['saved'],$pid,$channel]);
    cm_require($previous,'Такого плана нет у этого магазина. Вернитесь к расчёту по артикулу.');
}
$args=$previous?cm_plan_print(json_decode($previous['params'],true)):$_GET;
$days=cm_int($_GET['days']??30,1,180);
$trend=cm_plan_trend($pid,$channel,$days);
try{
    $params=cm_plan_read($args);
    $matrix=cm_plan_matrix($pid,$channel,$params);
    $selected=$matrix['result'][$channel];
    $calc=$selected['calc']??null;
    $paramsText=cm_plan_print($params);
}catch(DomainException $e){
    $matrix=$calc=null;$paramsText=[];
    echo '<p class="cm-warning" role="alert">'.h($e->getMessage()).'</p>';
}
?>
<div class="cm-row"><a href="<?= h(cm_page('cost').'?'.http_build_query(['sku'=>$sku,'channel'=>$channel])) ?>">← К тарифам и закупке</a>
<a href="<?= $href() ?>">Сбросить сценарий</a></div>
<section class="cm-sheet">
<div class="cm-row"><h2>План продаж</h2><span><?= h($shops[$channel]) ?></span></div>
<p>Задайте условия партии. Сравнение использует сохранённые тарифы каждого магазина. Цены на витрине и площадках останутся прежними.</p>
<form method="get" class="cm-stack">
<?= cm_hidden('sku',$sku).cm_hidden('plan',1).cm_hidden('days',$days) ?>
<div class="biz-fields">
<?= cm_select('channel','Основной магазин',$shops,$channel) ?>
<?= cm_field('quantity','Продажи, шт.',$args['quantity']??1,'number',true,'min="1" max="100000"') ?>
<?= cm_field('scenario_price','Единая цена до скидки, ₽',$args['scenario_price']??'','money',false,'placeholder="Цена каждого магазина"') ?>
<?= cm_field('discount','Скидка продавца, %',$args['discount']??0,'money',false) ?>
</div>
<div class="biz-fields">
<?= cm_field('growth','Рост закупки, %',$args['growth']??0,'money',false) ?>
<?= cm_field('extra','Доп. реклама, % выручки',$args['extra']??0,'money',false) ?>
<?= cm_field('overhead','Расходы на партию, ₽',$args['overhead']??0,'money',false) ?>
<?= cm_field('objective','Цель по прибыли, ₽',$args['objective']??0,'money',false) ?>
</div>
<div class="cm-row"><small>Общие расходы партии учитываются один раз. Незаполненная цена означает сравнение по текущим ценам магазинов.</small><?= cm_button('Сравнить результат') ?></div>
</form></section>
<?php if($matrix): ?>
<section class="cm-sheet">
<div class="cm-row"><h2>Результат партии</h2><span><?= $params['quantity'] ?> шт. · <?= h($shops[$channel]) ?></span></div>
<?php if($previous): $old=json_decode($previous['result'],true)['calc']; ?>
<div class="cm-row"><span>В плане «<?= h($previous['title']) ?>» от <?= cm_time($previous['created']) ?></span>
<strong><?= cm_rub($old['profit']) ?> прибыли</strong><?php if($calc): ?><span>Изменение · <?= cm_rub($calc['profit']-$old['profit']) ?></span><?php endif ?></div>
<small>Показан пересчёт сохранённых условий по свежим данным. Исходная версия остаётся в истории.</small>
<?php endif ?>
<?php if(!$calc): ?>
<p><?= h($selected['why']) ?> <a href="<?= $costUrl(['sku'=>$sku]) ?>">Проверить расчёт</a></p>
<?php else: ?>
<div class="biz-report">
<?php foreach(['revenue'=>'Выручка','invested'=>'Закупка партии','profit'=>'Прибыль','margin'=>'Маржа'] as $key=>$caption): ?>
<div><small><?= $caption ?></small><strong data-plan-total="<?= $key ?>" class="<?= $calc[$key]<0?'cm-negative':'' ?>"><?= $key==='margin'?str_replace('.',',',$calc[$key]).'%':cm_rub($calc[$key]) ?></strong></div>
<?php endforeach ?>
</div>
<?php if($calc['sensitive']): ?><p class="cm-warning">Расходы рассчитаны для цены <?= cm_rub($calc['basis']) ?>. Для точного сравнения обновите тариф.</p><?php endif ?>
<?php if(!$calc['meets']): ?><p class="cm-warning">До цели по прибыли не хватает <?= cm_rub($params['target']-$calc['profit']) ?>.</p><?php endif ?>
<?php if($calc['short']): ?><p class="cm-warning">Для плана не хватает <?= $calc['short'] ?> шт. на своём складе. <a href="/admin/commerce/purchase?q=<?= rawurlencode($sku) ?>">Проверить закупку</a></p><?php endif ?>
<div class="cm-row"><span>После скидки за штуку</span><b><?= cm_rub($calc['net']) ?></b></div>
<div class="cm-row"><span>Прибыль за штуку до общих расходов</span><b><?= cm_rub($calc['unit']['profit']) ?></b></div>
<div class="cm-row"><span>Цена до скидки, чтобы получить <?= cm_rub($params['target']) ?> за партию</span><b><?= $calc['required']===null?($calc['basis']?'Нужен тариф для новой цены':'Выше лимита'):cm_rub($calc['required']) ?></b></div>
<?php if($calc['volume']===null): ?>
<p>Каждая продажа уменьшает итог. Снизьте затраты или поднимите цену до увеличения объёма.</p>
<?php elseif($calc['volume']): ?><div class="cm-row"><span>Продажи для покрытия расходов и цели при текущей скидке</span><b><?= $calc['volume'] ?> шт.</b></div><?php endif ?>
<div class="cm-row"><span>Скидка с учётом наценки, целевой маржи и выбранной медианы</span><b><?= $calc['maxPct']===null?($calc['basis']?'Нужен тариф после скидки':'Цена уже ниже порога'):'до '.str_replace('.',',',cm_decimal($calc['maxPct'])).'%' ?></b></div>
<small>Порог скидки рассчитан для одной продажи. Расходы партии и цель по прибыли учитываются отдельно, в расчёте всей партии.</small>
<details><summary>На что уйдёт выручка</summary>
<?php
$unit=$calc['unit'];$n=$params['quantity'];
foreach(['Закупка'=>$calc['invested'],'Затраты на единицу без возвратов'=>($unit['fixed']-$unit['reserve'])*$n,
'Резерв на возвраты'=>$unit['reserve']*$n,'Процентные удержания'=>$unit['variable']*$n,'Расходы партии'=>$params['overhead']] as $label=>$money)
    echo '<div class="cm-row"><span>'.h($label).'</span><b>'.cm_rub($money).'</b></div>';
?></details>
<?= cm_form('plan_save',['id'=>$pid,'channel'=>$channel,'digest'=>$matrix['digest'],'nonce'=>cm_id()]+$paramsText,'cm-actions')
    .cm_field('title','Название для истории','','text',true,'maxlength="80"').cm_end('Сохранить сценарий',false) ?>
<?php endif ?>
</section>
<section class="cm-sheet">
<h2>Сравнение магазинов</h2>
<p class="cm-quiet">Каждая строка показывает продажу всей партии через один магазин. Суммы разных строк не складываются. Доступный остаток общий.</p>
<table><thead><tr><th>Магазин</th><th>Цена со скидкой</th><th>Закупка за штуку</th><th>Прибыль партии</th><th>Маржа</th></tr></thead>
<tbody>
<?php foreach($matrix['result'] as $key=>$item): $x=$item['calc']??null; ?>
<tr><td data-title="Магазин"><a href="<?= $href(['channel'=>$key]+$paramsText) ?>"><?= h($item['label']) ?></a>
<?php if(in_array($key,$matrix['best'],true)): ?><small>Наибольшая прибыль</small><?php endif ?>
<?php if(!empty($x['sensitive'])): ?><small>Обновите тариф</small><?php endif ?></td>
<?php if($x): ?>
<td data-title="Цена со скидкой"><?= cm_rub($x['net']) ?></td><td data-title="Закупка за штуку"><?= cm_rub($x['cost']) ?></td>
<td data-title="Прибыль партии" class="<?= $x['profit']<0?'cm-negative':'' ?>"><?= cm_rub($x['profit']) ?></td>
<td data-title="Маржа"><?= str_replace('.',',',$x['margin']) ?>%</td>
<?php else: ?><td colspan="4" data-title="Для расчёта"><?= h($item['why']) ?> <a href="<?= $costUrl(['channel'=>$key,'sku'=>$sku]) ?>">Открыть условия</a></td><?php endif ?>
</tr>
<?php endforeach ?></tbody></table>
</section>
<?php endif ?>
<?php $saved=q_all('SELECT * FROM cm_scenario WHERE product=? AND channel=? AND archived IS NULL ORDER BY id DESC LIMIT 30',[$pid,$channel]);if($saved): ?>
<section class="cm-sheet"><h2>Сохранённые сценарии</h2>
<?php foreach($saved as $plan): $snap=json_decode($plan['result'],true)['calc']; ?>
<div class="cm-row"><div><a href="<?= $href(['saved'=>$plan['id']]) ?>"><?= h($plan['title']) ?></a>
<small><?= cm_time($plan['created']).' · '.h($plan['actor']) ?></small></div><span>Прибыль <?= cm_rub($snap['profit']) ?></span>
<?= cm_form('plan_archive',['id'=>$pid,'channel'=>$channel,'saved'=>$plan['id']],'').cm_end('Убрать в архив',false) ?></div>
<?php endforeach ?></section>
<?php endif ?>
<section class="cm-sheet">
<div class="cm-row"><h2>История цен</h2><div class="cm-actions">
<?php foreach([7,30,90,180] as $v)echo '<a class="cm-button'.($days===$v?' cm-primary':'').'" href="'.$href(['days'=>$v]+$paramsText).'">'.$v.' дней</a>'; ?>
</div></div>
<p class="cm-quiet">Дневные значения появляются при работе обработчика и сохранении расчёта. Медиана за период считается только за дни с данными.</p>
<?php if(!$trend['stats']): ?><p>По этому товару ещё нет дневных значений. Сохраните расчёт для выбранного магазина.</p>
<?php else: $titles=['current'=>'Цена магазина','median'=>'Медиана площадок','cost'=>'Закупка','safe_price'=>'Рекомендация']; ?>
<div class="biz-report"><?php foreach($titles as $field=>$label): $s=$trend['stats'][$field]??null;if(!$s)continue; ?>
<div><small><?= $label ?></small><strong><?= cm_rub($s['last']) ?></strong>
<small><?= $s['n']>1?'Изменение за период · '.cm_rub($s['change']):'Первое значение' ?></small>
<small>Медиана · <?= cm_rub($s['middle']) ?> за <?= $s['n'] ?> дн.</small>
</div>
<?php endforeach ?></div>
<?php if(count($trend['rows'])>1)cm_plan_graph($trend); ?>
<details><summary>Данные по дням</summary><table><thead><tr><th>Дата</th><?php foreach($titles as $t)echo '<th>'.$t.'</th>'; ?></tr></thead>
<tbody><?php foreach(array_reverse($trend['rows']) as $line): ?>
<tr><td data-title="Дата"><?= date('d.m.y',$line['day']) ?></td>
<?php foreach($titles as $key=>$t)echo '<td data-title="'.$t.'">'.cm_rub($line[$key]).'</td>'; ?></tr>
<?php endforeach ?></tbody></table></details>
<?php endif ?></section>
