<?php
if(!defined('AVTOM'))exit;

cm_require(is_owner(),'История размещений доступна владельцу.');
$jobId=cm_int($_GET['job']??0,0,2147483647);
$review=isset($_GET['review']);
$cursor=cm_int($_GET['before']??0,0,2147483647);
$where="kind IN ('publish','wb_media','ozon_import')";
if($jobId)$where.=' AND id='.$jobId;
if($review)$where.=" AND state='review'";
if($cursor)$where.=' AND id<'.$cursor;
$list=q_all("SELECT * FROM cm_job WHERE $where ORDER BY id DESC LIMIT 21");
$more=count($list)>20;
if($more)array_pop($list);
$shops=cm_wh_channels();
?>
<section class="cm-sheet">
<div class="cm-row"><h2>История отправок</h2><a href="<?= cm_page('cards') ?>">К карточкам</a></div>
<p>Проверьте статус в кабинете магазина. Приём задания ещё не означает, что товар прошёл модерацию.</p>
<div class="cm-actions">
<a href="?placements=1">Все отправки</a><a href="?placements=1&amp;review=1">Нужна проверка</a>
<a href="<?= cm_page('connections') ?>">Проверить подключения</a></div>
<?php if(!$list)cm_empty($review?'Все отправки проверены.':'Здесь появятся отправки карточек, фото WB и результаты импорта Ozon.'); ?>
</section>
<?php foreach($list as $j):
$info=cm_placement_info($j);
$rec=$info['record'];$pub=$info['pub'];
$shop=$rec?:$pub;
$label=$shop?($shops[$shop['market'].'.'.$shop['shop']]??strtoupper($shop['market']).' · магазин №'.$shop['shop']):'Магазин не определён';
$status=$info['main']&&$rec?CM_PLACEMENT_STAGE[$rec['stage']]:CM_JOB[$j['state']];
if($j['state']==='review')$status=CM_JOB['review'];
?>
<section class="cm-sheet">
<div class="cm-row"><h3><?= h($info['sku']?:'Без артикула') ?> · <?= h($label) ?></h3><strong><?= h($status) ?></strong></div>
<p>№<?= $j['id'] ?> · <?= h(CM_KIND[$j['kind']]) ?> · <?= cm_time($j['updated']) ?></p>
<?php if($j['error']): ?><p class="cm-warning"><?= h($j['error']) ?></p><?php endif ?>
<?php if($pub&&$rec&&$rec['stage']==='sent'): ?>
<p><?= h(CM_PUB_STATE[$pub['state']]??'Сверьте результат') ?><?= $pub['task']?' · задание №'.h($pub['task']):'' ?></p>
<?php endif ?>
<div class="cm-actions">
<?php if($shop&&($key=q_val('SELECT sku FROM products WHERE id=?',[$shop['product']]))): ?><a href="?sku=<?= rawurlencode($key) ?>">Открыть карточку</a><?php endif ?>
<a href="<?= cm_page('jobs') ?>?job=<?= $j['id'] ?>">Задание в очереди</a>
<?php if($j['kind']==='ozon_import'&&$j['state']==='review'&&cm_placement_pollable($j['payload']))echo cm_form('queue_poll',['checks['.$j['id'].']'=>$j['updated']],'cm-actions').cm_end('Запросить статус Ozon'); ?>
</div>
<?php if($rec): ?>
<details><summary>Ход отправки</summary>
<?php foreach(q_all('SELECT * FROM cm_placement_event WHERE placement=? ORDER BY revision',[$rec['id']]) as $e): ?>
<p><?= cm_time($e['created']) ?> · <?= h($e['actor']) ?> · <?= h($e['event']) ?><?= $e['note']!==''?' · '.h($e['note']):'' ?></p>
<?php endforeach ?>
</details>
<?php endif ?>
<?php if($info['actions']): $cancel=isset($info['actions']['cancel']); ?>
<details<?= $j['state']==='review'?' open':'' ?>><summary><?= $cancel?'Отменить задание':'Сверить с кабинетом магазина' ?></summary>
<?= cm_form('placement_review',['id'=>$j['id'],'stamp'=>$info['stamp']],'cm-stack') ?>
<?php if($cancel): ?>
<?= cm_hidden('decision','cancel').cm_check('checked','Отменить передачу этой версии до отправки',false,true).cm_end('Отменить передачу',false) ?>
<?php else: ?>
<p>Проверьте артикул и историю загрузок в нужном магазине. Если ответа ещё нет, дождитесь результата.</p>
<?= cm_select('decision','Результат проверки',[''=>'Выберите результат']+$info['actions'],'','required') ?>
<?= cm_field('note','Что показал кабинет','', 'text',true,'maxlength="200"') ?>
<?= cm_check('checked','Сверил результат на площадке и закрываю задание без повторной отправки',false,true).cm_end('Сохранить результат') ?>
<?php endif ?>
</details>
<?php endif ?>
</section>
<?php endforeach ?>
<?php if($more): ?><a class="cm-button" href="?placements=1<?= $review?'&amp;review=1':'' ?>&amp;before=<?= end($list)['id'] ?>">Более ранние отправки</a><?php endif ?>
