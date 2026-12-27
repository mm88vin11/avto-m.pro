<?php
if(!defined('AVTOM'))exit;

$review=$result['statement'];
$sum=['in'=>0,'out'=>0];
foreach($review['input'] as $line)$sum[$line['sign']]+=cm_cents($line['actual'],CM_CF_MAX);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Сверка платежей</h2><a href="?cash=register">К списку операций</a></div>
<?php if(isset($review['saved'])): ?>
<p>Сохранено платежей · <?= $review['saved'] ?>. Для остальных строк проверьте замечания ниже.</p>
<?php else: ?>
<p>Готово к сверке · <?= count($review['input']) ?>. Поступления по файлу · <?= cm_rub($sum['in']) ?>. Списания · <?= cm_rub($sum['out']) ?>.</p>
<?php endif ?>
<?php if($review['skip']): ?>
<h3>Пропущено · <?= count($review['skip']) ?></h3>
<?php foreach($review['skip'] as $n=>$why): ?>
<div class="cm-row"><b>Строка <?= $n ?></b><span><?= h($why) ?></span></div>
<?php endforeach ?>
<?php endif ?>
<?php if($review['input']): ?>
<?= cm_form('cf_import',['key'=>$review['key']],'cm-stack') ?>
<table class="biz-figures"><thead><tr><th>Включить</th><th>Платёж</th><th>Операция</th><th>По плану</th><th>По выписке</th></tr></thead>
<tbody>
<?php foreach($review['input'] as $n=>$line): ?>
<tr><td data-title="Включить"><?= cm_check("lines[$n]","Строка $n",true) ?></td>
<td data-title="Платёж"><span><?= h($line['title']) ?><small>№<?= $line['id'] ?> · <?= $line['sign']==='in'?'Приход':'Расход' ?></small></span></td>
<td data-title="Операция"><span><?= h($line['document']) ?><small><?= date('d.m.Y',cm_fin_date($line['paid'])) ?></small></span></td>
<td data-title="По плану"><?= cm_rub($line['amount']) ?></td>
<td data-title="По выписке"><span><b><?= cm_rub(cm_cents($line['actual'],CM_CF_MAX)) ?></b>
<?php if($line['note']!==''): ?><small><?= h($line['note']) ?></small><?php endif ?></span></td></tr>
<?php endforeach ?>
</tbody></table>
<?= cm_check('confirm','Сверил отмеченные суммы и номера операций по выписке',false,true) ?>
<div class="cm-actions"><?= cm_button('Подтвердить выбранные платежи') ?><a href="?cash=register">Отмена</a></div>
</form>
<?php endif ?>
</section>
