<?php
if(!defined('AVTOM'))exit;
require_once __DIR__.'/unified_orders.php';
cm_require(is_owner(),'Общая лента заказов доступна владельцу.');
try{
    ['filter'=>$filter,'rows'=>$rows,'next'=>$next]=cm_unified_orders($_GET);
}catch(DomainException $e){
    echo '<p class="cm-warning" role="alert">'.h($e->getMessage()).' <a href="?unified=1">Сбросить фильтры</a></p>';
    return;
}
$channels=cm_channels_list();
$page=$filter['page'];
$active=array_filter($filter,static fn($x)=>$x!==''&&$x!==1);
$step=static fn(int $n)=>h(cm_unified_url(['page'=>$n]+$filter));
$detail=static fn(string $tab,int $ref)=>h(cm_page($tab).'?'.http_build_query(['id'=>$ref,'timeline'=>$active?:['page'=>1]]));
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Общая лента заказов</h2><div class="cm-actions">
<a href="<?= cm_page('orders') ?>">Сборка в магазине</a>
<a href="<?= cm_page('fbo') ?>">Загрузка со складов площадок</a>
</div></div>
<p>Здесь видны загруженные заказы и отправления. Откройте номер для просмотра состава. Суммы показаны по отдельности, у площадок разные правила расчёта.</p>
<form method="get" class="cm-stack">
<?= cm_hidden('unified','1') ?>
<div class="cm-grid">
<?= cm_field('q','Номер или артикул',$filter['q'],'search',false,'maxlength="250"') ?>
<?= cm_select('channel','Магазин',[''=>'Все магазины']+$channels,$filter['channel']) ?>
<?= cm_select('origin','Где собирают',CM_UNIFIED_ORIGIN,$filter['origin']) ?>
</div>
<div class="cm-grid">
<?= cm_select('status','Статус',CM_UNIFIED_STATUS,$filter['status']) ?>
<?= cm_field('from','С даты, МСК',$filter['from'],'date',false) ?>
<?= cm_field('to','По дату, МСК',$filter['to'],'date',false) ?>
</div>
<div class="cm-actions">
<?= cm_button('Найти заказы') ?>
<?php if($active||$page>1): ?><a href="?unified=1">Сбросить фильтры</a><?php endif ?>
<small>Введите точный артикул, номер заказа, отправления или корзины WB.</small>
</div>
</form>
</section>
<section class="cm-sheet">
<?php if(!$rows): ?>
<h2><?= $page>1?'Дальше записей нет':($active?'Подходящих заказов нет':'Лента пока пуста') ?></h2>
<?php if($page>1): ?><a href="<?= $step(1) ?>">К первой странице</a>
<?php elseif($active): ?><p>Проверьте, соответствует ли магазин выбранному складу. Попробуйте убрать ограничение по датам.</p>
<?php else: ?><p>Заказы с сайта появятся после оформления. Для площадок проверьте, включено ли получение заказов по нужным складам.</p>
<a href="<?= cm_page('connections') ?>?section=channels">Проверить подключение магазинов</a>
<?php endif ?>
<?php else: ?>
<div class="cm-row"><h2>Сначала новые</h2><small>Страница <?= $page ?> · строк <?= count($rows) ?></small></div>
<?php if(array_filter($rows,static fn($r)=>$r['twin'])): ?>
<p class="cm-warning">В двух журналах совпали номера отправлений или заказов. Откройте обе записи и сверьте склад до сборки. Объединение в ленте не меняет резервы.</p>
<?php endif ?>
<table><thead><tr>
<th>Заказ</th><th>Дата, МСК</th><th>Магазин и склад</th><th>Статус</th><th>Сумма</th>
</tr></thead><tbody>
<?php foreach($rows as $row):
    $platform=$row['origin']==='platform';
    $market=$row['market'];
    $channel=$market.'.'.$row['shop'];
    $shop=$channels[$channel]??((CM_MARKETS[$market]??'Площадка').' · №'.$row['shop']);
    $current=($platform?CM_FBO_STATE:CM_STATE)[$row['state']]??'Проверьте статус';
    $location=$platform?'Склад площадки · '.(CM_FBO_MODE[$market]??''):'Склад магазина';
?>
<tr id="<?= $row['origin'].'-'.$row['id'] ?>">
<td data-title="Заказ"><div>
<a href="<?= $detail($platform?'fbo':'orders',$row['id']) ?>"><?= $platform&&$market==='ozon'?'Отправление ':'' ?>№<?= h($platform?$row['remote']:$row['id']) ?></a>
<?php if($platform&&$row['parent_no']!==''): ?><small><?= $market==='wb'?'Корзина':'Заказ' ?> №<?= h($row['parent_no']) ?></small><?php endif ?>
<?php if(!$platform&&$market!=='site'): ?><small><?= $market==='ozon'?'Отправление':'На площадке' ?> №<?= h($row['remote']) ?></small><?php endif ?>
<?php if($row['twin']): ?><small><a href="<?= $detail($platform?'orders':'fbo',$row['twin']) ?>">Сверить запись <?= $platform?'магазина':'площадки' ?></a></small><?php endif ?>
</div></td>
<td data-title="Дата, МСК"><div><?= cm_time($row['created']) ?><?php if($row['proxy']): ?><small>Дата операции WB</small><?php endif ?></div></td>
<td data-title="Магазин и склад"><div><?= h($shop) ?><small><?= h($location) ?></small></div></td>
<td data-title="Статус"><div><b><?= h($current) ?></b>
<?php if(!$platform): ?><small><?= h(CM_PAY[$row['payment']]??'Проверьте оплату') ?></small>
<?php if($row['claim']): ?><small><?= $row['claim']===1?'Возврат завершён':'Заявка на возврат' ?></small><?php endif ?>
<?php elseif($row['issue']): ?><small>Сверьте с площадкой</small><?php endif ?>
</div></td>
<td data-title="Сумма"><div><b><?= h(cm_rub($row['total'])) ?></b>
<?php if($row['units']): ?><small><?= $row['units'] ?> шт.</small><?php endif ?></div></td>
</tr>
<?php endforeach ?>
</tbody></table>
<?php if($page>1||$next): ?>
<nav aria-label="Страницы общей ленты" class="cm-actions">
<?php if($page>1): ?><a class="cm-button" href="<?= $step($page-1) ?>">← Предыдущие заказы</a><?php endif ?>
<?php if($next): ?><a class="cm-button" href="<?= $step($page+1) ?>">Следующие заказы →</a><?php endif ?>
</nav>
<?php endif ?>
<?php endif ?>
</section>
