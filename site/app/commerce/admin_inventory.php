<?php
if(!defined('AVTOM'))exit;
cm_require(is_owner(),'Сверка остатков доступна владельцу.');
if(isset($_GET['guard'])||isset($result['guard_preview'])){
    require_once __DIR__.'/stock_guard_admin.php';
    cm_stock_guard_page($_GET,$result??[]);
    return;
}
$channels=cm_wh_channels();
if(isset($result['route'])):
    $check=$result['route'];$target=$check['target'];$c=$check['context'];
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Подтвердите склад Маркета</h2><a href="<?= h(cm_wh_url('inventory',['channel'=>$c['channel']])) ?>">Отменить</a></div>
<p><?= h($channels[$c['channel']]) ?> · кабинет №<?= $check['business'] ?></p>
<div class="cm-row"><span>Кампания №<?= $target['campaign'] ?></span><strong>Склад №<?= $target['warehouse'] ?></strong>
<?php if(isset($target['group'])): ?><strong>Группа №<?= $target['group'] ?></strong><?php endif ?></div>
<p>Склад будет использоваться для новых заданий по всем включённым привязкам этого магазина. Старые задания не перейдут на другой склад. После смены проверьте очередь и сверьте остатки.</p>
<?= cm_form('inventory_route_confirm',['token'=>$check['token']],'cm-stack')
    .($c['enabled']?cm_check('active_ok','Передача уже включена. Разрешаю применять новый склад для следующих заданий',false,true):'')
    .(isset($target['group'])?cm_check('group_ok','Подтверждаю, что общий остаток изменится на всех складах этой группы',false,true):'')
    .cm_check('confirm','Проверил кабинет, кампанию и склад',false,true)
    .cm_end('Сохранить проверенный склад') ?>
</section>
<?php return;endif;
if(isset($result['inventory'])):
    $plan=$result['inventory'];$channel=$plan['channel'];
?>
<section class="cm-sheet">
<div class="cm-row"><h2>Проверка перед отправкой</h2><a href="<?= h(cm_wh_url('inventory',$_GET)) ?>">Отменить</a></div>
<p>Магазин · <b><?= h($channels[$channel]) ?></b>. Изменится доступное количество на площадке. Запас на сайте останется прежним.</p>
<?php foreach($plan['items'] as $row): $target=$row['target']; ?>
<div class="cm-row">
<div><b><?= h($row['sku']) ?></b><small>Код на площадке · <?= h($row['remote']) ?></small>
<?php if(isset($target['warehouse'])): ?><small>Склад №<?= $target['warehouse'] ?><?= isset($target['campaign'])?' · кампания №'.$target['campaign']:'' ?><?= isset($target['group'])?' · группа №'.$target['group']:'' ?></small><?php endif ?>
<small>Проверено <?= cm_time($row['checked']) ?></small></div>
<span>Было <?= $row['actual'] ?> шт.</span><strong>Будет <?= $row['site'] ?> шт.</strong></div>
<?php endforeach ?>
<p>Перед постановкой в очередь проверим склад и количество ещё раз. Если данные изменились, потребуется новая сверка.</p>
<?= cm_form('inventory_confirm',['token'=>$result['token']],'cm-stack')
    .($plan['group']?cm_check('group_ok','Подтверждаю изменение остатков на всех складах группы Маркета',false,true):'')
    .cm_check('confirm','Сверил выбранные товары, склад и количество. Разрешаю отправку',false,true)
    .cm_end('Добавить в очередь · '.count($plan['items'])) ?>
