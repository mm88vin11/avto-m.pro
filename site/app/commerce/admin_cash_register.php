<?php
if(!defined('AVTOM'))exit;

if($tabCF==='add'){
    $source=cm_cf_origin($_GET);
    $recent=q_all("SELECT p.id,p.name FROM cm_purchase p WHERE p.state IN ('ordered','received')
        AND NOT EXISTS(SELECT 1 FROM cm_cash_plan x WHERE x.purchase=p.id AND x.state<>'void') ORDER BY p.id DESC LIMIT 25");
    $bills=q_all("SELECT id,note,booked,amount FROM cm_expense e WHERE voided IS NULL
        AND NOT EXISTS(SELECT 1 FROM cm_cash_plan x WHERE x.expense=e.id AND x.state<>'void') ORDER BY booked DESC,id DESC LIMIT 25");
?>
<section class="cm-sheet">
<h2>Новый платёж</h2>
<p>Добавьте ожидаемое поступление или расход. Для маркетплейса укажите сумму к перечислению после удержаний. Для покупки используйте договор или заказ поставщику.</p>
<?php if(!$source): ?>
<details><summary>Взять сумму из закупки или расхода</summary>
<p>Здесь последние 25 документов каждого вида без записи в календаре. Ранние можно найти по номеру. Проверьте по выписке, нет ли дублирующей записи вручную.</p>
<form method="get" class="cm-actions">
<?= cm_hidden('cash','add').cm_select('origin','Документ',['purchase'=>'Закупка','expense'=>'Расход'])
.cm_field('source_id','Номер документа','','number',true,'min="1"').cm_button('Найти документ',false) ?>
</form>
<?php foreach($recent as $p): ?>
<div class="cm-row"><a href="?cash=add&amp;origin=purchase&amp;source_id=<?= $p['id'] ?>">Закупка №<?= $p['id'] ?></a><span><?= h($p['name']) ?></span></div>
<?php endforeach ?>
<?php foreach($bills as $e): ?>
<div class="cm-row"><div><a href="?cash=add&amp;origin=expense&amp;source_id=<?= $e['id'] ?>">Расход №<?= $e['id'] ?></a>
<small><?= date('d.m.Y',$e['booked']) ?> · <?= h($e['note']) ?></small></div><b><?= cm_rub($e['amount']) ?></b></div>
<?php endforeach ?>
</details>
<?php endif ?>
<?= cm_form('cf_add',['nonce'=>cm_id()],'cm-stack') ?>
<?php if($source): ?>
<?= cm_hidden('origin',$_GET['origin']).cm_hidden('source_id',$_GET['source_id']).cm_hidden('origin_stamp',$source['origin_stamp']) ?>
<div class="cm-row"><div><b><?= h($source['title']) ?></b>
<small>План одной выплаты по документу</small></div><strong><?= cm_rub($source['amount']) ?></strong></div>
<?= cm_field('due','Плановая дата',$today,'date') ?>
<?php else: ?>
<?= cm_field('title','Назначение платежа','','text',true,'maxlength="230" placeholder="Например, выплата за неделю"') ?>
<div class="biz-fields">
<?= cm_select('category','Вид операции',array_map(static fn($v)=>($v[0]==='in'?'Приход':'Расход').' · '.$v[1],CM_CF_CATEGORY))
.cm_select('channel','Магазин',$storeOptions,'')
.cm_field('amount','Сумма одного платежа, ₽','','money')
.cm_field('due','Плановая дата',$today,'date') ?>
</div>
<details><summary>Повторять по графику</summary>
<div class="biz-fields">
<?= cm_select('term','Повторять',CM_CF_TERM).cm_field('count','Всего платежей, включая первый',2,'number',false,'min="2" max="24"') ?>
</div>
<p>Сразу добавятся отдельные операции. Если нужного числа в месяце нет, платёж попадёт на последний день этого месяца.</p>
</details>
<?php endif ?>
<div class="cm-actions"><?= cm_button('Добавить в план') ?><a href="?cash=register">Все операции</a></div>
</form>
<small>Сохранение плана не оплачивает счета и не добавляет расходы в прибыль повторно.</small>
</section>
<?php return; }
if($tabCF==='register'){
    $reg=cm_cf_register($_GET);
    $params=['cash'=>'register','store'=>$reg['channel'],'find'=>$reg['find'],'date'=>$reg['theDay'],'show'=>$reg['state']];
    $to=static fn($i)=>h('?'.http_build_query($params+['page'=>$i]));
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Операции · <?= $reg['qty'] ?></h2><a class="cm-button cm-primary" href="?cash=add">Добавить платёж</a></div>
<form method="get" class="biz-fields">
<?= cm_hidden('cash','register')
.cm_field('find','Название или документ',$reg['find'],'text',false,'maxlength="110"')
.cm_select('show','Статус',CM_CF_STATE+['late'=>'Просрочено'],$reg['state'])
.cm_select('store','Магазин',[''=>'Все магазины']+$channels,$reg['channel'])
.cm_field('date','Плановая дата или день оплаты',$reg['theDay'],'date',false) ?>
<div class="cm-actions"><?= cm_button('Найти платежи') ?><a href="?cash=register">Сбросить</a></div>
</form>
<?php if($reg['rows']&&in_array($reg['state'],['expected','late'],true)): ?>
<details id="statement">
<summary>Сверить по таблице</summary>
<p>Скачайте CSV с этой страницы. Оставьте первые шесть столбцов без изменений. Дополните строки, которые провели по выписке. Пример даты — <?= $today ?>. При расхождении сумм заполните последний столбец.</p>
<p>Используйте только этот шаблон. Не загружайте банковские реквизиты, данные карт или полную выписку.</p>
<a class="cm-button" href="<?= h('?'.http_build_query(['cash_sheet'=>1,'page'=>$reg['page']]+$params)) ?>">Скачать шаблон платежей</a>
<form method="post" enctype="multipart/form-data" class="cm-actions">
<?= csrf_field().cm_hidden('task','cf_upload').cm_field('sheet','Заполненный CSV','','file',true,'accept=".csv,text/csv"').cm_end('Проверить таблицу',false) ?>
</details>
<?php endif ?>
<?php if(!$reg['rows'])cm_empty('Нет платежей по этим условиям. Проверьте статус или создайте план.'); ?>
<?php foreach($reg['rows'] as $item):
    $late=$item['state']==='expected'&&$item['due']<cm_cf_day(time(),0);
    $date=$item['paid']??$item['due']; ?>
<div class="cm-row">
<div><a href="?cash=item&amp;entry=<?= $item['id'] ?>"><?= h($item['title']) ?></a>
<small>№<?= $item['id'] ?> · <?= h(CM_CF_CATEGORY[$item['category']][1]) ?><?= $item['channel']!==''?' · '.h($channels[$item['channel']]??$item['channel']):'' ?></small></div>
<div><b><?= ($item['direction']==='out'?'−':'+').cm_rub($item['actual']??$item['amount']) ?></b>
<small class="<?= $late?'cm-negative':'' ?>"><?= date('d.m.Y',$date) ?> · <?= $late?'Просрочено':CM_CF_STATE[$item['state']] ?></small></div>
</div>
<?php endforeach ?>
<?php if($reg['pages']>1): ?>
<nav class="cm-row" aria-label="Страницы операций">
<?php if($reg['page']>1): ?><a href="<?= $to($reg['page']-1) ?>">← Назад</a><?php endif ?>
<span>Страница <?= $reg['page'] ?> из <?= $reg['pages'] ?></span>
<?php if($reg['page']<$reg['pages']): ?><a href="<?= $to($reg['page']+1) ?>">Далее →</a><?php endif ?>
</nav>
<?php endif ?>
</section>
<?php return; }

$entry=cm_int($_GET['entry']??0,1,2147483647);
$item=q_one('SELECT * FROM cm_cash_plan WHERE id=?',[$entry]);
cm_require($item,'Платёж не найден.');
$args=['id'=>$entry,'rev'=>$item['revision']];
$alert=cm_cf_alert($item);
$rows=q_all('SELECT id,amount,due,state FROM cm_cash_plan WHERE series=? ORDER BY id',[$item['series']]);
?>
<section class="cm-sheet">
<div class="cm-row"><div><h2><?= h($item['title']) ?></h2>
<small>№<?= $entry ?> · <?= CM_CF_STATE[$item['state']] ?> · <?= h(CM_CF_CATEGORY[$item['category']][1]) ?></small></div>
<a href="?cash=register&amp;show=<?= h($item['state']) ?>">Все операции этого статуса</a></div>
<div class="cm-row"><span><?= $item['direction']==='in'?'Поступление':'Расход' ?> по плану · <?= date('d.m.Y',$item['due']) ?></span>
<strong><?= cm_rub($item['amount']) ?></strong></div>
<?php if($item['channel']): ?><p><?= h($channels[$item['channel']]??$item['channel']) ?></p><?php endif ?>
<?php if($alert): ?><p class="cm-warning"><?= h($alert) ?></p><?php endif ?>
<?php if($item['state']==='confirmed'): ?>
<div class="cm-row"><div><b>Выписка · <?= h($item['document']) ?></b><small><?= date('d.m.Y',$item['paid']) ?></small></div><strong><?= cm_rub($item['actual']) ?></strong></div>
<?php if($cut&&$item['paid']<$cut['day']): ?><p>Операция до последней сверки. Её сумма уже должна входить в остаток на начало дня.</p><?php endif ?>
<?php endif ?>
<?php if(count($rows)>1): ?>
<details><summary>Все даты этого платежа · <?= count($rows) ?></summary>
<?php foreach($rows as $part): ?>
<div class="cm-row"><a href="?cash=item&amp;entry=<?= $part['id'] ?>"><?= date('d.m.Y',$part['due']) ?></a><span><?= CM_CF_STATE[$part['state']] ?></span><b><?= cm_rub($part['amount']) ?></b></div>
<?php endforeach ?>
</details>
<?php endif ?>
</section>
<?php if($item['state']==='expected'&&!$alert): ?>
<section class="cm-sheet">
<h2>Сверить с выпиской</h2>
<?= cm_form('cf_post',$args,'cm-stack') ?>
<div class="biz-fields">
<?= cm_field('paid','Дата операции',$today,'date',true,'max="'.$today.'"')
.cm_field('actual','Фактическая сумма, ₽',cm_decimal($item['amount']),'money')
.cm_field('document','Номер операции в выписке','','text',true,'maxlength="80"') ?>
</div>
<?= cm_field('note','Причина расхождения, если сумма изменилась','','text',false,'maxlength="240"')
.cm_check('confirm','Вижу эту операцию в выписке. Платёж прошёл полностью',false,true) ?>
<div class="cm-actions"><?= cm_button('Подтвердить по выписке') ?></div>
</form>
<small>Запись влияет только на прогноз. Статусы оплаты заказов, прибыль и остатки покупателей сохранятся.</small>
</section>
<?php endif ?>
<section class="cm-sheet">
<?php if($item['state']==='expected'): ?>
<details><summary>Перенести платёж</summary>
<?= cm_form('cf_move',$args,'cm-actions')
.cm_field('due','Новая дата',date('Y-m-d',$item['due']),'date')
.cm_field('note','Причина переноса','','text',true,'maxlength="240"')
.cm_end('Перенести',false) ?>
</details>
<details><summary>Отменить план</summary>
<?= cm_form('cf_void',$args,'cm-stack')
.cm_field('note','Причина отмены','','text',true,'maxlength="240"')
.cm_check('confirm','Убрать эту запись из плана. Сохранить историю',false,true)
.cm_end('Отменить запись',false) ?>
</details>
<?php elseif($item['state']==='confirmed'): ?>
<details><summary>Исправить ошибочную отметку</summary>
<?= cm_form('cf_reopen',$args,'cm-stack')
.cm_field('note','Причина исправления','','text',true,'maxlength="240"')
.cm_check('confirm','Вернуть запись в ожидаемые платежи и сохранить историю',false,true)
.cm_end('Снять отметку',false) ?>
</details>
<?php endif ?>
<h2>История платежа</h2>
<?php foreach(q_all('SELECT * FROM cm_cash_audit WHERE plan=? ORDER BY revision DESC',[$entry]) as $log):
    $was=json_decode($log['snapshot'],true); ?>
<div class="cm-row">
<div><b><?= h($log['event']) ?></b>
<small><?= h($log['actor']) ?> · <?= cm_time($log['created']) ?></small>
<?php if($log['note']): ?><small><?= h($log['note']) ?></small><?php endif ?></div>
<div><?= cm_rub($was['actual']??$was['amount']) ?><small><?= date('d.m.Y',$was['paid']??$was['due']) ?> <?= h($was['document']) ?></small></div>
</div>
<?php endforeach ?>
</section>
