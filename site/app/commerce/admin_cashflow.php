<?php
if(!defined('AVTOM'))exit;

cm_require(is_owner(),'Календарь доступен владельцу.');
$tabsCF=['plan'=>'Прогноз','register'=>'Операции','add'=>'Добавить платёж','cut'=>'Остаток и резерв'];
$tabCF=cm_text($_GET['cash']??'plan',15);
if(!isset($tabsCF[$tabCF])&&$tabCF!=='item')$tabCF='plan';
$storeOptions=[''=>'Без привязки']+$channels;
$cut=cm_cf_cut();
$today=date('Y-m-d');
?>
<div class="cm-row"><h2>Платёжный календарь</h2><a href="<?= cm_page('finance') ?>">← К финансам</a></div>
<div class="biz-calendar-nav"><?php cm_nav($tabsCF,$tabCF==='item'?'register':$tabCF,'?cash='); ?></div>
<?php if(isset($result['statement'])){require __DIR__.'/admin_cash_statement.php';return;} ?>
<?php if($tabCF==='cut'): ?>
<section class="cm-sheet">
<h2>Сколько было на счёте в начале дня</h2>
<p>Укажите общий остаток по кассе и счетам до первого движения в выбранную дату. Резерв — сумма, которая должна оставаться доступной после расходов.</p>
<?= cm_form('cf_cut',['cut'=>$cut['id']??0],'cm-stack') ?>
<div class="biz-fields">
<?= cm_field('day','Дата остатка',$today,'date',true,'max="'.$today.'"'.($cut?' min="'.date('Y-m-d',$cut['day']).'"':''))
.cm_field('balance','Доступные деньги, ₽','','money')
.cm_field('reserve','Резерв, ₽',cm_decimal($cut['reserve']??0),'money') ?>
</div>
<?= cm_check('confirm','Я сверил сумму и дату по выписке',false,true) ?>
<div class="cm-actions"><?= cm_button('Сохранить остаток') ?><a href="?cash=plan">Открыть прогноз</a></div>
</form>
<p>Проведённые ранее операции сохранятся в истории. В прогнозе заново учитываются движения с указанной даты включительно. Проверьте, нет ли старых платежей со статусом «Ожидается».</p>
</section>
<?php if($cut): ?>
<section class="cm-sheet">
<h2>Последние сверки</h2>
<?php foreach(q_all('SELECT * FROM cm_cash_cut ORDER BY id DESC LIMIT 20') as $row): ?>
<div class="cm-row"><div><b><?= date('d.m.Y',$row['day']) ?></b><small><?= h($row['actor']) ?> · <?= cm_time($row['created']) ?></small></div>
<strong><?= cm_rub($row['balance']) ?></strong><span>Резерв <?= cm_rub($row['reserve']) ?></span></div>
<?php endforeach ?>
</section>
<?php endif ?>
<?php return;endif;
if($tabCF==='add'||$tabCF==='item'||$tabCF==='register'){require __DIR__.'/admin_cash_register.php';return;}
$fc=cm_cf_forecast($_GET);
$opt=$fc['options'];
$sim=['days'=>$opt['days'],'delay'=>$opt['delay'],'loss'=>cm_decimal($opt['loss']),'exclude'=>(int)$opt['exclude']];
$scenario=$opt['exclude']||$opt['delay']||$opt['loss'];
?>
<?php if(!$cut): ?>
<section class="cm-sheet">
<h2>Начните с остатка на утро</h2>
<p>Укажите сумму по выписке и резерв на непредвиденные расходы. Затем добавьте ожидаемые выплаты площадок и предстоящие закупки. Здесь можно вести план и сверять фактические движения. Деньги остаются на ваших счетах.</p>
<div class="cm-actions"><a href="?cash=cut" class="cm-button cm-primary">Указать остаток</a><a href="?cash=add">Внести план платежей</a></div>
</section>
<?php endif ?>
<section class="cm-sheet">
<div class="cm-row"><h2>План до <?= date('d.m.Y',$fc['last']) ?></h2><a class="cm-button cm-primary" href="?cash=add">Добавить платёж</a></div>
<?php if($cut): ?>
<div class="biz-report biz-watch-grid">
<div><small>Сейчас по учёту</small><strong><?= cm_rub($fc['balance']) ?></strong><small>Резерв <?= cm_rub($fc['reserve']) ?></small></div>
<div><small>Ожидаем</small><strong><?= cm_rub($fc['expected']) ?></strong><small>Без просроченных выплат</small></div>
<div><small>Предстоит оплатить</small><strong><?= cm_rub($fc['due']) ?></strong><small>Включая просроченные</small></div>
<div><small>Останется по плану</small><strong class="<?= $fc['actualEnd']<$fc['reserve']?'cm-negative':'' ?>"><?= cm_rub($fc['actualEnd']) ?></strong>
<small>К вечеру <?= date('d.m',$fc['last']) ?></small></div>
</div>
<details><summary>Из чего складывается текущая сумма</summary>
<p>На утро <?= date('d.m.Y',$cut['day']) ?> было <?= cm_rub($cut['balance']) ?>. Подтверждено поступлений на <?= cm_rub($fc['actual']['in']) ?> и списаний на <?= cm_rub($fc['actual']['out']) ?>.</p>
<div class="cm-actions"><a href="?cash=register&amp;show=confirmed">Проверить движения</a><a href="?cash=cut">Сверить остаток</a></div>
</details>
<?php endif ?>
<?php if($fc['overdueIn']||$fc['overdueOut']): ?>
<div class="cm-notice">Просроченные поступления на <?= cm_rub($fc['overdueIn']) ?> не увеличивают прогноз. Неоплаченные расходы на <?= cm_rub($fc['overdueOut']) ?> учитываются сегодня.
<a href="?cash=register&amp;show=late">Проверить просроченные</a></div>
<?php endif ?>
<?php if(!$fc['pending']): ?><p>В выбранном периоде нет запланированных операций. Укажите платежи с датами из договоров или добавьте закупки из учёта.</p><?php endif ?>
</section>
<section class="cm-sheet biz-projection" id="forecast">
<h2>Если выплаты задержатся</h2>
<p>Измените срок и сумму ожидаемых выплат маркетплейсов для проверки. Подтверждённые суммы и сам календарь сохранятся.</p>
<form method="get" class="cm-stack" action="#forecast">
<?= cm_hidden('cash','plan') ?>
<div class="biz-fields">
<?= cm_select('days','На какой срок',CM_CF_HORIZONS,$opt['days']).cm_field('delay','Задержка, дней',$opt['delay'],'number',true,'min="0" max="60"')
.cm_field('loss','Снижение выплат, %',cm_decimal($opt['loss']),'money') ?>
</div>
<?= cm_check('exclude','Проверить без всех ожидаемых поступлений',$opt['exclude']) ?>
<div class="cm-actions"><?= cm_button('Пересчитать прогноз') ?><?php if($scenario): ?><a href="?cash=plan&amp;days=<?= $opt['days'] ?>#forecast">Сбросить условия</a><?php endif ?>
<a href="<?= h('?'.http_build_query(['cash'=>'plan','cash_csv'=>1]+$sim)) ?>">Скачать прогноз CSV</a></div>
</form>
<?php if($cut): ?>
<div class="biz-report biz-watch-grid">
<div><small>Останется по сценарию</small><strong><?= cm_rub($fc['scenarioEnd']) ?></strong><small><?= $fc['muted']?'Поступит меньше на '.cm_rub($fc['muted']):'В пределах плана' ?></small></div>
<div><small>Самый низкий остаток</small><strong><?= cm_rub($fc['minimum']) ?></strong><small><?= date('d.m.Y',$fc['lowDay']) ?> до поступлений</small></div>
<div><small>Нужно до резерва</small><strong class="<?= $fc['gap']?'cm-negative':'' ?>"><?= cm_rub($fc['gap']) ?></strong>
<small><?= $fc['gap']?'Впервые ниже резерва '.date('d.m',$fc['firstGap']):'Резерв сохраняется' ?></small></div>
</div>
<?php if($fc['pending'])require __DIR__.'/admin_cash_chart.php'; ?>
<?php if($fc['gap']): ?><p class="cm-warning">К <?= date('d.m',$fc['firstGap']) ?> проверьте сроки оплат. Чтобы сохранить резерв на весь период, понадобится ещё <?= cm_rub($fc['gap']) ?>. <a href="?cash=register">Проверить платежи</a></p><?php endif ?>
<?php endif ?>
<p>Сначала вычитаем запланированные расходы дня, затем учитываем поступления. Так видна нехватка денег утром, даже если выплату обещали к вечеру.</p>
</section>
<?php if($fc['pending']): ?>
<section class="cm-sheet">
<div class="cm-row"><h2>Дни с платежами</h2><a href="?cash=register">Все операции</a></div>
<table class="biz-figures"><thead><tr><th>Дата</th><th>Поступит по плану</th><th>К оплате</th><th>Поступит по сценарию</th><th>До поступлений</th><th>В конце дня</th></tr></thead>
<tbody>
<?php foreach($fc['timeline'] as $day=>$row): if(!$row['count']&&!$row['scenario'])continue; ?>
<tr><td data-title="Дата"><?= date('d.m.Y',$day) ?></td>
<?php foreach(['incoming'=>'Поступит по плану','out'=>'К оплате','scenario'=>'Поступит по сценарию','low'=>'До поступлений','stress'=>'В конце дня'] as $k=>$caption): ?>
<td data-title="<?= $caption ?>" class="<?= $cut&&in_array($k,['stress','low'])&&$row[$k]<$fc['reserve']?'cm-negative':'' ?>"><?= cm_rub($row[$k]) ?></td>
<?php endforeach ?></tr>
<?php endforeach ?>
</tbody></table>
</section>
<?php endif ?>
