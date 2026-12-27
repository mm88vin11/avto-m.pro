<?php
if(!defined('AVTOM'))exit;
cm_require(is_owner(),'Планировать закупки может только владелец.');
$date=static fn($value)=>date('d.m.Y',strtotime($value));
$offer=cm_int($_GET['offer']??0,0,2147483647);
$run=cm_int($_GET['run']??0,0,2147483647);
$plan=$result['procurement']??null;
?>
<div class="cm-actions"><a href="/admin/commerce/purchase">Все закупки</a><a href="/admin/commerce/packages">Складские комплекты</a>
<a href="/admin/commerce/suppliers">Прайсы поставщиков</a>
<?php if($offer||$run||$plan): ?><a href="?procurement=1">Новый расчёт</a><?php endif ?>
</div>
<?php if($offer):
$o=cm_procurement_offer($offer);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Условия партии</h2><strong><?= h($o['name']) ?></strong></div>
<div><strong><?= h($o['brand'].' · '.$o['sku']) ?></strong><small><?= h($o['title']) ?></small></div>
<div class="cm-row"><span><?= cm_rub($o['cost']) ?> за штуку · <?= $o['qty'] ?> шт. в прайсе</span><b><?= $o['days']+$o['delay'] ?> дн. с поправкой</b></div>
<p>Условия относятся только к этой паре артикула и бренда у выбранного поставщика. Например, при минимуме 5 и кратности 3 допустимы партии по 6, 9 или 12 шт. Значение 1 в обоих полях снимает ограничения.</p>
<?= cm_form('procurement_terms',['offer'=>$offer,'stamp'=>hash('sha256',cm_json($o))],'cm-stack') ?>
<div class="cm-grid"><?= cm_field('minimum','Минимум, шт.',$o['minimum'],'number',true,'min="1" max="1000000"')
    .cm_field('step','Кратность, шт.',$o['step'],'number',true,'min="1" max="1000000"') ?></div>
