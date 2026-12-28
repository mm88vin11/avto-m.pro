<?php
if (!defined('AVTOM')) exit;

if(isset($_GET['calendar'])){
    cm_vendor_calendar_screen(cm_int($_GET['calendar'],1,2147483647));
    return;
}
if(isset($_GET['review_offer'])){
    cm_vendor_review_screen(cm_int($_GET['review_offer'],1,2147483647));
    return;
}
if(isset($_GET['mapping'])){
    require __DIR__.'/admin_supplier_rest.php';
    return;
}
if(cm_wh_header('suppliers',$result))return;
$f=cm_wh_filters('suppliers',$_GET);
$all=q_all('SELECT * FROM cm_supplier ORDER BY name');
$suppliers=array_column($all,'name','id');
$routes=cm_vendor_routes();
$edit=array_column($all,null,'id')[$id]??[];
$connectors=[''=>'Ручной ввод'];
foreach(cm_cfg('suppliers',[]) as $key=>$api)$connectors[$key]=$api['label']??$key;
$tiers=['0=200','100=100','500=50'];
if($edit){$tiers=[];foreach(json_decode($edit['tiers'],true) as $k=>$v)$tiers[]=cm_decimal($k).'='.cm_decimal($v);}
?>
<section class="cm-sheet"><div class="cm-row"><h2>Поставщики и наценки</h2><div class="cm-actions"><a href="/admin/commerce/requests?state=open">Запросы покупателей</a><a href="?mapping=1">Настроить поля API</a></div><?php if($edit): ?><a href="/admin/commerce/suppliers">Добавить поставщика</a><?php endif ?></div>
<?php foreach($all as $r): ?>
<div class="cm-row"><a href="?supplier=<?= $r['id'] ?>"><?= h($r['name']) ?></a><a href="?id=<?= $r['id'] ?>">Условия</a><a href="?calendar=<?= $r['id'] ?>">Расписание<?= isset($routes[$r['id']])?' · включено':'' ?></a><span><?= h($connectors[$r['connector']]??'Проверьте подключение') ?></span><span>Запас по сроку · <?= $r['delay'] ?> дн.</span><b><?= $r['visible']?'На витрине':'Скрыт' ?></b></div>
<?php endforeach ?>
<details <?= !$all||$edit?'open':'' ?>><summary><?= $edit?'Изменить условия':'Новый поставщик' ?></summary>
<p>Укажите нижнюю границу цены и наценку в процентах. Например, 100=80 означает наценку 80% с 100 ₽ до следующей границы.</p>
<?= cm_form('supplier',['id'=>$edit['id']??0]).cm_field('name','Название',$edit['name']??'').cm_select('connector','Подключение',$connectors,$edit['connector']??'').cm_field('delay','Добавить дней к сроку',$edit['delay']??0,'number',true,'min="0"').cm_field('tiers','Цена от = наценка, %',implode("\n",$tiers),'textarea').cm_check('visible','Показывать в поиске',!empty($edit['visible'])).cm_end('Сохранить условия') ?>
</details></section>
<?php if(!$suppliers)return; ?>
<section class="cm-sheet"><h2>Найти у поставщика</h2>
<?php cm_wh_upload('suppliers',$suppliers,$f['supplier']); ?>
<details><summary>Запросить по API</summary>
<?= cm_form('refresh').cm_select('supplier','Поставщик',$suppliers,$f['supplier']).cm_field('sku','Артикул',$sku).cm_field('brand','Бренд',$f['brand']).cm_end('Запросить по API') ?></details>
<details><summary>Внести предложение вручную</summary>
<?= cm_form('offer').cm_select('supplier','Поставщик',$suppliers,$f['supplier']).cm_field('sku','Артикул',$sku).cm_field('brand','Бренд',$f['brand']).cm_field('title','Название').cm_field('cost','Закупка, ₽','','money').cm_field('qty','Остаток, шт.','','number').cm_field('days','Поставка, дней','','number').cm_field('description','Описание','','textarea',false).cm_end('Сохранить предложение',false) ?>
</details></section>
<?php
[$sql,$args,$order]=cm_wh_sql('suppliers',$f);
$page=cm_wh_page($sql,$args,$order,$_GET);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Предложения · <?= $page['total'] ?></h2><div class="cm-actions"><a href="/admin/commerce/purchase">Закупки</a>
<a class="cm-button" href="<?= h(cm_wh_url('suppliers',$f+['wh_export'=>'list'])) ?>"><?= $f['supplier']?'Скачать прайс CSV':'Скачать сводку CSV' ?></a></div></div>
<form method="get" class="cm-grid">
<?= cm_field('q','Найти в прайсах',$f['q'],'search',false).cm_select('supplier','Поставщик',[0=>'Все поставщики']+$suppliers,$f['supplier']).cm_field('sku','Точный артикул',$f['sku'],'text',false).cm_field('brand','Точный бренд',$f['brand'],'text',false) ?>
<?= cm_select('status','Предложения',CM_WH_OFFER,$f['status']).cm_wh_size($page) ?>
<div class="cm-actions"><?= cm_button('Найти') ?><a href="/admin/commerce/suppliers">Сбросить</a></div></form>
<?php if($page['rows']): cm_wh_controls('suppliers',$f,$page,$suppliers); ?>
<table class="wh-table"><thead><tr><th class="wh-pick" aria-label="Выбор"></th><th>Товар</th><th>Закупка</th><th>Розница</th><th>Остаток</th><th>Срок</th><th>Обновлено</th></tr></thead><tbody>
<?php foreach($page['rows'] as $o): $url=rawurlencode($o['product_sku']??$o['sku']);$stale=$o['updated']<cm_wh_cutoff(); ?>
<tr><?= cm_wh_check($o,'suppliers') ?>
<td data-title="Товар"><div><b><?= h($o['brand'].' · '.$o['sku']) ?></b><small><?= h($o['name'].' · '.$o['title']) ?></small>
<?php if($o['product']): ?>
<div class="cm-actions"><a href="/admin/commerce/stock?sku=<?= $url ?>">Склад</a><a href="/admin/commerce/cost?sku=<?= $url ?>">Расчёт цены</a></div>
<?php elseif(q_val('SELECT id FROM products WHERE sku=?',[$o['sku']])): ?><small>Сверьте бренд в каталоге</small>
<?php else: ?><a href="?review_offer=<?= $o['id'] ?>">Проверить и создать черновик</a><?php endif ?>
</div></td>
<td data-title="Закупка"><div><?= cm_rub($o['cost']) ?><small>
<a href="/admin/commerce/purchase?procurement=1&amp;offer=<?= $o['id'] ?>"><?= ($rule=cm_procurement_rule($o['id']))?'От '.$rule['minimum'].' · кратно '.$rule['step']:'Условия партии' ?></a>
</small></div></td>
<td data-title="Розница"><?= $stale?'—':cm_rub(cm_retail($o['cost'],json_decode($o['tiers'],true))) ?></td>
<td data-title="Остаток"><?= $o['qty'] ?> шт.</td>
<?php $slot=cm_vendor_slot($o,$routes); ?>
<td data-title="Срок"><div><?= $slot['eta'] ?> дн.<?php if($slot['dispatch']): ?><small>Отгрузка <?= h($slot['dispatch']) ?></small><?php endif ?></div></td>
<td data-title="Обновлено"><div><?= $stale?'<strong>Обновите цену</strong>':'' ?><small><?= cm_time($o['updated']) ?></small></div></td></tr>
<?php endforeach ?>
</tbody></table>
<?php endif;cm_wh_pager('suppliers',$f,$page) ?>
</section>
