<?php
if(!defined('AVTOM'))exit;
$period=cm_fin_period($_GET);
$data=cm_perf_compare($period);
$filter=['from'=>date('Y-m-d',$period['from']),'to'=>date('Y-m-d',$period['to']-1),'channel'=>$period['channel']];
$href=static fn(array $v=[])=>h(cm_page('finance').'?'.http_build_query($v+$filter));
$a=$data['now'];$b=$data['past'];$delta=$a['profit']!==null&&$b['profit']!==null?$a['profit']-$b['profit']:null;
$number=static function(string $key,$v):string {
    if($v===null)return '—';
    if(in_array($key,['orders','cancelled','open','margin','missing','losses'],true))return str_replace('.',',',(string)$v).($key==='margin'?'%':'');
    return cm_rub($v);
};
?>
<form method="get" class="cm-grid biz-filters biz-period">
<?= cm_hidden('compare',1).cm_field('from','Дата начала',$filter['from'],'date').cm_field('to','Дата окончания',$filter['to'],'date')
    .cm_select('channel','Магазин',[''=>'Все магазины']+$channels,$filter['channel']).cm_button('Сравнить периоды') ?>
</form>
<section class="cm-sheet">
<div class="cm-row"><h2>Как изменилась прибыль</h2><a href="<?= $href(['fin_export'=>'compare']) ?>">Скачать сравнение CSV</a></div>
<p>Сравниваем полученные заказы со своего склада по дате создания за два равных периода. Возвраты уже вычтены из выручки.</p>
<?php if($period['channel']!==''): ?><small>Общие расходы без привязки к магазину учтены только при выборе всех магазинов.</small><?php endif ?>
<div class="biz-report">
<div><small>Текущий период</small><strong><?= cm_rub($a['profit']) ?></strong><small><?= cm_perf_dates($period) ?></small></div>
<div><small>Предыдущий период</small><strong><?= cm_rub($b['profit']) ?></strong><small><?= cm_perf_dates($data['then']) ?></small></div>
<div><small>Изменение прибыли</small><strong class="<?= $delta!==null&&$delta<0?'cm-negative':'' ?>"><?= cm_perf_signed($delta) ?></strong><small>После общих расходов</small></div>
<div><small>Заказы с убытком</small><strong><?= $a['losses'] ?></strong><small>До общих расходов</small></div>
</div>
<div class="cm-row"><span>Сверено по документам · <?= $a['settled'] ?> из <?= $a['orders'] ?></span><span>За прошлый период · <?= $b['settled'] ?> из <?= $b['orders'] ?></span></div>
<?php if($a['estimate']+$b['estimate']): ?>
<small>Заказов с расчётными затратами за оба периода — <?= $a['estimate']+$b['estimate'] ?>. До сверки прибыль предварительная.</small>
<?php endif ?>
<?php foreach([[$a,$period],[$b,$data['then']]] as [$row,$periodRow]): if(!$row['missing'])continue; ?>
<div class="cm-row"><span><?= cm_perf_dates($periodRow) ?> · не хватает расходов. Итоговая прибыль скрыта.</span>
<a class="cm-button" href="<?= $href(['basis'=>'incomplete','from'=>date('Y-m-d',$periodRow['from']),'to'=>date('Y-m-d',$periodRow['to']-1)]) ?>#orders">Проверить заказы · <?= $row['missing'] ?></a></div>
<?php endforeach ?>
<?php if($data['bridge']): $maxImpact=max(array_map('abs',$data['bridge'])); ?>
<h3>Что повлияло на результат</h3>
<?php foreach($data['bridge'] as $name=>$effect): ?>
<div class="perf-bridge"><span><?= h($name) ?></span>
<meter min="0" max="<?= $maxImpact ?>" value="<?= abs($effect) ?>" aria-label="<?= h($name) ?>" aria-valuetext="<?= cm_perf_signed($effect) ?>" class="<?= $effect<0?'perf-minus':'' ?>"></meter>
<strong class="<?= $effect<0?'cm-negative':'' ?>"><?= cm_perf_signed($effect) ?></strong></div>
<?php endforeach ?>
<small>Плюс означает рост прибыли. При снижении расходов разница также показана со знаком плюс.</small>
<?php elseif($delta===0): ?>
<p><?= $a['orders']+$b['orders']?'Результат за оба периода совпал.':'За оба периода нет полученных заказов. Измените даты или выберите другой магазин.' ?></p>
<?php endif ?>
<details><summary>Все показатели, включая средний и медианный чек</summary>
<table><thead><tr><th>Показатель</th><th>Сейчас</th><th>Ранее</th></tr></thead><tbody>
<?php foreach(cm_perf_metrics() as $key=>$label): ?>
<tr><td data-title="Показатель"><?= $label ?></td><td data-title="Сейчас"><?= $number($key,$a[$key]) ?></td><td data-title="Ранее"><?= $number($key,$b[$key]) ?></td></tr>
<?php endforeach ?></tbody></table>
<small>Оба показателя чека включают плату за доставку. В медиане разовый крупный заказ меньше влияет на итоговое значение.</small>
</details>
</section>
<section class="cm-sheet">
<div class="cm-row"><h2>Расходы по расчёту и документам</h2><a href="<?= $href(['report'=>0]) ?>">Сверить с площадкой</a></div>
<?php if(!$a['matched']): ?>
<p>Пока нет сопоставимых заказов. Нужны расчёт на момент продажи и подтверждённые расходы по этому же заказу. Заказы с возвратами в сравнение расходов не входят.</p>
<?php else: ?>
<p>Заказов с исходным расчётом и документами без возврата — <?= $a['matched'] ?>.
<?= $a['overrun']===0?'Сумма расходов совпала с расчётом.':('По документам расходы '.($a['overrun']>0?'выше':'ниже').' расчёта на '.cm_rub(abs($a['overrun'])).'.') ?></p>
<table><thead><tr><th>Статья</th><th>Расчёт</th><th>По документам</th><th>Разница расходов</th></tr></thead><tbody>
<?php foreach(CM_REAL as $key=>$label): $amount=$a['actual'][$key]-$a['plan'][$key]; ?>
<tr><td data-title="Статья"><?= $label ?></td><td data-title="Расчёт"><?= cm_rub($a['plan'][$key]) ?></td>
<td data-title="По документам"><?= cm_rub($a['actual'][$key]) ?></td><td data-title="Разница расходов" class="<?= $amount>0?'cm-negative':'' ?>"><?= cm_perf_signed($amount) ?></td></tr>
<?php endforeach ?></tbody></table>
<?php if($a['deltas']): ?>
<details><summary>Крупнейшие расхождения · <?= count($a['deltas']) ?></summary>
<?php foreach($a['deltas'] as $row): ?>
<div class="cm-row"><a href="?sale=<?= $row['id'] ?>">Заказ №<?= $row['id'] ?></a>
<span><?= CM_REAL[$row['driver']].' '.cm_perf_signed($row['driverDelta']) ?></span><b>Всего <?= cm_perf_signed($row['change']) ?></b></div>
<?php endforeach ?>
</details>
<?php endif;endif ?>
</section>
<?php if($a['worst']): ?>
<section class="cm-sheet">
<div class="cm-row"><h2>Убыточные заказы · <?= $a['losses'] ?></h2><strong class="cm-negative"><?= cm_rub($a['loss']) ?></strong></div>
<small>По известным затратам до общих расходов. Показано до 30 самых крупных убытков. Откройте заказ для сверки.</small>
<?php foreach($a['worst'] as $row): ?>
<div class="cm-row"><a href="?sale=<?= $row['id'] ?>">№<?= $row['id'].' · '.h($channels[$row['channel']]??$row['channel']) ?></a>
<span><?= cm_fin_basis($row) ?></span><b><?= cm_rub($row['profit']) ?></b></div>
<?php endforeach ?></section>
<?php endif ?>
<a href="<?= $href() ?>">← К доходам и расходам</a>
