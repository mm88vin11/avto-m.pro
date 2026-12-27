<?php
if(!defined('AVTOM'))exit;
cm_require(is_owner(),'Настройка комплектов доступна владельцу.');
if(isset($result['late'])):
$late=$result['late'];$market=$late['market'];$event=$late['data']['event'];
?>
<div class="cm-actions"><a href="/admin/commerce/jobs?state=review">Вернуться в очередь</a></div>
<section class="cm-sheet">
<div class="cm-row"><h2>Заказ <?= h($late['remote']) ?></h2><strong><?= h(cm_wh_channels()[$market.'.'.$late['shop']]) ?></strong></div>
<div class="cm-row"><span><?= cm_time($late['created']) ?> · <?= CM_STATE[$event['state']] ?></span><span>Версия <?= $late['version'] ?> · задание №<?= $late['job']['id'] ?></span>
<b><?= cm_rub($late['total']) ?></b></div>
<p class="cm-warning">Заказ поступил после смены состава. Сверьте фактическую комплектацию и состояние заказа в кабинете. Подтверждение спишет весь заказ по текущим настройкам склада. Если детали уже учтены или состав отличается, оставьте задание на проверке.</p>
<?php foreach($late['items'] as $item):
$link=$item['link'];$v=$late['delayed'][$item['product']]??null; ?>
<div class="cm-row"><div><b><?= h($item['sku']) ?> × <?= $item['qty'] ?></b><small><?= h($item['title']) ?></small>
<small>ID <?= h($link['remote']) ?><?= $link['warehouse']!==''?' · склад или кампания '.h($link['warehouse']):'' ?></small>
<?php if($v): ?><small>Режим изменён <?= cm_time($v['changed']) ?> · версия №<?= $v['id'] ?></small><?php endif ?></div>
<span><?= $item['parts']?'На комплект '.h(implode(', ',array_map(fn($r)=>$r['sku'].' × '.$r['units'],$item['parts']))):'Готовый товар' ?></span></div>
<?php endforeach ?>
<h3>Списание со склада</h3>
<?php foreach($late['stock'] as $row): ?>
<div class="cm-row"><div><strong><?= h($row['sku']) ?> · списать <?= $row['required'] ?> шт.</strong><small><?= h($row['name']) ?></small></div>
<span>Было <?= $row['qty'] ?> · запас <?= $row['buffer'] ?></span>
<strong>Будет <?= $row['after'] ?> шт.<?= $row['after']<0?' · дефицит':($row['after']<$row['buffer']?' · ниже запаса':'') ?></strong></div>
<?php endforeach ?>
<?= cm_form('package_resolve',['token'=>$result['token']],'cm-stack')
    .cm_field('reason','Результат сверки и причина решения','','textarea',true,'minlength="8" maxlength="500"')
    .cm_check('confirm','Проверил кабинет, заказ и склад. Подтверждаю списание всех позиций по указанному составу.',false,true)
    .cm_end('Принять заказ и списать со склада') ?>
