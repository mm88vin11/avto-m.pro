<?php
if(!defined('AVTOM'))exit;

$review=$result['rates'];
$channel=$review['channel'];$mode=$review['mode'];
$how=CM_RATE_MODE[$mode];
$number=count($review['ready']);$skip=count($review['skip']);
$back=$costUrl(array_intersect_key($_GET,array_flip(['brand','category','status','all','rate_state','q','page'])));
?>
<section class="cm-sheet">
<div class="cm-row"><h2><?= $how ?></h2><a href="<?= $back ?>">Вернуться к выбору</a></div>
<strong><?= h($ch[$channel]) ?> · Подходит <?= $number ?> из <?= $number+$skip ?></strong>
<?php if($mode==='off'): ?>
<p>Будущие проверки остановятся. Сохранённые тарифы останутся в расчётах.</p>
<?php else: ?>
<p>Запросы пройдут через очередь после подключения обмена. Площадка получит только запрос тарифа. Цены и остатки останутся прежними.</p>
<p><?= match(explode('.',$channel)[0]){
    'ozon'=>'В расчётах обновятся комиссия и логистика FBS.',
    'wb'=>'В расчётах обновится комиссия FBS по предмету.',
    'ym'=>'В расчёты попадёт сумма услуг по пробной цене. Комиссия и эквайринг обнулятся, поскольку они уже учтены в общей сумме.'
} ?></p>
<?php if($mode==='once'): ?><small>Если для товара уже включена ежедневная проверка, она продолжит работать.</small><?php endif ?>
<?php endif ?>
<?php if($number): ?>
<?= cm_form('rates_apply',['rate_key'=>$result['rate_key']],'cm-stack')
.cm_check('confirm','Проверил магазин, товары и условия',false,true)
.cm_end($how.' · '.$number,true) ?>
<details <?= $number<=15?'open':'' ?>><summary>Какие товары войдут · <?= $number ?></summary>
<?php foreach($review['ready'] as $item): $input=$item['preset']; ?>
<div class="cm-row"><div><b><?= h($item['sku']) ?></b><small><?= h($item['title']) ?></small></div>
<?php if($input): ?>
<span><?= h(isset($input['offer'])?'Ozon · '.$input['offer']:'Категория · '.$input['category']) ?>
<?php if(str_starts_with($channel,'ym.')): ?><small><?= cm_rub(cm_cents($item['basis'])) ?> · <?= h(CM_TARIFF_SCHEDULE[$item['cycle']]) ?></small><?php endif ?></span>
<?php endif ?></div>
<?php endforeach ?>
</details>
<?php endif ?>
</section>
<?php if($skip): ?>
<section class="cm-sheet">
<h2>Пропущено · <?= $skip ?></h2>
<?php $groups=[];foreach($review['skip'] as $s)$groups[$s['note']][]=$s; ?>
<?php foreach($groups as $note=>$items): ?>
<details <?= $skip<=15?'open':'' ?>><summary><?= h($note) ?> · <?= count($items) ?></summary>
<?php foreach($items as $x): ?>
<div class="cm-row"><a href="<?= $costUrl(['sku'=>$x['sku']]) ?>"><?= h($x['sku']) ?></a><small><?= h($x['title']) ?></small></div>
<?php endforeach ?></details>
<?php endforeach ?>
</section>
<?php endif ?>
