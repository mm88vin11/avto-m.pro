<?php
if (!defined('AVTOM')) exit;

$all=q_all('SELECT * FROM cm_supplier ORDER BY name');
$suppliers=array_column($all,'name','id');
$edit=array_column($all,null,'id')[$id]??[];
$connectors=[''=>'Ручной ввод'];
foreach(cm_cfg('suppliers',[]) as $key=>$api)$connectors[$key]=$api['label']??$key;
$tiers=['0=200','100=100','500=50'];
if($edit){$tiers=[];foreach(json_decode($edit['tiers'],true) as $k=>$v)$tiers[]=cm_decimal($k).'='.cm_decimal($v);}
?>
<section class="cm-sheet"><div class="cm-row"><h2>Поставщики и наценки</h2><?php if($edit): ?><a href="/admin/commerce/suppliers">Добавить поставщика</a><?php endif ?></div>
<?php foreach($all as $r): ?>
<div class="cm-row"><a href="?id=<?= $r['id'] ?>"><?= h($r['name']) ?></a><span><?= h($connectors[$r['connector']]??'Проверьте подключение') ?></span><span>Запас по сроку · <?= $r['delay'] ?> дн.</span><b><?= $r['visible']?'На витрине':'Скрыт' ?></b></div>
<?php endforeach ?>
<details <?= !$all||$edit?'open':'' ?>><summary><?= $edit?'Изменить условия':'Новый поставщик' ?></summary>
<p>Укажите нижнюю границу цены и наценку в процентах. Например, 100=80 означает наценку 80% с 100 ₽ до следующей границы.</p>
<?= cm_form('supplier',['id'=>$edit['id']??0]).cm_field('name','Название',$edit['name']??'').cm_select('connector','Подключение',$connectors,$edit['connector']??'').cm_field('delay','Добавить дней к сроку',$edit['delay']??0,'number',true,'min="0"').cm_field('tiers','Цена от = наценка, %',implode("\n",$tiers),'textarea').cm_check('visible','Показывать в поиске',!empty($edit['visible'])).cm_end('Сохранить условия') ?>
</details></section>
<?php if(!$suppliers)return; ?>
<section class="cm-sheet"><h2>Найти у поставщика</h2>
<?= cm_form('refresh').cm_select('supplier','Поставщик',$suppliers).cm_field('sku','Артикул',$sku).cm_field('brand','Бренд').cm_end('Запросить по API') ?>
<details><summary>Внести предложение вручную</summary>
<?= cm_form('offer').cm_select('supplier','Поставщик',$suppliers).cm_field('sku','Артикул',$sku).cm_field('brand','Бренд').cm_field('title','Название').cm_field('cost','Закупка, ₽','','money').cm_field('qty','Остаток, шт.','','number').cm_field('days','Поставка, дней','','number').cm_field('description','Описание','','textarea',false).cm_end('Сохранить предложение',false) ?>
</details></section>
<section class="cm-sheet"><div class="cm-row"><h2>Предложения</h2><form method="get" class="cm-actions"><?= cm_field('sku','Артикул',$sku,'text',false).cm_button('Найти',false) ?></form></div>
<?php
$offers=q_all('SELECT o.*,s.name,s.tiers,s.delay FROM cm_offer o JOIN cm_supplier s ON s.id=o.supplier '.($sku?'WHERE o.sku=? ':'').'ORDER BY o.updated DESC LIMIT 100',$sku?[mb_strtoupper($sku)]:[]);
if(!$offers)cm_empty('Здесь будут закупочные цены, доступное количество и срок поставки.');
foreach($offers as $o){$url=rawurlencode($o['sku']);$old=$o['updated']<time()-cm_cfg('offer_ttl',86400);
echo '<div class="cm-row"><div><strong>'.h($o['brand'].' · '.$o['sku']).'</strong><small>'.h($o['name'].' · '.$o['title']).'</small></div><span>'.cm_rub($o['cost']).' → '.cm_rub(cm_retail($o['cost'],json_decode($o['tiers'],true))).'</span><span>'.$o['qty'].' шт. · '.($o['days']+$o['delay']).' дн.</span><small>'.($old?'Обновите цену · ':'').cm_time($o['updated']).'</small>';
if(q_val('SELECT id FROM products WHERE sku=?',[$o['sku']]))echo '<a href="/admin/commerce/cost?sku='.$url.'">Рассчитать цену</a>';
else echo cm_form('draft',['id'=>$o['id']],'').cm_end('Создать черновик',false);
echo '</div>';
}
?></section>
