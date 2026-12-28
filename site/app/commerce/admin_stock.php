<?php
if (!defined('AVTOM')) exit;

if(cm_wh_header('stock',$result))return;
if($pid&&is_owner())echo '<div class="cm-actions"><a href="/admin/commerce/connections?section=trial&amp;article[]='.rawurlencode($sku).'&amp;quantity[]=1">Пробная продажа</a><a href="/admin/commerce/packages?sku='.rawurlencode($sku).'">Складской комплект</a><a href="/admin/commerce/inventory?sku='.rawurlencode($sku).'">Сверить остатки с площадками</a></div>';
if(!$pid):
    $f=cm_wh_filters('stock',$_GET);
    [$sql,$args,$order]=cm_wh_sql('stock',$f);
    $page=cm_wh_page($sql,$args,$order,$_GET);$channels=cm_wh_channels();
    $links=[];
    if($page['rows']){
        $ids=array_column($page['rows'],'id');
        foreach(q('SELECT * FROM cm_link WHERE product IN ('.implode(',',$ids).') ORDER BY id') as $link){
            $key=$link['market'].'.'.$link['shop'];
            $links[$link['product']][]=($channels[$key]??$key).($link['enabled']?'':' · выкл.');
        }
    }
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Остатки магазина · <?= $page['total'] ?></h2><div class="cm-actions">
<?php if(admin_can('products')): ?><a href="/admin/products">Каталог</a><?php endif ?>
<?php if(is_owner()): ?><a href="/admin/commerce/connections?section=trial">Пробная продажа</a><a href="/admin/commerce/packages">Комплекты</a><a href="/admin/commerce/inventory">Сверить с площадками</a><a href="/admin/commerce/purchase">Закупки</a><a class="cm-button" href="<?= h(cm_wh_url('stock',$f+['wh_export'=>'list'])) ?>">Скачать CSV</a><?php endif ?>
</div></div>
<form method="get" class="cm-grid">
<?= cm_field('q','Артикул, товар или бренд',$f['q'],'search',false).cm_select('status','Остаток',CM_WH_STOCK,$f['status']) ?>
<?= cm_select('category','Категория',[0=>'Все категории']+array_column(q_all('SELECT id,name FROM categories ORDER BY name'),'name','id'),$f['category']) ?>
<?= cm_select('brand_id','Бренд',[0=>'Все бренды']+array_column(q_all('SELECT id,name FROM brands ORDER BY name'),'name','id'),$f['brand_id']) ?>
<?= cm_select('channel','Привязка',[''=>'Все каналы','none'=>'Нет активных','active'=>'Есть активные']+$channels,$f['channel']).cm_wh_size($page) ?>
<div class="cm-actions"><?= cm_button('Найти') ?><a href="/admin/commerce/stock">Сбросить</a></div></form>
<?php if(is_owner()){cm_wh_upload('stock');if($page['rows'])cm_wh_controls('stock',$f,$page,array_column(q_all('SELECT id,name FROM cm_supplier ORDER BY name'),'name','id'));} ?>
<?php if($page['rows']): ?>
<table class="wh-table"><thead><tr><?php if(is_owner()): ?><th class="wh-pick" aria-label="Выбор"></th><?php endif ?><th>Товар</th><th>Свободно</th><th>Запас</th><th>В продаже</th><th>Каналы</th><th>Обновлено</th></tr></thead>
<tbody>
<?php foreach($page['rows'] as $row): $url=rawurlencode($row['sku']); ?>
<tr><?= is_owner()?cm_wh_check($row,'stock'):'' ?>
<td data-title="Товар"><div><a href="?sku=<?= $url ?>"><b><?= h($row['sku']) ?></b></a> <?= h($row['brand']) ?><small><?= h($row['name']) ?><?= $row['published']?'':' · Черновик' ?></small>
<?php if(is_owner()): ?><div class="cm-actions"><a href="/admin/commerce/cost?sku=<?= $url ?>">Цена</a><a href="/admin/commerce/suppliers?sku=<?= $url ?>">Поставщики</a></div><?php endif ?>
</div></td>
<td data-title="Свободно"><?= !empty($row['package_version'])?'По деталям':($row['qty']??'—') ?></td>
<td data-title="Запас"><?= !empty($row['package_version'])?'—':($row['buffer']??'—') ?></td>
<td data-title="В продаже"><strong><?= !$row['revision']?'Без учёта':($row['qty']<0?'Дефицит '.(-$row['qty']):max(0,$row['qty']-$row['buffer'])) ?></strong></td>
<td data-title="Каналы"><small><?= h(implode(', ',$links[$row['id']]??['Только сайт'])) ?></small></td>
<td data-title="Обновлено"><small><?= $row['updated']?cm_time($row['updated']):'—' ?></small></td></tr>
<?php endforeach ?>
</tbody></table>
<?php endif;cm_wh_pager('stock',$f,$page) ?>
</section>
<?php return;endif; ?>
<div class="cm-actions"><a href="/admin/commerce/stock">Все остатки</a>
<?php if(is_owner()): ?><a href="/admin/commerce/suppliers?sku=<?= rawurlencode($sku) ?>">Предложения поставщиков</a><a href="/admin/commerce/purchase?q=<?= rawurlencode($sku) ?>">Закупки товара</a><?php endif ?></div>
<?php
$s=q_one('SELECT * FROM cm_sale_stock WHERE product=?',[$pid]);
if(is_owner()){
    $wbPending=setting_global('mp_import_stamp.'.$pid)['wb_sku_pending']??null;
    if(is_array($wbPending)&&($wbPending[2]??null)===$sku&&($wbOffer=q_val("SELECT offer_code FROM mp_product_ids WHERE market='wb' AND product_id=? AND shop_id=? AND external_id=? AND retired=0",[$pid,$wbPending[0]??-1,$wbPending[1]??'']))&&$wbOffer!==$sku){
        echo '<p class="cm-notice">У карточки WB №'.h($wbPending[1]).' новый артикул продавца <strong>'.h($wbOffer).'</strong>. ';
        if(product_package_active($pid))echo 'Для переименования сначала выведите этот товар из активных комплектов. ';
        echo 'Сверьте номер WB, завершите правки и повторите полный импорт карточек WB.</p>';
    }
}
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Остаток на складе</h2><strong><?= $s?'Для продажи '.max(0,$s['qty']-$s['buffer']).' шт.':'Учёт не начат' ?></strong></div>
<?php if(!empty($s['package_version'])): ?>
<p>Сборка по деталям. Страховой запас учитывается у каждой детали. В CSV готовый комплект не входит.</p>
<?php foreach(cm_package_parts($pid) as $part): ?>
<div class="cm-row"><a href="?sku=<?= rawurlencode($part['sku']) ?>"><?= h($part['sku']) ?></a>
<strong><?= $part['units'] ?> шт. на комплект</strong></div>
<?php endforeach ?>
<?php if(is_owner()): ?><a href="/admin/commerce/cost?sku=<?= rawurlencode($sku) ?>">Управление ценой</a><?php endif ?>
<?php else: ?>
<p>Укажите свободное количество без уже принятых заказов. Страховой запас останется на складе. Новые заказы спишутся один раз.</p>
<?= cm_form('stock',['id'=>$pid,'rev'=>$s['revision']??0]+(is_owner()?['seen_price'=>$s['price']??'']:[])).cm_field('qty','Свободно, шт.',$s['qty']??'','number',true,'min="0"').cm_field('buffer','Страховой запас, шт.',$s['buffer']??0,'number',true,'min="0"') ?>
<?php if(is_owner())echo cm_field('price','Цена заказа, ₽',$s&&$s['price']?cm_decimal($s['price']):'','money',false,'placeholder="Из каталога"'); ?>
<?= cm_end('Сохранить остаток') ?>
<?php if(is_owner())cm_empty('Пустая цена берётся из каталога. Цены действующих объявлений при этом не меняются.'); ?>
<?php endif ?>
<?php foreach(q_all('SELECT p.sku,i.units FROM cm_package_parts i JOIN products p ON p.id=i.product WHERE i.component=? ORDER BY p.sku',[$pid]) as $parent): ?>
<div class="cm-row"><a href="?sku=<?= rawurlencode($parent['sku']) ?>">Входит в <?= h($parent['sku']) ?></a><span><?= $parent['units'] ?> шт. на комплект</span></div>
<?php endforeach ?>
</section>
<section class="cm-sheet"><h2>Куда передавать количество</h2>
<?php $links=q_all('SELECT * FROM cm_link WHERE product=?',[$pid]);
if(!$links)cm_empty('Сейчас остаток учитывается только на сайте.');
foreach($links as $l){
    $enabled=$l['enabled'];$name=shop_list($l['market']==='avito'?'avito':'mp')[$l['shop']]??'';
    echo '<div class="cm-row"><strong>'.CM_MARKETS[$l['market']].' · '.h($name).'</strong><span>'.h($l['remote'].' / '.$l['warehouse']).'</span><b>'.($enabled?'Включено':'Отключено').'</b>';
    if(is_owner())echo cm_form('wh_toggle',['id'=>$l['id'],'product'=>$pid,'binding_rev'=>$l['binding_rev']],'').cm_end($enabled?'Отключить':'Включить',false);
    echo '</div>';
    if(is_owner()&&!$enabled){
        echo '<details><summary>Исправить привязку · '.h(CM_MARKETS[$l['market']].' · '.$name).'</summary>';
        cm_empty('Сначала проверьте открытые заказы и очередь. После замены включите передачу вручную.');
        echo cm_form('wh_replace',['id'=>$l['id'],'product'=>$pid,'binding_rev'=>$l['binding_rev']])
            .cm_field('remote','ID товара на площадке',$l['remote'])
            .cm_field('warehouse','ID склада или кампании',$l['warehouse'],'text',$l['market']!=='avito')
            .cm_check('checked','Проверил товар и склад',false,true).cm_end('Заменить привязку',false);
        echo '</details>';
    }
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
