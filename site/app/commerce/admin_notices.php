<?php
if(!defined('AVTOM'))exit;
cm_require(is_owner(),'Журнал служебных уведомлений доступен владельцу.');
$channels=['email'=>'Почта','sms'=>'SMS','call'=>'Звонок'];
$filters=[];$where=[];$args=[];
foreach(['channel'=>$channels,'topic'=>CM_NOTICE_TOPIC,'result'=>CM_NOTICE_STATES] as $key=>$choices){
    $value=$_GET[$key]??'';
    if($value==='')continue;
    cm_require(is_string($value)&&isset($choices[$value]),'Проверьте фильтр уведомлений.');
    $filters[$key]=$value;
    $where[]='n.'.($key==='result'?'state':$key).'=?';$args[]=$value;
}
if(($_GET['customer']??'')!==''){
    $filters['customer']=cm_int($_GET['customer'],1,2147483647);
    $where[]='n.customer=?';$args[]=$filters['customer'];
}
$number=cm_int($_GET['page']??1,1,1000000);
$offset=($number-1)*40;
$ready=cm_notice_ready();
$items=q_all("SELECT n.id,n.customer,n.channel,n.topic,n.target,n.state,n.reason,n.attempts,n.created,n.updated,n.expires,n.terms,
    j.id job,j.state queue,j.next FROM cm_notice n LEFT JOIN cm_job j ON j.uniq=n.uniq ".
    ($where?'WHERE '.implode(' AND ',$where):'')." ORDER BY n.id DESC LIMIT 41 OFFSET $offset",$args);
$today=q_one("SELECT COUNT(*) total,COALESCE(SUM(state='accepted'),0) accepted,
    COALESCE(SUM(state='blocked'),0) blocked,COALESCE(SUM(state='review'),0) uncertain
    FROM cm_notice WHERE created>=?",[time()-86400]);
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Служебные уведомления</h2><a href="?">К очереди</a></div>
<small>Все уведомления за последние 24 часа</small>
<div class="biz-report"><div>Создано<strong><?= $today['total'] ?></strong></div>
<div>Принято сервисом<strong><?= $today['accepted'] ?></strong></div>
<div>Остановлено<strong><?= $today['blocked'] ?></strong></div>
<div>Требует сверки<strong><?= $today['uncertain'] ?></strong></div></div>
<p>Подтверждение сервиса означает приём сообщения. Доставку на устройство и прочтение проверить здесь нельзя.</p>
<small>Повторное письмо доступно, если передача ещё не состоялась. При неопределённом результате сверьтесь с провайдером. Покупатель сам запрашивает новое SMS или звонок.</small>
<div class="cm-actions"><a href="?notices=1&amp;result=blocked">Остановленные</a>
<a href="?notices=1&amp;result=review">Требуют сверки</a>
<a href="/admin/commerce/crm?marketing=history">Рекламные письма</a>
<a href="/admin/commerce/connections">Проверить подключения</a></div>
</section>
<section class="cm-sheet">
<h2>История уведомлений</h2>
<form method="get" class="cm-stack">
<?= cm_hidden('notices','1') ?>
<div class="cm-grid">
<?= cm_select('channel','Канал',[''=>'Все']+$channels,$filters['channel']??'').
    cm_select('topic','Событие',[''=>'Все']+CM_NOTICE_TOPIC,$filters['topic']??'').
    cm_select('result','Результат',[''=>'Все']+CM_NOTICE_STATES,$filters['result']??'').
    cm_field('customer','Номер клиента',$filters['customer']??'','number',false,'min="1"') ?>
</div>
<div class="cm-actions"><?= cm_button('Показать') ?><a href="?notices=1">Очистить фильтры</a></div></form>
<?php if(!$items)cm_empty('По этим условиям уведомлений нет.');
foreach(array_slice($items,0,40) as $item):
    $retry=$item['channel']==='email'&&in_array($item['state'],['blocked','queued'],true)&&$item['queue']==='review'&&
        $item['attempts']<6&&$item['expires']>time()+30;
?>
<div class="cm-row">
<div><b><?= h(CM_NOTICE_TOPIC[$item['topic']]) ?></b>
<small><?= $channels[$item['channel']] ?> · №<?= $item['id'] ?> · <?= cm_time($item['created']) ?></small>
<a href="/admin/commerce/crm?id=<?= $item['customer'] ?>">Клиент №<?= $item['customer'] ?></a>
<?php if($item['channel']==='call'&&$item['terms']!==''): ?><small>Разрешён один звонок · условия <?= h($item['terms']) ?></small><?php endif ?>
<?php if($item['target']&&$item['topic']!=='supply'): ?>
<a href="/admin/commerce/orders?id=<?= $item['target'] ?>">Заказ №<?= $item['target'] ?></a>
<?php elseif($item['target']): ?><span>Запрос №<?= $item['target'] ?></span><?php endif ?>
</div>
<div><strong><?= h(CM_NOTICE_STATES[$item['state']]) ?></strong>
<small><?= cm_time($item['updated']) ?> · попыток <?= $item['attempts'] ?></small>
<?php if($item['reason']!=='')cm_empty(CM_NOTICE_REASON[$item['reason']]??'Сверьте результат.');
if($item['queue']==='retry'&&$item['state']==='blocked')cm_empty('Следующая попытка · '.cm_time($item['next']));
if($retry&&$ready): ?>
<details><summary>Повторить письмо</summary>
<?= cm_form('retry',['id'=>$item['job']],'cm-stack').cm_check('checked','Проверил настройки почты и разрешаю повтор',false,true).
    cm_end('Вернуть в очередь',false) ?></details>
<?php endif ?>
</div></div>
<?php endforeach ?>
<div class="cm-actions">
<?php foreach([-1=>'Предыдущие',1=>'Следующие'] as $step=>$label):
    if(($step<0&&$number===1)||($step>0&&count($items)<=40))continue; ?>
<a href="?<?= h(http_build_query(['notices'=>1,'page'=>$number+$step]+$filters)) ?>"><?= $label ?></a>
<?php endforeach ?>
</div>
</section>
