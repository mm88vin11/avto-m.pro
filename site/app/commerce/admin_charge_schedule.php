<?php
if(!defined('AVTOM'))exit;

$rules=array_column(q_all('SELECT channel,enabled,days,lag,every_days,hour,revision,updated,next,checked,detail,actor FROM cm_charge_schedule ORDER BY channel'),null,'channel');
$target=$_GET['schedule']??null;
if(!is_string($target)||!isset($shops[$target]))$target=null;
$basePlan=['days'=>14,'every_days'=>7,'hour'=>8,'lag'=>1,'revision'=>0,'enabled'=>0];
?>
<section class="cm-sheet" id="calendar">
<div class="cm-row"><h2>Отчёты по расписанию</h2>
<span>Включено · <?= count(array_filter($rules,static fn($item)=>$item['enabled'])) ?></span></div>
<p>Магазин может сам запрашивать удержания за прошедшие дни. Отчёты останутся в истории. Изменение расходов и цен требует вашего подтверждения.</p>
<?php if(!$shops): ?><a href="/admin/commerce/connections?section=channels">Подключить магазин</a><?php endif ?>
<?php foreach($shops as $key=>$name):
    $s=$rules[$key]??$basePlan;
    $period=cm_watch_period($s['next']??time(),$s['days'],$s['lag']);
    $post=['channel'=>$key,'rev'=>$s['revision']];
    $enabled=$s['enabled'];
    $last=q_one('SELECT run FROM cm_charge_timed WHERE channel=? ORDER BY run DESC LIMIT 1',[$key]);
    $editable=!empty(cm_cfg('channels',[])[$key]['accruals']);
?>
<div class="cm-row">
<div><b><?= h($name) ?></b>
<small><?= $enabled?CM_WATCH_PERIOD[$s['every_days']].' · следующий запрос после '.cm_time($s['next']):'Выключено' ?></small>
<?php if(!empty($s['detail'])): ?><small><?= h($s['detail']) ?></small><?php endif ?>
</div>
<div class="cm-actions">
<?php if($last): ?><a href="?report=<?= $last['run'] ?>">Отчёт №<?= $last['run'] ?></a><?php endif ?>
<?php if($target!==$key&&$editable): ?><a class="cm-button" href="?report=0&amp;schedule=<?= rawurlencode($key) ?>#calendar"><?= $enabled?'Изменить':'Настроить' ?></a>
<?php elseif(!$editable): ?><a href="/admin/commerce/connections?section=channels">Разрешить чтение отчётов</a><?php endif ?>
<?php if($enabled): ?>
<?= cm_form('watch_stop',$post,'').cm_end('Выключить расписание',false,'data-confirm="Прекратить автоматические запросы только для этого магазина?"') ?>
<?php endif ?>
</div>
</div>
<?php if($target===$key&&$editable): ?>
<?= cm_form('watch_save',$post,'cm-stack') ?>
<div class="biz-fields">
<?= cm_select('every_days','Как часто',CM_WATCH_PERIOD,$s['every_days']) ?>
<?= cm_field('hour','Час запроса по Москве',$s['hour'],'number',true,'min="0" max="23"') ?>
<?= cm_field('days','Дней в отчёте',$s['days'],'number',true,'min="1" max="31"') ?>
<?= cm_field('lag','Пропустить последних дней',$s['lag'],'number',true,'min="0" max="30"') ?>
</div>
<p>В отчёт входят только полные дни. Укажите 0, чтобы закончить вчерашним днём. Для опаздывающих начислений возьмите период длиннее интервала между запросами.</p>
<?php if($enabled): ?><small>По сохранённому расписанию ближайший отчёт охватит <?= h(date('d.m.Y',cm_fin_date($period['from']))) ?> — <?= h(date('d.m.Y',cm_fin_date($period['to']))) ?>.</small><?php endif ?>
<?= cm_check('confirm','Разрешаю чтение отчётов по расписанию для магазина «'.$name.'»',false,true) ?>
<div class="cm-actions"><?= cm_button($enabled?'Сохранить расписание':'Включить расписание') ?><a href="?report=0#calendar">Отменить</a></div>
</form>
<?php endif ?>
<?php endforeach ?>
</section>
