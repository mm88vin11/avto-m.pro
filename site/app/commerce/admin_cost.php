<?php
if (!defined('AVTOM')) exit;

if(!$pid){echo '<section class="cm-sheet"><h2>Себестоимость и маржинальность</h2><p>Укажите артикул выше. Для комплекта выберите несколько предложений поставщиков и количество каждой детали.</p><a href="/admin/commerce/suppliers">К поставщикам</a></section>';return;}
$parts=cm_cost($pid);
$offers=q_all('SELECT o.*,s.name FROM cm_offer o JOIN cm_supplier s ON o.supplier=s.id ORDER BY o.brand,o.sku');
$options=[];
foreach($offers as $o)$options[$o['id']]=$o['sku'].' · '.$o['brand'].' · '.$o['name'].' · '.cm_rub($o['cost']);
$latest=q_one('SELECT * FROM cm_price WHERE product=? ORDER BY updated DESC LIMIT 1',[$pid]);
$fees=$result['fees']??json_decode($latest['fees']??'[]',true);
$site=cm_site_offer($pid);
$med=isset($site['median'])?(int)round($site['median']*100):null;
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Состав комплекта</h2><strong><?= $parts['rows']?'Закупка '.cm_rub($parts['cost']).' · доступно '.$parts['capacity'].' компл.':'Можно указать закупку вручную' ?></strong></div>
<?php if($parts['stale'])echo '<p class="cm-warning">Закупочные цены устарели. Запросите свежие предложения у поставщика.</p>';
foreach($parts['rows'] as $part)echo '<div class="cm-row"><div>'.h($part['sku'].' · '.$part['name']).'</div><span>'.$part['units'].' шт. × '.cm_rub($part['cost']).'</span><strong>'.cm_rub($part['units']*$part['cost']).'</strong>'.cm_form('part',['id'=>$pid,'offer'=>$part['id'],'units'=>0],'').cm_end('Убрать',false).'</div>';
if($offers)echo cm_form('part',['id'=>$pid]).cm_select('offer','Позиция поставщика',$options).cm_field('units','Количество в комплекте',1,'number',true,'min="1"').cm_end('Задать количество',false);
else echo '<a href="/admin/commerce/suppliers">Добавить предложение поставщика</a>'; ?>
</section>
<section class="cm-sheet">
<div class="cm-row"><h2>Расходы на одну продажу</h2><span>Медиана площадок <?= cm_rub($med) ?></span></div>
<?= cm_form('estimate',['id'=>$pid],'cm-stack') ?>
<div class="cm-grid">
<?= cm_select('market','Площадка',CM_MARKETS,$fees['market']??'site').cm_select('shop','Магазин',shop_list('mp'),$fees['shop']??0) ?>
<?php if(!$parts['rows'])echo cm_field('cost','Закупка, ₽',$fees['cost']??'','money');else echo cm_hidden('cost','0'); ?>
<?= cm_field('price','Цена продажи, ₽',$fees['price']??($site['current']??''),'money',false) ?>
</div>
<div class="cm-grid"><?php foreach(['commission'=>'Комиссия, %','acquiring'=>'Эквайринг, %','tax'=>'Налоги, %','other'=>'Прочие расходы, %','logistics'=>'Логистика, ₽','packing'=>'Упаковка, ₽','target'=>'Целевая маржа, %','markup'=>'Наценка, %'] as $k=>$label)echo cm_field($k,$label,$fees[$k]??0,'money'); ?></div>
<details><summary>Получить тарифы по API</summary>
<p class="cm-quiet">WB вернёт комиссию по ID предмета. Для Ozon нужен offer ID, берём верхнюю оценку логистики FBS. Для Маркета укажите категорию, цену и габариты. Сумма его тарифов попадёт в поле логистики, включая комиссию и приём платежа.</p>
<div class="cm-grid"><?php foreach(['offer'=>'Offer ID Ozon','category'=>'ID категории','length'=>'Длина, см','width'=>'Ширина, см','height'=>'Высота, см','weight'=>'Масса, г'] as $k=>$label)echo cm_field($k,$label,$fees[$k]??($k==='offer'?$sku:''),'text',false); ?>
<?= cm_button('Загрузить тарифы',false,'name="task" value="tariff"') ?></div></details>
<div class="cm-row"><small>Расчёт сохраняется отдельно. Цены на сайте и площадках не меняются.</small><?= cm_button('Рассчитать цену') ?></div></form>
<?php if($fees): $v=$result['values']??cm_estimate($pid,$fees); ?>
<div class="cm-row"><div><h2>Рекомендуемая цена</h2><small>Максимум из медианы, цены с наценкой и минимальной цены по марже</small></div><b class="cm-price"><?= cm_rub($v['recommended']) ?></b></div>
<div class="cm-row"><span>При продаже за <?= cm_rub($v['price']) ?></span><span>Расходы сверх закупки <?= cm_rub($v['expenses']) ?></span><strong class="<?= $v['profit']<0?'cm-negative':'' ?>">Прибыль <?= cm_rub($v['profit']) ?> · <?= $v['margin'] ?>%</strong></div>
<div class="cm-row"><span>Минимум по целевой марже</span><b><?= cm_rub($v['minPrice']) ?></b></div>
<?php endif ?></section>
