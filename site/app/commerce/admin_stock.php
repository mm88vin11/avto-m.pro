<?php
if (!defined('AVTOM')) exit;

if(!$pid){
    $rows=q_all('SELECT s.*,p.sku,p.name,(SELECT COUNT(*) FROM cm_link l WHERE l.product=s.product AND l.enabled=1) channels FROM cm_stock s JOIN products p ON p.id=s.product ORDER BY (s.qty-s.buffer<=0) DESC, s.updated DESC LIMIT 100');
    echo '<section class="cm-sheet"><h2>Остатки магазина</h2>';
    if(!$rows)cm_empty('Найдите товар по артикулу. Укажите свободный остаток после вычета уже принятых заказов. Затем выберите, куда его передавать.');
    foreach($rows as $s)echo '<div class="cm-row"><div><a href="?sku='.rawurlencode($s['sku']).'">'.h($s['sku']).'</a><small>'.h($s['name']).'</small></div><span>Каналов · '.$s['channels'].'</span><strong>'.($s['qty']<0?'Дефицит '.(-$s['qty']):'Доступно '.max(0,$s['qty']-$s['buffer'])).' шт.</strong></div>';
    echo '</section>';return;
}
$s=q_one('SELECT * FROM cm_stock WHERE product=?',[$pid]);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Остаток на складе</h2><strong><?= $s?'Для продажи '.max(0,$s['qty']-$s['buffer']).' шт.':'Учёт не начат' ?></strong></div>
<p>Укажите свободное количество без уже принятых заказов. Страховой запас останется на складе. Новые заказы спишутся один раз.</p>
<?= cm_form('stock',['id'=>$pid,'rev'=>$s['revision']??0]).cm_field('qty','Свободно, шт.',$s['qty']??'','number',true,'min="0"').cm_field('buffer','Страховой запас, шт.',$s['buffer']??0,'number',true,'min="0"') ?>
<?php if(is_owner())echo cm_field('price','Цена заказа, ₽',$s&&$s['price']?cm_decimal($s['price']):'','money',false,'placeholder="Из каталога"'); ?>
<?= cm_end('Сохранить остаток') ?>
<?php if(is_owner())cm_empty('Пустая цена берётся из каталога. Цены действующих объявлений при этом не меняются.'); ?>
</section>
<section class="cm-sheet"><h2>Куда передавать количество</h2>
<?php $links=q_all('SELECT * FROM cm_link WHERE product=?',[$pid]);
if(!$links)cm_empty('Сейчас остаток учитывается только на сайте.');
foreach($links as $l){
    $enabled=$l['enabled'];$name=shop_list($l['market']==='avito'?'avito':'mp')[$l['shop']]??'';
    echo '<div class="cm-row"><strong>'.CM_MARKETS[$l['market']].' · '.h($name).'</strong><span>'.h($l['remote'].' / '.$l['warehouse']).'</span><b>'.($enabled?'Включено':'Отключено').'</b>';
    if(is_owner())echo cm_form('toggle',['id'=>$l['id'],'enabled'=>(int)!$enabled],'').cm_end($enabled?'Отключить':'Включить',false);
    echo '</div>';
}
if(is_owner()): ?>
<details <?= $links?'':'open' ?>><summary>Привязать товар к магазину</summary>
<p class="cm-quiet">Для WB укажите chrtId, для Ozon и Маркета — offer ID, для Авито — номер активного объявления. У Маркета укажите кампанию вместо склада. Для Авито оставьте склад пустым.</p>
<?= cm_form('link',['id'=>$pid]).cm_select('market','Площадка',array_diff_key(CM_MARKETS,['site'=>0])).cm_select('shop','Магазин',shop_list('mp')+shop_list('avito')).cm_field('remote','ID товара на площадке').cm_field('warehouse','ID склада или кампании','','text',false).cm_check('enabled','Передавать остаток').cm_end('Добавить привязку') ?>
</details>
<?php endif ?></section>
<section class="cm-sheet"><h2>Последние операции</h2>
<?php foreach(q_all('SELECT * FROM cm_movement WHERE product=? ORDER BY id DESC LIMIT 30',[$pid]) as $r)echo '<div class="cm-row"><span>'.cm_time($r['created']).'</span><span>'.h($r['actor']).'</span><span>'.h($r['reason']).'</span><b>'.sprintf('%+d',$r['delta']).' → '.$r['qty'].'</b></div>'; ?>
</section>