<small>Сверка действует 10 минут. Решение останется в журнале. Статус заказа на площадке не изменится.</small>
</section>
<?php return;endif;
$preview=$result['plan']??null;
if($preview)$sku=$preview['parent']['sku'];
?>
<div class="cm-actions"><a href="/admin/commerce/stock">Остатки магазина</a>
<a href="<?= h(cm_procurement_url(['sku'=>$sku])) ?>">Закупка под комплекты</a>
<?php if($sku!==''): ?><a href="/admin/commerce/packages">Все комплекты</a><a href="/admin/commerce/stock?sku=<?= rawurlencode($sku) ?>">Карточка остатка</a><?php endif ?>
</div>
<?php if($preview):
$parent=$preview['parent'];$enabled=(bool)$preview['parts'];
?>
<section class="cm-sheet">
<div class="cm-row"><h2><?= $enabled?'Проверка состава':'Переход на отдельный учёт' ?></h2><b><?= h($sku) ?></b></div>
<p><?= h($parent['name'].' · '.$parent['brand']) ?><?= $parent['published']?'':' · Черновик' ?></p>
<div class="cm-row"><span>Доступно сейчас <?= $parent['available'] ?> шт.</span><strong>После подтверждения <?= $preview['available'] ?> шт.</strong></div>
<?php if($preview['old']): ?>
<div><strong>Текущий состав на один комплект</strong><small><?= h(implode(', ',array_map(fn($r)=>$r['sku'].' × '.$r['units'],$preview['old']))) ?></small></div>
<?php endif ?>
<?php if($enabled): ?><h3>Новый состав</h3>
<?php foreach($preview['parts'] as $r): ?>
<div class="cm-row"><div><strong><?= h($r['sku']) ?> × <?= $r['units'] ?></strong><small><?= h($r['brand'].' · '.$r['name']) ?></small></div>
<span>На складе <?= $r['qty'] ?> · запас <?= $r['buffer'] ?></span>
<b>Хватит на <?= $r['capacity'] ?> шт.<?= $r['capacity']===$preview['available']?' · предел':'' ?></b></div>
<?php endforeach ?>
<p>При заказе магазин спишет детали. Остальные комплекты с такими деталями станут доступны в меньшем количестве. Цена, закупки и учёт FBO останутся прежними.</p>
<?php else: ?>
<p>Сборка из деталей прекратится. Количество деталей сохранится. Укажите наличие готовой продукции после фактической проверки склада.</p>
<?php endif ?>
<?php if($preview['links']): ?>
<h3>Передача доступного количества</h3>
<?php foreach($preview['links'] as $link): ?>
<div class="cm-row"><span><?= h(CM_MARKETS[$link['market']].' · '.(($link['market']==='avito'?shop_list('avito'):shop_list('mp'))[$link['shop']]??'№'.$link['shop'])) ?></span>
<span><?= h($link['remote'].($link['warehouse']!==''?' / '.$link['warehouse']:'')) ?></span>
<b><?= $link['enabled']?'В очередь · '.$preview['available'].' шт.':'Выключено' ?></b></div>
<?php endforeach ?>
<?php endif ?>
<p class="cm-warning">Остатки на разных площадках обновляются с задержкой. Одни и те же детали могут заказать дважды. Сверьте заказы и страховой запас перед переключением. Опоздавшие заказы за прошлый период потребуют отдельной проверки.</p>
<?= cm_form('package_apply',['token'=>$result['token']],'cm-stack')
    .cm_check('confirm','Проверил заказы и состав. Учитываю риск одновременных продаж.',false,true)
    .cm_end($enabled?'Подтвердить сборку по деталям':'Перейти на отдельный учёт') ?>
