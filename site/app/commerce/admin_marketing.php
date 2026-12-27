<?php
if (!defined('AVTOM')) exit;
cm_require(is_owner(),'Рассылки доступны владельцу магазина.');
$mode=isset($result['marketing'])?'preview':($_GET['marketing']??'compose');
$page=min(100000,max(1,(int)($_GET['part']??1)));
$offset=($page-1)*40;
$policy=cm_mkt_policy();
$run=max(0,(int)($_GET['run']??0));
$link=static fn($values)=>'?'.h(http_build_query($values));
$pager=static function(int $count,array $values)use($link,$page,$offset){
    echo '<div class="cm-actions">';
    if($page>1)echo '<a class="cm-button" href="'.$link($values+['part'=>$page-1]).'">Назад</a>';
    if($count>$offset+40)echo '<a class="cm-button" href="'.$link($values+['part'=>$page+1]).'">Далее</a>';
    echo '</div>';
};
?>
<nav class="cm-actions" aria-label="Рассылки"><a href="/admin/commerce/crm">Покупатели и промокоды</a>
<a href="?marketing=compose">Новое письмо</a><a href="?marketing=history">История рассылок</a>
<a href="?marketing=settings">Настройки рассылок</a></nav>
<?php if($mode==='settings'){require __DIR__.'/admin_marketing_policy.php';return;} ?>
<?php if($mode==='history'): ?>
<section class="cm-sheet">
<?php if(!$run):
$items=q_all("SELECT c.*,SUM(m.state='sent') sent,SUM(m.state IN ('queued','sending')) waiting,SUM(m.state='review') issues FROM cm_mkt_campaign c
    LEFT JOIN cm_mkt_status m ON m.campaign=c.id GROUP BY c.id ORDER BY c.id DESC LIMIT 41 OFFSET $offset"); ?>
<h2>История рассылок</h2>
<?php if(!$items)cm_empty('Здесь появятся подтверждённые рассылки.');
foreach(array_slice($items,0,40) as $item):
$status=match(true){
    !empty($item['cancelled'])=>($item['sent']?'Остановлена':'Отменена'),$item['starts']>time()=>'Запланирована',
    $item['issues']>0=>'Нужна проверка',$item['waiting']>0=>'В очереди',default=>'Обработана'}; ?>
<div class="cm-row"><div><a href="?marketing=history&amp;run=<?= $item['id'] ?>"><?= h($item['subject']) ?></a>
<small><?= cm_time($item['starts']).' · '.h($item['actor']) ?></small></div><strong><?= $status ?></strong>
<span>Принято почтой · <?= (int)$item['sent'] ?> из <?= $item['audience'] ?></span>
<a class="cm-button" href="?marketing=history&amp;run=<?= $item['id'] ?>">Открыть</a></div>
<?php endforeach; $pager($offset+count($items),['marketing'=>'history']);
else:
$record=q_one('SELECT * FROM cm_mkt_campaign WHERE id=?',[$run]);
cm_require($record,'Рассылка не найдена.');
$states=array_column(q_all("SELECT state,COUNT(*) n FROM cm_mkt_status WHERE campaign=? GROUP BY state",[$run]),'n','state');
$credited=q_val("SELECT COALESCE(SUM(bonus),0) FROM cm_ledger WHERE ref GLOB ?",['campaign:'.$record['batch'].':*']);
$items=q_all("SELECT m.*,c.name,c.email FROM cm_mkt_status m JOIN cm_customer c ON c.id=m.customer
    WHERE m.campaign=? ORDER BY c.id LIMIT 40 OFFSET $offset",[$run]);
?>
<div class="cm-top"><h2><?= h($record['subject']) ?></h2><small>Рассылка №<?= $run ?></small></div>
<div class="cm-row"><span>Запуск · <?= cm_time($record['starts']) ?></span>
<span>Подтвердил · <?= h($record['actor']) ?></span></div>
<div class="biz-report"><div>Получателей<strong><?= $record['audience'] ?></strong></div>
<div>Бюджет бонусов<strong><?= cm_rub($record['audience']*$record['bonus']) ?></strong></div>
<div>Начислено<strong><?= cm_rub($credited) ?></strong></div></div>
<details><summary>Условия отбора получателей</summary><p><?= h(cm_crm_segment_text(json_decode($record['segment'],true)?:[])) ?></p></details>
<p><?= nl2br(h($record['body'])) ?></p>
<?php if($record['cancelled']): ?>
<p class="cm-notice">Остановил <?= h($record['cancelled_by']) ?> · <?= cm_time($record['cancelled']) ?></p>
<?php elseif($record['starts']>time()): ?>
<?= cm_form('mkt_cancel',['id'=>$run],'cm-stack').cm_check('confirm','Отменить отложенную рассылку',false,true)
    .cm_end('Отменить запуск',false,'data-confirm="Отменить запуск для всех получателей?"') ?>
<?php elseif(q_val("SELECT 1 FROM cm_mkt_member WHERE campaign=? AND state='queued' LIMIT 1",[$run])): ?>
<p>Можно остановить ещё не переданные письма. Уже начатые отправки и начисления сохранятся.</p>
<?= cm_form('mkt_stop',['id'=>$run],'cm-stack').cm_check('confirm','Остановить оставшиеся письма этой рассылки',false,true)
    .cm_end('Остановить отправку',false,'data-confirm="Отменить оставшиеся письма этой рассылки?"') ?>
<?php endif ?>
<?php $response=cm_crm_response($run);if($response['sent']): ?>
<div class="cm-row"><h3>Отклик за 30 дней после письма</h3>
<a href="?marketing=compose&amp;previous=<?= $run ?>">Составить письмо для этой аудитории</a></div>
<div class="biz-report">
<div>Принято почтой<strong><?= $response['sent'] ?></strong></div>
<div>Заказали<strong><?= $response['buyers'] ?></strong></div>
<div>Доля покупателей<strong><?= cm_crm_fraction($response['buyers'],$response['sent']) ?></strong></div>
<div>Оборот<strong><?= cm_rub($response['turnover']) ?></strong></div>
</div>
<div class="cm-row"><span>Получено заказов · <?= $response['orders'] ?></span>
<span>Покупали и до письма · <?= $response['repeat_buyers'] ?></span>
<span>Отписались по ссылке · <?= $response['left'] ?></span></div>
<?php if($record['coupon']!==''): ?>
<div class="cm-row"><b>С промокодом <?= h($record['coupon']) ?></b>
<span>Заказов · <?= $response['coupon_orders'] ?></span><strong><?= cm_rub($response['coupon_revenue']) ?></strong></div>
<?php endif ?>
<details><summary>Как мы считаем отклик</summary>
<p>Учитываем полученные заказы сайта, созданные в течение 30 суток после приёма письма почтой. Если заказ подходит нескольким акциям, приоритет получает последняя с совпадающим промокодом. Без совпадения учитываем последнее письмо. Из сумм вычитаем возвраты. Оборот может измениться после получения или возврата товара.</p>
<p>Связь по времени не доказывает влияние письма на покупку. Открытия и переходы не отслеживаются. Отписки по ссылке считаем за весь срок её действия.</p>
</details>
<?php endif ?>
<div class="cm-top"><h3>Получатели</h3><a href="?marketing=history&amp;run=<?= $run ?>">Обновить статусы</a></div>
<div class="cm-actions"><?php foreach($states as $key=>$n)echo '<span>'.CM_MKT_STATES[$key].' · '.$n.'</span>'; ?></div>
<?php if(!empty($states['review'])): ?><p class="cm-warning">Сверьте спорные отправки с журналом почты. После начала попытки повторное письмо этому получателю в рамках рассылки заблокировано.</p><?php endif ?>
<?php foreach($items as $r): ?>
<div class="cm-row"><div><a href="?id=<?= $r['customer'] ?>"><?= h($r['name']) ?></a>
<small><?= h($r['email']) ?></small></div><span><?= cm_time($r['updated']) ?></span>
<strong><?= CM_MKT_STATES[$r['state']] ?></strong><?php if($r['note'])cm_empty($r['note']); ?></div>
<?php endforeach; $pager($record['audience'],['marketing'=>'history','run'=>$run]);endif ?>
</section>
<?php return;endif;
if($mode==='preview'):
$view=$result['marketing']??cm_marketing_checked($actor,$_SESSION['cm_mkt_preview']['batch']??'',$page);
$input=$view['input']; ?>
<section class="cm-sheet">
<div class="cm-top"><h2>Проверьте рассылку</h2><a href="?marketing=compose&amp;edit=1">Изменить условия и письмо</a></div>
<div class="biz-report">
<div>Получателей<strong><?= $view['count'] ?></strong></div>
<div>Каждому<strong><?= cm_rub($input['bonus']) ?></strong></div>
<div>Бюджет бонусов<strong><?= cm_rub($view['budget']) ?></strong></div>
</div>
<div class="cm-row"><strong><?= h($input['subject']) ?></strong>
<span><?= $input['starts']?'Запуск '.cm_time($input['starts']).' по Москве':'Запуск после подтверждения' ?></span></div>
<p><strong>Условия отбора</strong><br><?= h(cm_crm_segment_text($input['segment'])) ?></p>
<p><?= nl2br(h($view['body'])) ?></p>
<small>В конце письма будет личная ссылка для отписки. Перед отправкой ещё раз проверим согласие, выбранные условия и доступность промокода.</small>
<?php if($view['coupon'])cm_empty('У промокода осталось применений — '.$view['coupon']['quota'].'. Применения не резервируются.');
if(!$view['count']):cm_empty('Нет подписчиков по выбранным условиям. Измените фильтры и повторите проверку.');
else: ?>
<details open><summary>Получатели · <?= ($offset+1).'–'.($offset+count($view['rows'])).' из '.$view['count'] ?></summary>
<?php foreach($view['rows'] as $r): ?>
<div class="cm-row"><div><a href="?id=<?= $r['id'] ?>"><?= h($r['name']) ?></a><small><?= h($r['email']) ?></small></div>
<span><?= $r['received']?'Последнее получение · '.date('d.m.Y',$r['received']):'Покупок нет' ?></span>
<?php if(!empty($r['duplicate'])): ?><b>Совпало с другим письмом</b><?php endif ?>
<span>Покупок · <?= $r['purchases'] ?></span><span>Оборот · <?= cm_rub($r['turnover']) ?></span><span>Бонусы · <?= cm_rub($r['points']) ?></span></div>
<?php endforeach; $pager($view['count'],['marketing'=>'preview']); ?>
</details>
<small>Предпросмотр действует 15 минут. Если данные изменятся, потребуется новая проверка. Бонус начисляется перед попыткой отправки и останется на балансе, даже если почта не подтвердит приём.</small>
<?php $block=cm_mkt_block($policy,$view['count'],$view['budget'],$view['duplicates']); ?>
<?php if($block!==''): ?>
<p class="cm-warning"><?= h($block) ?> <a href="?marketing=settings">Настройки рассылок</a></p>
<?php elseif(cm_marketing_ready()&&cm_notice_ready()): ?>
<?= cm_form('mkt_confirm',['batch'=>$view['batch']],'cm-stack').cm_check('confirm','Проверил получателей, письмо и бюджет начислений',false,true)
    .cm_end($input['starts']?'Запланировать рассылку':'Подтвердить рассылку',true,'data-confirm="Подтвердить запуск рассылки?"') ?>
<?php else: ?>
<p class="cm-notice">Отправка отключена. Для запуска проверьте почту и разрешение на обмен в <a href="/admin/commerce/connections">подключениях</a>.</p>
<?php endif;endif ?>
</section>
<?php return;endif;
$templates=q_all('SELECT * FROM cm_mkt_template ORDER BY title');
$tid=(int)($_GET['template']??0);
$group=is_string($_GET['group']??null)?$_GET['group']:'';
$values=cm_crm_target($group);
if(isset($_GET['previous']))$values['previous']=cm_int($_GET['previous'],1,2147483647);
if($tid)$values+=(q_one('SELECT * FROM cm_mkt_template WHERE id=?',[$tid])??[]);
if((isset($_GET['edit'])||($_POST['task']??'')==='mkt_confirm')&&isset($_SESSION['cm_mkt_preview']['input'])){
    $draft=$_SESSION['cm_mkt_preview']['input'];
    $values=$draft+['code'=>$draft['coupon']];
    $values['bonus']=cm_decimal($draft['bonus']);
    $values['starts']=$draft['starts']?date('Y-m-d\TH:i',$draft['starts']):'';
    foreach($draft['segment'] as $key=>$v)if($v!==null){
        $values[$key]=match(true){
            str_starts_with($key,'received_')=>date('Y-m-d',$v),
            preg_match('/^(points|turnover)_/',$key)===1=>cm_decimal($v),
            default=>$v
        };
    }
}
if(in_array($_POST['task']??'',['mkt_template','mkt_preview'],true))$values=array_filter($_POST,'is_string')+$values;
$previous=[''=>'Любые подписчики'];
foreach(q_all("SELECT id,subject FROM cm_mkt_campaign c WHERE EXISTS(SELECT 1 FROM cm_mkt_member m WHERE m.campaign=c.id AND m.state='sent') ORDER BY id DESC LIMIT 100") as $m)
    $previous[$m['id']]='№'.$m['id'].' · '.$m['subject'];
if(!empty($values['previous'])&&!isset($previous[$values['previous']])){
    $old=cm_int($values['previous'],1,2147483647);
    $previous[$old]='№'.$old.' · '.(q_val('SELECT subject FROM cm_mkt_campaign WHERE id=?',[$old])?:'Проверьте рассылку');
}
$codes=[''=>'Без промокода'];
foreach(q_all('SELECT * FROM cm_coupon WHERE quota>0 AND expires>=? ORDER BY expires',[time()]) as $cp)
    $codes[$cp['code']]=$cp['code'].' · '.cm_decimal($cp['bp']).'% · осталось '.$cp['quota'];
?>
<section class="cm-sheet">
<div class="cm-top"><h2>Новое письмо</h2><a href="?marketing=settings">Настроить ограничения</a></div>
<?php if(!$policy['active']): ?><p class="cm-notice">Рекламные письма отключены. Можно сохранить шаблон или проверить аудиторию и бюджет.</p>
<?php else: ?><small>Ограничения магазина · до <?= $policy['audience'] ?> получателей · до <?= cm_rub($policy['budget']) ?> бонусов за рассылку · перерыв <?= $policy['gap'] ?> дн.</small><?php endif ?>
<p>В список попадут только подписчики с подтверждённой почтой. Пустые поля не ограничивают выборку.</p>
<details><summary>Шаблоны писем · <?= count($templates) ?></summary>
<?php foreach($templates as $tpl): ?>
<div class="cm-row"><strong><?= h($tpl['title']) ?></strong><span><?= h($tpl['subject']) ?></span>
<a href="<?= $link(['marketing'=>'compose','template'=>$tpl['id'],'group'=>$group]+array_intersect_key($_GET,['previous'=>true])) ?>">Использовать</a></div>
<?php endforeach ?>
<?= cm_form('mkt_template',[],'cm-stack').cm_field('title','Название шаблона',$values['title']??'','text',true,'maxlength="80"')
    .cm_field('subject','Тема шаблона',$values['subject']??'','text',true,'maxlength="120"')
    .cm_field('body','Текст шаблона',$values['body']??'','textarea',true,'maxlength="3000"') ?>
<small>Чтобы обновить шаблон, сохраните его под прежним названием.</small>
<?= cm_end('Сохранить шаблон',false) ?></details>
<?= cm_form('mkt_preview',[],'cm-stack') ?>
<h3>Получатели</h3>
<div class="biz-fields">
<?= cm_select('garage','Гараж',CM_MKT_GARAGE,$values['garage']??'')
    .cm_field('model','Марка или модель',$values['model']??'','text',false,'maxlength="100"')
    .cm_field('year_from','Год выпуска от',$values['year_from']??'','number',false,'min="1900"')
    .cm_field('year_to','Год выпуска до',$values['year_to']??'','number',false,'min="1900"') ?>
</div>
<div class="cm-grid">
<?= cm_select('history','Полученные заказы',CM_MKT_HISTORY,$values['history']??'')
    .cm_field('received_from','Последнее получение с',$values['received_from']??'','date',false)
    .cm_field('received_to','По дату включительно',$values['received_to']??'','date',false) ?>
</div>
<div class="biz-fields">
<?php foreach(['turnover'=>'Оборот','points'=>'Бонусы'] as $key=>$name){
    echo cm_field($key.'_from',$name.' от, ₽',$values[$key.'_from']??'','money',false)
        .cm_field($key.'_to',$name.' до, ₽',$values[$key.'_to']??'','money',false);
} ?>
</div>
<div class="cm-grid">
<?= cm_field('purchases_from','Покупок от',$values['purchases_from']??'','number',false,'min="0"').
    cm_field('purchases_to','Покупок до',$values['purchases_to']??'','number',false,'min="0"').
    cm_field('bought_sku','Артикул в полученном заказе',$values['bought_sku']??'','text',false,'maxlength="120"') ?>
</div>
<div class="cm-grid">
<?= cm_select('previous','Получатели прошлой рассылки',$previous,$values['previous']??'').
    cm_field('quiet_days','Перерыв между письмами, дней',$values['quiet_days']??'','number',false,'min="0" max="365"') ?>
</div>
<small>Учитываются полученные заказы сайта с положительной суммой после вычета возвратов. Артикул ищем целиком в составе такого заказа. Оборот включает доставку. При ограничении частоты также пропускаем начатые отправки с неизвестным результатом.</small>
<h3>Содержание и запуск</h3>
<?= cm_field('subject','Тема письма',$values['subject']??'','text',true,'maxlength="120"')
    .cm_field('body','Текст письма',$values['body']??'','textarea',true,'maxlength="3000"') ?>
<div class="cm-grid">
<?= cm_select('code','Промокод',$codes,$values['code']??'')
    .cm_field('bonus','Бонус каждому, ₽',$values['bonus']??'0','money')
    .cm_field('starts','Запуск по Москве',$values['starts']??'','datetime-local',false) ?>
</div>
<small>Без даты запуск возможен сразу после подтверждения. Получатели, уже применившие выбранный промокод, исключаются.</small>
<?= cm_end('Проверить получателей и бюджет') ?>
</section>
