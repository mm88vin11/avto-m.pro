<?php
if(!defined('AVTOM'))exit;

$channels=cm_channels_list();
$base=cm_page('finance');
if(isset($_GET['cash'])){require __DIR__.'/admin_cashflow.php';return;}
if(isset($_GET['mix'])){require __DIR__.'/admin_mix.php';return;}
if(isset($_GET['compare'])){require __DIR__.'/admin_performance.php';return;}
if(isset($_GET['report'])){require __DIR__.'/admin_accruals.php';return;}
if(!empty($_GET['sale'])){
    $o=cm_fin_sale((int)$_GET['sale']);$sale=$o['id'];
    $values=$o['actual']??$o['expected']??[];
    echo '<div class="cm-row"><a href="'.$base.'">← К отчёту</a><a href="'.cm_page('orders').'?id='.$sale.'">Открыть заказ №'.$sale.'</a></div>';
    echo '<section class="cm-sheet"><div class="cm-row"><h2>Сверка заказа №'.$sale.'</h2><span>'.h($channels[$o['channel']]??$o['channel']).' · '.cm_time($o['created']).'</span></div>';
    foreach($o['lines'] as $l)echo '<div class="cm-row"><a href="'.cm_page('cost').'?'.h(http_build_query(['sku'=>$l['sku'],'channel'=>$o['channel']])).'">'.h($l['sku']).'</a><span>'.$l['qty'].' шт. × '.cm_rub($l['price']).'</span><b>'.cm_rub($l['qty']*$l['price']).'</b></div>';
    if(count($o['lines'])>1){
        echo '<details><summary>Как распределены суммы по товарам</summary>';
        foreach(cm_fin_parts($o) as $part){
            echo '<div class="cm-row"><span>'.h($part['sku']).'</span><span>Выручка '.cm_rub($part['rev']).'</span><span>Закупка '.cm_rub($part['fees']['purchase']??null).'</span><strong>Прибыль '.cm_rub($part['profit']).'</strong></div>';
        }
        cm_empty('Вклад каждой позиции оценочный. Выручка и расходы в сумме совпадают с заказом.');
        echo '</details>';
    }
    echo '<div class="biz-report">';
    foreach(['Скидка и бонусы'=>$o['discount']+$o['bonus'],'Доставка от покупателя'=>$o['freight'],'Возвраты'=>$o['returned'],'Выручка'=>$o['revenue']] as $title=>$amount)
        echo '<div><small>'.$title.'</small><strong>'.cm_rub($amount).'</strong></div>';
    echo '</div></section><section class="cm-sheet"><div class="cm-row"><h2>Расходы по документам</h2><span>'.cm_fin_basis($o).'</span></div>';
    if(!$o['actual'])cm_empty($o['issue']?:'Пока здесь расчётные суммы. Сверьте каждую с выпиской и отчётом о продажах.');
    cm_empty('Укажите расходы за весь заказ в рублях. Вернувшийся на склад товар исключите из закупки. Одинаковые удержания учитывайте один раз.');
    if($o['waiting']){echo '<a href="'.cm_page('returns').'">Проверить возвраты</a></section>';return;}
    $fromReport=[];
    if(isset($_GET['source'])){
        $source=cm_charge_order($sale,(int)$_GET['source']);
        $sourceId=$source['report']['id'];
        echo '<section class="biz-suggestions"><div class="cm-row"><h3>Удержания по отчёту №'.$sourceId.'</h3><a href="?report='.$sourceId.'">Вернуться к строкам</a></div>';
        foreach($source['totals'] as $k=>$n)echo '<div class="cm-row"><span>'.h(CM_CHARGE_BUCKET[$k]).'</span><b>'.cm_rub($n).'</b></div>';
        if($source['manual']||$source['info']||$source['credits'])cm_empty('Уточнить строк — '.$source['manual'].'. Справочных — '.$source['info'].'. Отдельно проверьте компенсации и итоговые суммы.');
        if(isset($_GET['fill'])){
            $values=array_replace($values,$source['allowed']);
            $fromReport=['charge_id'=>$sourceId,'charge_digest'=>$source['digest']];
            cm_empty('Подставлены суммы распознанных статей. Проверьте остальные расходы, укажите документ и подтвердите сверку.');
            echo '<a href="?sale='.$sale.'&amp;source='.$sourceId.'">Вернуть исходные суммы</a>';
        }elseif($source['allowed'])echo '<a class="cm-button" href="?sale='.$sale.'&amp;source='.$sourceId.'&amp;fill=1">Подставить суммы из отчёта</a>';
        echo '</section>';
    }
    echo cm_form('fin_settle',['id'=>$sale,'version'=>$o['version']]+$fromReport,'cm-stack biz-verify').'<div class="cm-grid">';
    foreach(CM_REAL as $k=>$name)echo cm_field($k,$name,isset($values[$k])?cm_decimal($values[$k]):'','money');
    echo cm_field('reference','Номер отчёта или документа',$o['reference']??'').'</div>';
    echo '<div class="cm-row"><span>Прибыль до общих расходов</span><output data-sales="'.$o['revenue'].'" class="cm-price">'.cm_rub($o['profit']).'</output></div>';
    echo '<div class="cm-row">'.cm_check('checked','Сверил расходы с документами',false,true).cm_button('Подтвердить суммы').'</div></form>';
    $history=q_all('SELECT * FROM cm_fin_history WHERE sale=? ORDER BY id DESC',[$sale]);
    if($history){
        echo '<details><summary>История сверки · '.count($history).'</summary>';
        foreach($history as $h){
            $a=json_decode($h['details'],true);
            echo '<div class="cm-row"><div>'.h($a['reference']).'<small>'.h($h['actor']).' · '.cm_time($h['created']).'</small></div><strong>'.cm_rub(array_sum(array_intersect_key($a['amounts'],CM_REAL))).'</strong></div>';
        }
        echo '</details>';
    }
    echo '</section>';return;
}
$period=cm_fin_period($_GET);$channel=$period['channel'];
$orders=cm_fin_orders($period);
$expenses=cm_fin_expenses($period);
$s=cm_fin_summary($orders,array_sum(array_column($expenses,'amount')));
$filter=['from'=>date('Y-m-d',$period['from']),'to'=>date('Y-m-d',$period['to']-1),'channel'=>$channel];
$href=fn($a)=>h($base.'?'.http_build_query($a+$filter));
$todo=count($orders)-$s['n']-count(array_filter($orders,fn($o)=>$o['state']==='cancelled'));
?>
<form method="get" class="cm-grid biz-filters biz-period">
<?= cm_field('from','Дата начала',$filter['from'],'date').cm_field('to','Дата окончания',$filter['to'],'date').cm_select('channel','Магазин',[''=>'Все магазины']+$channels,$channel).cm_button('Сформировать отчёт') ?>
</form>
<section class="cm-sheet biz-summary">
<h2>Результат продаж</h2><div class="cm-actions"><a href="?cash=plan">Платёжный календарь</a><a href="<?= $href(['mix'=>1]) ?>">Прибыль по товарам</a><a href="<?= $href(['compare'=>1]) ?>">Сравнить периоды</a><a href="<?= $href(['fin_export'=>1]) ?>">Скачать CSV</a><a class="cm-button" href="#expenses" data-expand="expenses">Добавить расход</a></div>
<div class="biz-report">
<div><small>Выручка</small><strong><?= cm_rub($s['revenue']) ?></strong><small>Получено заказов · <?= $s['n'] ?></small></div>
<div><small>Возвраты</small><strong><?= cm_rub($s['returns']) ?></strong><small>Уже вычтены из выручки</small></div>
<div><small>Общие расходы</small><strong><?= cm_rub($s['overhead']) ?></strong><small><?= $channel?'Только этот магазин':'Все подразделения' ?></small></div>
<div><small><?= $s['estimate']?'Ожидаемая прибыль':'Прибыль за период' ?></small><strong class="<?= $s['net']<0?'cm-negative':'' ?>"><?= cm_rub($s['net']) ?></strong><small><?= $s['margin']!==null?'Маржа '.str_replace('.',',',$s['margin']).'%':($s['incomplete']?'Расходы неполные':'Нет выручки') ?></small></div>
</div>
<?php if(!$s['n']): ?>
<p>Здесь появятся результаты по полученным заказам за выбранный период. <?php if($todo): ?><a href="<?= cm_page('orders') ?>">В работе · <?= $todo ?></a><?php else: ?><a href="<?= cm_page('cost') ?>">Рассчитать цену до продажи</a><?php endif ?></p>
<?php else: ?>
<div class="cm-row"><span>Сверено по документам · <b><?= $s['actual'] ?> из <?= $s['n'] ?></b></span><span>По расчёту · <?= $s['estimate'] ?></span>
<?php if($s['incomplete']): ?><a href="<?= $href(['basis'=>'incomplete']) ?>#orders">Уточнить расходы · <?= $s['incomplete'] ?></a><?php endif ?></div>
<?php if($s['incomplete'])cm_empty('Нужна сверка части заказов. Прибыль за весь период пока скрыта. Откройте заказ и заполните суммы по документам.');
elseif($s['estimate'])cm_empty('До сверки берём закупку и тариф на дату заказа. Скидки и бонусы уже учтены.');
foreach($s['byChannel'] as $key=>$a): ?>
<div class="biz-channel"><a href="<?= $href(['channel'=>$key]) ?>"><?= h($channels[$key]??$key) ?></a>
<meter min="0" max="<?= max(1,$s['revenue']) ?>" value="<?= max(0,$a['revenue']) ?>"></meter>
<span><?= cm_rub($a['revenue']) ?></span><span><?= $a['unknown']?'Нужна сверка':'До общих расходов '.cm_rub($a['profit']) ?></span></div>
<?php endforeach;endif ?>
<?php if($channel)cm_empty('Общие расходы без привязки к магазину входят только в отчёт по всем магазинам.') ?>
</section>
<?php if(isset($result['docs'])): ?>
<section class="cm-sheet">
<div class="cm-row"><h2>Сверка по таблице · <?= count($result['docs']) ?></h2><a href="<?= $href([]) ?>">Отменить</a></div>
<p>Строки с пустым документом пропущены. После подтверждения суммы расходов в списке заменят прежние. История сохранится в каждом заказе.</p>
<?php foreach($result['docs'] as $id=>$a): ?>
<div class="cm-row"><div><strong>№<?= $id ?> · <?= h($a['values']['reference']) ?></strong>
<small><?= $a['basis']==='actual'?'Повторная сверка':'Первая сверка' ?> · выручка <?= cm_rub($a['revenue']) ?></small></div>
<span>Прибыль <?= cm_rub($a['before']) ?> → <b><?= cm_rub($a['profit']) ?></b></span></div>
<?php endforeach ?>
<?= cm_form('fin_commit',['key'=>$result['key']],'cm-row').cm_check('confirm','Проверил расходы и документы',false,true).cm_end('Подтвердить сверку') ?>
</section>
<?php return;endif ?>
<section class="cm-sheet">
<div class="cm-row"><div><h2>Сверка с площадками</h2><small>Загрузите удержания по заказам и проверьте расходы перед подтверждением.</small></div><a class="cm-button" href="<?= $href(['report'=>0]) ?>">Отчёты WB, Ozon и Маркета</a></div>
<?php $fbo=cm_fbo_summary($filter);if($fbo['orders']): ?>
<div class="cm-row"><div><h3>Со складов площадок</h3><small>Получено · <?= $fbo['delivered'] ?> на <?= cm_rub($fbo['amount']) ?>. Показаны отдельно от прибыли магазина.</small></div>
<a href="<?= h(cm_page('fbo').'?'.http_build_query($filter)) ?>">Проверить заказы · <?= $fbo['orders'] ?></a></div>
<?php endif ?>
<details id="statement">
<summary>Сверить несколько заказов по таблице</summary>
<div class="cm-stack">
<p>Скачайте заказы выбранного периода. Проверьте расходы по документам в рублях. Если расхода нет, впишите ноль. Заполните поле «Документ» только в проверенных строках. Остальные заказы останутся как есть.</p>
<a href="<?= $href(['fin_export'=>'template']) ?>">Скачать шаблон сверки</a>
<form method="post" enctype="multipart/form-data" class="cm-actions"><?= csrf_field().cm_hidden('task','fin_import').cm_field('sheet','Таблица CSV до 5 МБ','','file',true,'accept=".csv"').cm_button('Проверить таблицу',false) ?></form>
</div></details>
<?php if($s['n']): ?>
<details><summary>Вклад товаров в выручку · ABC-анализ</summary>
<p class="cm-quiet">А — товары, дающие первые 80% выручки, В — следующие 15%, С — оставшиеся. Порог определяет сумма до добавления товара. По заказам с несколькими товарами распределяем выручку по стоимости позиций, возвраты относим к их товарам. Закупку и удержания делим по каждой статье расходов с учётом расчёта на дату заказа. Для решения по конкретной цене используйте расчёт по артикулу.</p>
<a href="<?= $href(['fin_export'=>'abc']) ?>">Скачать анализ всех артикулов</a>
<table><thead><tr><th>Группа</th><th>Артикул</th><th>Выручка</th><th>Доля</th><th>Прибыль до общих затрат</th></tr></thead><tbody>
<?php foreach(array_slice(cm_fin_assortment($orders),0,20) as $a): ?>
<tr><td data-title="Группа"><?= $a['class'] ?></td><td data-title="Артикул"><a href="<?= cm_page('cost').'?sku='.rawurlencode($a['sku']).'&amp;channel='.rawurlencode($channel?:'site.0') ?>"><?= h($a['sku']) ?></a></td><td data-title="Выручка"><?= cm_rub($a['rev']) ?></td>
<td data-title="Доля"><?= $a['share']!==null?str_replace('.',',',$a['share']).'%':'—' ?></td><td data-title="Прибыль"><?= $a['unknown']?'Нужна сверка':(($a['est']?'≈ ':'').cm_rub($a['profit'])) ?></td></tr>
<?php endforeach ?></tbody></table>
</details>
<?php endif ?>
</section>
<section class="cm-sheet" id="orders">
<div class="cm-row"><h2>Расходы по заказам</h2><div class="cm-actions">
<?php $basis=$_GET['basis']??'';
foreach([''=>'Все полученные','incomplete'=>'Нужны расходы','estimate'=>'По расчёту','actual'=>'Сверены'] as $k=>$name)
    echo '<a class="cm-button'.($k===$basis?' cm-primary':'').'" href="'.$href(['basis'=>$k]).'#orders">'.$name.'</a>';
