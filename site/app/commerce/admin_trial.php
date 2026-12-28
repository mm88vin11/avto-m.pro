<?php
if(!defined('AVTOM'))exit;
require_once __DIR__.'/trial.php';
cm_require(is_owner(),'Раздел доступен владельцу.');
$report=null;$problem='';$rows=[['sku'=>'','quantity'=>1]];
try{
    $input=$_GET;
    $names=$input['article']??null;$qty=$input['quantity']??null;
    if(is_array($names)&&array_is_list($names)&&is_array($qty)&&array_is_list($qty)
       &&count($names)===count($qty)&&count($names)>=1&&count($names)<=CM_TRIAL_LIMIT){
        if(isset($input['drop'])&&count($names)>1){
            $i=cm_int($input['drop'],0,count($names)-1);
            array_splice($input['article'],$i,1);
            array_splice($input['quantity'],$i,1);
        }
        // Preserve the other editable lines even if a single quantity is invalid.
        $rows=[];
        foreach($input['article'] as $i=>$name){
            $value=$input['quantity'][$i];
            $rows[]=['sku'=>is_scalar($name)?mb_substr((string)$name,0,150):'',
                'quantity'=>is_scalar($value)?mb_substr((string)$value,0,12):''];
        }
    }
    $rows=cm_trial_input($input);
    if(isset($input['add'])&&count($rows)<CM_TRIAL_LIMIT)$rows[]=['sku'=>'','quantity'=>1];
    elseif(!isset($input['drop'])&&isset($input['article']))$report=cm_trial_snapshot($rows);
}catch(DomainException $e){$problem=$e->getMessage();}
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Пробная продажа</h2><a href="<?= cm_page('stock') ?>">Найти артикул</a></div>
<p>Посмотрите, что останется после продажи и отмены. Заказ не создаётся, склад и объявления не изменятся.</p>
<form method="get" class="cm-stack" id="trial-form">
<?= cm_hidden('section','trial') ?>
<button type="submit" hidden aria-hidden="true" tabindex="-1">Рассчитать остатки</button>
<?php foreach($rows as $i=>$r): ?>
<div class="trial-line<?= count($rows)>1?' trial-multi':'' ?>">
<?= cm_field('article[]','Артикул'.(count($rows)>1?' '.($i+1):''),$r['sku'],'text',false,'maxlength="150" autocomplete="off"') ?>
<?= cm_field('quantity[]','Штук',$r['quantity'],'number',true,'min="1" max="99" inputmode="numeric"') ?>
<?php if(count($rows)>1): ?>
<button class="cm-button" type="submit" name="drop" value="<?= $i ?>" formnovalidate aria-label="Убрать строку <?= $i+1 ?>" title="Убрать строку <?= $i+1 ?>"><span>Убрать</span><svg width="18" height="18" viewBox="0 0 20 20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M5 5l10 10M15 5L5 15"/></svg></button>
<?php endif ?>
</div>
<?php endforeach ?>
<div class="cm-actions">
<?= cm_button('Рассчитать остатки') ?>
<?php if(count($rows)<CM_TRIAL_LIMIT): ?><?= cm_button('Добавить позицию',false,'name="add" value="1"') ?><?php endif ?>
<a href="?section=trial">Сбросить</a>
</div>
</form>
<?php if($problem): ?><p role="alert" class="cm-warning"><?= h($problem) ?></p><?php endif ?>
</section>
<?php if(!$report)return; ?>
<div id="trial-result">
<section class="cm-sheet">
<div class="cm-row">
<h2><?= $report['issues']?'Что проверить перед продажей':'Товара хватает' ?></h2>
<span>Расчёт на <?= cm_time(time()) ?></span>
</div>
<?php foreach($report['issues'] as [$issue,$url,$label]): ?>
<div class="cm-row cm-warning"><span><?= h($issue) ?></span><?php if($url): ?><a href="<?= h($url) ?>"><?= h($label) ?></a><?php endif ?></div>
<?php endforeach ?>
<?php foreach($report['lines'] as $item): ?>
<div class="cm-row"><div><b><?= h($item['sku']) ?></b> · <?= h($item['title']) ?></div>
<span><?= $item['count'] ?> шт. <?= $item['price']?'× '.cm_rub($item['price']):'· нет цены' ?></span></div>
<?php endforeach ?>
<div class="cm-row"><strong>По ценам сайта без доставки и промокода</strong><b><?= $report['sum']!==null?cm_rub($report['sum']):'Нужны цены' ?></b></div>
<?php if(!$report['online']): ?><p>Оформление на сайте выключено. <a href="?section=general">Проверить настройки сайта</a></p><?php endif ?>
</section>
<section class="cm-sheet">
<h2>Свободный остаток</h2>
<p><?= $report['stockOK']?'Показан расчёт при полном резерве заказа и его отмене до отгрузки. Повторное получение того же заказа не спишет детали ещё раз.':'Для полного заказа не хватает деталей. Пока он не собран, частичное списание не планируется.' ?></p>
<div class="trial-stock" role="table" aria-label="Свободный остаток в штуках">
<div class="trial-head" role="row"><span role="columnheader">Товар</span><span role="columnheader">Сейчас</span><span role="columnheader">Продажа</span><span role="columnheader">Отмена</span></div>
<?php foreach($report['changes'] as $row): ?>
<div role="row" class="trial-record">
<div role="rowheader"><a href="<?= h(cm_wh_url('stock',['sku'=>$row['sku']])) ?>"><?= h($row['sku']) ?></a>
<small><?= $row['type'] ?><?= $row['selected']?' · в заказе':' · связан с заказом' ?><?= isset($row['use'])?' · нужно '.$row['use'].' шт.':'' ?><?= !empty($row['buffer'])?' · запас '.$row['buffer'].' шт.':'' ?></small></div>
<span role="cell"><small>Сейчас</small><?= $row['before']??'—' ?></span>
<strong role="cell"><small>Продажа</small><?= $row['after']??'—' ?></strong>
<span role="cell"><small>Отмена</small><?= $row['after']!==null?$row['before']:'—' ?></span>
</div>
<?php endforeach ?>
</div>
<small>Комплекты расходуют те же детали, что и поштучная продажа. Их количество нельзя прибавлять к общему запасу.</small>
</section>
<section class="cm-sheet">
<div class="cm-row"><h2>Остатки по магазинам</h2><a href="<?= cm_page('inventory') ?>">Сверить с площадкой</a></div>
<p><?= $report['net']?'Состояние очереди · '.h($report['health']['title']).'.':'Внешний обмен выключен.' ?> Здесь показаны настройки сайта. Фактические остатки площадок нужно сверить отдельно.</p>
<?php foreach($report['absent'] as $sku): ?>
<div class="cm-row"><b><?= h($sku) ?></b><span>Нет привязок к магазинам</span><a href="<?= h(cm_wh_url('stock',compact('sku'))) ?>">Проверить привязки</a></div>
<?php endforeach ?>
<?php foreach($report['destinations'] as $d): ?>
<div class="cm-row">
<div><b><?= h($d['shop']) ?></b> · <?= h($d['sku']) ?><small><?= h($d['note']) ?></small></div>
<?php if($d['state']==='linked'&&$d['value']!==null): ?><strong>По расчёту <?= $d['value'] ?> шт.</strong><?php endif ?>
<a href="<?= h($d['url']) ?>"><?= h($d['label']) ?></a>
</div>
<?php endforeach ?>
</section>
</div>
