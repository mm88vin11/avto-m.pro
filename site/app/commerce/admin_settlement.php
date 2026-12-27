<?php
if(!defined('AVTOM'))exit;
cm_require(is_owner(),'Сверка заказов доступна владельцу.');
require_once __DIR__.'/settlement_queue.php';
try{$view=cm_settlement_tasks($_GET);}
catch(DomainException $e){
    echo '<p class="cm-warning">'.h($e->getMessage()).'</p><a href="'.cm_page('settlement').'">Сбросить фильтры</a>';
    return;
}
$f=$view['filter'];$health=cm_worker_health();
$active=array_filter([CM_SETTLEMENT_KINDS[$f['kind']]??'',$f['age']?'от '.$f['age'].' д.':'',$f['sale']?'№'.$f['sale']:'',$f['ref']!==''?'по операции':'']);
$url=static fn(array $changes)=>h(cm_page('settlement').'?'.http_build_query(array_filter($changes+$f,static fn($v)=>$v!==''&&$v!==0)));
?>
<section class="cm-sheet" id="tasks">
<div class="cm-row">
    <h2>Задачи сайта</h2><a href="<?= $url(['page'=>$view['page']]) ?>">Обновить</a>
</div>
<?php if(!in_array($health['health'],['ok','busy'],true)): ?>
<div class="cm-warning cm-row"><strong><?= h($health['title']) ?></strong>
    <a href="<?= cm_page('jobs') ?>">Проверить очередь</a></div>
<?php endif ?>
<details id="task-filters"><summary>Поиск и фильтры<?= $active?' · '.h(implode(' · ',$active)):'' ?></summary>
<form class="cm-stack" method="get">
    <div class="cm-grid">
        <?= cm_select('kind','Раздел',[''=>'Все разделы']+CM_SETTLEMENT_KINDS,$f['kind']) ?>
        <?= cm_field('age','Возраст от, дней',$f['age']?:'','number',false,'min="0" max="3650"') ?>
        <?= cm_field('sale','Номер заказа',$f['sale']?:'','number',false,'min="1"') ?>
        <?= cm_field('ref','Номер операции',$f['ref'],'text',false,'maxlength="180" autocomplete="off"') ?>
    </div>
    <small>Для точного поиска введите номер операции банка, документа о выплате, отправления или обратной накладной Ozon.</small>
    <small>Поиск идёт по сохранённым данным сайта. У одного заказа может быть несколько задач. Возраст задачи не задаёт срок по закону или договору.</small>
    <div class="cm-actions"><?= cm_button('Найти') ?><a href="<?= cm_page('settlement') ?>">Сбросить фильтры</a></div>
</form>
</details>
<?php if($f['sale']||$f['ref']): ?>
<div class="cm-actions">
    <?php if(!$view['found']): ?>Заказы не найдены. Проверьте номер и написание.<?php endif ?>
    <?php foreach(array_slice($view['found'],0,10) as $found): ?>
    <a href="<?= cm_page('orders').'?id='.$found['id'] ?>">Заказ №<?= $found['id'] ?> · <?= h(CM_PAY[$found['payment']]??'Проверить оплату') ?></a>
    <?php endforeach ?>
    <?php if(count($view['found'])>10): ?>Уточните номер заказа. Показаны последние десять совпадений.<?php endif ?>
</div>
<?php endif ?>
<nav class="cm-actions" aria-label="Фильтр задач">
<?php foreach([''=>'Все задачи']+CM_SETTLEMENT_STATES as $code=>$label):
    $n=$code===''?array_sum($view['counts']):($view['counts'][$code]??0);
    if($f['state']===$code): ?><b aria-current="page"><?= h($label) ?> · <?= $n ?></b>
    <?php else: ?><a href="<?= $url(['state'=>$code]) ?>"><?= h($label) ?> · <?= $n ?></a><?php endif ?>
<?php endforeach ?>
</nav>
</section>
<?php if(!$view['rows']): ?>
<section class="cm-sheet"><?php cm_empty('Открытых задач по этим условиям нет.'); ?></section>
<?php endif ?>
<?php foreach($view['rows'] as $task): ?>
<article class="cm-sheet">
    <div class="cm-row">
        <h2><a href="<?= cm_page('orders').'?id='.$task['sale'] ?>">№<?= $task['sale'] ?></a> · <?= h($task['title']) ?></h2>
        <?php if(isset($task['amount'])): ?><strong><?= cm_rub($task['amount']) ?></strong><?php endif ?>
    </div>
    <div class="cm-row"><span><?= h(CM_SETTLEMENT_KINDS[$task['kind']].' · '.CM_SETTLEMENT_STATES[$task['bucket']]) ?></span>
        <?php if($task['status']!==''): ?><strong><?= h($task['status']) ?></strong><?php endif ?>
        <small><?= cm_time($task['stamp']).' · '.h($task['age']) ?></small></div>
    <p><?= h($task['hint']) ?></p>
    <div class="cm-actions"><a class="cm-button" href="<?= h($task['link']) ?>"><?= h($task['button']) ?></a>
        <?php if($task['kind']==='reverse'): ?><a href="<?= cm_page('returns').'?sale='.$task['sale'] ?>">Заявки на возврат</a><?php endif ?>
        <?php if($task['job']&&!in_array($task['jobstate'],['done','skipped'],true)): ?>
        <a href="<?= cm_page('jobs').'?job='.$task['job'] ?>">Задание №<?= $task['job'] ?> · <?= h(CM_JOB[$task['jobstate']]??'Проверить') ?></a>
        <?php if($task['next']>time()): ?><small>Не раньше <?= cm_time($task['next']) ?> мск</small><?php endif ?>
        <?php endif ?>
    </div>
</article>
<?php endforeach ?>
<?php if($view['pages']>1): ?>
<nav class="cm-actions" aria-label="Страницы задач">
    <?php if($view['page']>1): ?><a href="<?= $url(['page'=>$view['page']-1]) ?>">Предыдущие</a><?php endif ?>
    <span><?= $view['page'].' из '.$view['pages'] ?></span>
    <?php if($view['page']<$view['pages']): ?><a href="<?= $url(['page'=>$view['page']+1]) ?>">Следующие</a><?php endif ?>
</nav>
<?php endif ?>