$visible=array_filter($orders,fn($o)=>$o['state']==='done'&&(!$basis||$o['basis']===$basis));
$page=max(1,(int)($_GET['page']??1)); ?>
</div></div>
<?php if(!$visible)cm_empty('По выбранным условиям полученных заказов нет. Измените даты или магазин.');else{ ?>
<table><thead><tr><th>Заказ</th><th>Магазин</th><th>Выручка</th><th>До общих расходов</th><th>Маржа</th><th>Сверка</th></tr></thead><tbody>
<?php foreach(array_slice($visible,($page-1)*30,30) as $o): ?>
<tr><td data-title="Заказ"><a href="<?= $base.'?sale='.$o['id'] ?>">№<?= $o['id'] ?> · <?= date('d.m',$o['created']) ?></a></td>
<td data-title="Магазин"><?= h($channels[$o['channel']]??$o['channel']) ?></td><td data-title="Выручка"><?= cm_rub($o['revenue']) ?></td>
<td data-title="До общих расходов" class="<?= $o['profit']<0?'cm-negative':'' ?>"><?= cm_rub($o['profit']) ?></td><td data-title="Маржа"><?= $o['margin']!==null?str_replace('.',',',$o['margin']).'%':'—' ?></td>
<td data-title="Сверка"><a href="<?= $base.'?sale='.$o['id'] ?>"><?= cm_fin_basis($o) ?></a></td></tr>
<?php endforeach ?></tbody></table>
<div class="cm-actions"><?php foreach([-1=>'Назад',1=>'Далее'] as $i=>$text)if($page+$i>0&&($page+$i-1)*30<count($visible))echo '<a href="'.$href(['page'=>$page+$i,'basis'=>$basis]).'#orders">'.$text.'</a>'; ?></div>
<?php } ?>
</section>
<section class="cm-sheet">
<details id="expenses" <?= $why?'open':'' ?>><summary>Общие расходы · <?= cm_rub($s['overhead']) ?></summary>
<p>Запишите расходы, которые ещё не учли в заказах. Дата определяет месяц отчёта.</p>
<?= cm_form('fin_expense',['nonce'=>cm_id()]).cm_field('booked','Дата расхода',$filter['to'],'date').cm_select('category','Статья',CM_BILLS).cm_select('channel','Магазин',[''=>'Общий расход']+$channels,$channel).cm_field('amount','Сумма, ₽','','money').cm_field('note','Назначение').cm_end('Сохранить расход') ?>
</details>
<?php foreach($expenses as $e): ?>
<div class="cm-row"><div><b><?= h(CM_BILLS[$e['category']].' · '.$e['note']) ?></b><small><?= date('d.m.Y',$e['booked']).' · '.h($channels[$e['channel']]??'Общий расход').' · '.h($e['actor']) ?></small></div><b><?= cm_rub($e['amount']) ?></b>
<details><summary>Отменить</summary><?= cm_form('fin_void',['id'=>$e['id']],'cm-actions').cm_check('confirm','Исключить из отчёта',false,true).cm_end('Подтвердить',false) ?></details></div>
<?php endforeach ?>
</section>
