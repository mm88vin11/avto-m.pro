<?php
if(!defined('AVTOM'))exit;

cm_require(is_owner(),'Очередь доступна владельцу.');
if(isset($_GET['notices'])){
    require __DIR__.'/admin_notices.php';
    return;
}
$shops=cm_wh_channels();
$health=cm_worker_health();
$last=$health['done'];
$sync=q_all('SELECT name,updated,error FROM cm_sync ORDER BY name');
$limited=q_all('SELECT * FROM cm_stock_gate WHERE until>? ORDER BY until',[time()]);
$bad=count(array_filter($sync,static fn($r)=>$r['error']!==''));
try{$view=cm_queue_query($_GET);}
catch(DomainException $e){echo '<p class="cm-warning">'.h($e->getMessage()).'</p><a href="'.cm_page('jobs').'">Сбросить фильтры</a>';return;}
$filter=['kind'=>$view['kind'],'state'=>$view['state'],'job'=>$view['id']?:''];
$uri=static fn(array $change=[])=>h(cm_page('jobs').'?'.http_build_query(array_filter($change+$filter,static fn($v)=>$v!=='')));
$readable=static fn($j)=>$j['can_poll']&&!$j['hold']&&$j['state']==='review'&&in_array($j['kind'],CM_JOB_POLL,true);
$batch=array_filter($view['jobs'],$readable);
?>
<section class="cm-sheet">
<div class="cm-row"><h2><?= h($health['title']) ?></h2>
<a class="cm-button" href="<?= $uri(['page'=>$view['page']]) ?>">Обновить страницу</a></div>
<p><?= h($health['message']) ?></p>
<?php if($last): ?>
<div class="cm-row"><span>Последний завершённый запуск · <?= cm_time($last['finished']) ?></span>
<span>Получено <?= $last['received'] ?> · обработано <?= $last['handled'] ?> · устарело <?= $last['folded'] ?></span></div>
<?php endif ?>
<?php if($health['stats']['n']): ?><small>Готовы к запуску · <?= $health['stats']['n'] ?>. Самое раннее задание от <?= cm_time($health['stats']['oldest']) ?>.</small><?php endif ?>
<?php foreach($limited as $pause): ?>
<p class="cm-notice"><?= h($shops[$pause['market'].'.'.$pause['shop']]??'Магазин') ?> · пауза в передаче остатков до <?= cm_time($pause['until']) ?>.</p>
<?php endforeach ?>
<div class="cm-actions">
<a class="cm-button" href="?notices=1">Служебные уведомления</a>
<a href="<?= cm_page('connections') ?>?section=check">Локальная диагностика</a>
<a href="<?= cm_page('connections') ?>">Настроить подключения</a>
</div>
<?php if($sync): ?>
<details<?= $bad?' open':'' ?>><summary>Последний обмен с магазинами<?= $bad?' · проверьте '.$bad:'' ?></summary>
<?php foreach($sync as $run):
    [$code,$shop,$type]=array_pad(explode('.',$run['name']),3,'');
    $title=($shops[$code.'.'.$shop]??'Магазин').' · '.(cm_conn_features($code)[$type]??'Обмен');
    if(str_ends_with($run['name'],'.history'))$title.=' · История';
?>
<div class="cm-row"><b><?= h($title) ?></b><span><?= cm_time($run['updated']) ?></span><span><?= h($run['error']?:'Успешно') ?></span></div>
<?php endforeach ?>
</details>
<?php endif ?>
</section>
<section class="cm-sheet">
<div class="cm-row"><h2>Очередь операций · <?= $view['total'] ?></h2>
<?php if(array_filter($filter)): ?><a href="<?= cm_page('jobs') ?>">Сбросить фильтры</a><?php endif ?>
</div>
<form class="biz-fields" method="get">
<?= cm_select('kind','Действие',[''=>'Все действия']+CM_KIND,$view['kind']) ?>
<?= cm_select('state','Статус',[''=>'Все статусы']+CM_JOB,$view['state']) ?>
<?= cm_field('job','Номер операции',$view['id']?:'','number',false,'min="1" max="2147483647" inputmode="numeric"') ?>
<?= cm_button('Найти операции') ?>
</form>
<nav class="cm-actions" aria-label="Статусы операций">
<?php foreach([''=>'Все','review'=>'Проверить','running'=>'В работе','retry'=>'Повторим','pending'=>'В очереди','done'=>'Выполнены','skipped'=>'Пропущены'] as $k=>$label):
    $count=$k===''?array_sum($view['counts']):($view['counts'][$k]??0);
    if(!$count&&$view['state']!==$k)continue;
