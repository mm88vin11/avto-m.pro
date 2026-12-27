<?php
if(!defined('AVTOM'))exit;
cm_require(admin_can('commerce'),'Нет доступа к сборке.');
$batchId=cm_int($_GET['batch'],0,2147483647);
if(!$batchId):
    $page=cm_int($_GET['page']??1,1,2147483647);
    $offset=($page-1)*25;
    $batches=q_all("SELECT b.*,(SELECT count(*) FROM cm_pick_member m WHERE m.batch=b.id) orders
        FROM cm_pick_batch b ORDER BY b.state='open' DESC,b.updated DESC,b.id DESC LIMIT 26 OFFSET $offset");
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Группы подбора</h2><a class="cm-button cm-primary" href="/admin/commerce/orders">Выбрать заказы</a></div>
<?php if(!$batches)cm_empty('Отметьте заказы магазина или площадок со своего склада и нажмите «Начать подбор». Здесь можно продолжить начатую сборку.'); ?>
<?php foreach(array_slice($batches,0,25) as $b): ?>
<div class="cm-row"><div><a href="<?= cm_pick_url($b['id']) ?>">Подбор №<?= $b['id'] ?></a><small><?= h($b['actor']) ?> · <?= cm_time($b['updated']) ?></small></div>
<span>Заказов в начале · <?= $b['orders'] ?></span><b><?= CM_PICK_STATE[$b['state']] ?></b></div>
<?php endforeach ?>
<div class="cm-actions"><?php if($page>1): ?><a href="?batch=0&amp;page=<?= $page-1 ?>">Назад</a><?php endif ?>
<?php if(count($batches)>25): ?><a href="?batch=0&amp;page=<?= $page+1 ?>">Следующие группы</a><?php endif ?></div>
</section>
<?php return;endif;
$d=cm_pick_data($batchId);
$b=$d['batch'];$open=$b['state']==='open';$mine=cm_pick_can_change($b);
$path=cm_pick_url($batchId);
$fields=['id'=>$batchId,'stamp'=>$d['stamp']];
$log=q_all('SELECT * FROM cm_pick_action WHERE batch=? ORDER BY revision DESC LIMIT 50',[$batchId]);
$orders=$d['orders'];
$saleOptions=[0=>'Определить по коду'];
foreach($orders as $sale=>$o)$saleOptions[$sale]='№'.$sale.' · '.CM_MARKETS[$o['market']];
$retry=($_POST['task']??'')==='fulfill_pick_scan'&&($_POST['stamp']??null)===$d['stamp'];
$selected=$retry?($_POST['sale']??0):($_GET['sale']??0);
if(!is_scalar($selected)||!isset($saleOptions[$selected]))$selected=0;
$complete=$d['qty']>0&&$d['qty']===$d['picked'];
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Подбор №<?= $batchId ?> · <?= CM_PICK_STATE[$b['state']] ?></h2><a href="?batch=0">Все группы</a></div>
<div class="cm-row"><span><?= h($b['actor']) ?> · <?= cm_time($b['created']) ?></span><a href="/admin/commerce/orders">К заказам</a></div>
<?php if(!$open): ?>
<?php foreach(q_all('SELECT o.id,o.state,o.market FROM cm_order o JOIN cm_pick_member m ON m.sale=o.id WHERE m.batch=? ORDER BY o.id',[$batchId]) as $o): ?>
<div class="cm-row"><a href="?id=<?= $o['id'] ?>">Заказ №<?= $o['id'] ?> · <?= CM_MARKETS[$o['market']] ?></a><b><?= CM_STATE[$o['state']] ?></b></div>
<?php endforeach ?>
<?php else: ?>
<?php if(!$mine)cm_empty('Менять подбор и отмечать печать может сотрудник, который начал сборку, или владелец.'); ?>
<?php if($d['blocked']): ?>
<p class="cm-warning" role="status">Состояние заказа или артикул изменились. Отложите детали проблемного заказа отдельно. Чтобы продолжить подбор, исключите его из группы.</p>
<?php else: ?>
<div class="cm-row" id="scan"><strong>Собрано <?= $d['picked'] ?> из <?= $d['qty'] ?> шт.</strong>
<?php if($mine): ?><a href="?pick_print=<?= $batchId ?>">Печать группы</a><?php endif ?>
</div>
<?php $last=$log[0]??null;if(empty($why)&&$last&&in_array($last['kind'],['scan','reduce'],true)): ?>
<p class="cm-notice" role="status"><?= CM_PICK_ACTION[$last['kind']] ?> · заказ №<?= $last['sale'] ?> · <?= h($last['code']) ?> · <?= $last['qty'] ?> шт.</p>
<?php endif ?>
<?php if($mine&&!$complete): ?>
<?= cm_form('fulfill_pick_scan',$fields,'cm-grid',$path) ?>
<?= cm_select('sale','Заказ',$saleOptions,$selected) ?>
<?= cm_field('qty','Количество за один раз',1,'number',true,'min="1" max="1000000" inputmode="numeric"') ?>
<?= cm_field('code','Штрихкод или артикул','','text',true,'maxlength="100" autocomplete="off" spellcheck="false" enterkeyhint="done"'.(($last['kind']??'')==='scan'&&empty($why)?' autofocus':'')) ?>
<?= cm_end('Проверить и добавить') ?>
<small>Введите код с упаковки или отсканируйте его в поле и нажмите Enter. Для одинаковых деталей в разных заказах сначала выберите заказ.</small>
<?php elseif($mine): ?>
<?= cm_form('fulfill_pick_done',$fields,'cm-stack',$path)
    .cm_check('confirm','Детали разложены по заказам. Перевести все заказы группы в статус «Собран».',false,true).cm_end('Завершить сборку группы') ?>
<?php endif ?>
<details><summary>Всего по артикулам · <?= count($d['totals']) ?></summary>
<?php foreach($d['totals'] as $row): ?>
<div class="cm-row"><div><b><?= h($row['sku']) ?></b><small><?= h($row['title']) ?></small></div><span>Нужно <?= $row['qty'] ?> шт.</span><b>Осталось <?= $row['qty']-$row['picked'] ?> шт.</b></div>
<?php endforeach ?></details>
<?php endif;endif ?>
</section>
<?php foreach($orders as $sale=>$o): $blocked=isset($d['blocked'][$sale]); ?>
<section class="cm-sheet">
<div class="cm-row"><h2><a href="?id=<?= $sale ?>">Заказ №<?= $sale ?></a> · <?= CM_MARKETS[$o['market']] ?></h2>
<?php if($o['market']!=='site'): ?><span><?= h($o['remote']) ?></span><?php endif ?></div>
<?php if($blocked): ?><p class="cm-warning">Исключите заказ из подбора. Текущий статус · <?= CM_STATE[$o['state']] ?>. Проверьте артикулы и количество.</p><?php endif ?>
<?php foreach($d['groups'] as $g): if($g['sale']!==$sale)continue; ?>
<div class="cm-row">
<div><strong><?= h($g['sku']) ?></strong><small><?= h($g['title']) ?></small><?= cm_package_note($g['lines'][0]['id'],$g['qty']) ?><?php if($g['codes']): ?><small>Штрихкод · <?= h(implode(', ',$g['codes'])) ?></small><?php endif ?></div>
<b><?= $g['picked']===$g['qty']?'Собрано':'Проверено' ?> <?= $g['picked'] ?> из <?= $g['qty'] ?> шт.</b>
<?php if($mine&&$g['picked']&&!$d['blocked']): ?>
<details><summary>Исправить</summary>
<?= cm_form('fulfill_pick_reduce',$fields+['sale'=>$sale,'product'=>$g['product']],'cm-stack',$path)
    .cm_field('qty','Убрать из сборки, шт.',1,'number',true,'min="1" max="'.$g['picked'].'"')
    .cm_check('confirm','Отложил эти детали отдельно',false,true).cm_end('Убрать отметки',false) ?>
</details>
<?php endif ?></div>
<?php endforeach ?>
<?php if($mine): ?>
<details <?= $blocked?'open':'' ?>><summary>Исключить заказ №<?= $sale ?></summary>
<?= cm_form('fulfill_pick_remove',$fields+['sale'=>$sale],'cm-stack',$path)
    .cm_check('confirm','Убрать заказ только из группы. Сохранить отметки подбора.',false,true).cm_end('Исключить из группы',false) ?>
</details>
<?php endif ?>
</section>
<?php endforeach ?>
<section class="cm-sheet">
<details><summary>Последние действия · <?= count($log) ?></summary>
<?php foreach($log as $a): ?>
<div class="cm-row"><div><strong><?= CM_PICK_ACTION[$a['kind']] ?></strong><small><?= h($a['actor']) ?> · <?= cm_time($a['created']) ?></small></div>
<?php if($a['sale']): ?><a href="?id=<?= $a['sale'] ?>">Заказ №<?= $a['sale'] ?></a><?php endif ?>
<?php if($a['qty']): ?><b><?= h($a['code']) ?> · <?= $a['qty'] ?> шт.</b><?php endif ?></div>
<?php endforeach ?>
</details>
<?php if($mine&&$open): ?>
<details><summary>Остановить подбор</summary>
<?= cm_form('fulfill_pick_release',$fields,'cm-stack',$path)
    .cm_check('confirm','Освободить заказы для другой группы и сохранить отмеченные количества',false,true)
    .cm_end('Остановить подбор',false) ?>
</details>
<?php endif ?>
</section>