</section>
<?php return;endif;
$sku=cm_text($_GET['sku']??'',120,true);
$default=q_val("SELECT l.market||'.'||l.shop FROM cm_link l JOIN products p ON p.id=l.product
    WHERE (?='' OR p.sku=?) ORDER BY l.enabled DESC,l.id LIMIT 1",[$sku,$sku]);
$channel=cm_text($_GET['channel']??$default??array_key_first($channels),40);
cm_require(isset($channels[$channel]),'Выберите магазин.');
[$market,$shop]=explode('.',$channel);
$filter=cm_text($_GET['filter']??'',25,true);
$filters=[''=>'Все привязки','diff'=>'Были расхождения','same'=>'Было совпадение','empty'=>'Без данных','error'=>'Ошибки чтения'];
cm_require(isset($filters[$filter]),'Выберите состояние сверки.');
$condition=match($filter){
    'diff'=>'i.actual<>i.site','same'=>'i.actual=i.site','empty'=>'i.actual IS NULL','error'=>"i.error<>''",default=>'1=1'};
$sql="SELECT l.*,p.sku,p.name,s.qty,s.buffer,s.revision,i.scope,i.actual,i.checked,i.started,i.target,i.error,i.site,i.job,
    j.state AS job_state,j.error AS job_error
    FROM cm_link l JOIN products p ON p.id=l.product LEFT JOIN cm_sale_stock s ON s.product=l.product
    LEFT JOIN cm_inventory i ON i.id=l.id LEFT JOIN cm_job j ON j.uniq=i.job
    WHERE l.market=? AND l.shop=? AND $condition";
$args=[$market,$shop];
if($sku!==''){
    cm_wh_register();
    $sql.=' AND (wh_upper(p.sku)=wh_upper(?) OR l.remote=? OR instr(wh_upper(p.name),wh_upper(?)))';
    array_push($args,$sku,$sku,$sku);
}
$page=cm_wh_page($sql,$args,'l.enabled DESC,p.sku,l.id',['size'=>25]+$_GET);
$context=null;$problem='';$saved=null;
try{
    $context=cm_inventory_context($channel);
    if($market==='ym')$saved=cm_inventory_route((int)$shop,(int)$context['location']);
}
catch(Throwable $e){$problem=cm_safe($e);}
?>
<div class="cm-top"><a href="<?= cm_page('stock') ?>">← К остаткам магазина</a>
<div class="cm-actions"><a href="<?= cm_page('connections').'?section=channels&amp;key='.rawurlencode($channel) ?>">Настройки магазина</a>
<a href="<?= h(cm_stock_guard_url()) ?>">Риски</a><a href="<?= h(cm_stock_guard_url(compact('channel'))) ?>">Сверить кабинет</a><a href="<?= cm_page('jobs') ?>">Очередь отправки</a></div></div>
<section class="cm-sheet">
<form method="get" class="cm-grid">
<?= cm_select('channel','Площадка и магазин',$channels,$channel)
    .cm_field('sku','Артикул, товар или код',$sku,'search',false)
    .cm_select('filter','Последнее чтение',$filters,$filter).cm_button('Показать привязки') ?>
</form>
<?php if($problem): ?><p class="cm-warning"><?= h($problem) ?></p>
<?php elseif(!$context['enabled']): ?><p class="cm-notice">Передача отключена. Доступно только чтение.</p><?php endif ?>
<?php if($market==='ym'&&$context):
    $current=$saved['target']??[];$legacy=($current['mode']??'')==='legacy';
    $mode=$legacy?'group':($current['mode']??'single');
    $warehouse=$mode==='single'?($current['warehouse']??''):'';
?>
<details <?= !$saved||$legacy?'open':'' ?>>
<summary>Склад для передачи остатков · <?= $saved?($legacy?'прежняя схема':'№'.$current['warehouse']):'нужно подтверждение' ?></summary>
<div class="cm-stack">
<?php if($legacy): ?><p>Прежнее подключение продолжает передавать остатки по кампании. Для перехода на новый метод Маркета проверьте склад и подтвердите выбор. Маркет планирует отключить прежний метод 2 июня 2027 года.</p>
<?php elseif($saved): ?><p>Кабинет №<?= $saved['business'] ?> · кампания №<?= $saved['campaign'] ?> · склад №<?= $current['warehouse'] ?><?= isset($current['group'])?' · группа №'.$current['group']:'' ?></p>
<small>Подтвердил <?= h($saved['actor']) ?> · <?= cm_time($saved['updated']) ?></small>
<?php else: ?><p>Проверьте и подтвердите склад для кампании №<?= h($context['location']) ?>. Затем включите передачу в настройках магазина.</p><?php endif ?>
<p>Укажите ID самостоятельного склада из кабинета. Если склады объединены в группу, выберите группу и оставьте поле ID пустым. Маркет определит склад по кампании.</p>
<?= cm_form('inventory_route',compact('channel')).cm_select('mode','Тип склада',['single'=>'Самостоятельный','group'=>'В группе складов'],$mode)
    .cm_field('warehouse','ID самостоятельного склада',$warehouse,'text',false,'inputmode="numeric"').cm_end('Проверить склад Маркета',false) ?>
</div></details>
<?php endif ?>
<?php if(!$page['rows']): ?>
<h2>Привязок по этим условиям нет</h2>
<p>Откройте <a href="<?= cm_page('stock').($sku!==''?'?sku='.rawurlencode($sku):'') ?>">остатки магазина</a>, выберите товар и настройте привязку к нужному магазину.</p>
<?php else: ?>
<div class="cm-row"><h2><?= h($channels[$channel]) ?></h2><span>Привязок · <?= $page['total'] ?></span></div>
<p>Отметьте товары и прочитайте остатки. На сайте для продажи доступно свободное количество за вычетом страхового запаса. Чтение сохраняет результат сверки на сайте.</p>
<?= cm_form('inventory_select',compact('channel'),'cm-stack') ?>
<?php if($market==='ym'&&$saved&&!$legacy): ?>
<?= cm_hidden('mode',$mode).cm_hidden('warehouse',$warehouse) ?>
<p>Чтение со склада №<?= $current['warehouse'] ?><?= isset($current['group'])?' · группа №'.$current['group']:'' ?></p>
<?php elseif($market==='ym'): ?>
<div class="cm-grid"><?= cm_select('mode','Склады кабинета',['single'=>'Самостоятельные','group'=>'Группы складов'],$mode??'single')
    .cm_field('warehouse','ID самостоятельного склада','','text',false,'inputmode="numeric"') ?></div>
<?php cm_empty('Для самостоятельного склада укажите его ID в кабинете. Для группы определим склад по кампании магазина. Группа разделяет один остаток.');endif ?>
<div class="cm-actions"><?= cm_button('Прочитать остатки',true,'name="operation" value="read"') ?></div>
<table><thead><tr><th>Товар</th><th>Привязка</th><th>На сайте</th><th>На площадке</th><th>Сверка</th><th>Время, МСК</th></tr></thead>
<tbody>
<?php foreach($page['rows'] as $r):
    $available=$r['revision']?max(0,$r['qty']-$r['buffer']):null;
    $issue=match(true){
        !$r['enabled']=>'Привязка отключена',!$context=>'Проверьте настройки',
        $r['warehouse']!==$context['location']=>'Другой склад или кампания',
        $available===null=>'Нет учёта на сайте',default=>''};
    $stale=$r['checked']&&(!$context||$r['scope']!==cm_inventory_scope($context,$r)||$r['checked']<time()-CM_INVENTORY_TTL);
    $diff=$available!==null&&$r['actual']!==null?$r['actual']-$available:null;
    $target=json_decode($r['target']??'{}',true);
    $status=match(true){
        $issue!==''=>$issue,!$r['started']=>'Ещё не проверяли',
        !$r['checked']=>$r['started']>time()-180?'Читаем данные':'Чтение прервалось',
        $r['error']!==''=>$r['error'],$r['job']!==null=>(CM_JOB[$r['job_state']]??'Задание завершено').' · проверьте повторно',
        $stale=>'Повторите чтение',$diff===0=>'Совпадает',$diff>0=>'На площадке больше на '.$diff,
        default=>'На площадке меньше на '.(-$diff)};
?>
<tr>
<td data-title="Товар"><div>
<?php if($issue===''): ?><label class="cm-check"><input type="checkbox" name="ids[<?= $r['id'] ?>]" value="<?= $r['binding_rev'] ?>"><b><?= h($r['sku']) ?></b></label>
<?php else: ?><b><?= h($r['sku']) ?></b><?php endif ?>
<a href="<?= cm_page('stock').'?sku='.rawurlencode($r['sku']) ?>"><?= h($r['name']) ?></a></div></td>
<td data-title="Привязка"><?= h($r['remote']) ?>
<?php if($r['warehouse']!==''): ?><small><?= $market==='ym'?'Кампания':'Склад' ?> №<?= h($r['warehouse']) ?></small><?php endif ?>
<?php if($market==='ym'&&isset($target['warehouse'])): ?><small>Склад №<?= $target['warehouse'] ?><?= isset($target['group'])?' · группа №'.$target['group']:'' ?></small><?php endif ?></td>
<td data-title="На сайте"><strong><?= $available??'—' ?></strong><?php if($r['buffer']): ?><small>Запас · <?= $r['buffer'] ?></small><?php endif ?></td>
<td data-title="На площадке"><b><?= $r['actual']??'—' ?></b></td>
<td data-title="Сверка"><?= h($status) ?><?php if($r['job_error']): ?><small><?= h($r['job_error']) ?></small><?php endif ?></td>
<td data-title="Время, МСК"><?= $r['checked']?cm_time($r['checked']):'—' ?></td>
</tr>
<?php endforeach ?>
</tbody></table>
<?php if(!empty($context['enabled'])): ?>
<p>Для повторной отправки отметьте только расхождения, проверенные за последние 15 минут. На следующем шаге проверьте количество для каждой позиции.</p>
<div class="cm-actions"><?= cm_button('Проверить перед отправкой',false,'name="operation" value="preview"') ?></div>
<?php endif ?>
</form>
<?php cm_wh_pager('inventory',compact('channel','sku','filter'),$page);endif ?>
</section>
