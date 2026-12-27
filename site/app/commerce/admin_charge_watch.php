<?php
if(!defined('AVTOM'))exit;

$report=cm_watch_totals($r,$_GET);
$link=static fn(array $v=[])=>h('?'.http_build_query($v+['report'=>$id,'compare_fees'=>1,'change'=>$report['mode']]));
$counts=$report['counts'];
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Сверка удержаний по заказам</h2><a href="?report=<?= $id ?>">Все строки отчёта</a></div>
<p>По каждому заказу сравниваем статьи из этого отчёта с подтверждёнными расходами. Если сверки ещё не было, используем расчёт на дату продажи.</p>
<div class="biz-report biz-watch-grid">
<div><small>Сопоставлено заказов</small><strong><?= $report['compared'] ?> из <?= array_sum($counts) ?></strong></div>
<div><small>Удержано сверх расчёта</small><strong><?= cm_rub($report['compared']?$report['extra']:null) ?></strong></div>
<div><small>Удержано меньше расчёта</small><strong><?= cm_rub($report['compared']?$report['saved']:null) ?></strong></div>
<div><small>Возможен убыток</small><strong><?= $report['compared']?$report['negative']:'—' ?></strong><small>заказов в этом сценарии</small></div>
</div>
<?php if(!empty($counts['manual'])||!empty($counts['credit'])||!empty($counts['missing'])): ?>
<p class="cm-notice">Не вошли в суммы заказы без расчёта, с неразобранными статьями и корректировками. Их можно открыть по фильтру ниже.</p>
<?php endif ?>
<?php if($report['details']): ?>
<details><summary>Сравнить статьи расходов</summary>
<table><thead><tr><th>Статья</th><th>Заказов</th><th>По учёту</th><th>В отчёте</th><th>Разница</th></tr></thead><tbody>
<?php foreach($report['details'] as $bucket=>$row): ?>
<tr><td data-title="Статья"><?= CM_REAL[$bucket] ?></td><td data-title="Заказов"><?= $row['qty'] ?></td>
<td data-title="По учёту"><?= cm_rub($row['ref']) ?></td><td data-title="В отчёте"><?= cm_rub($row['amount']) ?></td>
<td data-title="Разница"><?= cm_perf_signed($row['amount']-$row['ref']) ?></td></tr>
<?php endforeach ?>
</tbody></table>
</details>
<?php endif ?>
<small>Суммы выше относятся ко всему отчёту. Строки без связи с заказом остаются в исходной таблице. Отчёты за пересекающиеся даты нельзя складывать.</small>
</section>
<section class="cm-sheet">
<form method="get" class="cm-actions">
<?= cm_hidden('report',$id).cm_hidden('compare_fees',1) ?>
<?php $choices=['all'=>'Все заказы · '.array_sum($counts)];
foreach(CM_WATCH_STATE as $k=>$label)if($counts[$k]||$report['mode']===$k)$choices[$k]=$label.' · '.$counts[$k]; ?>
<?= cm_select('change','Результат сверки',$choices,$report['mode']) ?>
<?= cm_button('Найти заказы') ?>
<?php if($report['matches']): ?><a class="cm-button" href="<?= $link(['watch_export'=>1]) ?>">Скачать сверку CSV</a><?php endif ?>
</form>
<p>В столбце «Если учесть отчёт» показана прибыль при замене только указанных статей. Остальные затраты остаются прежними. Проверьте полноту удержаний перед сохранением расходов в заказе.</p>
<?php if(!$report['selected']): ?>
<p>Подходящих заказов нет. Проверьте фильтр или откройте исходные строки.</p>
<?php else: ?>
<table class="biz-watch-table">
<thead><tr><th>Заказ</th><th>Удержания</th><th>Разница</th><th>Если учесть отчёт</th><th>Действие</th></tr></thead>
<tbody>
<?php foreach($report['selected'] as $line): $num=$line['sale']; ?>
<tr>
<td data-title="Заказ"><a href="/admin/commerce/orders?id=<?= $num ?>">№<?= $num ?></a><small><?= CM_WATCH_STATE[$line['reason']] ?></small></td>
<td data-title="Удержания">
<?php if($line['items']): ?>
<details><summary><?= $line['reported']===null?'Проверить строки':cm_rub($line['reported']) ?></summary>
<?php foreach($line['items'] as $k=>$entry): ?><p><?= CM_REAL[$k] ?> · <?= cm_rub($entry['value']) ?></p><small>По учёту <?= cm_rub($entry['reference']) ?></small><?php endforeach ?>
</details>
<?php else: ?>—<?php endif ?>
<?php if($line['unknown']): ?><small>Уточнить строк · <?= $line['unknown'] ?></small><?php endif ?>
</td>
<td data-title="Разница"><b class="<?= $line['delta']>0?'cm-negative':'' ?>"><?= cm_perf_signed($line['delta']) ?></b>
<?php if($line['planned']!==null): ?><small><?= $line['basis']==='actual'?'Документы':'Расчёт' ?> · <?= cm_rub($line['planned']) ?></small><?php endif ?></td>
<td data-title="Если учесть отчёт"><strong class="<?= $line['impact']<0?'cm-negative':'' ?>"><?= cm_rub($line['impact']) ?></strong>
<?php if($line['margin']!==null): ?><small>Маржа <?= h(number_format($line['margin'],2,',',' ')) ?>%</small><?php endif ?></td>
<td data-title="Действие">
<?php if($line['reason']==='open'): ?><a href="/admin/commerce/orders?id=<?= $num ?>">Открыть заказ</a>
<?php elseif($line['reason']==='manual'): ?><a href="?report=<?= $id ?>&amp;filter=unknown">Уточнить статью</a>
<?php else: ?><a href="?sale=<?= $num ?>&amp;source=<?= $id ?>">Сверить расходы</a><?php endif ?>
</td></tr>
<?php endforeach ?>
</tbody></table>
<?php endif ?>
<nav class="cm-row" aria-label="Страницы сверки">
<?php if($report['page']>1): ?><a href="<?= $link(['page'=>min($report['page']-1,$report['pages'])]) ?>">← Назад</a><?php endif ?>
<span>Найдено заказов · <?= $report['matches'] ?></span>
<?php if($report['page']<$report['pages']): ?><a href="<?= $link(['page'=>$report['page']+1]) ?>">Далее →</a><?php endif ?>
</nav>
</section>