<?= cm_check('confirm','Сверил единицы и размер партии с поставщиком',false,true).cm_end('Сохранить условия') ?>
<small>Прайс и розничная цена останутся прежними. После изменения условий повторите расчёт.</small>
<a href="<?= h(cm_procurement_url(['sku'=>$o['sku']])) ?>">Рассчитать закупку артикула</a>
</section>
<?php return;endif;
if($run):
$r=q_one('SELECT * FROM cm_procurement_run WHERE id=?',[$run]);
cm_require($r,'Расчёт не найден.');
$detail=json_decode($r['detail'],true,40,JSON_THROW_ON_ERROR);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Закупка по расчёту №<?= $run ?></h2><strong><?= cm_rub($r['total']) ?></strong></div>
<small><?= cm_time($r['created']) ?> · <?= h($r['actor']) ?> · <?= CM_PROC_STRATEGY[$r['strategy']] ?></small>
<p>Расчётная готовность <?= $date($r['arrival']) ?> при передаче в день расчёта. Нужна к <?= $date($r['deadline']) ?>. Это первоначальный план. Актуальный статус смотрите в каждом заказе.</p>
<?php foreach($detail['goods'] as $g): ?>
<div class="cm-row"><strong><?= h($g['sku']) ?> × <?= $g['target'] ?></strong><span><?= h($g['name']) ?></span></div>
<?php endforeach ?>
<h3>Заказы поставщикам</h3>
<?php foreach(q_all('SELECT p.*, (SELECT sum(l.cost*l.qty) FROM cm_purchase_line l WHERE l.purchase=p.id) total
    FROM cm_procurement_order c JOIN cm_purchase p ON p.id=c.purchase WHERE c.run=? ORDER BY p.id',[$run]) as $order): ?>
<div class="cm-row"><a href="?id=<?= $order['id'] ?>">№<?= $order['id'] ?> · <?= h($order['name']) ?></a>
<span><?= CM_WH_STATES[$order['state']] ?></span><b><?= cm_rub($order['total']) ?></b></div>
<?php endforeach ?>
<details><summary>Как рассчитаны партии</summary>
<?php foreach($detail['materials'] as $m): ?>
<p><b><?= h($m['sku']) ?></b> · потребность <?= $m['target'] ?> · склад <?= $m['card']['qty'] ?> · запас <?= $m['card']['buffer'] ?> · в пути к сроку <?= $m['used'] ?> · докупить <?= $m['need'] ?> · сверх потребности <?= $m['surplus'] ?></p>
<?php foreach($m['chosen'] as $key=>$amount): $o=$m['offers'][$key]; ?>
<small><?= h($o['name']) ?> · <?= $amount ?> × <?= cm_rub($o['cost']) ?> · минимум <?= $o['minimum'] ?> · кратность <?= $o['step'] ?></small>
<?php endforeach;endforeach ?>
</details>
</section>
<?php return;endif;
if($plan):
$in=$plan['input'];
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Проверка закупки</h2><strong class="cm-price"><?= cm_rub($plan['total']) ?></strong></div>
<div class="cm-row"><span><?= CM_PROC_STRATEGY[$in['strategy']] ?> · к <?= $date($in['deadline']) ?></span>
<b><?= $plan['issues']?'Есть ограничения':'Готовность '.$date($plan['arrival']) ?></b></div>
<?php if(!$plan['issues']&&$plan['orders']&&$plan['comparison']['cost']!==$plan['comparison']['speed']):
$other=$in['strategy']==='cost'?'speed':'cost';$alternative=$plan['comparison'][$other]; ?>
<p class="cm-notice">Вариант «<?= CM_PROC_STRATEGY[$other] ?>» · <?= cm_rub($alternative['sum']) ?> к <?= $date($alternative['date']) ?>.
Измените приоритет в выборе поставщиков, чтобы проверить его состав.</p>
<?php endif ?>
<?php foreach($plan['goods'] as $g): ?>
<div class="cm-row"><strong><?= h($g['sku']) ?> × <?= $g['target'] ?></strong>
<span><?= h($g['name']) ?></span>
<?php if($g['package_version']): ?><small>На комплект <?= h(implode(', ',array_map(fn($item)=>$item['sku'].' × '.$item['units'],$g['parts']))) ?></small><?php endif ?></div>
<?php endforeach ?>
<?php foreach($plan['issues'] as $why): ?><p class="cm-warning"><?= h($why) ?></p><?php endforeach ?>
<?php if(!$plan['issues']&&!$plan['orders']): ?><p class="cm-notice">Склад и ожидаемые поставки покрывают потребность. Новые закупки не нужны.</p><?php endif ?>
<?php if($plan['orders']): ?>
<h3><?= $plan['issues']?'Доступная часть расчёта':'Что заказать' ?></h3>
<?php foreach($plan['orders'] as $order): ?>
<div class="cm-row"><strong><?= h($order['name']) ?></strong><span>К <?= $date($order['eta']) ?></span><b><?= cm_rub($order['total']) ?></b></div>
<?php foreach($order['lines'] as $line): ?>
<div class="cm-row"><span><?= h($line['brand'].' · '.$line['sku']) ?></span><span><?= $line['qty'] ?> шт. × <?= cm_rub($line['cost']) ?></span><b><?= cm_rub($line['cost']*$line['qty']) ?></b></div>
<?php endforeach;endforeach ?>
<?php endif ?>
<small>Срок рассчитан в календарных днях при передаче поставщикам сегодня. В сумму входят все закупаемые штуки, включая излишки. Транспортные расходы в расчёт не входят.</small>
<?php if($plan['ready']): ?>
<?= cm_form('procurement_apply',['token'=>$result['token']],'cm-stack') ?>
<?php if($plan['extra'])echo cm_check('extra','Согласен заказать сверх потребности '.$plan['extra'].' шт. из-за условий партии',false,true) ?>
<?php if($plan['risky'])echo cm_check('replace','Проверил опаздывающие поставки. Согласен на дополнительную закупку',false,true) ?>
<?= cm_check('confirm','Проверил состав, сроки и сумму '.cm_rub($plan['total']),false,true).cm_end('Создать черновики закупок') ?>
<small>Подтверждение действует 10 минут. Поставщики не получат заказ автоматически. Количество на складе изменится только после приёмки.</small>
<?php endif ?>
</section>
<section class="cm-sheet">
<h2>Расход деталей и выбор поставщиков</h2>
<p>Каждая деталь учитывается один раз для всего списка. Чтобы изменить выбор, исключите лишние предложения и пересчитайте закупку.</p>
<?= cm_form('procurement_preview',[],'cm-stack') ?>
<?php foreach($in['targets'] as $i=>$target)echo cm_hidden("targets[$i][sku]",$target['sku']).cm_hidden("targets[$i][qty]",$target['qty']);
echo cm_hidden('deadline',$in['deadline']).cm_hidden('vendor',$in['vendor']).cm_hidden('budget',$in['budget']===null?'':cm_decimal($in['budget']));
foreach($plan['materials'] as $m): ?>
<div class="cm-row"><h3><?= h($m['brand'].' · '.$m['sku']) ?></h3><strong>Нужно докупить <?= $m['need'] ?> шт.</strong></div>
<div><p>Нужно <?= $m['target'] ?> · склад <?= $m['card']['qty'] ?> · запас <?= $m['card']['buffer'] ?> · учтено в пути <?= $m['used'] ?></p>
<?php if($m['surplus']): ?><b>Сверх потребности <?= $m['surplus'] ?> шт.</b><?php endif ?>
<?php if($m['short']): ?><b>Не хватает <?= $m['short'] ?> шт.</b><?php endif ?>
<?php foreach($m['incoming'] as $pending): ?>
<small><a href="?id=<?= $pending['purchase'] ?>">Закупка №<?= $pending['purchase'] ?></a> · <?= h($pending['name']) ?> · <?= $pending['remaining'] ?> шт. · <?= $pending['eta']?$date($pending['eta']):'Черновик' ?> · учтено <?= $pending['credit'] ?></small>
<?php endforeach ?></div>
<?php foreach($m['offers'] as $o):
$oid=$o['id'];$qty=$m['chosen'][$oid]??0; ?>
<div class="cm-row">
<div><b><?= h($o['name']) ?> · <?= $qty?'выбрано '.$qty.' шт.':h($o['why']?:'не выбрано') ?></b>
<small>Закупка <?= cm_rub($o['cost']) ?> · с наценкой <?= cm_rub($o['retail']) ?> за штуку</small>
<small>Прайс <?= $o['qty'] ?> · в заказах <?= $o['busy'] ?> · свободно <?= $o['free'] ?></small></div>
<div><span>К <?= $date($o['eta']) ?> · <?= $o['days'] ?> + <?= $o['delay'] ?> дн.</span>
<small><a href="<?= h(cm_procurement_url(['offer'=>$oid])) ?>">Минимум <?= $o['minimum'] ?> · кратность <?= $o['step'] ?></a></small>
<label class="cm-check"><input type="checkbox" name="omit[]" value="<?= $oid ?>" <?= isset($in['omit'][$oid])?'checked':'' ?>>Исключить</label></div>
</div>
<?php endforeach;endforeach ?>
<div class="cm-grid"><?= cm_select('strategy','Приоритет',CM_PROC_STRATEGY,$in['strategy']).cm_button('Пересчитать с отбором',false) ?></div>
</form><small>Цена с наценкой показана для сравнения. Сайт не меняет розничные цены и формулы себестоимости.</small>
</section>
<?php endif;
$defaults=$plan['input']??[];
$rows=$plan?array_values($defaults['targets']):array_values(is_array($_POST['targets']??null)?$_POST['targets']:[['sku'=>$sku??'','qty'=>1]]);
$show=min(10,max(2,count(array_filter($rows,static fn($r)=>!empty($r['sku'])))+1));
?>
<section class="cm-sheet">
<h2><?= $plan?'Изменить задачу':'Закупка под комплекты' ?></h2>
<p>Укажите, сколько готовых наборов или отдельных товаров нужно иметь для продажи. Система учтёт общие детали, страховой запас и подтверждённые поставки к выбранной дате.</p>
<?= cm_form('procurement_preview',[],'cm-stack') ?>
<?php for($i=0;$i<10;$i++):
if($i===$show): ?><details><summary>Добавить товары · до 10</summary><div class="cm-stack"><?php endif ?>
<div class="cm-grid"><?= cm_field('targets['.$i.'][sku]','Артикул '.($i+1),is_string($rows[$i]['sku']??null)?$rows[$i]['sku']:'','text',false,'maxlength="120"')
    .cm_field('targets['.$i.'][qty]','Для продажи, шт.',is_scalar($rows[$i]['qty']??null)?$rows[$i]['qty']:'','number',false,'min="1" max="10000" inputmode="numeric"') ?></div>
<?php endfor;if($show<10): ?></div></details><?php endif ?>
<div class="cm-grid">
<?= cm_field('deadline','Нужно к дате',$defaults['deadline']??date('Y-m-d',strtotime('+7 days')),'date',true,'min="'.date('Y-m-d').'"')
    .cm_select('strategy','Приоритет',CM_PROC_STRATEGY,$defaults['strategy']??'cost')
    .cm_select('vendor','Поставщик',[0=>'Все поставщики']+array_column(q_all('SELECT id,name FROM cm_supplier ORDER BY name'),'name','id'),$defaults['vendor']??0)
    .cm_field('budget','Бюджет, ₽',isset($defaults['budget'])?cm_decimal($defaults['budget']):'','money',false) ?>
</div>
<?= cm_end($plan?'Пересчитать по всем предложениям':'Сравнить предложения') ?>
<small>Приоритет цены учитывает стоимость полной партии. Приоритет срока выбирает самый ранний день готовности всего списка и наименьшую сумму к этому дню.</small>
</section>
<?php
$recent=q_all('SELECT id,created,total FROM cm_procurement_run ORDER BY id DESC LIMIT 10');
if($recent): ?>
<section class="cm-sheet"><h2>Последние расчёты с закупками</h2>
<?php foreach($recent as $r): ?>
<div class="cm-row"><a href="?procurement=1&amp;run=<?= $r['id'] ?>">Расчёт №<?= $r['id'] ?></a><span><?= cm_time($r['created']) ?></span><b><?= cm_rub($r['total']) ?></b></div>
<?php endforeach ?></section>
<?php endif ?>