<small>Проверка действует 10 минут. Чтобы исправить состав, измените его ниже и повторите проверку.</small>
</section>
<?php endif ?>
<?php if($sku===''): ?>
<section class="cm-sheet">
<h2>Сборка из общих деталей</h2>
<p>Укажите артикул готового набора из каталога. Для сборки нужны отдельные карточки деталей с остатками. Например, из 11 креплений с запасом в 1 шт. получится 5 комплектов по 2 шт.</p>
<form method="get" class="cm-grid">
<?= cm_field('sku','Артикул комплекта').cm_button('Открыть товар') ?>
</form>
<small>По умолчанию каждый товар учитывается отдельно. Состав для расчёта закупочной цены у поставщика на складской учёт не влияет.</small>
</section>
<?php
$page=cm_wh_page("SELECT v.id,p.sku,p.name,v.changed,s.qty,
    (SELECT count(*) FROM cm_package_item i WHERE i.version=v.id) parts
    FROM cm_package a JOIN cm_package_version v ON v.id=a.version JOIN products p ON p.id=a.product
    JOIN cm_sale_stock s ON s.product=a.product WHERE v.enabled=1",[],'v.id DESC',$_GET);
?>
<section class="cm-sheet"><h2>Сборка включена · <?= $page['total'] ?></h2>
<?php foreach($page['rows'] as $r): ?>
<div class="cm-row"><div><a href="?sku=<?= rawurlencode($r['sku']) ?>"><strong><?= h($r['sku']) ?></strong></a><small><?= h($r['name']) ?></small></div>
<span>Деталей <?= $r['parts'] ?> · от <?= cm_time($r['changed']) ?></span><b>Доступно <?= $r['qty'] ?> шт.</b></div>
<?php endforeach ?>
<?php if($page['total'])cm_wh_pager('packages',[],$page);else cm_empty('Пока все товары учитываются отдельно.'); ?>
</section>
<?php return;endif;
$product=cm_product($sku);
$card=cm_package_card($product);
$current=cm_package_parts($product);
$keys=['id'=>$product,'revision'=>$card['revision']];
?>
<section class="cm-sheet">
<div class="cm-row"><h2><?= h($card['sku']) ?></h2><strong><?= $current?'Сборка по деталям':'Отдельный учёт' ?> · доступно <?= max(0,$card['available']-$card['buffer']) ?> шт.</strong></div>
<p><?= h($card['brand'].' · '.$card['name']) ?><?= $card['published']?'':' · Черновик' ?></p>
<?php if($card['qty']||$card['buffer']): ?>
<p class="cm-notice">Сейчас учитываются готовые товары. До смены режима проведите инвентаризацию и завершите их продажи. Для сборки нужны нулевой физический остаток и нулевой страховой запас комплекта.</p>
<?php else:
$posted=($_POST['task']??'')==='package_preview'&&($_POST['mode']??'')==='assemble'&&is_array($_POST['parts']??null);
$rows=$posted?array_values($_POST['parts']):$current;
$visible=min(20,max(2,count($current)+1));
$expanded=$posted&&count(array_filter(array_slice($rows,$visible),fn($v)=>!empty($v['sku'])||!empty($v['units'])));
?>
<p>На один комплект укажите точные артикулы деталей и расход в штуках. Чтобы удалить деталь, очистите оба поля. Запас задаётся в карточке каждой детали.</p>
<?= cm_form('package_preview',$keys+['mode'=>'assemble'],'cm-stack') ?>
<?php for($j=0;$j<20;$j++):
$r=$rows[$j]??[];
if($j===$visible): ?><details <?= $expanded?'open':'' ?>><summary>Добавить ещё детали · до 20</summary><div class="cm-stack"><?php endif ?>
<div class="cm-grid">
<?= cm_field('parts['.$j.'][sku]','Артикул детали '.($j+1),is_string($r['sku']??null)?$r['sku']:'','text',false,'maxlength="120"')
    .cm_field('parts['.$j.'][units]','На комплект, шт.',is_scalar($r['units']??null)?$r['units']:'','number',false,'min="1" max="1000" inputmode="numeric"') ?>
</div>
<?php endfor;if($visible<20): ?></div></details><?php endif ?>
<?= cm_end('Проверить состав') ?>
<?php if($current): ?>
<details><summary>Вернуть отдельный учёт</summary>
<p>После подтверждения доступное количество станет нулевым. Состав выполненных заказов сохранится.</p>
<?= cm_form('package_preview',$keys+['mode'=>'separate'],'cm-actions').cm_end('Проверить отключение',false) ?>
</details>
<?php endif;endif ?>
</section>
<?php $versions=q_all('SELECT * FROM cm_package_version WHERE product=? ORDER BY id DESC LIMIT 15',[$product]);
if($versions): ?>
<section class="cm-sheet"><h2>Последние изменения</h2>
<?php foreach($versions as $v):
$items=q_all('SELECT sku,units FROM cm_package_item WHERE version=? ORDER BY sku',[$v['id']]); ?>
<div class="cm-row"><span><?= cm_time($v['changed']) ?> · <?= h($v['actor']) ?></span>
<strong><?= $v['enabled']?h(implode(', ',array_map(fn($r)=>$r['sku'].' × '.$r['units'],$items))):'Отдельный учёт' ?></strong></div>
<?php endforeach ?>
</section>
<?php endif ?>