?>
<a href="<?= $uri(['state'=>$k]) ?>"<?= $view['state']===$k?' aria-current="page"':'' ?>><?= $label ?> · <?= $count ?></a>
<?php endforeach ?>
</nav>
<?php if($batch): ?>
<form method="post" id="cm-poll-jobs" class="cm-stack">
<?= csrf_field().cm_hidden('task','queue_poll') ?>
<p>Отметьте нужные статусы ниже. Сервер запросит результат без повторного списания, возврата денег или создания новой накладной.</p>
<div class="cm-actions">
<label class="cm-check" data-job-master hidden><input type="checkbox" id="cm-poll-all">Все проверки на странице · <?= count($batch) ?></label>
<?= cm_button('Обновить выбранные статусы') ?>
</div>
</form>
<?php endif ?>
<?php if(!$view['jobs'])cm_empty(array_filter($filter)?'По этим условиям операций нет. Измените фильтры.':'Когда появятся задания, здесь можно будет проверить результат каждого.'); ?>
<?php foreach($view['jobs'] as $j):
    $name=CM_KIND[$j['kind']]??'Операция';
    $poll=$readable($j);
    $review=$j['state']==='review';
    $tip=cm_queue_tip($j);
    $late=$j['kind']==='order'&&$review&&str_contains($j['error'],'создан до смены состава');
    [$label,$target]=$j['context'];
?>
<article class="cm-job" data-state="<?= h($j['state']) ?>">
<div class="cm-row">
<?php if($poll): ?>
<label class="cm-check"><input type="checkbox" name="checks[<?= $j['id'] ?>]" value="<?= $j['updated'] ?>" form="cm-poll-jobs"><b>№<?= $j['id'] ?> · <?= h($name) ?></b></label>
<?php else: ?><b>№<?= $j['id'] ?> · <?= h($name) ?></b><?php endif ?>
<strong><?= h(CM_JOB[$j['state']]??'Уточните статус') ?></strong>
</div>
<small><?= cm_time($j['created']) ?> · попыток <?= $j['attempts'] ?>
<?php if($j['hold']||(in_array($j['state'],['retry','pending'],true)&&$j['next']>time())): ?> · не раньше <?= cm_time($j['next']) ?><?php endif ?></small>
<?php if($j['error']): ?><p><?= h($j['error']) ?></p><?php endif ?>
<?php if($tip!==''): ?><p><?= h($tip) ?></p><?php endif ?>
<?php if($review||$poll||$j['state']==='retry'): ?>
<div class="cm-actions">
<a href="<?= h($target) ?>"><?= h($label) ?></a>
<?php if($j['hold']): ?><span>Дождитесь разрешённого времени и обновите страницу.</span>
<?php elseif($late): ?>
<?= cm_form('package_late',['id'=>$j['id']],'cm-actions',cm_page('packages')).cm_end('Сверить состав заказа') ?>
<?php elseif($review&&in_array($j['kind'],['publish','wb_media','ozon_import'],true)): ?>
<a class="cm-button" href="<?= cm_page('cards') ?>?placements=1&amp;job=<?= $j['id'] ?>">Сверить отправку</a>
<?php if($poll)echo cm_form('queue_poll',['checks['.$j['id'].']'=>$j['updated']],'cm-actions').cm_end('Обновить статус',false); ?>
<?php elseif($poll): ?>
<?= cm_form('queue_poll',['checks['.$j['id'].']'=>$j['updated']],'cm-actions').cm_end('Обновить статус',false) ?>
<?php elseif($review&&$j['kind']==='email'&&q_val('SELECT 1 FROM cm_notice n JOIN cm_job j ON j.uniq=n.uniq WHERE j.id=?',[$j['id']])): ?>
<a href="?notices=1">Проверить отправку письма</a>
<?php elseif($review&&$j['kind']==='reply'): ?><a href="/admin/commerce/messages">Сверить ответ</a>
<?php elseif($review&&!in_array($j['kind'],['phone_code','phone_notice'],true)): ?>
<details><summary>Повторить операцию</summary>
<?= cm_form('retry',['id'=>$j['id']],'cm-stack').cm_check('checked','Убедился, что операция не выполнена',false,true).cm_end('Поставить в очередь',false) ?>
</details>
<?php endif ?>
</div>
<?php endif ?>
</article>
<?php endforeach ?>
<?php if($view['pages']>1): ?>
<nav class="cm-row" aria-label="Страницы операций">
<?php if($view['page']>1): ?><a href="<?= $uri(['page'=>$view['page']-1]) ?>">← Назад</a><?php endif ?>
<span><?= $view['page'] ?> из <?= $view['pages'] ?></span>
<?php if($view['page']<$view['pages']): ?><a href="<?= $uri(['page'=>$view['page']+1]) ?>">Следующие операции →</a><?php endif ?>
</nav>
<?php endif ?>
</section>
