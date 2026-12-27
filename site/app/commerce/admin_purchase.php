<?php
if(!defined('AVTOM'))exit;
if(isset($_GET['procurement'])||isset($result['procurement'])){
    require __DIR__.'/admin_procurement.php';
    return;
}
if(cm_wh_header('purchase',$result))return;
if(!$id):
    $f=cm_wh_filters('purchase',$_GET);
    [$sql,$args,$order]=cm_wh_sql('purchase',$f);
    $page=cm_wh_page($sql,$args,$order,$_GET);
    $suppliers=array_column(q_all('SELECT id,name FROM cm_supplier ORDER BY name'),'name','id');
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Заказы поставщикам · <?= $page['total'] ?></h2><div class="cm-actions"><a class="cm-button" href="?procurement=1">Закупка под комплекты</a><a class="cm-button cm-primary" href="/admin/commerce/stock">Пополнить склад</a><a class="cm-button" href="/admin/commerce/suppliers">Выбрать из прайса</a></div></div>
<p>Отметьте товары в остатках или в прайсе и укажите, сколько оставить для продажи. Проверьте расчёт и создайте черновики заказов. После отправки поставщику отметьте передачу здесь.</p>
<form method="get" class="cm-grid">
<?= cm_field('q','Артикул, номер или фирма',$f['q'],'search',false).cm_select('supplier','Поставщик',[0=>'Все поставщики']+$suppliers,$f['supplier']).cm_select('status','Статус',[''=>'Все заказы']+CM_WH_STATES,$f['status']).cm_wh_size($page) ?>
<div class="cm-actions"><?= cm_button('Найти') ?><a href="/admin/commerce/purchase">Сбросить</a></div></form>
<?php if($page['rows']): ?>
<table class="wh-table"><thead><tr><th>Заказ</th><th>Поставщик</th><th>Состояние</th><th>Сумма заказа</th><th>К приёмке</th><th>Срок</th></tr></thead><tbody>
<?php foreach($page['rows'] as $r): ?>
<tr>
<td data-title="Заказ"><div><a href="?id=<?= $r['id'] ?>">№<?= $r['id'] ?> <?= h($r['reference']) ?></a><small><?= cm_time($r['created']) ?></small></div></td>
<td data-title="Поставщик"><?= h($r['name']) ?></td>
<td data-title="Состояние"><?= CM_WH_STATES[$r['state']] ?></td>
<td data-title="Сумма заказа"><?= cm_rub($r['total']) ?></td>
<td data-title="К приёмке"><?= $r['state']==='ordered'?$r['rest'].' шт.':'—' ?></td>
<td data-title="Срок"><?= $r['state']==='ordered'?date('d.m.Y',$r['ordered']+86400*$r['days']):'—' ?></td></tr>
<?php endforeach ?>
</tbody></table>
<?php endif;cm_wh_pager('purchase',$f,$page) ?>
</section>
<?php return;endif;
$h=q_one('SELECT * FROM cm_purchase WHERE id=?',[$id]);
cm_require($h,'Заказ не найден.');
$summary=q_one('SELECT sum(qty) ordered,sum(received) accepted,sum(qty*cost) total,sum(received*cost) paid,max(days) days
    FROM cm_purchase_line WHERE purchase=?',[$id]);
$fields=['id'=>$id,'rev'=>$h['revision']];
$receiving=$h['state']==='ordered';
$page=cm_wh_page('SELECT l.*,p.sku catalog_sku FROM cm_purchase_line l LEFT JOIN products p ON l.product=p.id WHERE l.purchase=?',[$id],'l.id',$_GET);
?>
<section class="cm-sheet">
<div class="cm-actions"><a href="/admin/commerce/purchase">Все закупки</a><a href="/admin/commerce/suppliers?supplier=<?= $h['supplier'] ?>">Прайс поставщика</a>
<?php if($run=q_val('SELECT run FROM cm_procurement_order WHERE purchase=?',[$id])): ?><a href="?procurement=1&amp;run=<?= $run ?>">Расчёт №<?= $run ?> · все поставщики</a><?php endif ?></div>
<div class="cm-row"><h2>Закупка №<?= $id ?> · <?= h($h['name']) ?></h2><strong><?= CM_WH_STATES[$h['state']] ?></strong><a class="cm-button" href="?id=<?= $id ?>&amp;wh_export=list">Скачать заказ CSV</a></div>
<div class="cm-row"><span>Заказано <?= $summary['ordered'] ?> шт. · <?= cm_rub($summary['total']) ?></span><b>Принято <?= $summary['accepted'] ?> шт. · <?= cm_rub($summary['paid']) ?></b></div>
<small><?= h($h['actor']) ?> · <?= cm_time($h['created']) ?><?= $h['reference']?' · '.h($h['reference']):'' ?><?= $receiving?' · Ожидаем до '.date('d.m.Y',$h['ordered']+$summary['days']*86400):'' ?></small>
<?php if($h['state']==='draft'): ?>
<p>Скачайте заказ и отправьте его поставщику. Сверьте цены, наличие и срок с подтверждением. На склад товар поступит при приёмке.</p>
<?php $changed=cm_wh_changed_terms($id);
if($changed)echo '<p class="cm-warning">Прайс изменился или устарел для '.$changed.' поз. Если поставщик не подтвердил прежние условия, отмените черновик и повторите расчёт.</p>';
if(cm_procurement_changed($id)){
    $changed=true;
    echo '<p class="cm-warning">Проверьте сроки, доступное количество и условия партии. Согласуйте исходное количество и дату с поставщиком или закройте черновик и пересчитайте закупку.</p>';
}
echo cm_form('wh_order',$fields,'cm-actions');
if($changed)echo cm_check('agreed','Поставщик подтвердил условия черновика',false,true);
echo cm_field('reference','Номер счёта или заказа','','text',false,'maxlength="100"').cm_end('Заказ передан поставщику',true,'data-confirm="Заказ передан, цены и количество подтверждены?"') ?>
<?php elseif($receiving): ?>
<p>При частичной поставке введите только количество из новой партии. Оставьте остальные поля пустыми. Полная приёмка оприходует все недостающие позиции заказа на всех страницах.</p>
<form method="post" id="wh-receive"><?= csrf_field().cm_hidden('task','wh_receive').cm_hidden('id',$id).cm_hidden('rev',$h['revision']) ?></form>
<?php endif ?>
<table class="wh-table"><thead><tr><th>Позиция</th><th>Цена</th><th>Срок</th><th>Заказано</th><th>Принято</th><th>Сумма</th><?= $receiving?'<th>Поступило, шт.</th>':'' ?></tr></thead><tbody>
<?php foreach($page['rows'] as $r): $left=$r['qty']-$r['received']; ?>
<tr>
<td data-title="Позиция"><div><?php if($r['catalog_sku']&&cm_code($r['catalog_sku'])===$r['sku']): ?><a href="/admin/commerce/stock?sku=<?= rawurlencode($r['catalog_sku']) ?>"><?= h($r['brand'].' · '.$r['sku']) ?></a><?php else: ?><?= h($r['brand'].' · '.$r['sku']) ?> · Проверьте карточку<?php endif ?><small><?= h($r['title']) ?></small></div></td>
<td data-title="Цена"><?= cm_rub($r['cost']) ?></td>
<td data-title="Срок"><?= $r['days'] ?> дн.</td>
<td data-title="Заказано"><?= $r['qty'] ?></td>
<td data-title="Принято"><?= $r['received'] ?></td>
<td data-title="Сумма"><?= cm_rub($r['cost']*$r['qty']) ?></td>
<?php if($receiving): ?>
<td data-title="Поступило, шт."><?php if($left): ?>
<label class="cm-field"><input type="number" form="wh-receive" name="receive[<?= $r['id'] ?>]" min="0" max="<?= $left ?>" placeholder="до <?= $left ?>" aria-label="Поступило <?= h($r['sku']) ?>"></label>
<?php else: ?>Принято<?php endif ?></td>
<?php endif ?></tr>
<?php endforeach ?>
</tbody></table>
<?php cm_wh_pager('purchase',['id'=>$id],$page); ?>
<?php if($receiving): ?>
<div class="cm-actions">
<?= cm_button('Принять указанное количество',true,'form="wh-receive" data-confirm="Зачислить указанные количества на склад?"') ?>
<?= cm_form('wh_receive',$fields+['receive_all'=>1],'').cm_end('Принять весь остаток заказа',false,'data-confirm="Принять все недостающие позиции со всех страниц? Введённые вручную количества не учитываются."') ?>
</div>
<?php endif ?>
<?php if($receiving||$h['state']==='draft')echo cm_form('wh_cancel',$fields,'').cm_end($receiving?'Закрыть без допоставки':'Отменить черновик',false,'data-confirm="Закрыть заказ? Уже принятый товар останется на складе."'); ?>
</section>
